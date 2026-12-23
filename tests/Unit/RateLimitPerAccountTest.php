<?php
/**
 * Tests for wrong tries counted per account, and the proxy check.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\RateLimit;
use Brain\Monkey\Functions;

final class RateLimitPerAccountTest extends TestCase {

	/**
	 * Transients: name => value.
	 *
	 * @var array<string, mixed>
	 */
	private array $transients = array();

	protected function setUp(): void {
		parent::setUp();
		$this->transients = array();
		Functions\when( 'wp_salt' )->justReturn( 'unit-test-salt' );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'has_filter' )->justReturn( false );
		Functions\when( 'get_transient' )->alias(
			function ( $name ) {
				return $this->transients[ $name ] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( $name, $value ) {
				$this->transients[ $name ] = $value;
				return true;
			}
		);
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
	}

	protected function tearDown(): void {
		unset( $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR'] );
		parent::tearDown();
	}

	public function test_wrong_tries_on_one_account_do_not_slow_down_another_from_the_same_address(): void {
		for ( $i = 0; $i < 10; $i++ ) {
			RateLimit::count_failure( 'not_me', 5 );
		}

		$this->assertTrue( RateLimit::is_limited( 'not_me', 10, 5 ) );
		$this->assertFalse( RateLimit::is_limited( 'not_me', 10, 6 ) );
		$this->assertFalse( RateLimit::is_limited( 'not_me', 10 ) );
	}

	public function test_the_account_is_read_from_the_start_of_a_key(): void {
		$this->assertSame( 12, RateLimit::user_in( '12.' . str_repeat( 'a', 48 ) ) );
		$this->assertSame( 0, RateLimit::user_in( 'nonsense' ) );
		$this->assertSame( 0, RateLimit::user_in( '' ) );
	}

	/**
	 * @dataProvider proxy_addresses
	 */
	public function test_private_and_cloudflare_addresses_look_like_a_proxy( string $ip, bool $expected ): void {
		$_SERVER['REMOTE_ADDR']          = $ip;
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';

		$this->assertSame( $expected, RateLimit::behind_proxy() );
	}

	public function proxy_addresses(): array {
		return array(
			'private'    => array( '10.0.0.5', true ),
			'loopback'   => array( '127.0.0.1', true ),
			'cloudflare' => array( '104.16.5.5', true ),
			'cloudflare second range' => array( '172.67.1.1', true ),
			'visitor'    => array( '203.0.113.9', false ),
			'another'    => array( '8.8.8.8', false ),
		);
	}

	public function test_a_private_address_without_a_forwarding_header_is_not_flagged(): void {
		$_SERVER['REMOTE_ADDR'] = '172.18.0.1';

		$this->assertFalse( RateLimit::behind_proxy() );
	}

	public function test_a_site_that_passes_the_real_address_on_is_not_flagged(): void {
		Functions\when( 'has_filter' )->justReturn( true );
		$_SERVER['REMOTE_ADDR']          = '10.0.0.5';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';

		$this->assertFalse( RateLimit::behind_proxy() );
	}
}
