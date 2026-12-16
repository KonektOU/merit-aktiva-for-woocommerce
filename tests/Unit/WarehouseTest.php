<?php
/**
 * Picking one warehouse that can ship a whole order.
 *
 * @package Merit Aktiva for WooCommerce
 */

namespace Konekt\WooCommerce\Merit_Aktiva\Tests\Unit;

use Brain\Monkey\Functions;
use Konekt\WooCommerce\Merit_Aktiva\API;
use Konekt\WooCommerce\Merit_Aktiva\Tests\TestCase;
use Mockery;

class WarehouseTest extends TestCase {

	/**
	 * @param array $stock product id => list of [ location, quantity ].
	 */
	private function api_with_stock( array $stock, array $warehouses = array( 'W1', 'W2' ) ) {
		$plugin = Mockery::mock();
		$plugin->shouldReceive( 'attach_product_quantities_by_warehouse' )->andReturnUsing(
			function ( $quantities, $product ) use ( $stock ) {
				return $stock[ $product->get_id() ] ?? array();
			}
		);
		Functions\when( 'wc_konekt_woocommerce_merit_aktiva' )->justReturn( $plugin );

		$integration = Mockery::mock();
		$integration->shouldReceive( 'get_warehouses' )->andReturn(
			array_map( function ( $id ) {
				return array( 'id' => $id );
			}, $warehouses )
		);
		$integration->shouldReceive( 'manually_update_product_stock_data' )->andReturn( false );

		return $this->make( API::class, array( 'integration' => $integration ) );
	}

	private function item( $product_id, $quantity ) {
		$product = Mockery::mock();
		$product->shouldReceive( 'get_id' )->andReturn( $product_id );

		$item = Mockery::mock();
		$item->shouldReceive( 'get_product' )->andReturn( $product );
		$item->shouldReceive( 'get_quantity' )->andReturn( $quantity );

		return $item;
	}

	public function test_first_warehouse_with_enough_of_everything() {
		$api = $this->api_with_stock( array(
			1 => array( array( 'location' => 'W1', 'quantity' => 5 ), array( 'location' => 'W2', 'quantity' => 5 ) ),
			2 => array( array( 'location' => 'W1', 'quantity' => 0 ), array( 'location' => 'W2', 'quantity' => 3 ) ),
		) );

		$this->assertSame( 'W2', $api->find_same_warehouse_for_items( array( $this->item( 1, 2 ), $this->item( 2, 3 ) ) ) );
	}

	public function test_prefers_the_first_warehouse_when_both_can() {
		$api = $this->api_with_stock( array(
			1 => array( array( 'location' => 'W1', 'quantity' => 5 ), array( 'location' => 'W2', 'quantity' => 5 ) ),
		) );

		$this->assertSame( 'W1', $api->find_same_warehouse_for_items( array( $this->item( 1, 5 ) ) ) );
	}

	public function test_null_when_no_warehouse_has_enough() {
		$api = $this->api_with_stock( array(
			1 => array( array( 'location' => 'W1', 'quantity' => 1 ), array( 'location' => 'W2', 'quantity' => 2 ) ),
		) );

		$this->assertNull( $api->find_same_warehouse_for_items( array( $this->item( 1, 3 ) ) ) );
	}

	public function test_items_without_a_product_are_skipped() {
		$api = $this->api_with_stock( array() );

		$this->assertSame( 'W1', $api->find_same_warehouse_for_items( array( new \stdClass() ) ) );
	}
}
