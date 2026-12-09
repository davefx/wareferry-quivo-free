<?php
/**
 * Tracking numbers of an order's shipment (HTML emails, My Account).
 *
 * Override in yourtheme/wareferry-for-quivo/order/wareferry-tracking.php.
 *
 * @package Wareferry\Quivo
 *
 * @var WC_Order                                                        $order
 * @var array<int, array{number: string, carrier: string, url: string}> $tracking
 * @var string                                                          $fulfiller_name
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="wareferry-tracking" style="margin-bottom: 24px;">
	<h2><?php esc_html_e( 'Shipment tracking', 'wareferry-for-quivo' ); ?></h2>
	<ul>
		<?php foreach ( $tracking as $wfquivo_item ) : ?>
			<li>
				<?php if ( '' !== $wfquivo_item['url'] ) : ?>
					<a href="<?php echo esc_url( $wfquivo_item['url'] ); ?>"><?php echo esc_html( $wfquivo_item['number'] ); ?></a>
				<?php else : ?>
					<?php echo esc_html( $wfquivo_item['number'] ); ?>
				<?php endif; ?>
				<?php if ( '' !== $wfquivo_item['carrier'] ) : ?>
					(<?php echo esc_html( $wfquivo_item['carrier'] ); ?>)
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
	</ul>
</section>
