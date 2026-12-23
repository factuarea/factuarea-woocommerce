<?php
/**
 * Which addresses this plugin sends to.
 *
 * @package Factuarea\WooCommerce
 */

declare( strict_types = 1 );

namespace Factuarea\WooCommerce\Transport;

/**
 * Orders, the API key and the signatures travel to the two addresses a merchant
 * types, so those have to be encrypted.
 *
 * Plain http is accepted in two cases where nothing leaves the reach of whoever
 * runs the shop: a destination on this same machine, and a shop WordPress itself
 * declares as `local`, which is a test environment whose receiver is another
 * container.
 *
 * An address stored before https was required is not dropped: it is reached over
 * https on the same host, so the shop keeps delivering. Saving the settings
 * screen then stores that form.
 */
final class SecureAddress {

	/**
	 * This same machine, as `wp_parse_url` leaves a loopback host.
	 *
	 * @var string
	 */
	private const LOOPBACK_HOST = '/\A(?:localhost|127(?:\.\d{1,3}){3}|\[::1\])\z/i';

	/**
	 * The scheme of an address that is sent encrypted instead.
	 *
	 * @var string
	 */
	private const PLAIN_PREFIX = 'http://';

	/**
	 * Whether an address may be stored and sent to as it is written.
	 *
	 * @param string $address Address.
	 * @return bool
	 */
	public static function accepts( string $address ): bool {
		$parts  = (array) wp_parse_url( $address );
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = (string) ( $parts['host'] ?? '' );

		if ( '' === $host ) {
			return false;
		}

		if ( 'https' === $scheme ) {
			return true;
		}

		return 'http' === $scheme
			&& ( 1 === preg_match( self::LOOPBACK_HOST, $host ) || self::is_local_test_shop() );
	}

	/**
	 * The address a request is actually made to.
	 *
	 * @param string $address Stored address.
	 * @return string The same address, or its https form when it is a plain http
	 *                one this plugin does not send to.
	 */
	public static function for_sending( string $address ): string {
		if ( 0 !== stripos( $address, self::PLAIN_PREFIX ) || self::accepts( $address ) ) {
			return $address;
		}

		$rest = substr( $address, strlen( self::PLAIN_PREFIX ) );

		// Port 80 written out is the plain one; https has its own.
		return 'https://' . (string) preg_replace( '#\A([^/?\#]*):80(?=[/?\#]|\z)#', '$1', $rest );
	}

	/**
	 * Whether WordPress declares this installation a local one.
	 *
	 * @return bool
	 */
	private static function is_local_test_shop(): bool {
		return function_exists( 'wp_get_environment_type' ) && 'local' === wp_get_environment_type();
	}
}
