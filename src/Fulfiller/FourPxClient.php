<?php
/**
 * 4PX API client.
 *
 * @package Wareferry\FourPx
 */

namespace Wareferry\FourPx\Fulfiller;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Wareferry\FourPx\Core\Fulfilment\ApiException;
use Wareferry\FourPx\Core\Fulfilment\CancelsOrdersInterface;
use Wareferry\FourPx\Core\Fulfilment\Dto\ApiError;
use Wareferry\FourPx\Core\Fulfilment\Dto\CostEstimate;
use Wareferry\FourPx\Core\Fulfilment\Dto\OrderStatus;
use Wareferry\FourPx\Core\Fulfilment\Dto\OutboundOrderRequest;
use Wareferry\FourPx\Core\Fulfilment\Dto\ProductRegistration;
use Wareferry\FourPx\Core\Fulfilment\Dto\ShippedBatch;
use Wareferry\FourPx\Core\Fulfilment\Dto\StockBatch;
use Wareferry\FourPx\Core\Fulfilment\Dto\TrackingEvent;
use Wareferry\FourPx\Core\Fulfilment\Dto\Warehouse;
use Wareferry\FourPx\Core\Fulfilment\EstimatesCostInterface;
use Wareferry\FourPx\Core\Fulfilment\FulfilmentClientInterface;
use Wareferry\FourPx\Core\Fulfilment\ListsServicesInterface;
use Wareferry\FourPx\Core\Fulfilment\ListsWarehousesInterface;
use Wareferry\FourPx\Core\Fulfilment\RegistersProductsInterface;
use Wareferry\FourPx\Core\Fulfilment\ReportsBatchStockInterface;
use Wareferry\FourPx\Core\Fulfilment\ReportsShippedBatchesInterface;
use Wareferry\FourPx\Core\Fulfilment\TrackingStatusMap;
use Wareferry\FourPx\Fulfiller\Api\Endpoints;
use Wareferry\FourPx\Fulfiller\Api\FourPxTransport;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text; every place that shows one escapes it there.

/**
 * Maps the core's DTOs to 4PX's overseas-warehouse (FB4) methods (docs/4PX-API-SPEC.md).
 *
 * Orders are identified by our reference (`ref_no`) and looked up with fu.wms.outbound.getlist
 * inside a creation window, because that method defaults to "today" and allows 30 days at most.
 */
final class FourPxClient implements FulfilmentClientInterface, CancelsOrdersInterface, ListsWarehousesInterface, ListsServicesInterface, ReportsBatchStockInterface, ReportsShippedBatchesInterface, EstimatesCostInterface, RegistersProductsInterface {

	/**
	 * Longest ref_no fu.wms.outbound.create accepts.
	 */
	public const MAX_REFERENCE_LENGTH = 50;

	/**
	 * Order status (出库委托状态) => acceptance state. N draft, S in progress, P picked,
	 * C shipped, X cancelled, D deleted, E exception.
	 */
	private const ORDER_STATES = array(
		'N' => OrderStatus::STATE_PROCESSING,
		'S' => OrderStatus::STATE_ACCEPTED,
		'P' => OrderStatus::STATE_ACCEPTED,
		'C' => OrderStatus::STATE_ACCEPTED,
		'E' => OrderStatus::STATE_EXCEPTION,
		'X' => OrderStatus::STATE_FAILED,
		'D' => OrderStatus::STATE_FAILED,
	);

	/**
	 * Exception sub-statuses (异常子状态).
	 */
	private const SUB_STATUSES = array(
		'G' => 'Account in arrears at 4PX',
		'B' => 'Billing error at 4PX',
		'R' => 'Rejected by 4PX review',
		'S' => 'Out of stock at the warehouse',
	);

	/**
	 * Stock quality => StockBatch quality. Only G is sellable.
	 */
	private const QUALITY = array(
		'G' => StockBatch::QUALITY_GOOD,
		'B' => StockBatch::QUALITY_DAMAGED,
		'R' => StockBatch::QUALITY_DEFECTIVE,
		'E' => StockBatch::QUALITY_UNKNOWN,
	);

	/**
	 * Cancel errors that mean "too late".
	 */
	private const NOT_CANCELLABLE = array(
		'ERR_OUTBOUND_CONSIGNMENT_SHIPPED',
		'ERR_OUTBOUND_CONSIGNMENT_STATUS_CANNOT_CANCEL',
		'ERR_TRANSPORT_ORDER_STATUS_CANNOT_CANCEL',
		'ERR_OUTBOUND_CONSIGNMENT_CANCEL_FAILURE',
	);

