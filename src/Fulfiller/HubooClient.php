<?php
/**
 * Huboo API client.
 *
 * @package Wareferry\Huboo
 */

namespace Wareferry\Huboo\Fulfiller;

use DateTimeImmutable;
use Exception;
use Wareferry\Huboo\Core\Fulfilment\ApiException;
use Wareferry\Huboo\Core\Fulfilment\CancelsOrdersInterface;
use Wareferry\Huboo\Core\Fulfilment\Dto\ApiError;
use Wareferry\Huboo\Core\Fulfilment\Dto\OrderStatus;
use Wareferry\Huboo\Core\Fulfilment\Dto\OutboundOrderRequest;
use Wareferry\Huboo\Core\Fulfilment\Dto\ProductRegistration;
use Wareferry\Huboo\Core\Fulfilment\Dto\ShippedBatch;
use Wareferry\Huboo\Core\Fulfilment\Dto\StockBatch;
use Wareferry\Huboo\Core\Fulfilment\Dto\TrackingEvent;
use Wareferry\Huboo\Core\Fulfilment\Dto\Warehouse;
use Wareferry\Huboo\Core\Fulfilment\FulfilmentClientInterface;
use Wareferry\Huboo\Core\Fulfilment\ListsWarehousesInterface;
use Wareferry\Huboo\Core\Fulfilment\RegistersProductsInterface;
use Wareferry\Huboo\Core\Fulfilment\ReportsBatchStockInterface;
use Wareferry\Huboo\Core\Fulfilment\ReportsShippedBatchesInterface;
use Wareferry\Huboo\Fulfiller\Api\Endpoints;
use Wareferry\Huboo\Fulfiller\Api\HubooTransport;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text; every place that shows one escapes it there.

/**
 * Maps the core's DTOs to Huboo's public API, OpenAPI 2.44.0 (docs/HUBOO-API-SPEC.md).
 *
 * Orders are found by our reference, sent as `client_order_id`. Products are found by the
 * WooCommerce SKU: first as Huboo's `client_sku` (the "Item SKU", which Huboo documents for
 * matching channel listings), then as a bundle's `bundle_sku`, and last as the product's
 * `identifier`. See resolve_lines().
 *
 * Huboo has no shipping-service list, no quote endpoint, no webhooks and no tracking
 * history, so ListsServicesInterface and EstimatesCostInterface are not implemented and
 * get_tracking() returns one event per dispatched parcel.
 */
final class HubooClient implements FulfilmentClientInterface, CancelsOrdersInterface, ListsWarehousesInterface, ReportsBatchStockInterface, ReportsShippedBatchesInterface, RegistersProductsInterface {

	/**
	 * Warehouse code meaning "every Huboo site". Huboo always chooses the site an order ships
	 * from; the warehouse setting only decides which stock is counted.
	 */
	public const ANY_WAREHOUSE = 'any';

	/**
	 * Service code meaning "the default shipping service of the Huboo account" (no
	 * shipping_service sent).
	 */
	public const DEFAULT_SERVICE = 'default';

	/**
	 * Longest reference Huboo accepts (client_order_id).
	 */
	public const MAX_REFERENCE_LENGTH = Endpoints::CLIENT_ORDER_ID_MAX;

	/**
	 * Most pages followed in one listing, as a guard against a loop.
	 */
	private const MAX_PAGES = 100;

	/**
	 * Order status => acceptance state. Definitions from Huboo's help centre ("Order Status
	 * Definitions"); Unprocessable is in the spec's enum but not defined there.
	 *
	 * Cancelled is an exception, not a failure: POST /order validates synchronously, so by the
	 * time Huboo reports Cancelled the plugin has nearly always recorded the order as accepted,
	 * and the core does not move an accepted order to failed. As a failure the cancellation was
	 * silently dropped; as an exception the merchant sees it and can send again or mark it
	 * cancelled (cancel_outbound_order() treats an order already Cancelled as done).
	 */
	private const ORDER_STATES = array(
		Endpoints::STATUS_IN_PROGRESS   => OrderStatus::STATE_ACCEPTED,
		Endpoints::STATUS_HOLD          => OrderStatus::STATE_ACCEPTED,
		Endpoints::STATUS_COMPLETE      => OrderStatus::STATE_ACCEPTED,
		Endpoints::STATUS_ERROR         => OrderStatus::STATE_EXCEPTION,
		Endpoints::STATUS_UNPROCESSABLE => OrderStatus::STATE_EXCEPTION,
		Endpoints::STATUS_CANCELLED     => OrderStatus::STATE_EXCEPTION,
	);

	/**
	 * Transport.
	 *
	 * @var HubooTransport
	 */
	private HubooTransport $transport;

	/**
	 * Whether the recipient's email is sent (optional for Huboo).
	 *
	 * @var bool
	 */
	private bool $send_email;

	/**
	 * Whether the recipient's phone is sent (optional for Huboo).
	 *
	 * @var bool
	 */
	private bool $send_phone;

