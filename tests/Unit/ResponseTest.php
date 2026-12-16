<?php
/**
 * Reading Merit's answers.
 *
 * @package Merit Aktiva for WooCommerce
 */

namespace Konekt\WooCommerce\Merit_Aktiva\Tests\Unit;

use Konekt\WooCommerce\Merit_Aktiva\API\Response;
use Konekt\WooCommerce\Merit_Aktiva\Tests\TestCase;

class ResponseTest extends TestCase {

	public function test_decodes_json_into_objects() {
		$response = new Response( '{"InvoiceId":"abc","InvoiceNo":"42"}' );

		$this->assertSame( 'abc', $response->response_data->InvoiceId );
		$this->assertSame( '42', $response->response_data->InvoiceNo );
	}

	public function test_decodes_lists() {
		$response = new Response( '[{"Code":"A"},{"Code":"B"}]' );

		$this->assertCount( 2, $response->response_data );
		$this->assertSame( 'B', $response->response_data[1]->Code );
	}

	public function test_invalid_json_gives_null() {
		$response = new Response( 'api-invalidSignature' );

		$this->assertNull( $response->response_data );
	}
}
