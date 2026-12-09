<?php
/**
 * Tests for the counters that slow down wrong tries.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\RateLimit;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class RateLimitTest extends TestCase {

	/**
	 * Transients: name => value.
	 *
	 * @var array<string, mixed>
	 */
	private array $transients = array();

	/**
	 * Lifetimes the transients were set with: name => seconds.
	 *
	 * @var array<string, int>
	 */
	private array $lifetimes = array();

	protected function setUp(): void {
		parent::setUp();
		$this->transients = array();
		$this->lifetimes  = array();
		Functions\when( 'wp_salt' )->justReturn( 'unit-test-salt' );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'get_transient' )->alias(
			function ( $name ) {
				return $this->transients[ $name ] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( $name, $value, $expiration = 0 ) {
				$this->transients[ $name ] = $value;
				$this->lifetimes[ $name ]  = (int) $expiration;
				return true;
			}
		);
		$_SERVER['REMOTE_ADDR'] = '10.0.0.1';
	}

	protected function tearDown(): void {
		unset( $_SERVER['REMOTE_ADDR'] );
		parent::tearDown();
	}

	public function test_wrong_tries_are_counted_per_address_and_per_page(): void {
		for ( $i = 0; $i < 10; $i++ ) {
			RateLimit::count_failure( 'not_me' );
		}

		$this->assertTrue( RateLimit::is_limited( 'not_me', 10 ) );
		$this->assertFalse( RateLimit::is_limited( 'device_swap', 10 ), 'The device list keeps its own count.' );
		$this->assertSame( array( 900 ), array_values( array_unique( $this->lifetimes ) ), '15 minutes by default.' );
		$this->assertStringNotContainsString( '10.0.0.1', (string) implode( ',', array_keys( $this->transients ) ), 'The address is never stored.' );

		$_SERVER['REMOTE_ADDR'] = '10.0.0.2';
		$this->assertFalse( RateLimit::is_limited( 'not_me', 10 ) );
	}

	public function test_behind_a_proxy_the_filter_gives_each_visitor_their_own_count(): void {
		// Every visitor arrives from the proxy, 10.0.0.1. The site passes the real address on.
		$visitor = '203.0.113.5';
		Filters\expectApplied( 'axle_sessions_rate_limit_ip' )->andReturnUsing(
			static function ( $ip, $feature ) use ( &$visitor ) {
				return '10.0.0.1' === $ip && in_array( $feature, array( 'not_me', 'device_swap' ), true ) ? $visitor : $ip;
			}
		);

		for ( $i = 0; $i < 10; $i++ ) {
			RateLimit::count_failure( 'device_swap' );
		}
		$this->assertTrue( RateLimit::is_limited( 'device_swap', 10 ) );

		$visitor = '198.51.100.7';
		$this->assertFalse( RateLimit::is_limited( 'device_swap', 10 ), 'Someone else behind the same proxy is not slowed down.' );
	}

	public function test_an_empty_filtered_address_falls_back_and_the_window_is_filterable(): void {
		Filters\expectApplied( 'axle_sessions_rate_limit_ip' )->andReturn( '' );
		$this->assertSame( '10.0.0.1', RateLimit::address( 'not_me' ) );

		Filters\expectApplied( 'axle_sessions_rate_limit_window' )->once()->andReturn( 5 );
		$this->assertSame( 60, RateLimit::window(), 'At least a minute.' );
	}
}