	/**
	 * Constructor.
	 *
	 * @param HubooTransport $transport  Transport.
	 * @param bool           $send_email Whether to send the recipient's email.
	 * @param bool           $send_phone Whether to send the recipient's phone.
	 */
	public function __construct( HubooTransport $transport, bool $send_email = false, bool $send_phone = false ) {
		$this->transport  = $transport;
		$this->send_email = $send_email;
		$this->send_phone = $send_phone;
	}

	/**
	 * Checks the token with a light read (GET /sites). A 404 still proves the token works.
	 *
	 * @throws ApiException When the token or the call fail.
	 */
	public function test_connection(): void {
		try {
			$this->transport->call( 'GET', Endpoints::PATH_SITES );
		} catch ( ApiException $e ) {
			if ( ApiError::CODE_NOT_FOUND !== $e->get_error()->get_code() ) {
				throw $e;
			}
		}
	}

	/**
	 * Sends an order (POST /order).
	 *
	 * Only what shipping needs is sent: recipient name and address, the email and phone only
	 * when the merchant turned them on (Huboo does not require them), and each line's product,
	 * quantity and unit sales value (required by Huboo, with the order's currency).
	 *
	 * Huboo does not document what it does with a client_order_id it already has. If it
	 * refuses the order with a 422, the order is looked up: when it exists, an earlier attempt
	 * created it and this one counts as done. Nothing is retried here.
	 *
	 * @param OutboundOrderRequest $request The order.
	 * @throws ApiException When Huboo rejects it, or a SKU cannot be sent.
	 */
	public function create_outbound_order( OutboundOrderRequest $request ): void {
		$body = $this->order_body( $request, $this->resolve_lines( $request ) );

		try {
			$this->transport->call( 'POST', Endpoints::PATH_ORDER, array(), $body );
		} catch ( ApiException $e ) {
			if ( 422 === $e->get_error()->get_http_status() && null !== $this->find_order( $request->get_reference() ) ) {
				return;
			}

			throw $e;
		}
	}

	/**
	 * Request body for an order.
	 *
	 * @param OutboundOrderRequest                $request  The order.
	 * @param array<string, array<string, mixed>> $products SKU => Huboo line key (see resolve_lines()).
	 * @return array<string, mixed>
	 */
	public function order_body( OutboundOrderRequest $request, array $products ): array {
		$lines    = array();
		$currency = strtoupper( $request->get_currency() );

		foreach ( $request->get_lines() as $line ) {
			$price   = (float) $line->get_unit_price();
			$lines[] = array_merge(
				$products[ $line->get_sku() ] ?? array( 'identifier' => $line->get_sku() ),
				array(
					'quantity'    => $line->get_quantity(),
					'sales_value' => array(
						// Huboo requires at least 0.01; free lines are sent at the minimum.
						'amount'   => round( max( Endpoints::MIN_SALES_VALUE, $price ), 2 ),
						'currency' => $currency,
					),
				)
			);
		}

		$body = array(
			'client_order_id' => self::wire_reference( $request->get_reference() ),
			'lines'           => $lines,
			'address'         => $this->address( $request ),
			'channel'         => Endpoints::CHANNEL,
		);

		$service = trim( $request->get_service_code() );

		if ( '' !== $service && self::DEFAULT_SERVICE !== strtolower( $service ) ) {
			$body['shipping_service'] = self::cut( $service, Endpoints::SHIPPING_MAX );
		}

		return $body;
	}

	/**
	 * Recipient address in Huboo's shape.
	 *
	 * `line_two` is required and may not be empty. It takes the second address line, or the
	 * town when there is none (Huboo's own example puts a locality there), so no new data is
	 * added. Huboo has no state or county field, so the state goes in `line_three`. The company
	 * name has no field and is not sent.
	 *
	 * @param OutboundOrderRequest $request The order.
	 * @return array<string, string>
	 */
	private function address( OutboundOrderRequest $request ): array {
		$recipient = $request->get_recipient();
		$line_two  = '' !== trim( $recipient->get_address_2() ) ? $recipient->get_address_2() : $recipient->get_city();

		if ( '' === trim( $line_two ) ) {
			$line_two = '' !== trim( $recipient->get_state() ) ? $recipient->get_state() : $recipient->get_postcode();
		}

		$address = array(
			'name'         => self::cut( $recipient->get_name(), Endpoints::NAME_MAX ),
			'line_one'     => self::cut( $recipient->get_address_1(), Endpoints::LINE_ONE_MAX ),
			'line_two'     => self::cut( $line_two, Endpoints::LINE_MAX ),
			'line_three'   => $line_two !== $recipient->get_state() ? self::cut( $recipient->get_state(), Endpoints::LINE_MAX ) : '',
			'town'         => self::cut( $recipient->get_city(), Endpoints::TOWN_MAX ),
			'country_code' => strtoupper( $recipient->get_country() ),
			'postcode'     => self::cut( $recipient->get_postcode(), Endpoints::POSTCODE_MAX ),
		);

		if ( $this->send_email ) {
			$address['email_address'] = self::cut( $recipient->get_email(), Endpoints::EMAIL_MAX );
		}

		if ( $this->send_phone ) {
			$address['phone_number'] = self::cut( $recipient->get_phone(), Endpoints::PHONE_MAX );
		}

		return array_filter(
			$address,
			static function ( string $value ): bool {
				return '' !== $value;
			}
		);
	}

