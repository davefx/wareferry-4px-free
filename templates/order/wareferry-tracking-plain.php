<?php
/**
 * Tracking numbers of an order's shipment (plain-text emails).
 *
 * Override in yourtheme/wareferry-for-4px/order/wareferry-tracking-plain.php.
 *
 * @package Wareferry\FourPx
 *
 * @var WC_Order                                                        $order
 * @var array<int, array{number: string, carrier: string, url: string}> $tracking
 * @var string                                                          $fulfiller_name
 */

defined( 'ABSPATH' ) || exit;

echo "\n" . esc_html( wc_strtoupper( __( 'Shipment tracking', 'wareferry-for-4px' ) ) ) . "\n\n";

foreach ( $tracking as $wf4px_item ) {
	echo esc_html( $wf4px_item['number'] );
	if ( '' !== $wf4px_item['carrier'] ) {
		echo ' (' . esc_html( $wf4px_item['carrier'] ) . ')';
	}
	if ( '' !== $wf4px_item['url'] ) {
		echo ': ' . esc_url( $wf4px_item['url'] );
	}
	echo "\n";
}

echo "\n";
