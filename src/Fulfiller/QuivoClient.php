<?php
/**
 * Quivo API client.
 *
 * @package Wareferry\Quivo
 */

namespace Wareferry\Quivo\Fulfiller;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Wareferry\Quivo\Core\Fulfilment\ApiException;
use Wareferry\Quivo\Core\Fulfilment\CancelsOrdersInterface;
use Wareferry\Quivo\Core\Fulfilment\Dto\ApiError;
use Wareferry\Quivo\Core\Fulfilment\Dto\OrderStatus;
use Wareferry\Quivo\Core\Fulfilment\Dto\OutboundOrderRequest;
use Wareferry\Quivo\Core\Fulfilment\Dto\ProductRegistration;
use Wareferry\Quivo\Core\Fulfilment\Dto\ShippedBatch;
use Wareferry\Quivo\Core\Fulfilment\Dto\StockBatch;
use Wareferry\Quivo\Core\Fulfilment\Dto\TrackingEvent;
use Wareferry\Quivo\Core\Fulfilment\Dto\Warehouse;
use Wareferry\Quivo\Core\Fulfilment\FulfilmentClientInterface;
use Wareferry\Quivo\Core\Fulfilment\ListsServicesInterface;
use Wareferry\Quivo\Core\Fulfilment\ListsWarehousesInterface;
use Wareferry\Quivo\Core\Fulfilment\RegistersProductsInterface;
use Wareferry\Quivo\Core\Fulfilment\ReportsBatchStockInterface;
use Wareferry\Quivo\Core\Fulfilment\ReportsShippedBatchesInterface;
use Wareferry\Quivo\Core\Fulfilment\TrackingStatusMap;
use Wareferry\Quivo\Fulfiller\Api\Endpoints;
use Wareferry\Quivo\Fulfiller\Api\QuivoTransport;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text; every place that shows one escapes it there.

/**
 * Maps the core's DTOs to Quivo's Connector API v2 (docs/QUIVO-API-SPEC.md).
 *
 * Orders are found by our reference, which is sent as both `orderIdentifier` (Quivo's
 * duplicate guard) and `orderReference`, with a search on `orderIdentifier` within our seller.
 *
 * Not implemented: a cost estimate. Quivo's only quote, POST /shipments/estimate, prices a
 * shipping label for a parcel weight (Send It Yourself), not a fulfilment order.
 */
final class QuivoClient implements FulfilmentClientInterface, CancelsOrdersInterface, ListsWarehousesInterface, ListsServicesInterface, ReportsBatchStockInterface, ReportsShippedBatchesInterface, RegistersProductsInterface {

	/**
	 * Warehouse code meaning "Quivo chooses" (no warehouseId sent).
	 */
	public const ANY_WAREHOUSE = 'any';

	/**
	 * Service code meaning "Quivo's shipping rules for the seller" (no shipping method sent).
	 */
	public const DEFAULT_SERVICE = 'default';

	/**
	 * Most pages followed in one listing, as a guard against a loop.
	 */
	private const MAX_PAGES = 20;

	/**
	 * SKUs per stock search (one `sellerSku:(… OR …)` query).
	 */
	private const SKUS_PER_QUERY = 50;

	/**
	 * Transport.
	 *
	 * @var QuivoTransport
	 */
	private QuivoTransport $transport;

	/**
	 * Tracking status map.
	 *
	 * @var TrackingStatusMap
	 */
	private TrackingStatusMap $tracking_map;

	/**
	 * Whether the recipient's email is sent (optional for Quivo).
	 *
	 * @var bool
	 */
	private bool $send_email;

	/**
	 * Whether the recipient's phone is sent (optional for Quivo).
	 *
	 * @var bool
	 */
	private bool $send_phone;

	/**
	 * Language of article names, one of Endpoints::ARTICLE_LANGUAGES.
	 *
	 * @var string
	 */
	private string $language;

	/**
	 * Seller id in use, once known.
	 *
	 * @var int
	 */
	private int $seller = 0;

	/**
	 * Constructor.
	 *
	 * @param QuivoTransport         $transport    Transport.
	 * @param bool                   $send_email   Whether to send the recipient's email.
	 * @param bool                   $send_phone   Whether to send the recipient's phone.
	 * @param string                 $language     Language of product names (EN by default).
	 * @param TrackingStatusMap|null $tracking_map Tracking map; defaults to the known Quivo values.
	 */
	public function __construct( QuivoTransport $transport, bool $send_email = false, bool $send_phone = false, string $language = 'EN', ?TrackingStatusMap $tracking_map = null ) {
		$this->transport    = $transport;
		$this->send_email   = $send_email;
		$this->send_phone   = $send_phone;
		$this->language     = in_array( strtoupper( $language ), Endpoints::ARTICLE_LANGUAGES, true ) ? strtoupper( $language ) : 'EN';
		$this->tracking_map = $tracking_map ?? TrackingCodes::map();
	}

