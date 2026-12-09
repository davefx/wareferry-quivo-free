<?php
/**
 * Tracking numbers of an order's shipment (plain-text emails).
 *
 * Override in yourtheme/wareferry-for-quivo/order/wareferry-tracking-plain.php.
 *
 * @package Wareferry\Quivo
 *
 * @var WC_Order                                                        $order
 * @var array<int, array{number: string, carrier: string, url: string}> $tracking
 * @var string                                                          $fulfiller_name
 */

defined( 'ABSPATH' ) || exit;

echo "\n" . esc_html( wc_strtoupper( __( 'Shipment tracking', 'wareferry-for-quivo' ) ) ) . "\n\n";

foreach ( $tracking as $wfquivo_item ) {
	echo esc_html( $wfquivo_item['number'] );
	if ( '' !== $wfquivo_item['carrier'] ) {
		echo ' (' . esc_html( $wfquivo_item['carrier'] ) . ')';
	}
	if ( '' !== $wfquivo_item['url'] ) {
		echo ': ' . esc_url( $wfquivo_item['url'] );
	}
	echo "\n";
}

echo "\n";
