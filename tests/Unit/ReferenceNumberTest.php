<?php
/**
 * Estonian 7-3-1 reference numbers.
 *
 * @package Merit Aktiva for WooCommerce
 */

namespace Konekt\WooCommerce\Merit_Aktiva\Tests\Unit;

use Konekt\WooCommerce\Merit_Aktiva\API;
use Konekt\WooCommerce\Merit_Aktiva\Tests\TestCase;

class ReferenceNumberTest extends TestCase {

	/**
	 * @dataProvider references
	 */
	public function test_appends_the_check_digit( $stamp, $expected ) {
		$api = $this->make( API::class );

		$this->assertSame( $expected, $api->generate_reference_number( $stamp ) );
	}

	public function references() {
		return array(
			'textbook example'    => array( '123456', '1234561' ),
			'short'               => array( '123', '1232' ),
			'sum divisible by 10' => array( '11', '110' ),
			'order number as int' => array( 2024, '20242' ),
		);
	}
}