	/**
	 * Checks the credential (a token is obtained) and the seller.
	 *
	 * @throws ApiException When the credential or the seller fail.
	 */
	public function test_connection(): void {
		$this->seller = 0;
		$this->seller();
	}

	/**
	 * The seller orders are written for: the configured one (checked with GET /sellers/{id}),
	 * else the only seller the credential sees.
	 *
	 * @throws ApiException When there is none, or several and none is configured.
	 */
	public function seller(): int {
		if ( $this->seller > 0 ) {
			return $this->seller;
		}

		$configured = $this->transport->credentials()->get_seller_id();

		if ( $configured > 0 ) {
			$this->transport->call( 'GET', sprintf( Endpoints::PATH_SELLER, $configured ) );
			$this->seller = $configured;

			return $configured;
		}

		$sellers = array();

		foreach ( self::rows( $this->transport->call( 'GET', Endpoints::PATH_SELLERS, array( 'pageSize' => 50 ) ) ) as $seller ) {
			if ( isset( $seller['id'] ) && is_numeric( $seller['id'] ) ) {
				$sellers[ (int) $seller['id'] ] = self::text( $seller, 'name' );
			}
		}

		if ( array() === $sellers ) {
			throw new ApiException( new ApiError( ApiError::CODE_CONFIGURATION, 'This Quivo credential sees no seller. Create it in The Connector for the seller that owns the stock.' ) );
		}

		if ( count( $sellers ) > 1 ) {
			$list = array();
			foreach ( $sellers as $id => $name ) {
				$list[] = $id . ( '' !== $name ? ' (' . $name . ')' : '' );
			}

			throw new ApiException( new ApiError( ApiError::CODE_CONFIGURATION, sprintf( 'This Quivo credential sees several sellers (%s). Enter the one to use as the seller ID.', implode( ', ', $list ) ) ) );
		}

		$this->seller = (int) array_key_first( $sellers );

		return $this->seller;
	}

	/**
	 * Sends an order (POST /orders). Never retried.
	 *
	 * Quivo answers 200 with an OrderPostResult whose `status` is "OK" and an `orderId`, or
	 * another status with the failing `field` and a `message`. When it refuses the order, the
	 * order is looked up by reference first: if it exists, an earlier attempt created it, and
	 * this one counts as done. A 2xx that is not an OrderPostResult (empty or not JSON) is
	 * reported as retryable, never as a rejection, because the order may have been created.
	 *
	 * @param OutboundOrderRequest $request The order.
	 * @throws ApiException When Quivo rejects it.
	 */
	public function create_outbound_order( OutboundOrderRequest $request ): void {
		$body = self::order_body( $request, $this->seller(), $this->send_email, $this->send_phone );

		try {
			$result = $this->transport->call( 'POST', Endpoints::PATH_ORDERS, array(), $body, false );
		} catch ( ApiException $e ) {
			$status = $e->get_error()->get_http_status();

			// A 2xx that cannot be read (not JSON) may hide an accepted order: let the status check decide.
			if ( $status >= 200 && $status < 300 ) {
				throw new ApiException( self::unclear_answer( $status ), $e );
			}

			if ( $status >= 400 && $status < 500 && ! in_array( $status, array( 401, 403, 429 ), true ) && null !== $this->find_order( $request->get_reference() ) ) {
				return;
			}

			throw $e;
		}

		$outcome = strtoupper( self::text( $result, 'status' ) );

		// "OK" is success, with or without an orderId: the status call finds the order by reference.
		if ( 'OK' === $outcome ) {
			return;
		}

		// No OrderPostResult at all (an empty body): the order may exist, and the search index
		// may not show a brand-new order yet, so a lookup now could wrongly report it missing.
		if ( '' === $outcome ) {
			throw new ApiException( self::unclear_answer( 200 ) );
		}

		if ( null !== $this->find_order( $request->get_reference() ) ) {
			return;
		}

		$message = '' !== self::text( $result, 'message' ) ? self::text( $result, 'message' ) : 'Quivo did not accept the order.';
		$field   = self::text( $result, 'field' );

		throw new ApiException( new ApiError( ApiError::CODE_VALIDATION, $message, 200, self::text( $result, 'status' ), '' !== $field ? array( $field => $message ) : array() ) );
	}

	/**
	 * Error for a successful HTTP answer to POST /orders that does not say what happened. It is
	 * retryable, so the core keeps the order in "sending" and reconciles it through the status
	 * call instead of declaring it failed (a resend would then create a second order).
	 *
	 * @param int $status HTTP status.
	 */
	private static function unclear_answer( int $status ): ApiError {
		return new ApiError( ApiError::CODE_SERVER, 'Quivo answered without saying whether it created the order.', $status );
	}

