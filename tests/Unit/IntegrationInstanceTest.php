<?php
/**
 * There is one Integration, the one WooCommerce built.
 *
 * Every Integration hooks itself into WordPress from its constructor, and its
 * Orders into the order hooks, so a second one means every notice, coupon
 * field and settings save twice - and, once anything asks it for its orders,
 * every invoice and credit note sent to Merit twice.
 *
 * @package Merit Aktiva for WooCommerce
 */

namespace Konekt\WooCommerce\Merit_Aktiva\Tests\Unit;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Konekt\WooCommerce\Merit_Aktiva\Integration;
use Konekt\WooCommerce\Merit_Aktiva\Plugin;
use Konekt\WooCommerce\Merit_Aktiva\Tests\TestCase;

class IntegrationInstanceTest extends TestCase {

	private function woocommerce( $integrations ) {
		$wc = new \stdClass();

		if ( null !== $integrations ) {
			$wc->integrations = new class( $integrations ) {
				public $integrations;

				public function __construct( $integrations ) {
					$this->integrations = $integrations;
				}

				public function get_integrations() {
					return $this->integrations;
				}
			};
		} else {
			$wc->integrations = null;
		}

		Functions\when( 'WC' )->justReturn( $wc );

		return $wc;
	}

	private function integration() {
		$integration     = $this->make( Integration::class );
		$integration->id = 'merit_aktiva';

		return $integration;
	}

	public function test_finds_the_instance_woocommerce_built_under_its_own_id() {
		$built = $this->integration();
		$this->woocommerce( array( 'maxmind_geolocation' => new \stdClass(), 'merit_aktiva' => $built ) );

		$plugin = $this->make( Plugin::class );

		$this->assertSame( $built, $plugin->get_integration() );
		$this->assertSame( $built, $plugin->get_integration() );
	}

	public function test_an_instance_made_early_keeps_woocommerce_from_building_another() {
		$early  = $this->integration();
		$plugin = $this->make( Plugin::class, array( 'integration' => $early ) );

		Actions\expectAdded( 'woocommerce_init' )->once();

		$this->assertSame( array( 'other' => 'Other_Integration' ), $plugin->load_integration( array( 'other' => 'Other_Integration' ) ) );
	}

	public function test_the_early_instance_is_handed_to_woocommerce_once_it_has_its_list() {
		$early  = $this->integration();
		$plugin = $this->make( Plugin::class, array( 'integration' => $early ) );
		$wc     = $this->woocommerce( array( 'maxmind_geolocation' => new \stdClass() ) );

		$handed = null;
		Actions\expectAdded( 'woocommerce_init' )->once()->whenHappen( function ( $callback ) use ( &$handed ) {
			$handed = $callback;
		} );

		$plugin->load_integration( array() );
		$handed();

		$this->assertSame( $early, $wc->integrations->get_integrations()['merit_aktiva'] );
	}

	public function test_without_an_early_instance_woocommerce_gets_the_class() {
		$plugin = $this->make( Plugin::class );

		$this->assertContains( Plugin::INTEGRATION_CLASS, $plugin->load_integration( array() ) );
	}
}
