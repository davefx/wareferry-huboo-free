<?php
/**
 * Tracking numbers of an order's shipment (HTML emails, My Account).
 *
 * Override in yourtheme/wareferry-for-huboo/order/wareferry-tracking.php.
 *
 * @package Wareferry\Huboo
 *
 * @var WC_Order                                                        $order
 * @var array<int, array{number: string, carrier: string, url: string}> $tracking
 * @var string                                                          $fulfiller_name
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="wareferry-tracking" style="margin-bottom: 24px;">
	<h2><?php esc_html_e( 'Shipment tracking', 'wareferry-for-huboo' ); ?></h2>
	<ul>
		<?php foreach ( $tracking as $wfhuboo_item ) : ?>
			<li>
				<?php if ( '' !== $wfhuboo_item['url'] ) : ?>
					<a href="<?php echo esc_url( $wfhuboo_item['url'] ); ?>"><?php echo esc_html( $wfhuboo_item['number'] ); ?></a>
				<?php else : ?>
					<?php echo esc_html( $wfhuboo_item['number'] ); ?>
				<?php endif; ?>
				<?php if ( '' !== $wfhuboo_item['carrier'] ) : ?>
					(<?php echo esc_html( $wfhuboo_item['carrier'] ); ?>)
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
	</ul>
</section>