	/**
	 * Request body for an order (OrderPost).
	 *
	 * Only what shipping needs: the recipient's name, company and address, the email and phone
	 * only when the merchant turned them on (both optional for Quivo), each line's SKU, name and
	 * quantity, and the customer's note for the warehouse. No prices: Quivo needs them only with
	 * hasInvoiceData, and customs values come from the article.
	 *
	 * @param OutboundOrderRequest $request    The order.
	 * @param int                  $seller     Seller id.
	 * @param bool                 $send_email Whether to include the email.
	 * @param bool                 $send_phone Whether to include the phone.
	 * @return array<string, mixed>
	 */
	public static function order_body( OutboundOrderRequest $request, int $seller, bool $send_email = false, bool $send_phone = false ): array {
		$recipient = $request->get_recipient();
		$reference = substr( $request->get_reference(), 0, Endpoints::MAX_ORDER_IDENTIFIER );
		$positions = array();

		foreach ( $request->get_lines() as $line ) {
			$positions[] = array(
				'sku'      => $line->get_sku(),
				'name'     => '' !== $line->get_name() ? $line->get_name() : $line->get_sku(),
				'quantity' => $line->get_quantity(),
			);
		}

		$body = array(
			'sellerId'        => $seller,
			'orderIdentifier' => $reference,
			'orderReference'  => $reference,
			'orderDate'       => $request->get_ordered_at()->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' ),
			'deliveryAddress' => self::filled(
				array(
					'name'        => $recipient->get_name(),
					'company'     => $recipient->get_company(),
					'phone'       => $send_phone ? $recipient->get_phone() : '',
					'email'       => $send_email ? $recipient->get_email() : '',
					'street'      => $recipient->get_address_1(),
					'street2'     => $recipient->get_address_2(),
					'zip'         => $recipient->get_postcode(),
					'city'        => $recipient->get_city(),
					'state'       => $recipient->get_state(),
					'countryIso2' => strtoupper( $recipient->get_country() ),
				)
			),
			'positions'       => $positions,
		);

		if ( ctype_digit( $request->get_warehouse_code() ) ) {
			$body['warehouseId'] = (int) $request->get_warehouse_code();
		}

		$service = trim( $request->get_service_code() );

		if ( '' !== $service && self::DEFAULT_SERVICE !== $service ) {
			$body['shippingMethodIdentifier'] = substr( $service, 0, Endpoints::MAX_SHIPPING_METHOD );
		}

		$note = trim( $request->get_customer_note() );

		if ( '' !== $note ) {
			$body['comment'] = mb_substr( $note, 0, Endpoints::MAX_COMMENT );
		}

		return array_merge( $body, $request->get_extra() );
	}

	/**
	 * Acceptance state of the order, from its status, errors and shipments (GET /orders).
	 *
	 * PENDING means Quivo cannot start for missing information: it is a problem when Quivo lists
	 * entity errors, and still being processed otherwise. PROCESSING and COMPLETED are accepted;
	 * CANCELLED is final.
	 *
	 * @param string $reference Merchant order reference.
	 * @throws ApiException When the order is unknown or the call fails.
	 */
	public function get_order_status( string $reference ): OrderStatus {
		$order  = $this->require_order( $reference );
		$status = strtoupper( self::text( $order, 'orderStatus' ) );
		$errors = array();

		foreach ( self::rows( $order['entityErrors'] ?? null ) as $error ) {
			$text = '' !== self::text( $error, 'errorMessage' ) ? self::text( $error, 'errorMessage' ) : self::text( $error, 'errorCode' );

			if ( '' !== $text ) {
				$errors[] = $text;
			}
		}

		switch ( $status ) {
			case Endpoints::ORDER_PROCESSING:
			case Endpoints::ORDER_COMPLETED:
				$state = OrderStatus::STATE_ACCEPTED;
				break;
			case Endpoints::ORDER_CANCELLED:
				$state = OrderStatus::STATE_FAILED;
				break;
			case Endpoints::ORDER_PENDING:
				$state = array() !== $errors ? OrderStatus::STATE_EXCEPTION : OrderStatus::STATE_PROCESSING;
				break;
			default:
				$state = OrderStatus::STATE_UNKNOWN;
		}

		$reason = implode( '; ', array_unique( $errors ) );

		if ( OrderStatus::STATE_FAILED === $state && '' === $reason ) {
			$reason = 'The order was cancelled at Quivo.';
		}

		$tracking = array();
		foreach ( self::rows( $order['shipmentTracking'] ?? null ) as $parcel ) {
			$tracking[] = self::text( $parcel, 'number' );
		}

		$shipments = array();
		foreach ( self::rows( $order['fulfillmentOrders'] ?? null ) as $fulfilment ) {
			foreach ( self::rows( $fulfilment['shipments'] ?? null ) as $shipment ) {
				$shipments[] = self::text( $shipment, 'shipmentIdentifier' );
			}
		}

		return new OrderStatus( $reference, $state, self::text( $order, 'orderId' ), array_filter( $shipments ), array_filter( $tracking ), $reason );
	}