	/**
	 * How each SKU of the order is named on a Huboo order line, which accepts the Huboo SKU
	 * ("P-number", `sku`), a bundle (`client_bundle_sku`) or the product's `identifier`.
	 *
	 * 1. GET /products?client_skus=… finds products whose Item SKU is the WooCommerce SKU
	 *    (case-insensitive, as Huboo compares them); the line is sent with their P-number.
	 * 2. GET /bundles?bundle_skus=… finds bundles with that SKU.
	 * 3. Anything else is sent as `identifier`; Huboo answers MISSING_IDENTIFIER if no
	 *    product has it.
	 *
	 * @param OutboundOrderRequest $request The order.
	 * @return array<string, array<string, mixed>> SKU => line key.
	 * @throws ApiException When a call fails or a SKU cannot be an identifier.
	 */
	public function resolve_lines( OutboundOrderRequest $request ): array {
		$skus = array();

		foreach ( $request->get_lines() as $line ) {
			$skus[ $line->get_sku() ] = true;
		}

		$skus     = array_map( 'strval', array_keys( $skus ) );
		$resolved = array();

		foreach ( $this->products_by_client_sku( $skus ) as $sku => $product ) {
			$resolved[ $sku ] = array( 'sku' => (int) $product['sku'] );
		}

		$left = array_values( array_diff( $skus, array_keys( $resolved ) ) );

		foreach ( array_chunk( $left, Endpoints::MAX_FILTER_VALUES ) as $chunk ) {
			$bundles = $this->rows_or_none(
				Endpoints::PATH_BUNDLES,
				array( 'bundle_skus' => self::filter_list( $chunk ) )
			);

			foreach ( $chunk as $sku ) {
				foreach ( $bundles as $bundle ) {
					if ( 0 === strcasecmp( self::text( $bundle, 'bundle_sku' ), $sku ) ) {
						$resolved[ $sku ] = array( 'client_bundle_sku' => self::text( $bundle, 'bundle_sku' ) );
						break;
					}
				}
			}
		}

		foreach ( $skus as $sku ) {
			if ( isset( $resolved[ $sku ] ) ) {
				continue;
			}

			$length = strlen( $sku );

			if ( $length < Endpoints::IDENTIFIER_MIN || $length > Endpoints::IDENTIFIER_MAX ) {
				throw new ApiException( new ApiError( ApiError::CODE_VALIDATION, sprintf( 'Huboo has no product with the Item SKU "%s", and it cannot be sent as an identifier (3 to 50 characters).', $sku ) ) );
			}

			$resolved[ $sku ] = array( 'identifier' => $sku );
		}

		return $resolved;
	}

	/**
	 * Acceptance state of the order.
	 *
	 * @param string $reference Merchant order reference.
	 * @throws ApiException When the order is unknown or the call fails.
	 */
	public function get_order_status( string $reference ): OrderStatus {
		$order  = $this->require_order( $reference );
		$status = self::text( $order, 'status' );
		$state  = '' === $status ? OrderStatus::STATE_PROCESSING : ( self::ORDER_STATES[ $status ] ?? OrderStatus::STATE_UNKNOWN );
		$reason = '';

		if ( Endpoints::STATUS_CANCELLED === $status ) {
			$reason = 'The order was cancelled in Huboo.';
		} elseif ( OrderStatus::STATE_EXCEPTION === $state ) {
			$reason = sprintf( 'Huboo marked the order "%s". Check it in your Huboo dashboard.', $status );
		}

		$numbers = array();

		foreach ( self::parcels( $order ) as $parcel ) {
			$numbers[] = self::text( $parcel, 'tracking_number' );
		}

		return new OrderStatus( $reference, $state, self::text( $order, 'id' ), array(), array_values( array_unique( $numbers ) ), $reason );
	}

