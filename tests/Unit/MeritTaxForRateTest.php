<?php
/**
 * Finding the Merit tax for a WooCommerce tax rate, from Merit's own list.
 *
 * @package Merit Aktiva for WooCommerce
 */

namespace Konekt\WooCommerce\Merit_Aktiva\Tests\Unit;

use Konekt\WooCommerce\Merit_Aktiva\Integration;
use Konekt\WooCommerce\Merit_Aktiva\Tests\TestCase;
use Mockery;

class MeritTaxForRateTest extends TestCase {

	/** A slice of what a real Estonian Merit account answers gettaxes with. */
	public static function merit_taxes() {
		$tax = function ( $id, $code, $pct, $name, $country = null, $inactive = false ) {
			return (object) array( 'Id' => $id, 'Code' => $code, 'TaxPct' => $pct, 'Name' => $name, 'CountryCode' => $country, 'NonActive' => $inactive );
		};

		return array(
			$tax( 'oss-24', '24%OSS', 24, 'xOSS müük EL (erikord)', 'FI' ),
			$tax( 'digital-24', '24%', 24, 'xDigiteenuste müük EL (erikord)', 'FI' ),
			$tax( 'eu-site-24', '24%', 24, 'xKäibemaks EL püsivas tegevuskohas' ),
			$tax( 'margin-24', '(erikord 24%)', 24, 'xKasuminormi maksustam. kord KMS §41,42' ),
			$tax( 'vat-24', '24%', 24, '24% käibemaks' ),
			$tax( 'vat-22', '22%', 22, '22% käibemaks' ),
			$tax( 'vat-20', '20%', 20, '20% käibemaks ' ),
			$tax( 'vat-9', '9%', 9, '9% Käibemaks' ),
			$tax( 'export-0', '0%', 0, 'Kauba eksport läbi EL riigi' ),
			$tax( 'exempt-0', '(maksuvaba)', 0, 'Maksuvaba käive' ),
			$tax( 'vat-0', '0%', 0, '0% käibemaks' ),
			$tax( 'old-13', '13%', 13, '13% käibemaks', null, true ),
			$tax( 'alv-25.5', '25,5%', 25.5, 'ALV 25,5%' ),
		);
	}

	private function integration( array $taxes ) {
		$integration = Mockery::mock( Integration::class )->makePartial();
		$integration->shouldReceive( 'get_taxes' )->andReturn( $taxes );

		return $integration;
	}

	/**
	 * @dataProvider rates
	 */
	public function test_picks_the_domestic_vat_of_that_rate( $rate, $expected ) {
		$this->assertSame( $expected, $this->integration( self::merit_taxes() )->get_merit_tax_id_for_rate( $rate ) );
	}

	public function rates() {
		return array(
			'24%, not the EU or OSS ones'   => array( 24, 'vat-24' ),
			'24 as WooCommerce stores it'   => array( '24.0000', 'vat-24' ),
			'22%'                           => array( 22, 'vat-22' ),
			'9%'                            => array( 9.0, 'vat-9' ),
			'0%, not export or exempt'      => array( 0, 'vat-0' ),
			'a decimal rate, comma in code' => array( '25.5000', 'alv-25.5' ),
			'inactive tax is not used'      => array( 13, null ),
			'no tax of that rate'           => array( 17, null ),
		);
	}

	public function test_nothing_when_merit_gave_no_list() {
		$this->assertNull( $this->integration( array() )->get_merit_tax_id_for_rate( 24 ) );
	}

	public function test_a_lone_tax_of_the_rate_is_used_whatever_its_name() {
		$only = array( (object) array( 'Id' => 'x', 'Code' => 'KM', 'TaxPct' => 24, 'Name' => 'Käibemaks', 'CountryCode' => null, 'NonActive' => false ) );

		$this->assertSame( 'x', $this->integration( $only )->get_merit_tax_id_for_rate( 24 ) );
	}
}
