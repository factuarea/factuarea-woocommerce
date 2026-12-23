<?php
/**
 * Which incoming deliveries are let in, and what the shop remembers about them.
 *
 * @package Factuarea\WooCommerce
 */

declare( strict_types = 1 );

namespace Factuarea\WooCommerce\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Factuarea\WooCommerce\Contract\Constants;
use Factuarea\WooCommerce\Contract\InboundResponseStatus;
use Factuarea\WooCommerce\Inbound\InboundDeliveryAuthenticator;
use Factuarea\WooCommerce\Transport\DeliverySigner;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use PHPUnit\Framework\TestCase;

/**
 * A timed delivery covers the instant, the route and the store on top of the
 * body. A body-only one is what the platform emitted before, and it is accepted
 * on the two routes that had a sender until the platform is seen signing the
 * timed way, plus a grace period.
 */
final class InboundDeliveryAuthenticatorTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const ROUTE = '/factuarea/v1/order-status';

	private const STORE = '01931b3e-7c4a-7f2e-9a8b-3c5d6e7f8a0d';

	private const SECRET = 'secreto-de-la-tienda';

	private const BODY = '{"order_id":"1042","status":"shipped"}';

	private const NOW = 1789812000;

	/**
	 * Options of the doubled WordPress.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = array();

	/**
	 * Names of the options written, in order.
	 *
	 * @var list<string>
	 */
	private array $written = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->options = array( Constants::OPTION_STORE_ID => self::STORE );
		$this->written = array();

		Functions\when( 'get_option' )->alias(
			function ( string $option, $default_value = false ) {
				return $this->options[ $option ] ?? $default_value;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( string $option, $value, $autoload = null ): bool {
				unset( $autoload );

				$this->options[ $option ] = $value;
				$this->written[]          = $option;

				return true;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_the_vector_computed_outside_the_plugin_is_accepted(): void {
		$fixture = json_decode( (string) file_get_contents( __DIR__ . '/../fixtures/inbound-signature-v2-vectors.json' ), true );
		$vector  = $fixture['vector'];

		$this->options[ Constants::OPTION_STORE_ID ] = $vector['store_id'];

		$request = $this->request(
			$vector['body'],
			array(
				Constants::INBOUND_TIMED_SIGNATURE_HEADER => $vector['presented'],
				Constants::INBOUND_TIMESTAMP_HEADER       => $vector['timestamp'],
				Constants::INBOUND_STORE_HEADER           => $vector['store_id'],
			)
		);

		$this->assertNull(
			( new InboundDeliveryAuthenticator() )->refusal( $request, $vector['route'], $vector['secret'], (int) $vector['timestamp'], false )
		);
	}

	public function test_a_timed_delivery_of_this_shop_is_accepted(): void {
		$this->assertNull( $this->refusal( $this->timed() ) );
		$this->assertNull( $this->refusal( $this->timed(), self::NOW + Constants::INBOUND_SIGNATURE_TOLERANCE_SECONDS ) );
		$this->assertNull( $this->refusal( $this->timed(), self::NOW - Constants::INBOUND_SIGNATURE_TOLERANCE_SECONDS ) );
	}

	/**
	 * The clock of a shop may be wrong, and that is no reason to lose the notice:
	 * the platform signs again on every retry.
	 */
	public function test_an_authentic_delivery_out_of_time_is_asked_for_again(): void {
		foreach ( array( 1, -1 ) as $direction ) {
			$now = self::NOW + $direction * ( Constants::INBOUND_SIGNATURE_TOLERANCE_SECONDS + 1 );

			$this->assertSame( InboundResponseStatus::OUT_OF_TIME, $this->refusal( $this->timed(), $now ) );
		}

		$this->assertSame( 'retryable', InboundResponseStatus::classification_of( InboundResponseStatus::OUT_OF_TIME ) );
		$this->assertSame( array(), $this->written, 'A refused delivery teaches the shop nothing.' );
	}

	/**
	 * Every operand is covered: change any of them and the signature stops
	 * corresponding.
	 */
	public function test_a_delivery_altered_in_any_of_the_things_it_covers_is_refused(): void {
		$signature = $this->sign( self::NOW, self::ROUTE, self::STORE, self::BODY );
		$headers   = array(
			Constants::INBOUND_TIMED_SIGNATURE_HEADER => $signature,
			Constants::INBOUND_TIMESTAMP_HEADER       => (string) self::NOW,
			Constants::INBOUND_STORE_HEADER           => self::STORE,
		);

		$altered = array(
			'body'                 => array( self::ROUTE, str_replace( '1042', '1043', self::BODY ), $headers ),
			'route'                => array( '/factuarea/v1/order-refund', self::BODY, $headers ),
			'instant'              => array( self::ROUTE, self::BODY, array( Constants::INBOUND_TIMESTAMP_HEADER => (string) ( self::NOW + 1 ) ) + $headers ),
			'no instant'           => array( self::ROUTE, self::BODY, array( Constants::INBOUND_TIMESTAMP_HEADER => null ) + $headers ),
			'instant not a number' => array( self::ROUTE, self::BODY, array( Constants::INBOUND_TIMESTAMP_HEADER => 'now' ) + $headers ),
			'store'                => array( self::ROUTE, self::BODY, array( Constants::INBOUND_STORE_HEADER => 'another-store' ) + $headers ),
		);

		foreach ( $altered as $case => list( $route, $body, $case_headers ) ) {
			$this->assertSame(
				InboundResponseStatus::UNAUTHORISED,
				( new InboundDeliveryAuthenticator() )->refusal( $this->request( $body, $case_headers ), $route, self::SECRET, self::NOW, true ),
				sprintf( 'Case "%s".', $case )
			);
		}
	}

	public function test_a_delivery_addressed_to_another_store_of_the_connection_is_refused(): void {
		$other = $this->timed( 'another-store-of-the-same-merchant' );

		$this->assertSame( InboundResponseStatus::UNAUTHORISED, $this->refusal( $other ) );
	}

	public function test_the_store_identifier_compares_without_regard_to_case_and_surrounding_space(): void {
		$this->options[ Constants::OPTION_STORE_ID ] = '  ' . strtoupper( self::STORE ) . ' ';

		$this->assertNull( $this->refusal( $this->timed() ) );
	}

	/**
	 * The identifier is optional in this plugin, and a shop that never filled it
	 * in keeps receiving.
	 */
	public function test_a_shop_without_a_store_identifier_accepts_the_delivery(): void {
		$this->options[ Constants::OPTION_STORE_ID ] = '';

		$this->assertNull( $this->refusal( $this->timed( 'whatever-the-platform-names' ) ) );
	}

	/**
	 * A timed signature that does not correspond is never rescued by the
	 * body-only header travelling next to it.
	 */
	public function test_a_wrong_timed_signature_does_not_fall_back_to_the_body_only_one(): void {
		$request = $this->request(
			self::BODY,
			array(
				Constants::INBOUND_TIMED_SIGNATURE_HEADER => 'not-the-signature',
				Constants::INBOUND_TIMESTAMP_HEADER       => (string) self::NOW,
				Constants::INBOUND_STORE_HEADER           => self::STORE,
				Constants::INBOUND_SIGNATURE_HEADER       => $this->body_only_signature(),
			)
		);

		$this->assertSame( InboundResponseStatus::UNAUTHORISED, $this->refusal( $request ) );
	}

	public function test_a_body_only_delivery_is_accepted_while_the_platform_has_not_signed_the_timed_way(): void {
		$this->assertNull( $this->refusal( $this->body_only() ) );
		$this->assertNull( $this->refusal( $this->body_only(), self::NOW + 365 * 86400 ) );
		$this->assertSame( array(), $this->written );
	}

	public function test_a_route_that_never_had_a_sender_takes_no_body_only_delivery(): void {
		$this->assertSame(
			InboundResponseStatus::UNAUTHORISED,
			( new InboundDeliveryAuthenticator() )->refusal( $this->body_only(), self::ROUTE, self::SECRET, self::NOW, false )
		);
	}

	public function test_body_only_deliveries_stop_being_accepted_after_the_grace_period(): void {
		$this->assertNull( $this->refusal( $this->timed() ) );
		$this->assertSame( array( Constants::OPTION_INBOUND_SIGNATURE_SEEN ), $this->written );

		$this->assertNull(
			$this->refusal( $this->body_only(), self::NOW + Constants::INBOUND_BODY_ONLY_GRACE_SECONDS - 1 ),
			'While the platform is being updated, two versions of it emit at once.'
		);
		$this->assertSame(
			InboundResponseStatus::UNAUTHORISED,
			$this->refusal( $this->body_only(), self::NOW + Constants::INBOUND_BODY_ONLY_GRACE_SECONDS )
		);
	}

	public function test_later_timed_deliveries_do_not_restart_the_grace_period(): void {
		$this->refusal( $this->timed() );

		$later = self::NOW + Constants::INBOUND_BODY_ONLY_GRACE_SECONDS;
		$this->refusal( $this->timed( self::STORE, $later ), $later );

		$this->assertSame( array( Constants::OPTION_INBOUND_SIGNATURE_SEEN ), $this->written );
		$this->assertSame( InboundResponseStatus::UNAUTHORISED, $this->refusal( $this->body_only(), $later ) );
	}

	/**
	 * What was learnt belongs to one secret: a new one starts over, as a new
	 * connection does.
	 */
	public function test_a_new_signing_secret_starts_over(): void {
		$this->refusal( $this->timed() );

		$request = $this->request(
			self::BODY,
			array( Constants::INBOUND_SIGNATURE_HEADER => ( new DeliverySigner() )->sign( self::BODY, 'a-new-secret' ) )
		);

		$this->assertNull(
			( new InboundDeliveryAuthenticator() )->refusal( $request, self::ROUTE, 'a-new-secret', self::NOW + 10 * Constants::INBOUND_BODY_ONLY_GRACE_SECONDS, true )
		);
	}

	public function test_what_is_remembered_does_not_carry_the_secret(): void {
		$this->refusal( $this->timed() );

		$this->assertStringNotContainsString(
			self::SECRET,
			(string) json_encode( $this->options[ Constants::OPTION_INBOUND_SIGNATURE_SEEN ] )
		);
		$this->assertContains( Constants::OPTION_INBOUND_SIGNATURE_SEEN, Constants::ALL_OPTIONS );
	}

	public function test_a_shop_with_no_secret_takes_nothing(): void {
		$this->assertSame(
			InboundResponseStatus::UNAUTHORISED,
			( new InboundDeliveryAuthenticator() )->refusal( $this->timed(), self::ROUTE, '', self::NOW, true )
		);
	}

	private function refusal( MockInterface $request, int $now = self::NOW ): ?int {
		return ( new InboundDeliveryAuthenticator() )->refusal( $request, self::ROUTE, self::SECRET, $now, true );
	}

	/**
	 * A delivery of the platform that signs the timed way: it carries the
	 * body-only signature too, for the shops that have not updated.
	 */
	private function timed( string $store = self::STORE, int $instant = self::NOW ): MockInterface {
		return $this->request(
			self::BODY,
			array(
				Constants::INBOUND_TIMED_SIGNATURE_HEADER => $this->sign( $instant, self::ROUTE, $store, self::BODY ),
				Constants::INBOUND_TIMESTAMP_HEADER       => (string) $instant,
				Constants::INBOUND_STORE_HEADER           => $store,
				Constants::INBOUND_SIGNATURE_HEADER       => $this->body_only_signature(),
			)
		);
	}

	private function body_only(): MockInterface {
		return $this->request( self::BODY, array( Constants::INBOUND_SIGNATURE_HEADER => $this->body_only_signature() ) );
	}

	private function body_only_signature(): string {
		return ( new DeliverySigner() )->sign( self::BODY, self::SECRET );
	}

	/**
	 * The timed signature, written out here and not asked of the plugin.
	 */
	private function sign( int $instant, string $route, string $store, string $body ): string {
		return base64_encode( hash_hmac( 'sha256', "v2\n{$instant}\n{$route}\n{$store}\n{$body}", self::SECRET, true ) );
	}

	/**
	 * A request double answering the body and the headers given.
	 *
	 * @param string                     $body    Bytes of the body.
	 * @param array<string, string|null> $headers Headers by name; absent ones answer null.
	 */
	private function request( string $body, array $headers ): MockInterface {
		$request = Mockery::mock( 'WP_REST_Request' );

		$request->shouldReceive( 'get_body' )->andReturn( $body );
		$request->shouldReceive( 'get_header' )->andReturnUsing(
			static function ( string $name ) use ( $headers ): ?string {
				return $headers[ $name ] ?? null;
			}
		);

		return $request;
	}
}