	/**
	 * Tracking history of every shipment of the order, oldest first.
	 *
	 * Quivo has no tracking-event list on orders. Each shipment of the order detail
	 * (GET /orders/{orderId}) points to a booked shipment whose `trackingDetails` are the
	 * events. A shipment without them gives the documented dates instead: `shipDate` (handed to
	 * the carrier) and `deliveryDate`.
	 *
	 * @param string $reference Merchant order reference.
	 * @return TrackingEvent[]
	 * @throws ApiException When the order is unknown or the call fails.
	 */
	public function get_tracking( string $reference ): array {
		$events = array();

		foreach ( $this->shipments( $this->order_detail( $reference ) ) as $shipment ) {
			$number  = self::tracking_number( $shipment );
			$carrier = '' !== self::text( $shipment, 'providerName' ) ? self::text( $shipment, 'providerName' ) : self::text( $shipment, 'provider' );
			$details = array();
			$booked  = (int) ( is_numeric( $shipment['bookedShipmentId'] ?? null ) ? $shipment['bookedShipmentId'] : 0 );

			if ( $booked > 0 ) {
				try {
					$details = self::rows( $this->transport->call( 'GET', sprintf( Endpoints::PATH_BOOKED_SHIPMENT, $booked ) )['trackingDetails'] ?? null );
				} catch ( ApiException $e ) {
					if ( ApiError::CODE_NOT_FOUND !== $e->get_error()->get_code() ) {
						throw $e;
					}
				}
			}

			foreach ( $details as $detail ) {
				$time = self::date( self::text( $detail, 'created' ) );

				if ( null === $time ) {
					continue;
				}

				$raw      = self::text( $detail, 'status' );
				$text     = '' !== self::text( $detail, 'message' ) ? self::text( $detail, 'message' ) : $raw;
				$text     = '' !== $carrier && '' !== $text ? $carrier . ': ' . $text : $text;
				$events[] = new TrackingEvent( $time, $this->tracking_map->status_for( TrackingCodes::normalise( $raw ) ), $text, '', $raw, $number );
			}

			if ( array() !== $details ) {
				continue;
			}

			foreach ( array(
				'shipDate'     => TrackingCodes::SHIPPED,
				'deliveryDate' => TrackingCodes::DELIVERED,
			) as $field => $code ) {
				$time = self::date( self::text( $shipment, $field ) );

				if ( null !== $time ) {
					$text     = TrackingCodes::SHIPPED === $code ? 'Handed to the carrier' : 'Delivered';
					$events[] = new TrackingEvent( $time, $this->tracking_map->status_for( $code ), '' !== $carrier ? $carrier . ': ' . $text : $text, '', $code, $number );
				}
			}
		}

		usort(
			$events,
			static function ( TrackingEvent $a, TrackingEvent $b ): int {
				return $a->get_occurred_at() <=> $b->get_occurred_at();
			}
		);

		return $events;
	}

	/**
	 * Asks Quivo to cancel the order (POST /orders/{orderId}/cancelRequest). Quivo allows it in
	 * PENDING and PROCESSING. It is a request: the order turns CANCELLED once Quivo processes it,
	 * which the status call picks up.
	 *
	 * @param string $reference Merchant order reference.
	 * @throws ApiException When the order is unknown or can no longer be cancelled.
	 */
	public function cancel_outbound_order( string $reference ): void {
		$order  = $this->require_order( $reference );
		$status = strtoupper( self::text( $order, 'orderStatus' ) );

		if ( Endpoints::ORDER_CANCELLED === $status ) {
			return;
		}

		if ( Endpoints::ORDER_COMPLETED === $status ) {
			throw new ApiException( new ApiError( ApiError::CODE_NOT_CANCELLABLE, 'Quivo has already handed this order to the carrier.' ) );
		}

		try {
			$this->transport->call( 'POST', sprintf( Endpoints::PATH_ORDER_CANCEL, (int) self::text( $order, 'orderId' ) ) );
		} catch ( ApiException $e ) {
			$code = $e->get_error()->get_http_status();

			if ( $code >= 400 && $code < 500 && ! in_array( $code, array( 401, 403, 404, 429 ), true ) ) {
				throw new ApiException( new ApiError( ApiError::CODE_NOT_CANCELLABLE, $e->get_error()->get_message(), $code ), $e );
			}

			throw $e;
		}
	}

	/**
	 * Warehouses the account can use (GET /warehouses), without deactivated ones, after
	 * "Quivo chooses", which sends no warehouse.
	 *
	 * @return Warehouse[]
	 * @throws ApiException When the call fails.
	 */
	public function list_warehouses(): array {
		$warehouses = array( new Warehouse( self::ANY_WAREHOUSE, __( 'Let Quivo choose the warehouse', 'wareferry-for-quivo' ), '' ) );

		foreach ( $this->list_all( Endpoints::PATH_WAREHOUSES, array() ) as $warehouse ) {
			if ( ! isset( $warehouse['id'] ) || ! is_numeric( $warehouse['id'] ) || '' !== self::text( $warehouse, 'deactivatedAt' ) ) {
				continue;
			}

			$address = is_array( $warehouse['warehouseAddress'] ?? null ) ? $warehouse['warehouseAddress'] : array();
			$country = strtoupper( self::text( $address, 'countryIso2' ) );

			$warehouses[] = new Warehouse( (string) (int) $warehouse['id'], self::text( $warehouse, 'name' ), 2 === strlen( $country ) ? $country : '' );
		}

		return $warehouses;
	}