	/**
	 * What Huboo knows about the parcels: for each dispatched group of lines, the carrier, its
	 * service and the tracking number. Huboo gives no event history and no dispatch time, so
	 * each parcel becomes one "picked up" event dated when Huboo received the order (its only
	 * timestamp).
	 *
	 * @param string $reference Merchant order reference.
	 * @return TrackingEvent[]
	 * @throws ApiException When the order is unknown or the call fails.
	 */
	public function get_tracking( string $reference ): array {
		$order  = $this->require_order( $reference );
		$time   = self::date( self::text( $order, 'created_at' ) ) ?? new DateTimeImmutable( '@0' );
		$events = array();

		foreach ( self::parcels( $order ) as $parcel ) {
			$carrier = self::text( $parcel, 'carrier_name' );
			$service = self::text( $parcel, 'carrier_service' );
			$text    = 'Dispatched by Huboo' . ( '' !== $carrier ? ' with ' . $carrier . ( '' !== $service ? ' (' . $service . ')' : '' ) : '' );

			$events[] = new TrackingEvent( $time, TrackingEvent::STATUS_PICKED_UP, $text, self::text( $parcel, 'dispatched_from_city' ), 'dispatched', self::text( $parcel, 'tracking_number' ) );
		}

		return $events;
	}

	/**
	 * Cancels the order (DELETE /order/{id}). Huboo allows it until picking starts. It answers
	 * 404 for an order already cancelled, so a 404 is checked against the order's status.
	 *
	 * @param string $reference Merchant order reference.
	 * @throws ApiException When the order is unknown or can no longer be cancelled.
	 */
	public function cancel_outbound_order( string $reference ): void {
		$order = $this->require_order( $reference );

		if ( Endpoints::STATUS_CANCELLED === self::text( $order, 'status' ) ) {
			return;
		}

		try {
			$this->transport->call( 'DELETE', sprintf( Endpoints::PATH_ORDER_ONE, rawurlencode( self::text( $order, 'id' ) ) ) );
		} catch ( ApiException $e ) {
			$error = $e->get_error();

			if ( 400 === $error->get_http_status() ) {
				throw new ApiException( new ApiError( ApiError::CODE_NOT_CANCELLABLE, $error->get_message(), 400, $error->get_carrier_code() ), $e );
			}

			if ( ApiError::CODE_NOT_FOUND === $error->get_code() ) {
				$again = $this->find_order( $reference );

				if ( null !== $again && Endpoints::STATUS_CANCELLED === self::text( $again, 'status' ) ) {
					return;
				}
			}

			throw $e;
		}
	}

	/**
	 * "Every site", then one entry per country that has a Huboo site (GET /sites). Huboo
	 * reports stock per country and city, not per site, and does not let an order choose its
	 * site, so a country is the finest stock scope the plugin can offer.
	 *
	 * @return Warehouse[]
	 * @throws ApiException When the call fails.
	 */
	public function list_warehouses(): array {
		$warehouses = array( new Warehouse( self::ANY_WAREHOUSE, __( 'Every Huboo site (Huboo chooses where each order ships from)', 'wareferry-for-huboo' ), '' ) );
		$countries  = array();

		foreach ( $this->rows_or_none( Endpoints::PATH_SITES, array() ) as $site ) {
			$country = strtoupper( self::text( $site, 'country_code' ) );

			if ( 2 === strlen( $country ) ) {
				$countries[ $country ][] = self::text( $site, 'name' );
			}
		}

		ksort( $countries );

		foreach ( $countries as $country => $names ) {
			$warehouses[] = new Warehouse(
				$country,
				/* translators: 1: country code, 2: Huboo site names. */
				sprintf( __( 'Stock in %1$s only (%2$s)', 'wareferry-for-huboo' ), $country, implode( ', ', array_filter( $names ) ) ),
				$country
			);
		}

		return $warehouses;
	}

