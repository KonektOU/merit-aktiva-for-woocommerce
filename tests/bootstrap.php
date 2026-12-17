<?php
/**
 * PHPUnit bootstrap: the plugin's classes and the framework, without WordPress.
 *
 * WordPress functions a test reaches are stubbed per test with Brain Monkey.
 *
 * @package Merit Aktiva for WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

$loader = require dirname( __DIR__ ) . '/vendor/autoload.php';
$loader->addPsr4( 'Konekt\\WooCommerce\\Merit_Aktiva\\', dirname( __DIR__ ) . '/includes' );

require __DIR__ . '/stubs.php';
