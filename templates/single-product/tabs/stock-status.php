<?php
/**
 * Merit Aktiva warehouse stock table.
 *
 * @package Merit Aktiva for WooCommerce
 */

defined( 'ABSPATH' ) || exit;

if ( empty( $quantities ) ) {
	return;
}
?>

<table class="shop_table">
	<thead>
		<tr>
			<th><?php esc_html_e( 'Warehouse', 'konekt-merit-aktiva' ); ?></th>
			<th><?php esc_html_e( 'Stock count', 'konekt-merit-aktiva' ); ?></th>
		</tr>
	</thead>
	<tbody>
		<?php foreach ( $quantities as $quantity ) : ?>
			<tr>
				<td><?php echo esc_html( $quantity['location_title'] ); ?></td>
				<td><?php echo esc_html( wc_stock_amount( $quantity['quantity'] ) ); ?></td>
			</tr>
		<?php endforeach; ?>
	</tbody>
</table>
