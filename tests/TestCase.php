<?php
/**
 * Base test case: Brain Monkey set up and torn down around every test.
 *
 * @package Merit Aktiva for WooCommerce
 */

namespace Konekt\WooCommerce\Merit_Aktiva\Tests;

use Brain\Monkey;
use Yoast\PHPUnitPolyfills\TestCases\TestCase as PolyfillTestCase;

abstract class TestCase extends PolyfillTestCase {

	protected function set_up() {
		parent::set_up();
		Monkey\setUp();
	}

	protected function tear_down() {
		Monkey\tearDown();
		parent::tear_down();
	}

	/**
	 * Builds an object without running its constructor.
	 *
	 * @param string $class Class name.
	 * @param array  $props Properties to set, private ones included.
	 *
	 * @return object
	 */
	protected function make( $class, array $props = array() ) {
		$reflection = new \ReflectionClass( $class );
		$object     = $reflection->newInstanceWithoutConstructor();

		foreach ( $props as $name => $value ) {
			$property = $this->find_property( $reflection, $name );
			$property->setAccessible( true );
			$property->setValue( $object, $value );
		}

		return $object;
	}

	/**
	 * Calls a non-public method.
	 *
	 * @param object $object Object.
	 * @param string $method Method name.
	 * @param array  $args   Arguments.
	 *
	 * @return mixed
	 */
	protected function call( $object, $method, array $args = array() ) {
		$reflection = new \ReflectionMethod( $object, $method );
		$reflection->setAccessible( true );

		return $reflection->invokeArgs( $object, $args );
	}

	private function find_property( \ReflectionClass $reflection, $name ) {
		do {
			if ( $reflection->hasProperty( $name ) ) {
				return $reflection->getProperty( $name );
			}
		} while ( $reflection = $reflection->getParentClass() );

		throw new \InvalidArgumentException( "No property {$name}" );
	}
}
