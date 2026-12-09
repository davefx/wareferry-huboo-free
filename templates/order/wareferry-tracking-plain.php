<?php
/**
 * Tracking numbers of an order's shipment (plain-text emails).
 *
 * Override in yourtheme/wareferry-for-huboo/order/wareferry-tracking-plain.php.
 *
 * @package Wareferry\Huboo
 *
 * @var WC_Order                                                        $order
 * @var array<int, array{number: string, carrier: string, url: string}> $tracking
 * @var string                                                          $fulfiller_name
 */

defined( 'ABSPATH' ) || exit;

echo "\n" . esc_html( wc_strtoupper( __( 'Shipment tracking', 'wareferry-for-huboo' ) ) ) . "\n\n";

foreach ( $tracking as $wfhuboo_item ) {
	echo esc_html( $wfhuboo_item['number'] );
	if ( '' !== $wfhuboo_item['carrier'] ) {
		echo ' (' . esc_html( $wfhuboo_item['carrier'] ) . ')';
	}
	if ( '' !== $wfhuboo_item['url'] ) {
		echo ': ' . esc_url( $wfhuboo_item['url'] );
	}
	echo "\n";
}

echo "\n";
