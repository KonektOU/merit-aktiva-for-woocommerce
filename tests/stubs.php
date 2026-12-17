<?php
/**
 * The little of WooCommerce that loading the plugin's classes needs.
 *
 * @package Merit Aktiva for WooCommerce
 */

if ( ! class_exists( 'WC_Settings_API' ) ) {
	abstract class WC_Settings_API {
		public $id = '';
	}
}

if ( ! class_exists( 'WC_Integration' ) ) {
	abstract class WC_Integration extends WC_Settings_API {}
}
