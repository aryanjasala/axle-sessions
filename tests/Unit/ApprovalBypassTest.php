<?php
/**
 * Tests that a held sign-in stays held whatever cookies it sends and whatever session limit is set.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\Activity;
use AryanX\Axle\Sessions\Approval;
use AryanX\Axle\Sessions\Limits;
use AryanX\Axle\Sessions\NewDevice;
use AryanX\Axle\Sessions\Sessions;
use AryanX\Axle\Sessions\Settings;
use Brain\Monkey\Functions;

final class ApprovalBypassTest extends SessionTestCase {

	private const LAPTOP = array(
		'ua' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:128.0) Gecko/20100101 Firefox/128.0',
		'ip' => '203.0.113.7',
	);
	private const PHONE  = array(
		'ua' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1',
		'ip' => '198.51.100.9',
	);

	private Sessions $store;

	private Approval $approval;

	private Limits $limits;

	/**
	 * Settings with approval on, and the policy of the author role.
	 *
	 * @param array $policy Policy of the role.
	 */
	private function prepare( array $policy = array() ): void {
		$this->policies( $policy ? array( 'author' => $policy ) : array(), array( 'approve_device' => true ) );
		$settings       = new Settings();
		$this->store    = new Sessions( $settings );
		$this->approval = new Approval( $settings, $this->store );
		$this->limits   = new Limits( $settings, $this->store );
		$this->user( 7, 'alice' );

		// Connects the two services the way the plugin does.
		$devices = new NewDevice( $settings, $this->store, null, $this->approval );
		Functions\when( 'do_action' )->alias(
			function ( $hook, ...$args ) use ( $devices ) {
				if ( 'axle_sessions_session_started' === $hook ) {
					$devices->check( ...$args );
				} elseif ( 'axle_sessions_device_approved' === $hook ) {
					$this->limits->after_approval( ...$args );
				}
			}
		);
	}

	/**
	 * Signs in the way WordPress does and returns the session's verifier.
	 *
	 * @param string $token  Raw token.
	 * @param array  $device Browser and address.
	 * @param int    $ago    Seconds since the sign-in.
	 */
	private function sign_in( string $token, array $device, int $ago = 0 ): string {
		$verifier = $this->session( 7, $token, $device + array( 'login' => time() - $ago ) );
		$this->limits->after_login( 'cookie', 0, time() + 3600, 7, 'logged_in', $token );

		return $verifier;
	}

	public function test_a_held_browser_that_sends_only_the_admin_cookie_is_still_signed_out(): void {
		$this->prepare();
		$this->sign_in( 'laptop', self::LAPTOP );
		$phone = $this->sign_in( 'phone', self::PHONE );
		$this->assertArrayHasKey( Approval::PENDING, $this->stored( 7 )[ $phone ] );

		foreach ( array( 'auth', 'secure_auth' ) as $scheme ) {
			$this->token   = '';
			$this->admin_cookies = array( $scheme => 'phone' );
			$this->assertFalse( $this->approval->hold( 7 ), $scheme );

			$this->token = 'made-up';
			$this->assertFalse( $this->approval->hold( 7 ), $scheme . ' next to a logged-in cookie that names nothing' );

			$this->admin_cookies = array( $scheme => 'laptop' );
			$this->assertSame( 7, $this->approval->hold( 7 ), $scheme );
		}
	}

	public function test_a_held_sign_in_does_not_push_out_the_session_that_can_answer(): void {
		$this->prepare( array( 'max_sessions' => 1 ) );
		$laptop = $this->sign_in( 'laptop', self::LAPTOP, 30 );
		$phone  = $this->sign_in( 'phone', self::PHONE );

		$stored = $this->stored( 7 );
		$this->assertArrayHasKey( $laptop, $stored );
		$this->assertArrayHasKey( Approval::PENDING, $stored[ $phone ] );
	}

	public function test_repeated_held_sign_ins_never_count_towards_the_limit(): void {
		$this->prepare( array( 'max_sessions' => 2 ) );
		$laptop = $this->sign_in( 'laptop', self::LAPTOP, 30 );
		foreach ( array( 'one', 'two', 'three' ) as $token ) {
			$held = $this->sign_in( $token, self::PHONE );
			$this->assertArrayHasKey( Approval::PENDING, $this->stored( 7 )[ $held ] );
		}
		$tablet = $this->sign_in( 'laptop-again', self::LAPTOP );

		$this->assertArrayHasKey( $laptop, $this->stored( 7 ) );
		$this->assertArrayHasKey( $tablet, $this->stored( 7 ) );
	}

	public function test_the_limit_applies_once_the_sign_in_is_approved(): void {
		$this->prepare( array( 'max_sessions' => 1 ) );
		$laptop = $this->sign_in( 'laptop', self::LAPTOP, 30 );
		$phone  = $this->sign_in( 'phone', self::PHONE );

		$this->assertSame( 'approved', $this->approval->answer( 7, $this->store->handle( 7, $phone ), true ) );

		$this->assertArrayNotHasKey( $laptop, $this->stored( 7 ) );
		$this->assertArrayHasKey( $phone, $this->stored( 7 ) );
	}

	public function test_the_first_sign_in_the_plugin_sees_is_held_when_another_session_is_live(): void {
		$this->prepare();
		// Signed in before the plugin remembered any device.
		$this->session( 7, 'laptop', self::LAPTOP );
		$phone = $this->sign_in( 'phone', self::PHONE );

		$this->assertArrayHasKey( Approval::PENDING, $this->stored( 7 )[ $phone ] );
	}

	public function test_an_idle_session_is_ended_when_only_the_admin_cookie_is_sent(): void {
		$this->prepare( array( 'idle_minutes' => 30 ) );
		$idle          = $this->session( 7, 'idle', array( 'last_seen' => time() - 31 * MINUTE_IN_SECONDS ) );
		$this->token   = '';
		$this->admin_cookies = array( 'secure_auth' => 'idle' );

		$this->assertFalse( ( new Activity( new Settings(), $this->store ) )->end_idle_session( 7 ) );
		$this->assertArrayNotHasKey( $idle, $this->stored( 7 ) );
	}
}
