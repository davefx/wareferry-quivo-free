<?php
/**
 * Quivo API hosts, paths and limits.
 *
 * @package Wareferry\Quivo
 */

namespace Wareferry\Quivo\Fulfiller\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Every literal from Quivo's API that the client depends on (docs/QUIVO-API-SPEC.md).
 * Pinned by EndpointsTest, so a rename shows up as a failing test.
 */
final class Endpoints {

	public const HOST_PRODUCTION = 'https://api.quivo.co';
	public const HOST_SANDBOX    = 'https://api-sandbox.quivo.co';

	/**
	 * Every path, the token endpoint included, starts with this prefix.
	 */
	public const BASE_PATH = '/v2';

	public const PATH_TOKEN  = '/oauth2/token';
	public const GRANT_TYPE  = 'client_credentials';
	public const TOKEN_TYPE  = 'Bearer';
	public const DEFAULT_TTL = 3600;

	public const PATH_SELLERS         = '/sellers';
	public const PATH_SELLER          = '/sellers/%d';
	public const PATH_WAREHOUSES      = '/warehouses';
	public const PATH_ORDERS          = '/orders';
	public const PATH_ORDER           = '/orders/%d';
	public const PATH_ORDER_CANCEL    = '/orders/%d/cancelRequest';
	public const PATH_BOOKED_SHIPMENT = '/shipments/%d';
	public const PATH_ITEMS_AT        = '/items/%d/%d';
	public const PATH_ITEM            = '/items/%d';
	public const PATH_ARTICLES        = '/articles';
	public const PATH_SELLER_ARTICLES = '/articles/%d';

	/**
	 * Order statuses (manage-orders guide).
	 */
	public const ORDER_PENDING    = 'PENDING';
	public const ORDER_PROCESSING = 'PROCESSING';
	public const ORDER_COMPLETED  = 'COMPLETED';
	public const ORDER_CANCELLED  = 'CANCELLED';

	/**
	 * Largest page size (pagination guide).
	 */
	public const MAX_PAGE_SIZE = 1000;

	/**
	 * OrderPost limits.
	 */
	public const MAX_ORDER_IDENTIFIER = 40;
	public const MAX_COMMENT          = 250;
	public const MAX_SHIPPING_METHOD  = 50;

	/**
	 * ArticlePost limits.
	 */
	public const MAX_SKU           = 50;
	public const MAX_ARTICLE_NAME  = 255;
	public const MAX_BARCODE       = 50;
	public const MAX_TARIFF_NUMBER = 20;

	/**
	 * Languages an article name can be given in (StringI18nDetail.language).
	 */
	public const ARTICLE_LANGUAGES = array( 'DE', 'EN', 'ES', 'PT', 'FR', 'IT', 'ZH' );
}