	/**
	 * Delivery services. An order takes only a free-text `shippingMethodIdentifier`, and Quivo
	 * publishes no list of its values, nor how they relate to the seller's shipping service
	 * groups (GET /shippingServiceGroups only feeds label booking and fulfilment-order updates).
	 * So the one choice offered is Quivo's own rules for the seller, which sends no method.
	 *
	 * @return array<string, string>
	 */
	public function list_services(): array {
		return array( self::DEFAULT_SERVICE => __( 'Quivo\'s shipping rules for your account', 'wareferry-for-quivo' ) );
	}

	/**
	 * Stock per lot of the seller's items in one warehouse (GET /items/{warehouseId}/{sellerId}),
	 * or in each active warehouse for ANY_WAREHOUSE. GET /items is not used: its query has no
	 * seller field, and the per-warehouse path is scoped to our seller.
	 *
	 * An item gives `quantity` (available), `inventory` (in the warehouse) and `reserved`; its
	 * lots (`itemInventories`) give lot, expiry and quantity, but not how much of each lot is
	 * reserved. So the item's available quantity is spread over its lots from the earliest expiry
	 * on, and the rest of each lot counts as reserved: the shelf-life check then never counts more
	 * than Quivo's available units, and rather fewer than more of the long-dated ones. Lots in a
	 * blocked location count as not sellable. The list endpoint may not carry the lots, so an item
	 * that requires lots or expiry dates and has none in the list is read on its own
	 * (GET /items/{itemId}).
	 *
	 * @param string   $warehouse_code Warehouse id, or ANY_WAREHOUSE.
	 * @param string[] $skus           SKUs to report; empty for all.
	 * @return StockBatch[]
	 * @throws ApiException When a call fails.
	 */
	public function list_stock_batches( string $warehouse_code, array $skus = array() ): array {
		$seller = $this->seller();
		$wanted = array_values( array_unique( array_filter( array_map( 'strval', $skus ) ) ) );
		$items  = array();
		$places = array( $warehouse_code );

		if ( ! ctype_digit( $warehouse_code ) ) {
			$places = array();
			foreach ( $this->list_warehouses() as $warehouse ) {
				if ( ctype_digit( $warehouse->get_code() ) ) {
					$places[] = $warehouse->get_code();
				}
			}
		}

		foreach ( $places as $place ) {
			$path = sprintf( Endpoints::PATH_ITEMS_AT, (int) $place, $seller );

			if ( array() === $wanted ) {
				$items = array_merge( $items, $this->list_all( $path, array() ) );
				continue;
			}

			foreach ( array_chunk( $wanted, self::SKUS_PER_QUERY ) as $chunk ) {
				$items = array_merge( $items, $this->list_all( $path, array( 'query' => 'sellerSku:(' . implode( ' OR ', array_map( array( self::class, 'quote' ), $chunk ) ) . ')' ) ) );
			}
		}

		$wanted  = array_flip( $wanted );
		$batches = array();

		foreach ( $items as $item ) {
			$sku = self::item_sku( $item );

			if ( '' === $sku || ( array() !== $wanted && ! isset( $wanted[ $sku ] ) ) || 'CARTON' === self::text( $item, 'articleType' ) ) {
				continue;
			}

			if ( ! array_key_exists( 'itemInventories', $item ) && ( ! empty( $item['lotRequired'] ) || ! empty( $item['expirationDateRequired'] ) ) && is_numeric( $item['itemId'] ?? null ) ) {
				$item = array_merge( $item, $this->transport->call( 'GET', sprintf( Endpoints::PATH_ITEM, (int) $item['itemId'] ) ) );
			}

			if ( ! is_numeric( $item['quantity'] ?? null ) ) {
				throw new ApiException( new ApiError( ApiError::CODE_UNKNOWN, sprintf( 'Quivo returned the item %s without its available quantity.', $sku ) ) );
			}

			foreach ( self::item_batches( $item, $sku, $warehouse_code ) as $batch ) {
				$batches[] = $batch;
			}
		}

		return $batches;
	}

