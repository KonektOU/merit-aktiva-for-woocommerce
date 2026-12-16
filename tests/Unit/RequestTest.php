<?php
/**
 * How a request to Merit is signed.
 *
 * @package Merit Aktiva for WooCommerce
 */

namespace Konekt\WooCommerce\Merit_Aktiva\Tests\Unit;

use Konekt\WooCommerce\Merit_Aktiva\API\Request;
use Konekt\WooCommerce\Merit_Aktiva\Tests\TestCase;

class RequestTest extends TestCase {

	public function test_params_carry_api_id_timestamp_and_signature() {
		$request = new Request( 'id-1', 'secret', 'POST', 'gettaxes' );

		$params = $request->get_params();

		$this->assertSame( 'id-1', $params['ApiId'] );
		$this->assertMatchesRegularExpression( '/^\d{14}$/', $params['timestamp'] );
		$this->assertArrayHasKey( 'signature', $params );
	}

	public function test_timestamp_is_utc() {
		$before = gmdate( 'YmdHis' );
		$params = ( new Request( 'id', 'key', 'POST', 'gettaxes' ) )->get_params();
		$after  = gmdate( 'YmdHis' );

		$this->assertGreaterThanOrEqual( $before, $params['timestamp'] );
		$this->assertLessThanOrEqual( $after, $params['timestamp'] );
	}

	public function test_signature_is_hmac_of_id_timestamp_and_sent_body() {
		$data    = array( 'Customer' => array( 'Name' => 'Õie Ärimees' ) );
		$request = new Request( 'id-1', 'secret', 'POST', 'sendinvoice', $data );

		$params   = $request->get_params();
		$expected = base64_encode( hash_hmac( 'sha256', 'id-1' . $params['timestamp'] . $request->to_string(), 'secret', true ) );

		$this->assertSame( $expected, $params['signature'] );
		$this->assertSame( json_encode( $data ), $request->to_string() );
	}

	public function test_request_without_data_signs_an_empty_body() {
		$request = new Request( 'id-1', 'secret', 'POST', 'getbanks' );

		$params   = $request->get_params();
		$expected = base64_encode( hash_hmac( 'sha256', 'id-1' . $params['timestamp'], 'secret', true ) );

		$this->assertSame( '', $request->to_string() );
		$this->assertSame( $expected, $params['signature'] );
	}

	public function test_extra_params_are_kept() {
		$params = ( new Request( 'id', 'key', 'GET', 'getitems', array(), array( 'page' => 2 ) ) )->get_params();

		$this->assertSame( 2, $params['page'] );
	}
}
