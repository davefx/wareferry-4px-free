<?php
/**
 * 4PX gateway and method names.
 *
 * @package Wareferry\FourPx
 */

namespace Wareferry\FourPx\Fulfiller\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Every literal from 4PX's open platform the client depends on (docs/4PX-API-SPEC.md). Pinned by
 * EndpointsTest, so a rename shows up as a failing test.
 */
final class Endpoints {

	public const URL_PRODUCTION = 'https://open.4px.com/router/api/service';
	public const URL_TEST       = 'https://open-test.4px.com/router/api/service';

	/**
	 * Method => version, exactly as each method page gives it.
	 */
	public const WAREHOUSES      = 'com.basis.warehouse.getlist';
	public const SERVICES        = 'com.basis.logistics_product.getlist';
	public const OUTBOUND_CREATE = 'fu.wms.outbound.create';
	public const OUTBOUND_LIST   = 'fu.wms.outbound.getlist';
	public const OUTBOUND_CANCEL = 'fu.wms.outbound.cancel';
	public const TRACKING        = 'tr.order.tracking.get';
	public const STOCK           = 'fu.wms.inventory.get';
	public const STOCK_DETAIL    = 'fu.wms.inventory.getdetail';
	public const PRICE           = 'com.css.price_calculator';
	public const SKU_CREATE      = 'fu.wms.sku.newcreate';
	public const SKU_LIST        = 'fu.wms.sku.getlist';

	public const VERSIONS = array(
		self::WAREHOUSES      => '1.1.0',
		self::SERVICES        => '1.0.0',
		self::OUTBOUND_CREATE => '1.0.0',
		self::OUTBOUND_LIST   => '1.0.0',
		self::OUTBOUND_CANCEL => '1.0.0',
		self::TRACKING        => '1.0.0',
		self::STOCK           => '1.0.0',
		self::STOCK_DETAIL    => '1.0.0',
		self::PRICE           => '1.0.0',
		self::SKU_CREATE      => '1.0.0',
		self::SKU_LIST        => '1.0.0',
	);

	/**
	 * Fulfilment service (订单履约) code for warehouses, services and SKUs.
	 */
	public const SERVICE_FULFILMENT = 'F';

	/**
	 * Most SKUs per stock query and distinct SKUs per outbound order.
	 */
	public const MAX_SKUS = 100;

	/**
	 * Largest page of orders or stock.
	 */
	public const MAX_PAGE_SIZE = 500;

	/**
	 * Widest creation window an order query accepts, in days.
	 */
	public const MAX_QUERY_DAYS = 30;
}
