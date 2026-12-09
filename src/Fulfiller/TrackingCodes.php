<?php
/**
 * Quivo tracking statuses.
 *
 * @package Wareferry\Quivo
 */

namespace Wareferry\Quivo\Fulfiller;

use Wareferry\Quivo\Core\Fulfilment\Dto\TrackingEvent;
use Wareferry\Quivo\Core\Fulfilment\TrackingStatusMap;

defined( 'ABSPATH' ) || exit;

/**
 * Quivo's booked shipments carry `trackingDetails[].status` as free text, with no published
 * list of values (open question in the spec). The only values its docs name are IN_TRANSIT and
 * DELIVERED, as examples of shipment tracking updates in the webhooks guide; those two are
 * mapped. Codes are compared normalised (lower case, letters and digits only), so "In Transit"
 * and "IN_TRANSIT" match. Anything else stays `unknown`, keeps its raw text on the event, and
 * can be mapped with the `wfquivo_tracking_status_map` filter.
 *
 * Two events the client derives from documented dates have codes of their own: the shipment's
 * `shipDate` (handed to the carrier) and `deliveryDate`.
 */
final class TrackingCodes {

	public const SHIPPED   = 'quivoshipdate';
	public const DELIVERED = 'quivodeliverydate';

	/**
	 * Normalised code => status.
	 */
	private const KNOWN = array(
		'intransit'     => TrackingEvent::STATUS_IN_TRANSIT,
		'delivered'     => TrackingEvent::STATUS_DELIVERED,
		self::SHIPPED   => TrackingEvent::STATUS_PICKED_UP,
		self::DELIVERED => TrackingEvent::STATUS_DELIVERED,
	);

	/**
	 * The map.
	 */
	public static function map(): TrackingStatusMap {
		return new TrackingStatusMap( self::KNOWN );
	}

	/**
	 * Normalised form of a status text.
	 *
	 * @param string $text Status as Quivo writes it.
	 */
	public static function normalise( string $text ): string {
		return (string) preg_replace( '/[^a-z0-9]/', '', strtolower( $text ) );
	}
}