	/**
	 * Stock of the merchant's SKUs (GET /inventory), per batch where Huboo tracks batches
	 * (GET /batches).
	 *
	 * For a country, the quantities come from the inventory's breakdown_by_country, in one row
	 * per SKU without a batch, because Huboo's batches have no country breakdown. For every
	 * site, a batched product gets one row per batch: Huboo gives each batch's total but not its
	 * free units, so the SKU's available quantity is spread over the batches earliest expiry
	 * first. That is the cautious reading: if a minimum shelf life rules out the oldest batch,
	 * the shop counts fewer units, never more.
	 *
	 * @param string   $warehouse_code ANY_WAREHOUSE or a country code.
	 * @param string[] $skus           SKUs to report; empty for all.
	 * @return StockBatch[]
	 * @throws ApiException When a call fails.
	 */
	public function list_stock_batches( string $warehouse_code, array $skus = array() ): array {
		$country  = self::ANY_WAREHOUSE === $warehouse_code ? '' : strtoupper( $warehouse_code );
		$products = $this->products_for_stock( array_values( array_unique( array_map( 'strval', $skus ) ) ) );

		if ( array() === $products ) {
			return array();
		}

		$inventory = array();
		$batches   = array();

		foreach ( array_chunk( array_keys( $products ), Endpoints::MAX_FILTER_VALUES ) as $chunk ) {
			$filter = array(
				'skus'     => implode( ',', $chunk ),
				'per_page' => Endpoints::MAX_PER_PAGE,
			);

			foreach ( $this->list_all( Endpoints::PATH_INVENTORY, $filter ) as $row ) {
				$inventory[ (int) ( $row['sku'] ?? 0 ) ] = $row;
			}

			if ( '' === $country ) {
				foreach ( $this->list_all( Endpoints::PATH_BATCHES, $filter ) as $row ) {
					$batches[ (int) ( $row['sku'] ?? 0 ) ] = self::rows( $row['batch_details'] ?? null );
				}
			}
		}

		$result = array();

		foreach ( $products as $p_number => $sku ) {
			if ( ! isset( $inventory[ $p_number ] ) ) {
				continue;
			}

			$quantities = self::quantities( $inventory[ $p_number ], $country );
			$lots       = array_values(
				array_filter(
					$batches[ $p_number ] ?? array(),
					static function ( array $lot ): bool {
						return (int) ( $lot['total_quantity'] ?? 0 ) > 0;
					}
				)
			);

			if ( array() === $lots ) {
				if ( $quantities['available'] > 0 || $quantities['onhand'] > 0 ) {
					$result[] = new StockBatch( $sku, $warehouse_code, '', StockBatch::QUALITY_GOOD, StockBatch::SHELF_LIFE_UNKNOWN, null, null, '', $quantities['available'], $quantities['onhand'], $quantities['allocated'] );
				}
				continue;
			}

			usort(
				$lots,
				static function ( array $a, array $b ): int {
					$x = self::date( self::text( $a, 'bbe_date' ) );
					$y = self::date( self::text( $b, 'bbe_date' ) );

					if ( null === $x || null === $y ) {
						return null === $x ? ( null === $y ? 0 : 1 ) : -1;
					}

					return $x <=> $y;
				}
			);

			$left = $quantities['available'];

			foreach ( $lots as $lot ) {
				$total     = (int) $lot['total_quantity'];
				$available = min( $total, $left );
				$left     -= $available;
				$result[]  = new StockBatch( $sku, $warehouse_code, self::text( $lot, 'batch_reference' ), StockBatch::QUALITY_GOOD, StockBatch::SHELF_LIFE_UNKNOWN, self::date( self::text( $lot, 'bbe_date' ) ), null, '', $available, $total, $total - $available );
			}
		}

		return $result;
	}

	/**
	 * Available, on-hand and allocated units of an inventory row, for every site or a country.
	 * Huboo's available quantity is on hand minus allocated, quarantined and unprocessed.
	 *
	 * @param array<mixed> $row     Inventory row.
	 * @param string       $country Country code, or '' for every site.
	 * @return array{available: int, onhand: int, allocated: int}
	 * @throws ApiException When the row holds stock but has no breakdown by country.
	 */
	private static function quantities( array $row, string $country ): array {
		if ( '' === $country ) {
			return array(
				'available' => max( 0, (int) ( $row['total_quantity'] ?? 0 ) ),
				'onhand'    => max( 0, (int) ( $row['total_onhand_quantity'] ?? 0 ) ),
				'allocated' => max( 0, (int) ( $row['total_allocated_quantity'] ?? 0 ) ),
			);
		}

		if ( ! isset( $row['breakdown_by_country'] ) || ! is_array( $row['breakdown_by_country'] ) ) {
			if ( (int) ( $row['total_onhand_quantity'] ?? 0 ) > 0 || (int) ( $row['total_quantity'] ?? 0 ) > 0 ) {
				throw new ApiException( new ApiError( ApiError::CODE_UNKNOWN, 'Huboo reported stock for a product without its breakdown by country.' ) );
			}

			return array(
				'available' => 0,
				'onhand'    => 0,
				'allocated' => 0,
			);
		}

		foreach ( self::rows( $row['breakdown_by_country'] ) as $place ) {
			if ( strtoupper( self::text( $place, 'country_code' ) ) === $country ) {
				return array(
					'available' => max( 0, (int) ( $place['quantity'] ?? 0 ) ),
					'onhand'    => max( 0, (int) ( $place['onhand_quantity'] ?? 0 ) ),
					'allocated' => max( 0, (int) ( $place['allocated_quantity'] ?? 0 ) ),
				);
			}
		}

		return array(
			'available' => 0,
			'onhand'    => 0,
			'allocated' => 0,
		);
	}