	/**
	 * Batches of one item.
	 *
	 * @param array<mixed> $item      Item (ItemInfo).
	 * @param string       $sku       Merchant SKU.
	 * @param string       $warehouse Warehouse code.
	 * @return StockBatch[]
	 */
	private static function item_batches( array $item, string $sku, string $warehouse ): array {
		$available = max( 0, (int) ( $item['quantity'] ?? 0 ) );
		$inventory = max( 0, (int) ( $item['inventory'] ?? 0 ) );
		$lots      = array();

		foreach ( self::rows( $item['itemInventories'] ?? null ) as $lot ) {
			if ( (int) ( $lot['quantity'] ?? 0 ) > 0 ) {
				$lots[] = $lot;
			}
		}

		if ( array() === $lots ) {
			if ( 0 === $available && 0 === $inventory ) {
				return array();
			}

			return array( new StockBatch( $sku, $warehouse, '', StockBatch::QUALITY_GOOD, StockBatch::SHELF_LIFE_UNKNOWN, null, null, '', $available, max( $inventory, $available ), max( 0, (int) ( $item['reserved'] ?? 0 ) ) ) );
		}

		usort(
			$lots,
			static function ( array $a, array $b ): int {
				$x = self::date( self::text( $a, 'expiration' ) );
				$y = self::date( self::text( $b, 'expiration' ) );

				if ( null === $x || null === $y ) {
					return null === $x ? ( null === $y ? 0 : 1 ) : -1;
				}

				return $x <=> $y;
			}
		);

		$batches = array();

		foreach ( $lots as $lot ) {
			$quantity = (int) $lot['quantity'];
			$blocked  = ! empty( $lot['locationBlocked'] );
			$share    = $blocked ? 0 : min( $quantity, $available );
			$expiry   = self::date( self::text( $lot, 'expiration' ) );

			$available -= $share;

			$batches[] = new StockBatch(
				$sku,
				$warehouse,
				self::text( $lot, 'lot' ),
				$blocked ? StockBatch::QUALITY_UNKNOWN : StockBatch::QUALITY_GOOD,
				StockBatch::SHELF_LIFE_UNKNOWN,
				null !== $expiry ? $expiry->setTime( 0, 0 ) : null,
				null,
				'',
				$share,
				$quantity,
				$quantity - $share
			);
		}

		return $batches;
	}

	/**
	 * Lots each line was shipped from: the positions of each shipment in the order detail
	 * (lot, expirationDate, quantity). Empty until Quivo ships.
	 *
	 * @param string $reference      Merchant order reference.
	 * @param string $warehouse_code Unused: Quivo reports per shipment.
	 * @return ShippedBatch[]
	 * @throws ApiException When the order is unknown or the call fails.
	 */
	public function shipped_batches( string $reference, string $warehouse_code ): array {
		$batches = array();

		foreach ( $this->shipments( $this->order_detail( $reference ) ) as $shipment ) {
			foreach ( self::rows( $shipment['positions'] ?? null ) as $position ) {
				$lot    = self::text( $position, 'lot' );
				$expiry = self::date( self::text( $position, 'expirationDate' ) );

				if ( '' === $lot && null === $expiry ) {
					continue;
				}

				$sku = '' !== self::text( $position, 'sellerSku' ) ? self::text( $position, 'sellerSku' ) : self::text( $position, 'sku' );

				$batches[] = new ShippedBatch( $sku, $lot, null !== $expiry ? $expiry->setTime( 0, 0 ) : null, '', (int) ( $position['quantity'] ?? 0 ) );
			}
		}

		return $batches;
	}

	/**
	 * Registers the product (POST /articles/{sellerId}) unless an article with the SKU exists,
	 * and returns Quivo's article id. Weight in kg and sizes in cm, as Quivo takes them. A shelf
	 * life turns on lot and expiry-date tracking.
	 *
	 * @param ProductRegistration $product The product.
	 * @throws ApiException When Quivo rejects it.
	 */
	public function register_product( ProductRegistration $product ): string {
		$data   = $product->to_array();
		$seller = $this->seller();

		if ( strlen( $data['sku'] ) > Endpoints::MAX_SKU ) {
			throw new ApiException( new ApiError( ApiError::CODE_VALIDATION, sprintf( 'Quivo accepts SKUs of up to %d characters.', Endpoints::MAX_SKU ), 0, '', array( 'sku' => $data['sku'] ) ) );
		}

		$query = array(
			'query'    => 'sku:' . self::quote( $data['sku'] ) . ' AND sellerId:' . $seller,
			'pageSize' => 10,
		);

		foreach ( self::rows( $this->transport->call( 'GET', Endpoints::PATH_ARTICLES, $query ) ) as $existing ) {
			if ( self::text( $existing, 'sku' ) === $data['sku'] && '' === self::text( $existing, 'deletedAt' ) ) {
				return self::article_id( $existing );
			}
		}

		$created = $this->transport->call( 'POST', sprintf( Endpoints::PATH_SELLER_ARTICLES, $seller ), array(), self::article_body( $product, $this->language ) );

		return self::article_id( $created );
	}