	/**
	 * Most pages read in one listing.
	 */
	private const MAX_PAGES = 50;

	/**
	 * Transport.
	 *
	 * @var FourPxTransport
	 */
	private FourPxTransport $transport;

	/**
	 * Configured warehouse code.
	 *
	 * @var string
	 */
	private string $warehouse_code;

	/**
	 * Whether the recipient's phone is sent.
	 *
	 * @var bool
	 */
	private bool $send_phone;

	/**
	 * Whether the recipient's email is sent.
	 *
	 * @var bool
	 */
	private bool $send_email;

	/**
	 * Tracking map.
	 *
	 * @var TrackingStatusMap
	 */
	private TrackingStatusMap $tracking_map;

	/**
	 * Warehouses, once read: code => row.
	 *
	 * @var array<string, array<mixed>>|null
	 */
	private ?array $warehouses = null;

	/**
	 * Constructor.
	 *
	 * @param FourPxTransport        $transport      Transport.
	 * @param string                 $warehouse_code Configured warehouse.
	 * @param bool                   $send_phone     Whether to send the recipient's phone.
	 * @param bool                   $send_email     Whether to send the recipient's email.
	 * @param TrackingStatusMap|null $tracking_map   Tracking map; defaults to the known 4PX codes.
	 */
	public function __construct( FourPxTransport $transport, string $warehouse_code = '', bool $send_phone = true, bool $send_email = false, ?TrackingStatusMap $tracking_map = null ) {
		$this->transport      = $transport;
		$this->warehouse_code = $warehouse_code;
		$this->send_phone     = $send_phone;
		$this->send_email     = $send_email;
		$this->tracking_map   = $tracking_map ?? TrackingCodes::map();
	}

	/**
	 * Checks the keys with the cheapest signed call (the fulfilment warehouses).
	 *
	 * @throws ApiException When the keys, the environment or the service fail.
	 */
	public function test_connection(): void {
		$this->transport->call( Endpoints::WAREHOUSES, array( 'service_code' => Endpoints::SERVICE_FULFILMENT ) );
	}

	/**
	 * Sends an outbound order (consignment type S, good stock).
	 *
	 * Sent: reference, warehouse, delivery method, recipient name and address, the phone and email
	 * only as the merchant chose, and each line's SKU and quantity. No prices.
	 *
	 * 4PX documents no duplicate-reference error, and answers "in progress" or 000020 when it does
	 * not know yet. In those cases, and on a duplicate-looking refusal, the order is looked up
	 * by reference: if it exists (not cancelled), this send counts as done.
	 *
	 * @param OutboundOrderRequest $request The order.
	 * @throws ApiException When 4PX refuses it.
	 */
	public function create_outbound_order( OutboundOrderRequest $request ): void {
		if ( count( $request->get_lines() ) > Endpoints::MAX_SKUS ) {
			throw new ApiException( new ApiError( ApiError::CODE_VALIDATION, sprintf( '4PX accepts at most %d different SKUs in one order.', Endpoints::MAX_SKUS ) ) );
		}

		try {
			$this->transport->call( Endpoints::OUTBOUND_CREATE, $this->order_body( $request ) );
		} catch ( ApiException $e ) {
			$order = $e->get_error()->is_retryable() || ApiError::CODE_VALIDATION === $e->get_error()->get_code() ? $this->find_order( $request->get_reference() ) : null;

			if ( null !== $order && ! in_array( self::text( $order, 'status' ), array( 'X', 'D' ), true ) ) {
				return;
			}

			throw $e;
		}
	}