	/**
	 * Batches each line was shipped from (lines[].batch_details, filled once the order is sent
	 * to the warehouse). Order lines carry the P-number and identifier but not the Item SKU, so
	 * the SKU comes from the tracking groups (which list client_sku per line), else the
	 * identifier.
	 *
	 * @param string $reference      Merchant order reference.
	 * @param string $warehouse_code Unused: Huboo reports per line.
	 * @return ShippedBatch[]
	 * @throws ApiException When the order is unknown or the call fails.
	 */
	public function shipped_batches( string $reference, string $warehouse_code ): array {
		$order       = $this->require_order( $reference );
		$client_skus = array();

		foreach ( self::rows( $order['tracking'] ?? null ) as $group ) {
			foreach ( self::rows( $group['lines'] ?? null ) as $line ) {
				if ( '' !== self::text( $line, 'client_sku' ) ) {
					$client_skus[ (int) ( $line['sku'] ?? 0 ) ] = self::text( $line, 'client_sku' );
				}
			}
		}

		$batches = array();

		foreach ( self::rows( $order['lines'] ?? null ) as $line ) {
			$sku = $client_skus[ (int) ( $line['sku'] ?? 0 ) ] ?? self::text( $line, 'identifier' );

			foreach ( self::rows( $line['batch_details'] ?? null ) as $batch ) {
				$batches[] = new ShippedBatch( $sku, self::text( $batch, 'batch_reference' ), self::date( self::text( $batch, 'bbe_date' ) ), '', (int) ( $batch['quantity'] ?? 0 ) );
			}
		}

		return $batches;
	}

	/**
	 * Registers the product (POST /products) unless one with this Item SKU exists, and returns
	 * its P-number. The WooCommerce SKU is both its `client_sku` and its `identifier`. Weight
	 * goes in grams; the commodity code only with 8, 10 or 14 digits; the customs value only in
	 * GBP, the one currency Huboo names for product prices. A shelf life asks for batch
	 * tracking, which Huboo refuses (403) on accounts without it: the product is then created
	 * without it. Barcodes are added afterwards as GTINs.
	 *
	 * @param ProductRegistration $product The product.
	 * @throws ApiException When Huboo rejects it.
	 */
	public function register_product( ProductRegistration $product ): string {
		$data = $product->to_array();
		$sku  = $data['sku'];

		$existing = $this->products_by_client_sku( array( $sku ) );

		if ( isset( $existing[ $sku ] ) ) {
			return (string) (int) $existing[ $sku ]['sku'];
		}

		if ( strlen( $sku ) < Endpoints::IDENTIFIER_MIN || strlen( $sku ) > Endpoints::IDENTIFIER_MAX ) {
			throw new ApiException( new ApiError( ApiError::CODE_VALIDATION, 'Huboo needs a SKU of 3 to 50 characters.' ) );
		}

		$title = self::cut( trim( $data['name'] ), Endpoints::TITLE_MAX );

		if ( mb_strlen( $title ) < Endpoints::TITLE_MIN ) {
			$title = self::cut( trim( $title . ' ' . $sku ), Endpoints::TITLE_MAX );
		}

		$entry = array(
			'identifier' => $sku,
			'client_sku' => $sku,
			'title'      => $title,
		);

		if ( $data['weight_kg'] > 0 ) {
			$entry['weight'] = max( 1, (int) round( $data['weight_kg'] * 1000 ) );
		}

		$image = $data['images'][0] ?? '';

		if ( '' !== $image && strlen( $image ) <= Endpoints::IMAGE_URL_MAX && false !== filter_var( $image, FILTER_VALIDATE_URL ) ) {
			$entry['image_url'] = $image;
		}

		$hs_code = (string) preg_replace( '/\D/', '', $data['hs_code'] );
		$customs = array();

		if ( in_array( strlen( $hs_code ), array( 8, 10, 14 ), true ) ) {
			$customs['commodity_code'] = $hs_code;
		}

		if ( 2 === strlen( $data['origin_country'] ) ) {
			$customs['country_code'] = $data['origin_country'];
		}

		if ( null !== $data['declared_value'] && 'GBP' === $data['currency'] ) {
			$customs['sales_price'] = round( $data['declared_value'], 2 );
		}

		if ( array() !== $customs ) {
			$customs['description'] = $title;
			$entry['customs']       = $customs;
		}

		if ( $data['shelf_life_days'] > 0 ) {
			$entry['is_batched'] = true;
		}

		try {
			$created = $this->transport->call( 'POST', Endpoints::PATH_PRODUCTS, array(), array( 'data' => array( $entry ) ) );
		} catch ( ApiException $e ) {
			if ( ! isset( $entry['is_batched'] ) || Endpoints::ERROR_FORBIDDEN !== $e->get_error()->get_carrier_code() ) {
				throw $e;
			}

			unset( $entry['is_batched'] );
			$created = $this->transport->call( 'POST', Endpoints::PATH_PRODUCTS, array(), array( 'data' => array( $entry ) ) );
		}

		$rows     = self::rows( $created['data'] ?? null );
		$p_number = isset( $rows[0]['sku'] ) && is_scalar( $rows[0]['sku'] ) ? (int) $rows[0]['sku'] : 0;
		$gtins    = array_slice( array_values( array_unique( $data['barcodes'] ) ), 0, Endpoints::MAX_GTINS );

		if ( $p_number > 0 && array() !== $gtins ) {
			try {
				$this->transport->call( 'POST', sprintf( Endpoints::PATH_PRODUCT_GTINS, $p_number ), array(), array( 'gtins' => $gtins ) );
			} catch ( ApiException $e ) {
				$error = $e->get_error();

				throw new ApiException( new ApiError( $error->get_code(), sprintf( 'Huboo created the product as P%d but refused its barcodes: %s', $p_number, $error->get_message() ), $error->get_http_status(), $error->get_carrier_code(), $error->get_field_errors() ), $e );
			}
		}

		return $p_number > 0 ? (string) $p_number : '';
	}

