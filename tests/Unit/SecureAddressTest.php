<?php
/**
 * Which addresses the plugin sends to.
 *
 * @package Factuarea\WooCommerce
 */

declare( strict_types = 1 );

namespace Factuarea\WooCommerce\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Factuarea\WooCommerce\Transport\SecureAddress;
use PHPUnit\Framework\TestCase;

/**
 * Orders, the API key and the signatures travel to these addresses, so they are
 * encrypted unless the destination is this same machine or the shop is a local
 * test one.
 */
final class SecureAddressTest extends TestCase {

	/**
	 * Environment type the doubled WordPress reports.
	 *
	 * @var string
	 */
	private string $environment = 'production';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->environment = 'production';

		Functions\when( 'wp_get_environment_type' )->alias( fn(): string => $this->environment );
		Functions\when( 'wp_parse_url' )->alias(
			static function ( string $url ) {
				return parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- This IS the double of the alternative function.
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_https_and_this_same_machine_are_accepted(): void {
		foreach ( array(
			'https://app.factuarea.example',
			'HTTPS://app.factuarea.example:8443/base',
			'http://localhost',
			'http://LocalHost:8888',
			'http://127.0.0.1:8000',
			'http://127.10.0.3',
			'http://[::1]:8000',
		) as $address ) {
			$this->assertTrue( SecureAddress::accepts( $address ), $address );
			$this->assertSame( $address, SecureAddress::for_sending( $address ), $address );
		}
	}

	public function test_anything_else_is_not_accepted(): void {
		foreach ( array(
			'http://app.factuarea.example',
			'http://localhost.example.com',
			'http://127.0.0.1.example.com',
			'http://127.0.0.1@example.com',
			'http://wordpress',
			'http://192.168.1.10',
			'ftp://localhost',
			'app.factuarea.example',
			'https://',
			'',
		) as $address ) {
			$this->assertFalse( SecureAddress::accepts( $address ), $address );
		}
	}

	public function test_a_local_test_shop_may_use_plain_http(): void {
		$this->environment = 'local';

		$this->assertTrue( SecureAddress::accepts( 'http://wordpress' ) );
		$this->assertSame( 'http://wordpress', SecureAddress::for_sending( 'http://wordpress' ) );
		$this->assertFalse( SecureAddress::accepts( 'ftp://wordpress' ) );
	}

	public function test_no_other_environment_type_relaxes_the_rule(): void {
		foreach ( array( 'development', 'staging', 'production' ) as $environment ) {
			$this->environment = $environment;

			$this->assertFalse( SecureAddress::accepts( 'http://wordpress' ), $environment );
		}
	}

	/**
	 * A shop that stored a plain http address keeps delivering: the same host
	 * and path are reached over https.
	 */
	public function test_a_stored_plain_http_address_is_sent_over_https(): void {
		foreach ( array(
			'http://app.factuarea.example'         => 'https://app.factuarea.example',
			'http://app.factuarea.example/'        => 'https://app.factuarea.example/',
			'HTTP://app.factuarea.example/base?x=1' => 'https://app.factuarea.example/base?x=1',
			'http://app.factuarea.example:80'      => 'https://app.factuarea.example',
			'http://app.factuarea.example:80/base' => 'https://app.factuarea.example/base',
			'http://app.factuarea.example:8080'    => 'https://app.factuarea.example:8080',
		) as $stored => $sent ) {
			$this->assertSame( $sent, SecureAddress::for_sending( $stored ), $stored );
		}
	}

	public function test_what_is_not_an_http_address_is_left_alone(): void {
		foreach ( array( '', 'app.factuarea.example', 'ftp://app.factuarea.example' ) as $address ) {
			$this->assertSame( $address, SecureAddress::for_sending( $address ) );
		}
	}
}