	/**
	 * Request body for an order.
	 *
	 * @param OutboundOrderRequest $request The order.
	 * @return array<string, mixed>
	 */
	public function order_body( OutboundOrderRequest $request ): array {
		$recipient = $request->get_recipient();
		$lines     = array();

		foreach ( $request->get_lines() as $line ) {
			$lines[] = array(
				'sku_code'      => $line->get_sku(),
				'qty'           => $line->get_quantity(),
				'stock_quality' => 'G',
			);
		}

		$street = trim( $recipient->get_address_1() . ( '' !== $recipient->get_address_2() ? ', ' . $recipient->get_address_2() : '' ) );

		return array(
			'ref_no'                 => $request->get_reference(),
			'from_warehouse_code'    => $request->get_warehouse_code(),
			'consignment_type'       => 'S',
			'logistics_service_info' => array( 'logistics_product_code' => $request->get_service_code() ),
			'oconsignment_desc'      => self::filled(
				array(
					'country'    => strtoupper( $recipient->get_country() ),
					'state'      => $recipient->get_state(),
					'city'       => $recipient->get_city(),
					'post_code'  => $recipient->get_postcode(),
					'street'     => self::cut( $street, 256 ),
					'company'    => self::cut( $recipient->get_company(), 64 ),
					'first_name' => self::cut( $recipient->get_name(), 128 ),
					'phone'      => $this->send_phone ? self::cut( $recipient->get_phone(), 64 ) : '',
					'email'      => $this->send_email ? self::cut( $recipient->get_email(), 64 ) : '',
				)
			),
			'oconsignment_sku'       => $lines,
			'sales_platform'         => 'WO',
		);
	}

	/**
	 * Acceptance state from the order's status and exception sub-status.
	 *
	 * @param string $reference Merchant order reference.
	 * @throws ApiException When the order is unknown or the call fails.
	 */
	public function get_order_status( string $reference ): OrderStatus {
		$order  = $this->require_order( $reference );
		$status = self::text( $order, 'status' );
		$reason = '';

		if ( 'E' === $status ) {
			$sub    = self::text( $order, 'sub_status' );
			$reason = self::SUB_STATUSES[ $sub ] ?? ( '' !== $sub ? 'Exception ' . $sub : 'Exception at 4PX' );
		}

		return new OrderStatus(
			$reference,
			self::ORDER_STATES[ $status ] ?? OrderStatus::STATE_UNKNOWN,
			self::text( $order, 'consignment_no' ),
			array( self::text( $order, '4px_tracking_no' ) ),
			self::tracking_numbers( $order ),
			$reason
		);
	}

