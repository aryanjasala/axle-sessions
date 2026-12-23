<?php
/**
 * Tests for the coarser network key of the new device email.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\NewDevice;
use AryanX\Axle\Sessions\Sessions;
use AryanX\Axle\Sessions\Settings;
use AryanX\Axle\Sessions\UserAgent;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class NewDeviceNetworkTest extends SessionTestCase {

	private const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1';

	/**
	 * Emails handed to wp_mail().
	 *
	 * @var array[]
	 */
	private array $sent = array();

	protected function setUp(): void {
		parent::setUp();
		$this->sent = array();
		Functions\when( 'wp_mail' )->alias(
			function ( $to, $subject, $message ) {
				$this->sent[] = compact( 'to', 'subject', 'message' );
				return true;
			}
		);
		Functions\when( 'get_bloginfo' )->justReturn( 'Example Shop' );
		Functions\when( 'wp_specialchars_decode' )->returnArg();
		Functions\when( 'wp_date' )->justReturn( '23 October 2026 10:00' );
		Functions\when( 'get_dashboard_url' )->justReturn( 'https://example.com/wp-admin/profile.php' );
		$this->options['date_format'] = 'j F Y';
		$this->options['time_format'] = 'H:i';
		$this->policies( array(), array( 'new_device_email' => true ) );
	}

	private function devices(): NewDevice {
		$settings = new Settings();

		return new NewDevice( $settings, new Sessions( $settings ) );
	}

	private function login( string $ip ): array {
		return array(
			'ua'    => self::IPHONE,
			'ip'    => $ip,
			'login' => time(),
		);
	}

	public function test_another_address_in_the_same_ipv4_network_is_not_a_new_device(): void {
		$user = $this->user( 7, 'alice' );
		$this->devices()->check( $user, $this->login( '203.0.113.7' ) );

		$this->devices()->check( $user, $this->login( '203.0.113.200' ) );

		$this->assertSame( array(), $this->sent );
	}

	public function test_another_ipv4_network_is_a_new_device(): void {
		$user = $this->user( 7, 'alice' );
		$this->devices()->check( $user, $this->login( '203.0.113.7' ) );

		$this->devices()->check( $user, $this->login( '203.0.114.7' ) );

		$this->assertCount( 1, $this->sent );
	}

	public function test_a_rotating_ipv6_suffix_inside_one_prefix_is_not_a_new_device(): void {
		$user = $this->user( 7, 'alice' );
		$this->devices()->check( $user, $this->login( '2001:db8:abcd:1::1' ) );

		$this->devices()->check( $user, $this->login( '2001:db8:abcd:ff:1234:5678:9abc:def0' ) );
		$this->assertSame( array(), $this->sent );

		$this->devices()->check( $user, $this->login( '2001:db8:abce::1' ) );
		$this->assertCount( 1, $this->sent );
	}

	public function test_a_device_remembered_by_its_full_address_before_the_update_is_still_known(): void {
		$user   = $this->user( 7, 'alice' );
		$parsed = UserAgent::parse( self::IPHONE );
		$legacy = substr( hash_hmac( 'sha256', strtolower( $parsed['browser'] . '|' . $parsed['os'] ) . '|203.0.113.7', 'unit-test-salt' ), 0, 32 );

		$this->meta[7][ NewDevice::META ] = array(
			'since'   => time() - DAY_IN_SECONDS,
			'devices' => array(
				$legacy => array(
					'label' => 'Safari on iOS',
					'seen'  => time() - 3600,
				),
			),
		);

		$this->devices()->check( $user, $this->login( '203.0.113.7' ) );

		$this->assertSame( array(), $this->sent );
		$this->assertCount( 2, $this->meta[7][ NewDevice::META ]['devices'], 'It is now remembered under the new key too.' );
	}

	public function test_the_fingerprint_is_a_filter_and_the_network_size_is_a_filter(): void {
		$user = $this->user( 7, 'alice' );
		Filters\expectApplied( 'axle_sessions_device_network_bits' )->andReturn( 32 );
		$this->devices()->check( $user, $this->login( '203.0.113.7' ) );

		$this->devices()->check( $user, $this->login( '203.0.113.8' ) );

		$this->assertCount( 1, $this->sent, 'With the full address the old behaviour is back.' );
	}
}