	/**
	 * Products whose Item SKU (client_sku) is one of these SKUs, compared without case as Huboo
	 * does (GET /products?client_skus=…, 50 per call).
	 *
	 * @param string[] $skus SKUs.
	 * @return array<string, array<mixed>> SKU as given => product.
	 * @throws ApiException When a call fails.
	 */
	private function products_by_client_sku( array $skus ): array {
		$found = array();

		foreach ( array_chunk( array_values( array_diff( $skus, array( '' ) ) ), Endpoints::MAX_FILTER_VALUES ) as $chunk ) {
			$rows = $this->rows_or_none(
				Endpoints::PATH_PRODUCTS,
				array(
					'client_skus' => self::filter_list( $chunk ),
					'per_page'    => Endpoints::MAX_PER_PAGE,
				)
			);

			foreach ( $chunk as $sku ) {
				foreach ( $rows as $row ) {
					if ( isset( $row['sku'] ) && 0 === strcasecmp( self::text( $row, 'client_sku' ), $sku ) ) {
						$found[ $sku ] = $row;
						break;
					}
				}
			}
		}

		return $found;
	}

	/**
	 * P-number => merchant SKU for the stock report. Requested SKUs are matched by Item SKU
	 * first and, for the rest, by identifier over the whole product list. With no SKUs, every
	 * product is reported under its Item SKU, or its identifier when it has none.
	 *
	 * @param string[] $skus Requested SKUs.
	 * @return array<int, string>
	 * @throws ApiException When a call fails.
	 */
	private function products_for_stock( array $skus ): array {
		$map = array();

		foreach ( $this->products_by_client_sku( $skus ) as $sku => $product ) {
			$map[ (int) $product['sku'] ] = $sku;
		}

		$left = array_values( array_diff( $skus, $map ) );

		if ( array() !== $skus && array() === $left ) {
			return $map;
		}

		$wanted = array_flip( $left );

		foreach ( $this->list_all( Endpoints::PATH_PRODUCTS, array( 'per_page' => Endpoints::MAX_PER_PAGE ) ) as $product ) {
			$p_number = (int) ( $product['sku'] ?? 0 );

			if ( $p_number <= 0 || isset( $map[ $p_number ] ) ) {
				continue;
			}

			if ( array() === $skus ) {
				$own = '' !== self::text( $product, 'client_sku' ) ? self::text( $product, 'client_sku' ) : self::text( $product, 'identifier' );

				if ( '' !== $own ) {
					$map[ $p_number ] = $own;
				}
			} elseif ( isset( $wanted[ self::text( $product, 'identifier' ) ] ) ) {
				$map[ $p_number ] = self::text( $product, 'identifier' );
			}
		}

		return $map;
	}

	/**
	 * Our order at Huboo (GET /orders?client_order_ids=…), or null.
	 *
	 * @param string $reference Merchant order reference.
	 * @return array<mixed>|null
	 * @throws ApiException When the call fails.
	 */
	private function find_order( string $reference ): ?array {
		$wire   = self::wire_reference( $reference );
		$orders = $this->rows_or_none(
			Endpoints::PATH_ORDERS,
			array(
				'client_order_ids' => self::filter_list( array( $wire ) ),
				'per_page'         => Endpoints::MIN_PER_PAGE,
			)
		);
		$match  = null;

		foreach ( $orders as $order ) {
			if ( self::text( $order, 'client_order_id' ) !== $wire ) {
				continue;
			}

			// Should Huboo hold two orders with our id, the live one wins over a cancelled one.
			if ( null === $match || Endpoints::STATUS_CANCELLED === self::text( $match, 'status' ) ) {
				$match = $order;
			}
		}

		return $match;
	}

	/**
	 * Our order at Huboo.
	 *
	 * @param string $reference Merchant order reference.
	 * @return array<mixed>
	 * @throws ApiException When it is unknown or the call fails.
	 */
	private function require_order( string $reference ): array {
		$order = $this->find_order( $reference );

		if ( null === $order ) {
			throw new ApiException( new ApiError( ApiError::CODE_NOT_FOUND, 'Huboo has no order with this reference.' ) );
		}

		return $order;
	}

	/**
	 * The reference as client_order_id, which takes 3 to 190 characters. WooCommerce order
	 * numbers can be shorter, so those are padded with leading zeros ("7" becomes "007"),
	 * the same way on every call.
	 *
	 * @param string $reference Merchant order reference.
	 */
	public static function wire_reference( string $reference ): string {
		return strlen( $reference ) < Endpoints::CLIENT_ORDER_ID_MIN ? str_pad( $reference, Endpoints::CLIENT_ORDER_ID_MIN, '0', STR_PAD_LEFT ) : $reference;
	}

