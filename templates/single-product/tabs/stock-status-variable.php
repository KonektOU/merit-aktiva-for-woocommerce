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

<?php foreach ( $quantities as $location_id => $warehouse ) : ?>

	<h3><?php echo esc_html( $warehouse['location_title'] ); ?></h3>

	<table class="shop_table">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Variation', 'konekt-merit-aktiva' ); ?></th>
				<th><?php esc_html_e( 'Stock count', 'konekt-merit-aktiva' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $warehouse['products'] as $product ) : ?>

				<?php
				if ( ! $product['product']->is_in_stock() ) {
					continue;
				}
				?>

				<tr>
					<td><?php echo esc_html( $product['product']->get_attribute_summary() ); ?></td>
					<td><?php echo esc_html( wc_stock_amount( $product['quantity'] ) ); ?></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
<?php endforeach; ?>