<?php
/**
 * Huboo API hosts, paths and limits.
 *
 * @package Wareferry\Huboo
 */

namespace Wareferry\Huboo\Fulfiller\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Every literal from Huboo's public API (OpenAPI 2.44.0) that the client depends on
 * (docs/HUBOO-API-SPEC.md). Pinned by EndpointsTest, so a rename shows up as a failing test.
 */
final class Endpoints {

	/**
	 * Base URLs, version segment included (spec `servers`; sandbox from Huboo's help centre).
	 */
	public const BASE_PRODUCTION = 'https://api.huboo.uk/v2';
	public const BASE_SANDBOX    = 'https://api.sandbox.huboo.io/v2';

	public const PATH_ORDER         = '/order';
	public const PATH_ORDERS        = '/orders';
	public const PATH_ORDER_ONE     = '/order/%s';
	public const PATH_PRODUCTS      = '/products';
	public const PATH_PRODUCT_GTINS = '/products/%d/gtins';
	public const PATH_INVENTORY     = '/inventory';
	public const PATH_BATCHES       = '/batches';
	public const PATH_BUNDLES       = '/bundles';
	public const PATH_SITES         = '/sites';

	/**
	 * `channel` value of an order (one of the documented enum values).
	 */
	public const CHANNEL = 'woocommerce';

	/**
	 * Most values in one comma-separated filter (client_order_ids, client_skus, skus, bundle_skus).
	 */
	public const MAX_FILTER_VALUES = 50;

	/**
	 * Page size range of every listing (`per_page`: 25 to 250).
	 */
	public const MIN_PER_PAGE = 25;
	public const MAX_PER_PAGE = 250;

	/**
	 * Most products per POST /products request.
	 */
	public const MAX_PRODUCTS_PER_CALL = 250;

	/**
	 * Field limits of POST /order.
	 */
	public const CLIENT_ORDER_ID_MIN = 3;
	public const CLIENT_ORDER_ID_MAX = 190;
	public const NAME_MAX            = 50;
	public const LINE_ONE_MAX        = 190;
	public const LINE_MAX            = 50;
	public const TOWN_MAX            = 100;
	public const POSTCODE_MAX        = 50;
	public const EMAIL_MAX           = 100;
	public const PHONE_MAX           = 24;
	public const SHIPPING_MAX        = 255;
	public const IDENTIFIER_MIN      = 3;
	public const IDENTIFIER_MAX      = 50;
	public const MIN_SALES_VALUE     = 0.01;

	/**
	 * Field limits of POST /products.
	 */
	public const TITLE_MIN     = 3;
	public const TITLE_MAX     = 80;
	public const IMAGE_URL_MAX = 400;
	public const MAX_GTINS     = 100;

	/**
	 * Order statuses (Order.status enum).
	 */
	public const STATUS_COMPLETE      = 'Complete';
	public const STATUS_HOLD          = 'Hold';
	public const STATUS_IN_PROGRESS   = 'In Progress';
	public const STATUS_CANCELLED     = 'Cancelled';
	public const STATUS_ERROR         = 'Error';
	public const STATUS_UNPROCESSABLE = 'Unprocessable';

	/**
	 * Business error codes of DELETE /order/{id} (400) and POST /products (403).
	 */
	public const ERROR_ORDER_LOCKED            = 'ORDER_LOCKED';
	public const ERROR_ORDER_CANNOT_BE_CHANGED = 'ORDER_CANNOT_BE_CHANGED';
	public const ERROR_ORDER_COMPLETED         = 'ORDER_COMPLETED';
	public const ERROR_FORBIDDEN               = 'FORBIDDEN';
}