	/**
	 * Request body for an article (ArticlePost).
	 *
	 * @param ProductRegistration $product  The product.
	 * @param string              $language Language of the name.
	 * @return array<string, mixed>
	 */
	public static function article_body( ProductRegistration $product, string $language = 'EN' ): array {
		$data = $product->to_array();
		$body = array(
			'sku'         => $data['sku'],
			'name'        => array(
				'value'    => mb_substr( $data['name'], 0, Endpoints::MAX_ARTICLE_NAME ),
				'language' => in_array( $language, Endpoints::ARTICLE_LANGUAGES, true ) ? $language : 'EN',
			),
			'articleType' => 'PRODUCT',
		);

		$barcodes = array_values(
			array_filter(
				$data['barcodes'],
				static function ( string $code ): bool {
					return strlen( $code ) <= Endpoints::MAX_BARCODE;
				}
			)
		);

		if ( array() !== $barcodes ) {
			$body['barcode'] = array_shift( $barcodes );
		}

		if ( array() !== $barcodes ) {
			$body['alternativeBarcodes'] = $barcodes;
		}

		if ( $data['weight_kg'] > 0 ) {
			$body['grossWeight'] = array(
				'value' => round( $data['weight_kg'], 3 ),
				'unit'  => 'KG',
			);
		}

		if ( $data['length_cm'] > 0 && $data['width_cm'] > 0 && $data['height_cm'] > 0 ) {
			foreach ( array( 'length', 'width', 'height' ) as $side ) {
				$body[ $side ] = array(
					'value' => round( $data[ $side . '_cm' ], 2 ),
					'unit'  => 'CM',
				);
			}
		}

		if ( 1 === preg_match( '/^[A-Z]{2}$/', $data['origin_country'] ) ) {
			$body['countryOfOrigin'] = $data['origin_country'];
		}

		$tariff = (string) preg_replace( '/\D/', '', $data['hs_code'] );

		if ( '' !== $tariff ) {
			$body['tariffNumber'] = substr( $tariff, 0, Endpoints::MAX_TARIFF_NUMBER );
		}

		if ( null !== $data['declared_value'] && 1 === preg_match( '/^[A-Z]{3}$/', $data['currency'] ) ) {
			$body['customsValue'] = array(
				'currencyCode' => $data['currency'],
				'value'        => $data['declared_value'],
			);
		}

		if ( $data['shelf_life_days'] > 0 ) {
			$body['lotRequired']            = true;
			$body['expirationDateRequired'] = true;
		}

		return array_merge( $body, $data['extra'] );
	}

	/**
	 * Article id: `id` in the schema, `articleId` in the guides (a conflict in Quivo's docs).
	 *
	 * @param array<mixed> $article Article.
	 */
	private static function article_id( array $article ): string {
		foreach ( array( 'id', 'articleId' ) as $key ) {
			if ( isset( $article[ $key ] ) && is_scalar( $article[ $key ] ) && '' !== (string) $article[ $key ] ) {
				return (string) $article[ $key ];
			}
		}

		return '';
	}

	/**
	 * Our order at Quivo (GET /orders?query=orderIdentifier:"…" AND sellerId:…), or null.
	 *
	 * @param string $reference Merchant order reference.
	 * @return array<mixed>|null
	 * @throws ApiException When the call fails.
	 */
	private function find_order( string $reference ): ?array {
		$identifier = substr( $reference, 0, Endpoints::MAX_ORDER_IDENTIFIER );
		$orders     = self::rows(
			$this->transport->call(
				'GET',
				Endpoints::PATH_ORDERS,
				array(
					'query'    => 'orderIdentifier:' . self::quote( $identifier ) . ' AND sellerId:' . $this->seller(),
					'pageSize' => 10,
				)
			)
		);

		foreach ( $orders as $order ) {
			if ( self::text( $order, 'orderIdentifier' ) === $identifier ) {
				return $order;
			}
		}

		return null;
	}

	/**
	 * Our order at Quivo.
	 *
	 * @param string $reference Merchant order reference.
	 * @return array<mixed>
	 * @throws ApiException When it is unknown or the call fails.
	 */
	private function require_order( string $reference ): array {
		$order = $this->find_order( $reference );

		if ( null === $order || ! is_numeric( $order['orderId'] ?? null ) ) {
			throw new ApiException( new ApiError( ApiError::CODE_NOT_FOUND, 'Quivo has no order with this reference for this seller.' ) );
		}

		return $order;
	}

	/**
	 * Full order (GET /orders/{orderId}).
	 *
	 * @param string $reference Merchant order reference.
	 * @return array<mixed>
	 * @throws ApiException When the order is unknown or the call fails.
	 */
	private function order_detail( string $reference ): array {
		return $this->transport->call( 'GET', sprintf( Endpoints::PATH_ORDER, (int) $this->require_order( $reference )['orderId'] ) );
	}

	/**
	 * Shipments of an order detail, across its fulfilment orders.
	 *
	 * @param array<mixed> $order Order detail.
	 * @return array<int, array<mixed>>
	 */
	private function shipments( array $order ): array {
		$shipments = array();

		foreach ( self::rows( $order['fulfillmentOrders'] ?? null ) as $fulfilment ) {
			foreach ( self::rows( $fulfilment['shipments'] ?? null ) as $shipment ) {
				if ( empty( $shipment['reversed'] ) ) {
					$shipments[] = $shipment;
				}
			}
		}

		return $shipments;
	}