	/**
	 * Tracking events of the carrier number (else 4PX's own), oldest first.
	 *
	 * @param string $reference Merchant order reference.
	 * @return TrackingEvent[]
	 * @throws ApiException When the order is unknown or a call fails.
	 */
	public function get_tracking( string $reference ): array {
		$order   = $this->require_order( $reference );
		$numbers = self::tracking_numbers( $order );

		if ( array() === $numbers && '' !== self::text( $order, '4px_tracking_no' ) ) {
			$numbers = array( self::text( $order, '4px_tracking_no' ) );
		}

		$carrier = self::text( $order, 'carrier_brand_name' );
		$events  = array();

		foreach ( $numbers as $number ) {
			try {
				$data = $this->transport->call( Endpoints::TRACKING, array( 'deliveryOrderNo' => $number ) );
			} catch ( ApiException $e ) {
				if ( ApiError::CODE_VALIDATION === $e->get_error()->get_code() ) {
					continue; // No tracking for this number yet.
				}

				throw $e;
			}

			foreach ( self::rows( $data['trackingList'] ?? null ) as $entry ) {
				$server = self::text( $data, 'serverName' );
				$event  = $this->event( $entry, '' !== $server ? $server : $carrier, $number );

				if ( null !== $event ) {
					$events[] = $event;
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
	 * One event, or null without a usable time. Times come as `yyyy-MM-dd HH:mm:ss` plus a
	 * `timeZone` such as `UTC-05:00`.
	 *
	 * @param array<mixed> $entry   Entry.
	 * @param string       $carrier Carrier.
	 * @param string       $number  Tracking number.
	 */
	private function event( array $entry, string $carrier, string $number ): ?TrackingEvent {
		$when = self::text( $entry, 'occurDatetime' );

		if ( '' === $when ) {
			return null;
		}

		$zone = new DateTimeZone( 'UTC' );

		if ( 1 === preg_match( '/^(?:UTC|GMT)?\s*([+-])(\d{1,2}):?(\d{2})?$/i', self::text( $entry, 'timeZone' ), $m ) ) {
			try {
				$zone = new DateTimeZone( sprintf( '%s%02d:%02d', $m[1], (int) $m[2], (int) ( $m[3] ?? 0 ) ) );
			} catch ( Exception $e ) {
				$zone = new DateTimeZone( 'UTC' );
			}
		}

		try {
			$time = new DateTimeImmutable( $when, $zone );
		} catch ( Exception $e ) {
			return null;
		}

		$location = '' !== self::text( $entry, 'occurLocation' ) ? self::text( $entry, 'occurLocation' ) : implode( ', ', array_filter( array( self::text( $entry, 'city' ), self::text( $entry, 'country' ) ) ) );

		return new TrackingEvent(
			$time,
			TrackingCodes::status( $this->tracking_map, self::text( $entry, 'businessLinkCode' ) ),
			self::text( $entry, 'trackingContent' ),
			$location,
			$carrier,
			$number
		);
	}

	/**
	 * Cancels the order. 4PX cancels free of charge before picking; after picking it charges an
	 * extra fee, so the plugin refuses then and leaves the decision to the merchant at 4PX.
	 *
	 * @param string $reference Merchant order reference.
	 * @throws ApiException When the order is unknown or can no longer be cancelled here.
	 */
	public function cancel_outbound_order( string $reference ): void {
		$order  = $this->require_order( $reference );
		$status = self::text( $order, 'status' );

		if ( in_array( $status, array( 'X', 'D' ), true ) ) {
			return;
		}

		if ( 'P' === $status || 'C' === $status ) {
			throw new ApiException(
				new ApiError(
					ApiError::CODE_NOT_CANCELLABLE,
					'C' === $status ? '4PX has already shipped this order.' : '4PX has already picked this order. Cancelling it now costs an extra fee, so do it from your 4PX account if you want to.'
				)
			);
		}

		try {
			$this->transport->call(
				Endpoints::OUTBOUND_CANCEL,
				array(
					'ref_no'      => $reference,
					'cancel_type' => 'BC',
				)
			);
		} catch ( ApiException $e ) {
			$code = $e->get_error()->get_carrier_code();

			if ( 'ERR_OUTBOUND_CONSIGNMENT_REPEAT_CANCEL' === $code ) {
				return;
			}

			if ( in_array( $code, self::NOT_CANCELLABLE, true ) ) {
				throw new ApiException( new ApiError( ApiError::CODE_NOT_CANCELLABLE, $e->get_error()->get_message(), 0, $code ), $e );
			}

			throw $e;
		}
	}

	/**
	 * 4PX's fulfilment warehouses. 4PX lists its whole network, not only where the merchant has
	 * stock.
	 *
	 * @return Warehouse[]
	 * @throws ApiException When the call fails.
	 */
	public function list_warehouses(): array {
		$list = array();

		foreach ( $this->warehouses() as $code => $row ) {
			$name   = '' !== self::text( $row, 'warehouse_name_en' ) ? self::text( $row, 'warehouse_name_en' ) : self::text( $row, 'warehouse_name_cn' );
			$list[] = new Warehouse( $code, $name, self::text( $row, 'country' ) );
		}

		return $list;
	}

	/**
	 * Last-mile delivery methods from the configured warehouse to its own country, which is
	 * where an overseas warehouse delivers.
	 *
	 * @return array<string, string>
	 * @throws ApiException When the call fails.
	 */
	public function list_services(): array {
		if ( '' === $this->warehouse_code ) {
			return array();
		}

		$warehouse = $this->warehouses()[ $this->warehouse_code ] ?? array();
		$body      = array(
			'service_code'         => Endpoints::SERVICE_FULFILMENT,
			'category_code'        => 'end',
			'source_position_code' => $this->warehouse_code,
		);

		if ( '' !== self::text( $warehouse, 'country' ) ) {
			$body['dest_country_code'] = self::text( $warehouse, 'country' );
		}

		$services = array();

		foreach ( self::rows( $this->transport->call( Endpoints::SERVICES, $body ) ) as $row ) {
			$code = self::text( $row, 'logistics_product_code' );

			if ( '' !== $code ) {
				$services[ $code ] = '' !== self::text( $row, 'logistics_product_name_en' ) ? self::text( $row, 'logistics_product_name_en' ) : self::text( $row, 'logistics_product_name_cn' );
			}
		}

		return $services;
	}

	/**
	 * Stock per batch and quality (fu.wms.inventory.get), with each batch's expiry date from
	 * fu.wms.inventory.getdetail. Available is 4PX's available stock; reserved is the stock
	 * waiting to go out; total adds the frozen stock. Production dates are not exposed by 4PX.
	 *
	 * @param string   $warehouse_code Warehouse.
	 * @param string[] $skus           SKUs; empty for all.
	 * @return StockBatch[]
	 * @throws ApiException When a call fails.
	 */
	public function list_stock_batches( string $warehouse_code, array $skus = array() ): array {
		$rows = array();

		if ( array() === $skus ) {
			$rows = $this->stock_rows( array( 'warehouse_code' => $warehouse_code ) );
		} else {
			foreach ( array_chunk( array_values( array_unique( array_map( 'strval', $skus ) ) ), Endpoints::MAX_SKUS ) as $chunk ) {
				$rows = array_merge(
					$rows,
					$this->stock_rows(
						array(
							'lstsku'         => $chunk,
							'warehouse_code' => $warehouse_code,
						)
					)
				);
			}
		}

		// The docs' example repeats rows: keep one per warehouse, SKU, batch and quality.
		$unique = array();
		foreach ( $rows as $row ) {
			$unique[ implode( '|', array( self::text( $row, 'warehouse_code' ), self::text( $row, 'sku_code' ), self::text( $row, 'batch_no' ), self::text( $row, 'stock_quality' ) ) ) ] = $row;
		}

		$skus_found = array();
		foreach ( $unique as $row ) {
			$skus_found[ self::text( $row, 'sku_code' ) ] = true;
		}

		$expiry  = $this->expiry_dates( $warehouse_code, array_map( 'strval', array_keys( $skus_found ) ) );
		$batches = array();

		foreach ( $unique as $row ) {
			$sku       = self::text( $row, 'sku_code' );
			$at        = self::text( $row, 'warehouse_code' );
			$batch     = self::text( $row, 'batch_no' );
			$available = (int) ( $row['available_stock'] ?? 0 );
			$pending   = (int) ( $row['pending_stock'] ?? 0 );
			$frozen    = (int) ( $row['freeze_stock'] ?? 0 );

			$batches[] = new StockBatch(
				$sku,
				'' !== $at ? $at : $warehouse_code,
				$batch,
				self::QUALITY[ self::text( $row, 'stock_quality' ) ] ?? StockBatch::QUALITY_UNKNOWN,
				StockBatch::SHELF_LIFE_UNKNOWN,
				'' !== $batch ? ( $expiry[ $sku . '|' . $batch ] ?? null ) : null,
				null,
				'',
				max( 0, $available ),
				max( 0, $available + $pending + $frozen ),
				max( 0, $pending )
			);
		}

		return $batches;
	}

	/**
	 * Every stock row of a query (fu.wms.inventory.get), page by page. A page shorter than
	 * asked ends the listing, unless the answer carries a total that is not reached yet.
	 *
	 * @param array<string, mixed> $query Query without paging.
	 * @return array<int, array<mixed>>
	 * @throws ApiException When a call fails, a page has no rows, or there are too many pages.
	 */
	private function stock_rows( array $query ): array {
		$rows = array();

		for ( $page = 1; $page <= self::MAX_PAGES; $page++ ) {
			$data  = $this->transport->call_data(
				Endpoints::STOCK,
				array_merge(
					$query,
					array(
						'page_no'   => $page,
						'page_size' => Endpoints::MAX_PAGE_SIZE,
					)
				)
			);
			$found = self::stock_page( $data );
			$data  = (array) $data;
			$rows  = array_merge( $rows, $found );
			$total = isset( $data['total'] ) && is_numeric( $data['total'] ) ? (int) $data['total'] : null;

			if ( array() === $found || ( null !== $total ? count( $rows ) >= $total : count( $found ) < Endpoints::MAX_PAGE_SIZE ) ) {
				return $rows;
			}
		}

		throw new ApiException( new ApiError( ApiError::CODE_UNKNOWN, sprintf( '4PX listed more stock than %d pages.', self::MAX_PAGES ) ) );
	}

	/**
	 * Rows of one stock page. The docs list them under `inventorylist` and the example under
	 * `data`; they do not show an empty answer, so only an empty list there or a total of 0
	 * means no stock. Anything else without rows is an error: read as "no stock", it would
	 * zero the store.
	 *
	 * @param array<mixed>|null $data Data part, or null when the answer had none.
	 * @return array<int, array<mixed>>
	 * @throws ApiException When the page has no rows.
	 */
	private static function stock_page( ?array $data ): array {
		if ( array() === $data ) {
			return array(); // An explicit empty `data`: nothing found.
		}

		if ( null === $data ) {
			throw new ApiException( new ApiError( ApiError::CODE_UNKNOWN, '4PX answered the stock query without its rows.' ) );
		}

		$list = null;

		foreach ( array( 'data', 'inventorylist' ) as $name ) {
			if ( isset( $data[ $name ] ) && is_array( $data[ $name ] ) ) {
				$list = $data[ $name ];
				break;
			}
		}

		if ( null === $list && array_values( $data ) === $data ) {
			$list = $data;
		}

		if ( null === $list && array_key_exists( 'total', $data ) && is_numeric( $data['total'] ) && 0 === (int) $data['total'] ) {
			return array();
		}

		if ( null === $list || count( self::rows( $list ) ) !== count( $list ) ) {
			throw new ApiException( new ApiError( ApiError::CODE_UNKNOWN, '4PX answered the stock query without its rows.' ) );
		}

		return self::rows( $list );
	}

	/**
	 * Expiry date per SKU and batch (fu.wms.inventory.getdetail, `expiry_date`).
	 *
	 * @param string   $warehouse_code Warehouse.
	 * @param string[] $skus           SKUs.
	 * @return array<string, DateTimeImmutable> "sku|batch" => date.
	 * @throws ApiException When a call fails.
	 */
	private function expiry_dates( string $warehouse_code, array $skus ): array {
		$dates = array();

		foreach ( array_chunk( array_filter( $skus ), Endpoints::MAX_SKUS ) as $chunk ) {
			$data = $this->transport->call(
				Endpoints::STOCK_DETAIL,
				array(
					'lstsku'         => $chunk,
					'warehouse_code' => $warehouse_code,
				)
			);

			foreach ( self::list_rows( $data, 'inventorydetaillist' ) as $row ) {
				$date = self::date( $row['expiry_date'] ?? null );

				if ( null !== $date && '' !== self::text( $row, 'batch_no' ) ) {
					$dates[ self::text( $row, 'sku_code' ) . '|' . self::text( $row, 'batch_no' ) ] = $date;
				}
			}
		}

		return $dates;
	}

	/**
	 * Batches each line shipped from (outboundlist_sku: batch_no, expired_date, qty), once 4PX
	 * has picked the order.
	 *
	 * @param string $reference      Merchant order reference.
	 * @param string $warehouse_code Unused: 4PX reports per order.
	 * @return ShippedBatch[]
	 * @throws ApiException When the order is unknown or the call fails.
	 */
	public function shipped_batches( string $reference, string $warehouse_code ): array {
		$order = $this->require_order( $reference );

		if ( ! in_array( self::text( $order, 'status' ), array( 'P', 'C' ), true ) ) {
			return array();
		}

		$batches = array();

		foreach ( self::rows( $order['outboundlist_sku'] ?? null ) as $line ) {
			$batch  = self::text( $line, 'batch_no' );
			$expiry = self::date( $line['expired_date'] ?? null );

			if ( '' === $batch && null === $expiry ) {
				continue;
			}

			$batches[] = new ShippedBatch( self::text( $line, 'sku_code' ), $batch, $expiry, '', (int) ( $line['qty'] ?? 0 ) );
		}

		return $batches;
	}

	/**
	 * 4PX's price for the order (com.css.price_calculator, service FB4) from its SKUs and
	 * destination, for the order's delivery method or the first one priced. 4PX prices in the
	 * merchant's contract currency.
	 *
	 * @param OutboundOrderRequest $request The order.
	 * @throws ApiException When the call fails or nothing is priced.
	 */
	public function estimate_cost( OutboundOrderRequest $request ): CostEstimate {
		$recipient = $request->get_recipient();
		$skus      = array();

		foreach ( $request->get_lines() as $line ) {
			$skus[] = array(
				'sku_code' => $line->get_sku(),
				'sku_qty'  => $line->get_quantity(),
			);
		}

		$rows = self::rows(
			$this->transport->call(
				Endpoints::PRICE,
				array(
					'service_code'   => 'FB4',
					'product_codes'  => array( $request->get_service_code() ),
					'billing_time'   => $this->transport->now_ms(),
					'warehouse_code' => $request->get_warehouse_code(),
					'destination'    => self::filled(
						array(
							'country'   => strtoupper( $recipient->get_country() ),
							'post_code' => strtoupper( $recipient->get_postcode() ),
							'state'     => $recipient->get_state(),
							'city'      => $recipient->get_city(),
						)
					),
					'skuList'        => $skus,
				)
			)
		);

		$chosen = null;
		foreach ( $rows as $row ) {
			if ( self::text( $row, 'product_code' ) === $request->get_service_code() ) {
				$chosen = $row;
				break;
			}
		}

		$chosen = $chosen ?? ( $rows[0] ?? null );

		if ( null === $chosen ) {
			throw new ApiException( new ApiError( ApiError::CODE_NOT_FOUND, '4PX returned no price for this order.' ) );
		}

		$currency = self::text( $chosen, 'currency' );
		$charges  = array();

		foreach ( self::rows( $chosen['fees'] ?? null ) as $fee ) {
			$charges[] = array(
				'name'     => self::text( $fee, 'fee_code' ),
				'amount'   => (float) ( $fee['amount'] ?? 0 ),
				'currency' => '' !== self::text( $fee, 'currency' ) ? self::text( $fee, 'currency' ) : $currency,
			);
		}

		$total = (float) ( $chosen['total_amount'] ?? 0 );

		return new CostEstimate( $total, $total, 0.0, $currency, $charges );
	}

	/**
	 * Registers the SKU (fu.wms.sku.newcreate) unless 4PX already has it, and returns 4PX's
	 * sku_id. 4PX requires a Chinese name and a customs declaration (value in USD or CNY) for
	 * the warehouse's country; weight in grams, sizes in cm. The SKU then goes through 4PX's
	 * review before it can receive stock.
	 *
	 * @param ProductRegistration $product The product.
	 * @throws ApiException When data 4PX requires is missing or 4PX refuses it.
	 */
	public function register_product( ProductRegistration $product ): string {
		$data = $product->to_array();

		foreach ( self::list_rows( $this->transport->call( Endpoints::SKU_LIST, array( 'lstsku' => array( $data['sku'] ) ) ), 'skulist' ) as $row ) {
			if ( strtoupper( self::text( $row, 'sku_code' ) ) === strtoupper( $data['sku'] ) ) {
				return self::text( $row, 'sku_id' );
			}
		}

		$name_cn  = is_string( $data['extra']['name_cn'] ?? null ) ? trim( $data['extra']['name_cn'] ) : '';
		$country  = self::text( $this->warehouses()[ $this->warehouse_code ] ?? array(), 'country' );
		$missing  = array();
		$currency = $data['currency'];

		if ( '' === $name_cn ) {
			$missing[] = 'Chinese name';
		}

		if ( null === $data['declared_value'] || ! in_array( $currency, array( 'USD', 'CNY' ), true ) ) {
			$missing[] = 'declared value in USD or CNY';
		}

		if ( '' === $data['origin_country'] ) {
			$missing[] = 'country of origin';
		}

		if ( '' === $country ) {
			$missing[] = 'a 4PX warehouse in the settings';
		}

		if ( array() !== $missing ) {
			throw new ApiException( new ApiError( ApiError::CODE_VALIDATION, sprintf( '4PX needs: %s.', implode( ', ', $missing ) ) ) );
		}

		$body = array(
			'sku_code'             => $data['sku'],
			'sku_name'             => self::cut( $data['name'], 120 ),
			'chinese_name'         => self::cut( $name_cn, 100 ),
			'weight'               => (int) round( $data['weight_kg'] * 1000 ),
			'length'               => round( $data['length_cm'], 3 ),
			'width'                => round( $data['width_cm'], 3 ),
			'height'               => round( $data['height_cm'], 3 ),
			'origin_country'       => $data['origin_country'],
			'battery_resource'     => '',
			'declare_country_list' => array(
				self::filled(
					array(
						'export_country' => $data['origin_country'],
						'country'        => $country,
						'hs_code'        => (string) preg_replace( '/\D/', '', $data['hs_code'] ),
						'declare_value'  => number_format( (float) $data['declared_value'], 2, '.', '' ),
						'currency'       => $currency,
					)
				),
			),
		);

		if ( array() !== $data['barcodes'] ) {
			$body['product_code'] = $data['barcodes'][0];
		}

		if ( '' !== $data['url'] ) {
			$body['sales_link'] = $data['url'];
		}

		if ( array() !== $data['images'] ) {
			$body['picture_url'] = array_slice( $data['images'], 0, 10 );
		}

		if ( $data['shelf_life_days'] > 0 ) {
			$body['expired_date'] = 'Y';
			$body['expired_max']  = min( 99, $data['shelf_life_days'] );
		}

		$created = $this->transport->call( Endpoints::SKU_CREATE, $body );

		return self::text( $created, 'sku_id' );
	}

	/**
	 * Warehouses, read once: code => row.
	 *
	 * @return array<string, array<mixed>>
	 * @throws ApiException When the call fails.
	 */
	private function warehouses(): array {
		if ( null === $this->warehouses ) {
			$this->warehouses = array();

			foreach ( self::rows( $this->transport->call( Endpoints::WAREHOUSES, array( 'service_code' => Endpoints::SERVICE_FULFILMENT ) ) ) as $row ) {
				if ( '' !== self::text( $row, 'warehouse_code' ) ) {
					$this->warehouses[ self::text( $row, 'warehouse_code' ) ] = $row;
				}
			}
		}

		return $this->warehouses;
	}

	/**
	 * Our order at 4PX, or null: looked up by ref_no within the last 30 days (the widest window
	 * 4PX allows; it defaults to today).
	 *
	 * @param string $reference Merchant order reference.
	 * @return array<mixed>|null
	 * @throws ApiException When the call fails.
	 */
	private function find_order( string $reference ): ?array {
		$now  = $this->transport->now_ms();
		$data = $this->transport->call(
			Endpoints::OUTBOUND_LIST,
			array(
				'ref_no'            => $reference,
				'create_time_start' => $now - Endpoints::MAX_QUERY_DAYS * 86400 * 1000 + 60000,
				'create_time_end'   => $now + 60000,
			)
		);

		$found = null;

		foreach ( self::list_rows( $data, 'outboundlist' ) as $order ) {
			if ( self::text( $order, 'ref_no' ) !== $reference ) {
				continue;
			}

			// Prefer a live order over a cancelled one with the same reference.
			if ( null === $found || in_array( self::text( $found, 'status' ), array( 'X', 'D' ), true ) ) {
				$found = $order;
			}
		}

		return $found;
	}

	/**
	 * Our order at 4PX.
	 *
	 * @param string $reference Merchant order reference.
	 * @return array<mixed>
	 * @throws ApiException When it is unknown or the call fails.
	 */
	private function require_order( string $reference ): array {
		$order = $this->find_order( $reference );

		if ( null === $order ) {
			throw new ApiException( new ApiError( ApiError::CODE_NOT_FOUND, '4PX has no outbound order with this reference in the last 30 days.' ) );
		}

		return $order;
	}

	/**
	 * Carrier tracking numbers of an order: shipping_no and the parcels' sub-waybills.
	 *
	 * @param array<mixed> $order Order.
	 * @return string[]
	 */
	private static function tracking_numbers( array $order ): array {
		$numbers = array( self::text( $order, 'shipping_no' ) );

		foreach ( self::rows( $order['consignment_packages'] ?? null ) as $package ) {
			$numbers[] = self::text( $package, 'subor_no' );
		}

		return array_values( array_unique( array_filter( $numbers ) ) );
	}

	/**
	 * Rows of a paged answer. The docs disagree on the shape: `data.data[]` in the examples,
	 * `data.{list}[]` in the field tables, or a bare list.
	 *
	 * @param array<mixed> $data Data part.
	 * @param string       $name Documented list name.
	 * @return array<int, array<mixed>>
	 */
	private static function list_rows( array $data, string $name ): array {
		if ( isset( $data['data'] ) && is_array( $data['data'] ) ) {
			return self::rows( $data['data'] );
		}

		if ( isset( $data[ $name ] ) && is_array( $data[ $name ] ) ) {
			return self::rows( $data[ $name ] );
		}

		return self::rows( $data );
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
	 * A date from milliseconds or a date string, or null.
	 *
	 * @param mixed $value Value.
	 */
	private static function date( $value ): ?DateTimeImmutable {
		if ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) && strlen( $value ) >= 12 ) ) {
			return new DateTimeImmutable( '@' . intdiv( (int) $value, 1000 ) );
		}

		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return null;
		}

		try {
			return new DateTimeImmutable( trim( $value ), new DateTimeZone( 'UTC' ) );
		} catch ( Exception $e ) {
			return null;
		}
	}

	/**
	 * Text cut to a length, in characters.
	 *
	 * @param string $text   Text.
	 * @param int    $length Maximum.
	 */
	private static function cut( string $text, int $length ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $length ) : substr( $text, 0, $length );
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
