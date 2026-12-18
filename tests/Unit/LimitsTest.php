<?php
/**
 * Tests for session limits and lifetimes at login.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\DeviceSwap;
use AryanX\Axle\Sessions\Limits;
use AryanX\Axle\Sessions\Sessions;
use AryanX\Axle\Sessions\Settings;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class LimitsTest extends SessionTestCase {

	private function limits(): Limits {
		$settings = new Settings();

		return new Limits( $settings, new Sessions( $settings ) );
	}

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_kses_post' )->returnArg();
	}

	public function test_block_mode_refuses_a_login_at_the_limit(): void {
		$user = $this->user( 7, 'alice' );
		$this->policies( array( 'author' => array( 'max_sessions' => 2 ) ), array( 'limit_mode' => 'block' ) );
		$this->session( 7, 'one' );
		$this->session( 7, 'two' );

		Actions\expectDone( 'axle_sessions_login_blocked' )->once()->with( $user, 2, 2 );
		Filters\expectApplied( 'axle_sessions_blocked_login_message' )->once()->with( \Mockery::type( 'string' ), $user, 2, 2 )->andReturn( 'Too many devices.' );

		$limits = $this->limits();
		$limits->start_sign_on();
		$result = $limits->block_over_limit( $user );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'axle_sessions_limit', $result->get_error_code() );
		$this->assertSame( 'Too many devices.', $result->get_error_message() );
	}

	public function test_idle_sessions_do_not_count_towards_the_limit(): void {
		$user = $this->user( 7, 'alice' );
		$this->policies(
			array(
				'author' => array(
					'max_sessions' => 1,
					'idle_minutes' => 10,
				),
			),
			array( 'limit_mode' => 'block' )
		);
		$this->session( 7, 'stale', array( 'last_seen' => time() - HOUR_IN_SECONDS ) );

		Actions\expectDone( 'axle_sessions_idle_session_ended' )->once()->with( 7, \Mockery::type( 'array' ), 'login' );

		$limits = $this->limits();
		$limits->start_sign_on();
		$this->assertSame( $user, $limits->block_over_limit( $user ) );
		$this->assertSame( array(), $this->stored( 7 ) );
	}

	public function test_only_logins_that_create_a_session_are_blocked(): void {
		$user = $this->user( 7, 'alice' );
		$this->policies( array( 'author' => array( 'max_sessions' => 1 ) ), array( 'limit_mode' => 'block' ) );
		$this->session( 7, 'one' );

		// No wp_signon(), such as an XML-RPC password check.
		$this->assertSame( $user, $this->limits()->block_over_limit( $user ) );

		$error = new \WP_Error( 'incorrect_password', 'Wrong' );
		$this->assertSame( $error, $this->limits()->block_over_limit( $error ) );
	}

	public function test_an_empty_message_falls_back_to_the_default(): void {
		Filters\expectApplied( 'axle_sessions_blocked_login_message' )->once()->andReturn( '  ' );

		$this->assertStringContainsString( 'signed in on 3 devices at a time', $this->limits()->blocked_message( $this->user( 7, 'alice' ), 3 ) );
	}

	public function test_the_refusal_states_the_limit_and_the_real_count_apart(): void {
		$user = $this->user( 7, 'alice' );
		$this->policies( array( 'author' => array( 'max_sessions' => 1 ) ), array( 'limit_mode' => 'block' ) );
		foreach ( array( 'one', 'two', 'three', 'four' ) as $token ) {
			$this->session( 7, $token );
		}

		Actions\expectDone( 'axle_sessions_login_blocked' )->once()->with( $user, 1, 4 );

		$limits = $this->limits();
		$limits->start_sign_on();
		$message = $limits->block_over_limit( $user )->get_error_message();

		$this->assertStringContainsString( 'This account can be signed in on 1 device at a time.', $message );
		$this->assertStringContainsString( 'It already has 4 active sessions.', $message );
		$this->assertStringNotContainsString( 'signed in on 1 device, the most', $message );
	}

	public function test_evict_mode_signs_out_the_oldest_and_announces_the_new_session(): void {
		$user = $this->user( 7, 'alice' );
		$this->policies( array( 'author' => array( 'max_sessions' => 2 ) ) );
		$oldest = $this->session( 7, 'oldest', array( 'login' => time() - 3000 ) );
		$middle = $this->session( 7, 'middle', array( 'login' => time() - 2000 ) );
		$new    = $this->session( 7, 'new', array( 'login' => time() ) );

		Actions\expectDone( 'axle_sessions_session_evicted' )
			->once()
			->with(
				7,
				\Mockery::on(
					static function ( $evicted ) {
						return time() - 3000 === $evicted['login'];
					}
				),
				\Mockery::on(
					static function ( $session ) {
						return isset( $session['handle'] );
					}
				)
			);
		Actions\expectDone( 'axle_sessions_session_started' )->once()->with( $user, \Mockery::type( 'array' ) );

		$this->limits()->after_login( 'cookie', 0, time() + 3600, 7, 'logged_in', 'new' );

		$this->assertSame( array( $middle, $new ), array_keys( $this->stored( 7 ) ) );
		$this->assertArrayNotHasKey( $oldest, $this->stored( 7 ) );
	}

	public function test_block_mode_ends_a_new_session_that_skipped_the_login_form(): void {
		$user = $this->user( 7, 'alice' );
		$this->policies( array( 'author' => array( 'max_sessions' => 1 ) ), array( 'limit_mode' => 'block' ) );
		$old = $this->session( 7, 'old', array( 'login' => time() - 3000 ) );
		$this->session( 7, 'social', array( 'login' => time() ) );

		Actions\expectDone( 'axle_sessions_login_blocked' )->once()->with( $user, 1, 1 );
		Actions\expectDone( 'axle_sessions_session_started' )->never();

		$this->limits()->after_login( 'cookie', 0, time() + 3600, 7, 'logged_in', 'social' );

		$this->assertSame( array( $old ), array_keys( $this->stored( 7 ) ) );
	}

	public function test_a_reissued_cookie_for_an_old_session_is_not_a_login(): void {
		$this->user( 7, 'alice' );
		$this->policies( array( 'author' => array( 'max_sessions' => 1 ) ) );
		$this->session( 7, 'a', array( 'login' => time() - 3000 ) );
		$this->session( 7, 'b', array( 'login' => time() - 2000 ) );

		Actions\expectDone( 'axle_sessions_session_started' )->never();
		Actions\expectDone( 'axle_sessions_session_evicted' )->never();

		$this->limits()->after_login( 'cookie', 0, time() + 3600, 7, 'logged_in', 'b' );
		$this->limits()->after_login( 'cookie', 0, time() + 3600, 7, 'logged_in', '' );

		$this->assertCount( 2, $this->stored( 7 ) );
	}

	public function test_a_new_session_stores_a_shortened_ip_when_asked(): void {
		$this->user( 7, 'alice' );
		$this->policies( array(), array( 'mask_ip' => true ) );
		$new = $this->session( 7, 'new', array( 'login' => time() ) );

		$this->limits()->after_login( 'cookie', 0, time() + 3600, 7, 'logged_in', 'new' );

		$this->assertSame( '203.0.113.0', $this->stored( 7 )[ $new ]['ip'] );
	}

	public function test_the_password_step_of_an_account_with_a_second_step_signs_no_one_out_and_announces_nothing(): void {
		$this->user( 7, 'alice' );
		$this->policies( array( 'author' => array( 'max_sessions' => 1 ) ), array( 'mask_ip' => true ) );
		$old = $this->session( 7, 'old', array( 'login' => time() - 3000 ) );
		$new = $this->session( 7, 'new', array( 'login' => time() ) );
		Filters\expectApplied( 'axle_sessions_uses_two_factor' )->andReturn( true );
		Actions\expectDone( 'axle_sessions_session_evicted' )->never();
		Actions\expectDone( 'axle_sessions_session_started' )->never();

		$limits = $this->limits();
		$limits->start_sign_on();
		$limits->after_login( 'cookie', 0, time() + 3600, 7, 'logged_in', 'new' );

		// Both stay. The new one is only marked, and Two Factor ends it before asking for the code.
		$this->assertSame( array( $old, $new ), array_keys( $this->stored( 7 ) ) );
		$this->assertSame( 1, $this->stored( 7 )[ $new ][ Limits::WAITING ] );
		$this->assertSame( '203.0.113.0', $this->stored( 7 )[ $new ]['ip'] );
		$this->assertArrayNotHasKey( Limits::WAITING, $this->stored( 7 )[ $old ] );
	}

	public function test_the_session_made_after_the_second_step_is_a_normal_login(): void {
		$user = $this->user( 7, 'alice' );
		$this->policies( array( 'author' => array( 'max_sessions' => 1 ) ) );
		$old = $this->session( 7, 'old', array( 'login' => time() - 3000 ) );
		$new = $this->session( 7, 'after-code', array( 'login' => time() ) );
		Filters\expectApplied( 'axle_sessions_uses_two_factor' )->andReturn( true );
		Actions\expectDone( 'axle_sessions_session_evicted' )->once();
		Actions\expectDone( 'axle_sessions_session_started' )->once()->with( $user, \Mockery::type( 'array' ) );

		// Two Factor's own request: wp_set_auth_cookie() without wp_signon().
		$this->limits()->after_login( 'cookie', 0, time() + 3600, 7, 'logged_in', 'after-code' );

		$this->assertSame( array( $new ), array_keys( $this->stored( 7 ) ) );
		$this->assertArrayNotHasKey( $old, $this->stored( 7 ) );
	}

	public function test_a_waiting_session_that_is_used_after_all_is_handled_on_its_first_request(): void {
		$user = $this->user( 7, 'alice' );
		$this->policies( array( 'author' => array( 'max_sessions' => 1 ) ) );
		$old = $this->session( 7, 'old', array( 'login' => time() - 3000 ) );
		$new = $this->session( 7, 'new', array( 'login' => time() ) );
		Filters\expectApplied( 'axle_sessions_uses_two_factor' )->andReturn( true );

		$limits = $this->limits();
		$limits->start_sign_on();
		$limits->after_login( 'cookie', 0, time() + 3600, 7, 'logged_in', 'new' );
		$this->assertCount( 2, $this->stored( 7 ) );

		// Nothing happens for a request without a session, or with one that is not waiting.
		$this->limits()->resume_waiting();
		$this->current_user = 7;
		$this->token        = 'old';
		$this->limits()->resume_waiting();
		$this->assertCount( 2, $this->stored( 7 ) );

		// No second step took the login over, and the session came back: it is handled now, once.
		Actions\expectDone( 'axle_sessions_session_evicted' )->once();
		Actions\expectDone( 'axle_sessions_session_started' )->once()->with(
			$user,
			\Mockery::on(
				static function ( $session ) {
					return isset( $session['handle'] ) && ! isset( $session[ Limits::WAITING ] );
				}
			)
		);
		$this->token = 'new';
		$this->limits()->resume_waiting();
		$this->limits()->resume_waiting();

		$this->assertSame( array( $new ), array_keys( $this->stored( 7 ) ) );
		$this->assertArrayNotHasKey( Limits::WAITING, $this->stored( 7 )[ $new ] );
	}

	public function test_refuse_mode_with_a_second_step_offers_the_list_only_after_that_step(): void {
		$user = $this->user( 7, 'alice' );
		$this->policies( array( 'author' => array( 'max_sessions' => 1 ) ), array( 'limit_mode' => 'block' ) );
		$phone = $this->session( 7, 'phone', array( 'login' => time() - 3000 ) );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$GLOBALS['pagenow']        = 'wp-login.php';
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'is_super_admin' )->justReturn( false );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'wp_clear_auth_cookie' )->justReturn( null );
		Functions\when( 'network_site_url' )->justReturn( 'https://example.com/wp-login.php' );
		Functions\when( 'add_query_arg' )->justReturn( 'https://example.com/wp-login.php?action=axle_sessions_devices' );
		Functions\when( 'is_ssl' )->justReturn( false );
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( $url ) {
				throw new \RuntimeException( 'redirect:' . $url );
			}
		);
		Filters\expectApplied( 'axle_sessions_uses_two_factor' )->andReturn( true );
		$settings = new Settings();
		$sessions = new Sessions( $settings );
		$swap     = new DeviceSwap( $settings, $sessions );

		// The password step: let through to the second step, nothing held, nothing offered.
		Actions\expectDone( 'axle_sessions_device_swap_offered' )->once();
		$limits = new Limits( $settings, $sessions, $swap );
		$limits->start_sign_on();
		$this->assertSame( $user, $limits->block_over_limit( $user ) );
		$this->session( 7, 'password-step', array( 'login' => time() ) );
		$limits->after_login( 'cookie', 0, time() + 3600, 7, 'logged_in', 'password-step' );
		$swap->decide( 'alice', $user );
		$this->assertArrayNotHasKey( DeviceSwap::META, $this->meta[7] );
		// Two Factor ends that session and asks for the code.
		$sessions->forget( 7, Sessions::verifier( 'password-step' ) );
		$swap->drop_undecided();

		// The code was accepted: Two Factor's new session is held, then turned into the list.
		$after = $this->session( 7, 'after-code', array( 'login' => time() ) );
		$second = new Limits( $settings, $sessions, $swap );
		$second->after_login( 'cookie', 0, time() + 3600, 7, 'logged_in', 'after-code' );
		try {
			$swap->decide_after_two_factor( $user );
			$this->fail( 'The browser should have been redirected.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'axle_sessions_devices', $e->getMessage() );
		}

		$this->assertSame( array( $phone ), array_keys( $this->stored( 7 ) ) );
		$this->assertNull( $sessions->get( 7, $after ) );
		$this->assertTrue( $this->meta[7][ DeviceSwap::META ]['second_step'] );
	}

	public function test_lifetime_follows_the_role(): void {
		$this->user( 7, 'alice' );
		$this->policies( array( 'author' => array( 'lifetime_hours' => 1 ) ) );

		$this->assertSame( HOUR_IN_SECONDS, $this->limits()->lifetime( 2 * DAY_IN_SECONDS, 7, false ) );
		$this->assertSame( 14 * DAY_IN_SECONDS, $this->limits()->lifetime( 14 * DAY_IN_SECONDS, 7, true ) );
		$this->assertSame( 2 * DAY_IN_SECONDS, $this->limits()->lifetime( 2 * DAY_IN_SECONDS, 99, false ), 'Unknown users keep the default.' );
	}
}