	/**
	 * First tracking number of a shipment.
	 *
	 * @param array<mixed> $shipment Shipment (ShipmentDetail).
	 */
	private static function tracking_number( array $shipment ): string {
		if ( '' !== self::text( $shipment, 'trackingNumber' ) ) {
			return self::text( $shipment, 'trackingNumber' );
		}

		foreach ( is_array( $shipment['trackingNumbers'] ?? null ) ? $shipment['trackingNumbers'] : array() as $number ) {
			if ( is_scalar( $number ) && '' !== trim( (string) $number ) ) {
				return trim( (string) $number );
			}
		}

		return '';
	}

	/**
	 * Merchant SKU of an item.
	 *
	 * @param array<mixed> $item Item.
	 */
	private static function item_sku( array $item ): string {
		return '' !== self::text( $item, 'sellerSku' ) ? self::text( $item, 'sellerSku' ) : self::text( $item, 'sku' );
	}

	/**
	 * Every item of a listing. Quivo returns bare arrays with no paging metadata; a full page is
	 * followed with `searchAfter` set to the last item's `sort` value, as the pagination guide
	 * describes, and a shorter page is the last.
	 *
	 * @param string                $path  Path.
	 * @param array<string, scalar> $query Query.
	 *
	 * A successful answer that is not such an array, a full page that cannot be followed, or
	 * more pages than MAX_PAGES are errors, never a shorter list: a missing item would read as
	 * no stock and the stock sync would set it to zero.
	 *
	 * @return array<int, array<mixed>>
	 * @throws ApiException When a call fails or the listing cannot be read in full.
	 */
	private function list_all( string $path, array $query ): array {
		$items             = array();
		$query['pageSize'] = Endpoints::MAX_PAGE_SIZE;

		for ( $page = 0; $page < self::MAX_PAGES; $page++ ) {
			$rows  = self::page_rows( $this->transport->call( 'GET', $path, $query ) );
			$items = array_merge( $items, $rows );

			if ( count( $rows ) < Endpoints::MAX_PAGE_SIZE ) {
				return $items;
			}

			$last = end( $rows );
			$sort = $last['sort'] ?? null;

			if ( is_array( $sort ) && array() !== $sort ) {
				$query['searchAfter'] = (string) wp_json_encode( array_values( $sort ) );
			} elseif ( is_scalar( $sort ) && '' !== (string) $sort ) {
				$query['searchAfter'] = (string) $sort;
			} else {
				throw new ApiException( new ApiError( ApiError::CODE_UNKNOWN, 'Quivo returned a full page without the sort key needed to read the next one.' ) );
			}
		}

		throw new ApiException( new ApiError( ApiError::CODE_UNKNOWN, sprintf( 'Quivo still had more pages after %d; the list was not read in full.', self::MAX_PAGES ) ) );
	}

	/**
	 * The items of one page, which Quivo returns as a bare array of objects (spec 5.3).
	 *
	 * @param array<mixed> $answer Decoded answer.
	 * @return array<int, array<mixed>>
	 * @throws ApiException When the answer is not a list of objects.
	 */
	private static function page_rows( array $answer ): array {
		if ( array_values( $answer ) !== $answer || count( self::rows( $answer ) ) !== count( $answer ) ) {
			throw new ApiException( new ApiError( ApiError::CODE_UNKNOWN, 'Quivo returned a list that is not an array of objects.' ) );
		}

		return self::rows( $answer );
	}

	/**
	 * A value quoted for Quivo's query syntax (Elasticsearch query string).
	 *
	 * @param string $value Value.
	 */
	private static function quote( string $value ): string {
		return '"' . addcslashes( $value, '"\\' ) . '"';
	}

	/**
	 * Rows that are arrays.
	 *
	 * @param mixed $value List.
	 * @return array<int, array<mixed>>
	 */
	private static function rows( $value ): array {
		return is_array( $value ) ? array_values( array_filter( $value, 'is_array' ) ) : array();
	}

	/**
	 * A scalar field as text.
	 *
	 * @param array<mixed> $row Row.
	 * @param string       $key Key.
	 */
	private static function text( array $row, string $key ): string {
		return isset( $row[ $key ] ) && is_scalar( $row[ $key ] ) ? trim( (string) $row[ $key ] ) : '';
	}

	/**
	 * A date, or null.
	 *
	 * @param string $value ISO 8601 date or date-time.
	 */
	private static function date( string $value ): ?DateTimeImmutable {
		if ( '' === $value ) {
			return null;
		}

		try {
			return new DateTimeImmutable( $value );
		} catch ( Exception $e ) {
			return null;
		}
	}

	/**
	 * The fields that are not empty.
	 *
	 * @param array<string, mixed> $fields Fields.
	 * @return array<string, mixed>
	 */
	private static function filled( array $fields ): array {
		return array_filter(
			$fields,
			static function ( $value ): bool {
				return '' !== $value && array() !== $value && null !== $value;
			}
		);
	}
}
