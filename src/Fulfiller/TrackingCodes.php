<?php
/**
 * 4PX tracking codes.
 *
 * @package Wareferry\FourPx
 */

namespace Wareferry\FourPx\Fulfiller;

use Wareferry\FourPx\Core\Fulfilment\Dto\TrackingEvent;
use Wareferry\FourPx\Core\Fulfilment\TrackingStatusMap;

defined( 'ABSPATH' ) || exit;

/**
 * 4PX tracking codes (轨迹代码): the key codes its merchant guide lists, then the code family
 * (FPX_L_ order, FPX_C_ facility, FPX_Q_/FPX_I_ customs, FPX_O_ carrier hand-over, FPX_D_ last
 * mile, FPX_S_ delivered, FPX_R_ returns, FPX_Y_ closed). Exact codes win, and the site can add
 * or override them with the tracking status filter.
 */
final class TrackingCodes {

	/**
	 * Exact codes.
	 */
	private const KNOWN = array(
		'FPX_L_RPIF' => TrackingEvent::STATUS_CREATED,
		'FPX_C_ADFF' => TrackingEvent::STATUS_PICKED_UP,
		'FPX_O_RR'   => TrackingEvent::STATUS_PICKED_UP,
		'FPX_O_IRO'  => TrackingEvent::STATUS_CREATED,
		'FPX_D_STPP' => TrackingEvent::STATUS_IN_TRANSIT,
		'FPX_D_SD'   => TrackingEvent::STATUS_OUT_FOR_DELIVERY,
		'FPX_D_OFD'  => TrackingEvent::STATUS_OUT_FOR_DELIVERY,
		'FPX_D_ATFA' => TrackingEvent::STATUS_EXCEPTION,
		'FPX_D_DEFC' => TrackingEvent::STATUS_EXCEPTION,
		'FPX_D_DEFB' => TrackingEvent::STATUS_EXCEPTION,
		'FPX_D_DEFK' => TrackingEvent::STATUS_EXCEPTION,
		'FPX_D_DEFJ' => TrackingEvent::STATUS_EXCEPTION,
		'FPX_S_OK'   => TrackingEvent::STATUS_DELIVERED,
		'FPX_S_OKCC' => TrackingEvent::STATUS_DELIVERED,
		'FPX_M_PRTS' => TrackingEvent::STATUS_RETURNED,
		'FPX_R_RDOW' => TrackingEvent::STATUS_RETURNED,
		'FPX_Y_DS'   => TrackingEvent::STATUS_EXCEPTION,
	);

	/**
	 * Code family => status, for codes not in KNOWN.
	 */
	private const FAMILIES = array(
		'FPX_L_' => TrackingEvent::STATUS_CREATED,
		'FPX_C_' => TrackingEvent::STATUS_IN_TRANSIT,
		'FPX_F_' => TrackingEvent::STATUS_IN_TRANSIT,
		'FPX_M_' => TrackingEvent::STATUS_IN_TRANSIT,
		'FPX_Q_' => TrackingEvent::STATUS_CUSTOMS,
		'FPX_I_' => TrackingEvent::STATUS_CUSTOMS,
		'FPX_O_' => TrackingEvent::STATUS_PICKED_UP,
		'FPX_D_' => TrackingEvent::STATUS_IN_TRANSIT,
		'FPX_S_' => TrackingEvent::STATUS_DELIVERED,
		'FPX_R_' => TrackingEvent::STATUS_RETURNED,
		'FPX_Y_' => TrackingEvent::STATUS_EXCEPTION,
	);

	/**
	 * The map of exact codes.
	 */
	public static function map(): TrackingStatusMap {
		return new TrackingStatusMap( self::KNOWN );
	}

	/**
	 * Status for a code: the map, then the code family.
	 *
	 * @param TrackingStatusMap $map  Map (filtered).
	 * @param string            $code Code.
	 */
	public static function status( TrackingStatusMap $map, string $code ): string {
		$status = $map->status_for( $code );

		if ( TrackingEvent::STATUS_UNKNOWN !== $status ) {
			return $status;
		}

		foreach ( self::FAMILIES as $prefix => $family ) {
			if ( 0 === strpos( $code, $prefix ) ) {
				return $family;
			}
		}

		return TrackingEvent::STATUS_UNKNOWN;
	}
}