	/**
	 * A comma-separated filter value. Values with a comma go in backquotes, as Huboo asks.
	 *
	 * @param string[] $values Values.
	 */
	private static function filter_list( array $values ): string {
		return implode(
			',',
			array_map(
				static function ( string $value ): string {
					return false !== strpos( $value, ',' ) ? '`' . $value . '`' : $value;
				},
				$values
			)
		);
	}

	/**
	 * Rows of a single-page listing ({data: […]}); a 404 (nothing matches) is an empty list.
	 *
	 * @param string                $path  Path.
	 * @param array<string, scalar> $query Query.
	 * @return array<int, array<mixed>>
	 * @throws ApiException When the call fails otherwise.
	 */
	private function rows_or_none( string $path, array $query ): array {
		try {
			return self::listing( $this->transport->call( 'GET', $path, $query ) );
		} catch ( ApiException $e ) {
			if ( ApiError::CODE_NOT_FOUND === $e->get_error()->get_code() ) {
				return array();
			}

			throw $e;
		}
	}

	/**
	 * Every row of a paged listing, following links.next. A 404 is an empty list.
	 *
	 * @param string                $path  Path.
	 * @param array<string, scalar> $query Query.
	 * @return array<int, array<mixed>>
	 * @throws ApiException When a call fails.
	 */
	private function list_all( string $path, array $query ): array {
		try {
			$answer = $this->transport->call( 'GET', $path, $query );
		} catch ( ApiException $e ) {
			if ( ApiError::CODE_NOT_FOUND === $e->get_error()->get_code() ) {
				return array();
			}

			throw $e;
		}

		$rows = array();

		for ( $page = 1; ; $page++ ) {
			foreach ( self::listing( $answer ) as $row ) {
				$rows[] = $row;
			}

			$next = self::next_page( $answer );

			if ( '' === $next ) {
				return $rows;
			}

			if ( $page >= self::MAX_PAGES ) {
				throw new ApiException( new ApiError( ApiError::CODE_UNKNOWN, sprintf( 'Huboo returned more than %d pages; the listing was stopped.', self::MAX_PAGES ) ) );
			}

			$answer = $this->transport->follow( $next );
		}
	}

	/**
	 * The rows of one listing page ({data: […], links, meta}). A "successful" answer without
	 * its data list is an error, never an empty listing, so the stock sync cannot set every
	 * product to zero; only an explicit empty list or meta.total 0 means nothing found.
	 *
	 * @param array<mixed> $answer Page.
	 * @return array<int, array<mixed>>
	 * @throws ApiException When the data list is missing.
	 */
	private static function listing( array $answer ): array {
		if ( isset( $answer['data'] ) && is_array( $answer['data'] ) ) {
			return self::rows( $answer['data'] );
		}

		if ( ! array_key_exists( 'data', $answer ) && isset( $answer['meta'] ) && is_array( $answer['meta'] ) && array_key_exists( 'total', $answer['meta'] ) && 0 === (int) $answer['meta']['total'] ) {
			return array();
		}

		throw new ApiException( new ApiError( ApiError::CODE_UNKNOWN, 'Huboo answered the listing without its data.' ) );
	}

	/**
	 * The URL of the next page (links.next), or '' on the last page (null or missing). A link of
	 * the wrong type is an error: reading it as the last page would cut the listing short.
	 *
	 * @param array<mixed> $answer Page.
	 * @throws ApiException When the link is not a URL.
	 */
	private static function next_page( array $answer ): string {
		$next = is_array( $answer['links'] ?? null ) ? ( $answer['links']['next'] ?? null ) : null;

		if ( null !== $next && ! is_string( $next ) ) {
			throw new ApiException( new ApiError( ApiError::CODE_UNKNOWN, 'Huboo answered the listing with a malformed next page link.' ) );
		}

		return trim( (string) $next );
	}

	/**
	 * Dispatched groups of lines with a tracking number.
	 *
	 * @param array<mixed> $order Order.
	 * @return array<int, array<mixed>>
	 */
	private static function parcels( array $order ): array {
		return array_values(
			array_filter(
				self::rows( $order['tracking'] ?? null ),
				static function ( array $group ): bool {
					return ! empty( $group['dispatched'] ) && '' !== self::text( $group, 'tracking_number' );
				}
			)
		);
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
	 * Text cut to a length in characters.
	 *
	 * @param string $value Text.
	 * @param int    $max   Most characters.
	 */
	private static function cut( string $value, int $max ): string {
		return trim( mb_substr( trim( $value ), 0, $max ) );
	}

	/**
	 * A date, or null. Huboo writes dates as "2024-03-01Z" and times as "2022-01-01T12:30:00Z".
	 *
	 * @param string $value Date.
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
}
