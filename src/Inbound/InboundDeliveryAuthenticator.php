<?php
/**
 * Whether an incoming delivery is let in.
 *
 * @package Factuarea\WooCommerce
 */

declare( strict_types = 1 );

namespace Factuarea\WooCommerce\Inbound;

use Factuarea\WooCommerce\Contract\Constants;
use Factuarea\WooCommerce\Contract\InboundResponseStatus;
use WP_REST_Request;

/**
 * The one door of every receiver of this plugin.
 *
 * ---------------------------------------------------------------------------
 * TWO SCHEMES, BECAUSE THE TWO SIDES UPDATE ON DIFFERENT DAYS
 * ---------------------------------------------------------------------------
 * The TIMED scheme signs the instant, the route and the store on top of the
 * body, so a captured delivery cannot be replayed later, on another route or at
 * another store of the same connection. The BODY-ONLY scheme is the one the
 * platform emitted before it, and it signs the body and nothing else.
 *
 * A sender that signs the timed way carries both headers, so that shops which
 * have not updated keep reading the body-only one. This plugin decides like
 * this:
 *
 *   - the timed header is present: it is the only one that counts;
 *   - it is absent: the body-only one is accepted on the routes that had a
 *     sender before the timed scheme, until the shop has seen an accepted timed
 *     delivery and the grace period after it has passed.
 *
 * The grace period exists because the platform runs two releases at once while
 * it is being deployed, or while a release is withdrawn. What the shop learnt is
 * remembered against a fingerprint of the signing secret, so a new secret starts
 * over.
 *
 * ---------------------------------------------------------------------------
 * AN AUTHENTIC DELIVERY OUT OF TIME IS ASKED FOR AGAIN, NOT REFUSED FOR GOOD
 * ---------------------------------------------------------------------------
 * A shop with a wrong clock would otherwise lose the notice: the sender treats a
 * 401 as final. It signs again on every retry, so a retryable answer gives the
 * merchant the whole retry schedule to set the clock right.
 */
final class InboundDeliveryAuthenticator {

	/**
	 * Sentence of the retryable answer. It carries no value of the delivery.
	 *
	 * @var string
	 */
	public const OUT_OF_TIME_MESSAGE = 'The notice is signed by the platform, but its instant and the clock of this shop differ by more than 15 minutes. Check the clock of the server: the platform signs the notice again when it retries.';

	/**
	 * Computes and compares the signatures.
	 *
	 * @var InboundSignatureVerifier|null
	 */
	private ?InboundSignatureVerifier $verifier;

	/**
	 * Constructor.
	 *
	 * @param InboundSignatureVerifier|null $verifier Verifier; built on first use when not given.
	 */
	public function __construct( ?InboundSignatureVerifier $verifier = null ) {
		$this->verifier = $verifier;
	}

	/**
	 * The status a delivery is refused with, or null when it is let in.
	 *
	 * @param WP_REST_Request $request           Incoming request.
	 * @param string          $route             REST route of the receiver, without the site address.
	 * @param string          $secret            Signing secret of this shop, empty when not configured.
	 * @param int             $now               Unix timestamp of the arrival.
	 * @param bool            $accepts_body_only Whether this route had a sender before the timed scheme.
	 * @return int|null Null to go on; `401` when it does not authenticate; `503` when it does but is out of time.
	 */
	public function refusal( WP_REST_Request $request, string $route, string $secret, int $now, bool $accepts_body_only ): ?int {
		$raw_body = (string) $request->get_body();
		$timed    = (string) $request->get_header( Constants::INBOUND_TIMED_SIGNATURE_HEADER );

		if ( '' === $timed ) {
			$holds = $accepts_body_only
				&& ! $this->body_only_is_closed( $secret, $now )
				&& $this->verifier()->verify( $raw_body, (string) $request->get_header( Constants::INBOUND_SIGNATURE_HEADER ), $secret );

			return $holds ? null : InboundResponseStatus::UNAUTHORISED;
		}

		$instant = (string) $request->get_header( Constants::INBOUND_TIMESTAMP_HEADER );
		$store   = (string) $request->get_header( Constants::INBOUND_STORE_HEADER );

		// A header value cannot carry a line feed, so no two sets of operands compose the same material.
		$material = implode( "\n", array( Constants::INBOUND_SIGNATURE_VERSION, $instant, $route, $store, $raw_body ) );

		if ( ! ctype_digit( $instant )
			|| ! $this->verifier()->verify( $material, $timed, $secret )
			|| ! self::names_this_store( $store ) ) {
			return InboundResponseStatus::UNAUTHORISED;
		}

		if ( abs( $now - (int) $instant ) > Constants::INBOUND_SIGNATURE_TOLERANCE_SECONDS ) {
			return InboundResponseStatus::OUT_OF_TIME;
		}

		$this->remember_timed_delivery( $secret, $now );

		return null;
	}

	/**
	 * Whether the delivery is addressed to this shop. The identifier is optional
	 * in this plugin: a shop that never filled it in accepts whichever is signed.
	 *
	 * @param string $store Store identifier the delivery is signed for.
	 * @return bool
	 */
	private static function names_this_store( string $store ): bool {
		$configured = trim( (string) get_option( Constants::OPTION_STORE_ID, '' ) );

		return '' === $configured || 0 === strcasecmp( $configured, $store );
	}

	/**
	 * Whether this shop no longer takes a body-only delivery for this secret.
	 *
	 * @param string $secret Signing secret of this shop.
	 * @param int    $now    Unix timestamp of the arrival.
	 * @return bool
	 */
	private function body_only_is_closed( string $secret, int $now ): bool {
		$since = self::timed_since( $secret );

		return null !== $since && $now - $since >= Constants::INBOUND_BODY_ONLY_GRACE_SECONDS;
	}

	/**
	 * Records the first accepted timed delivery of this secret.
	 *
	 * @param string $secret Signing secret of this shop.
	 * @param int    $now    Unix timestamp of the arrival.
	 * @return void
	 */
	private function remember_timed_delivery( string $secret, int $now ): void {
		if ( null !== self::timed_since( $secret ) ) {
			return;
		}

		update_option(
			Constants::OPTION_INBOUND_SIGNATURE_SEEN,
			array(
				'secret' => self::fingerprint( $secret ),
				'since'  => $now,
			),
			false
		);
	}

	/**
	 * When the first timed delivery of this secret was accepted.
	 *
	 * @param string $secret Signing secret of this shop.
	 * @return int|null Null when none has been.
	 */
	private static function timed_since( string $secret ): ?int {
		$seen = get_option( Constants::OPTION_INBOUND_SIGNATURE_SEEN, array() );

		if ( ! is_array( $seen ) || self::fingerprint( $secret ) !== ( $seen['secret'] ?? null ) ) {
			return null;
		}

		return (int) ( $seen['since'] ?? 0 );
	}

	/**
	 * A value that tells one secret from another and does not give it away.
	 *
	 * @param string $secret Signing secret of this shop.
	 * @return string
	 */
	private static function fingerprint( string $secret ): string {
		return hash_hmac( 'sha256', Constants::OPTION_INBOUND_SIGNATURE_SEEN, $secret );
	}

	/**
	 * The verifier, built on first use.
	 *
	 * @return InboundSignatureVerifier
	 */
	private function verifier(): InboundSignatureVerifier {
		if ( null === $this->verifier ) {
			$this->verifier = new InboundSignatureVerifier();
		}

		return $this->verifier;
	}
}
