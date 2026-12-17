<?php
/**
 * The tax each invoice and credit note row carries to Merit.
 *
 * @package Merit Aktiva for WooCommerce
 */

namespace Konekt\WooCommerce\Merit_Aktiva\Tests\Unit;

use Brain\Monkey\Functions;
use Konekt\WooCommerce\Merit_Aktiva\API;
use Konekt\WooCommerce\Merit_Aktiva\Tests\TestCase;
use Mockery;

class RowTaxTest extends TestCase {

	/**
	 * @param array $mapped WooCommerce rate id => Merit tax id, as set on the settings screen.
	 */
	private function api( array $mapped = array(), $zero_mapped = null ) {
		$integration = Mockery::mock();
		$integration->shouldReceive( 'get_matching_tax_code' )->andReturnUsing(
			function ( $class = null, $rate_id = null ) use ( $mapped, $zero_mapped ) {
				if ( 0 === $class ) {
					return $zero_mapped ?? false;
				}
				return $mapped[ $rate_id ] ?? false;
			}
		);
		$integration->shouldReceive( 'get_option' )->andReturn( null );
		$integration->shouldReceive( 'get_merit_tax_id_for_rate' )->andReturnUsing(
			function ( $rate ) {
				return array( 24 => 'vat-24', 22 => 'vat-22', 0 => 'vat-0' )[ (int) $rate ] ?? null;
			}
		);

		return $this->make( API::class, array( 'integration' => $integration ) );
	}

	/** An order whose tax lines say rate 1 is 24% and rate 2 is 22%. */
	private function order() {
		$tax = function ( $rate_id, $percent ) {
			$item = Mockery::mock();
			$item->shouldReceive( 'get_rate_id' )->andReturn( $rate_id );
			$item->shouldReceive( 'get_rate_percent' )->andReturn( $percent );
			return $item;
		};

		$order = Mockery::mock();
		$order->shouldReceive( 'get_id' )->andReturn( 7 );
		$order->shouldReceive( 'get_items' )->with( 'tax' )->andReturn( array( $tax( 1, 24.0 ), $tax( 2, 22.0 ) ) );

		return $order;
	}

	private function item( $total, $total_tax, array $taxes, $class = '' ) {
		$item = Mockery::mock();
		$item->shouldReceive( 'get_total' )->andReturn( $total );
		$item->shouldReceive( 'get_total_tax' )->andReturn( $total_tax );
		$item->shouldReceive( 'get_taxes' )->andReturn( array( 'total' => $taxes, 'subtotal' => $taxes ) );
		$item->shouldReceive( 'get_tax_class' )->andReturn( $class );

		return $item;
	}

	private function refund() {
		$refund = Mockery::mock();
		$refund->shouldReceive( 'get_total' )->andReturn( -18.6 );

		return $refund;
	}

	private function row_tax( $api, $item, $refund = null ) {
		return $this->call( $api, 'get_row_tax', array( $this->order(), $item, $refund ) );
	}

	public function test_a_mapped_rate_uses_the_mapping() {
		$row = $this->row_tax( $this->api( array( 1 => 'mapped' ) ), $this->item( 30, 7.2, array( 1 => '7.2' ) ) );

		$this->assertSame( 'mapped', $row['TaxId'] );
	}

	public function test_an_unmapped_rate_is_found_by_its_percentage() {
		$row = $this->row_tax( $this->api(), $this->item( 30, 6.6, array( 2 => '6.6' ) ) );

		$this->assertSame( 'vat-22', $row['TaxId'] );
	}

	public function test_a_credit_note_row_carries_its_tax_too() {
		$row = $this->row_tax( $this->api(), $this->item( -15, -3.6, array( 1 => '-3.6' ) ), $this->refund() );

		$this->assertSame( 'vat-24', $row['TaxId'] );
	}

	public function test_a_mapped_credit_note_row_uses_the_mapping() {
		$row = $this->row_tax( $this->api( array( 1 => 'mapped' ) ), $this->item( -15, -3.6, array( 1 => '-3.6' ) ), $this->refund() );

		$this->assertSame( 'mapped', $row['TaxId'] );
	}

	public function test_an_untaxed_row_is_zero_rated() {
		$row = $this->row_tax( $this->api(), $this->item( 30, 0, array() ) );

		$this->assertSame( 'vat-0', $row['TaxId'] );
	}

	public function test_an_untaxed_row_uses_the_mapped_zero_rate() {
		$row = $this->row_tax( $this->api( array(), 'mapped-zero' ), $this->item( 30, 0, array() ) );

		$this->assertSame( 'mapped-zero', $row['TaxId'] );
	}

	public function test_a_rate_the_order_has_no_line_for_is_worked_out_from_the_amounts() {
		$row = $this->row_tax( $this->api(), $this->item( 50, 12, array( 9 => '12' ) ) );

		$this->assertSame( 'vat-24', $row['TaxId'] );
	}

	public function test_no_merit_tax_for_the_rate_leaves_the_row_without_one() {
		$plugin = Mockery::mock();
		$plugin->shouldReceive( 'log' )->once()->with( Mockery::pattern( '/17%/' ) );
		Functions\when( 'wc_konekt_woocommerce_merit_aktiva' )->justReturn( $plugin );

		$row = $this->row_tax( $this->api(), $this->item( 100, 17, array( 9 => '17' ) ) );

		$this->assertArrayNotHasKey( 'TaxId', $row );
	}

	public function test_a_mapped_zero_rate_row_still_goes_to_the_zero_tax_account() {
		$integration = Mockery::mock();
		$integration->shouldReceive( 'get_matching_tax_code' )->andReturnUsing( function ( $class = null, $rate_id = null ) {
			return 0 === $class ? 'mapped-zero' : ( 3 === $rate_id ? 'mapped-3' : false );
		} );
		$integration->shouldReceive( 'get_option' )->with( 'zero_tax_account_code', null )->andReturn( '3010' );
		$api = $this->make( API::class, array( 'integration' => $integration ) );

		$row = $this->row_tax( $api, $this->item( 30, 0, array( 3 => '0' ) ) );

		$this->assertSame( array( 'TaxId' => 'mapped-zero', 'GLAccountCode' => '3010' ), $row );
	}
}
