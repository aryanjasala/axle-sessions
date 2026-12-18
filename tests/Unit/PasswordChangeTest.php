<?php
/**
 * Tests for what a new password does to the sessions made with the old one.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\History;
use AryanX\Axle\Sessions\Limits;
use AryanX\Axle\Sessions\LoginNotice;
use AryanX\Axle\Sessions\Sessions;
use AryanX\Axle\Sessions\Settings;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

final class PasswordChangeTest extends SessionTestCase {

	private Sessions $store;

	private History $history;

	/**
	 * Verifiers of Alice's laptop, phone and tablet.
	 *
	 * @var array<string, string>
	 */
	private array $devices = array();

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_kses_post' )->returnArg();

		$settings      = new Settings();
		$this->store   = new Sessions( $settings );
		$this->history = new History( $settings, $this->store );

		// WordPress runs every callback added to these. Brain Monkey does not, so the test does.
		$this->listen( 'wp_set_password', 'after_password_reset', 'profile_update' );
		$this->store->register();
		$this->history->register();
		Actions\expectDone( 'axle_sessions_session_revoked' )->zeroOrMoreTimes()->whenHappen( array( $this->history, 'on_revoked' ) );
		Actions\expectDone( 'axle_sessions_user_signed_out_everywhere' )->zeroOrMoreTimes()->whenHappen( array( $this->history, 'on_signed_out_everywhere' ) );

		$user            = $this->user( 7, 'alice' );
		$user->user_pass = '$wp$old-hash';
		foreach ( array( 'laptop', 'phone', 'tablet' ) as $device ) {
			$this->devices[ $device ] = $this->session( 7, $device );
			$this->history->on_started( $user, $this->store->get( 7, $this->devices[ $device ] ) + array( 'handle' => $this->store->handle( 7, $this->devices[ $device ] ) ) );
		}
	}

	/**
	 * Saves a new password the way core does, and returns the user as it was before.
	 *
	 * @return \WP_User
	 */
	private function new_password(): \WP_User {
		$old                       = clone $this->users[7];
		$this->users[7]->user_pass = '$wp$new-hash';

		return $old;
	}

	/**
	 * How each of Alice's sessions shows in her history: device => reason, or "active".
	 *
	 * @return array<string, string>
	 */
	private function history_states(): array {
		$states = array();
		foreach ( $this->devices as $device => $verifier ) {
			foreach ( $this->history->rows( 7 ) as $row ) {
				if ( $row['handle'] === $this->store->handle( 7, $verifier ) ) {
					$states[ $device ] = 'active' === $row['state'] ? 'active' : $row['reason'];
				}
			}
		}

		return $states;
	}

	public function test_changing_your_own_password_ends_your_other_sessions_and_keeps_this_one(): void {
		$this->current_user = 7;
		$this->token        = 'laptop';

		$this->fire( 'profile_update', 7, $this->new_password() );

		$this->assertSame( array( $this->devices['laptop'] ), array_keys( $this->stored( 7 ) ), 'Their cookies no longer work, so they are gone from the list and the count.' );
		$this->assertSame(
			array(
				'laptop' => 'active',
				'phone'  => 'password',
				'tablet' => 'password',
			),
			$this->history_states(),
			'The session in use carries on, so its history entry stays open.'
		);

		// Signing out of the laptop later is recorded as a sign out, not as the password change.
		$this->store->forget( 7, $this->devices['laptop'] );
		$this->history->end( 7, array( 'handle' => $this->store->handle( 7, $this->devices['laptop'] ) ), 'signed_out', 0 );
		$this->assertSame( 'signed_out', $this->history_states()['laptop'] );
	}

	public function test_before_wordpress_6_9_the_new_cookie_is_a_new_session_so_the_kept_one_ends(): void {
		$this->current_user = 7;
		$this->token        = 'laptop';
		$this->fire( 'profile_update', 7, $this->new_password() );

		// Core 6.6 to 6.8 makes a new session for the browser instead of reusing the old one.
		$this->new_cookie( 'laptop-after-change' );

		$this->assertSame( array(), $this->stored( 7 ), 'The new session is made by core after this, outside the test.' );
		$this->assertSame( 'password', $this->history_states()['laptop'] );
	}

	public function test_from_wordpress_6_9_the_new_cookie_keeps_the_same_session(): void {
		$this->current_user = 7;
		$this->token        = 'laptop';
		$this->fire( 'profile_update', 7, $this->new_password() );

		$this->new_cookie( 'laptop' );
		// Another cookie later in the same request, for someone else, changes nothing either.
		$this->store->drop_replaced_session( '', 0, 0, 7, 'logged_in', 'other' );

		$this->assertSame( array( $this->devices['laptop'] ), array_keys( $this->stored( 7 ) ) );
		$this->assertSame( 'active', $this->history_states()['laptop'] );
	}

	/**
	 * Runs what core's wp_set_auth_cookie() fires, with the token of the new cookie.
	 *
	 * @param string $token Token.
	 */
	private function new_cookie( string $token ): void {
		$this->assertNotFalse( has_action( 'set_logged_in_cookie', array( $this->store, 'drop_replaced_session' ) ) );
		$this->store->drop_replaced_session( 'cookie', time() + 3600, time() + 3600, 7, 'logged_in', $token );
	}

	public function test_an_administrator_changing_the_password_ends_every_session(): void {
		$this->current_user = 1;
		$this->token        = 'admin-browser';

		$this->fire( 'profile_update', 7, $this->new_password() );

		$this->assertSame( array(), $this->stored( 7 ) );
		$this->assertSame( array( 'password' ), array_values( array_unique( $this->history_states() ) ) );
	}

	public function test_saving_a_profile_without_a_new_password_ends_nothing(): void {
		$this->fire( 'profile_update', 7, clone $this->users[7] );

		$this->assertCount( 3, $this->stored( 7 ) );
	}

	public function test_a_password_reset_ends_every_session_even_in_the_browser_it_was_made_in(): void {
		$this->current_user = 7;
		$this->token        = 'laptop';
		$this->new_password();

		$this->fire( 'after_password_reset', $this->users[7], 'new password' );

		$this->assertSame( array(), $this->stored( 7 ) );
		$this->assertSame( array( 'password' ), array_values( array_unique( $this->history_states() ) ) );
	}

	public function test_wp_set_password_ends_the_sessions_once_the_new_password_is_saved(): void {
		$old = $this->new_password();

		$this->fire( 'wp_set_password', 'new password', 7, $old );

		$this->assertSame( array(), $this->stored( 7 ) );
	}

	public function test_wp_set_password_from_an_older_wordpress_without_the_old_user_ends_the_sessions(): void {
		$this->new_password();

		$this->fire( 'wp_set_password', 'new password', 7 );

		$this->assertSame( array(), $this->stored( 7 ) );
	}

	public function test_wp_update_user_announcing_a_password_before_saving_it_ends_nothing_yet(): void {
		// Since WordPress 6.9, wp_update_user() fires wp_set_password before it saves the new hash.
		$this->current_user = 7;
		$this->token        = 'laptop';

		$this->fire( 'wp_set_password', 'new password', 7, clone $this->users[7] );
		$this->assertCount( 3, $this->stored( 7 ) );

		// Then profile_update, once it is saved: the browser in use keeps its session.
		$this->fire( 'profile_update', 7, $this->new_password() );
		$this->assertSame( array( $this->devices['laptop'] ), array_keys( $this->stored( 7 ) ) );
	}

	public function test_after_a_reset_the_refused_login_is_let_in_instead_of_waiting_for_dead_sessions(): void {
		$this->policies( array( 'author' => array( 'max_sessions' => 2 ) ), array( 'limit_mode' => 'block' ) );
		$limits = new Limits( new Settings(), $this->store );
		$limits->start_sign_on();
		$this->assertInstanceOf( \WP_Error::class, $limits->block_over_limit( $this->users[7] ), 'Three sessions, two allowed.' );

		// Forgot the password on the laptop, reset it from the phone.
		$this->new_password();
		$this->fire( 'after_password_reset', $this->users[7], 'new password' );

		$this->assertSame( $this->users[7], $limits->block_over_limit( $this->users[7] ) );
	}

	public function test_the_login_screen_listens_where_core_refuses_a_cookie_after_a_password_change(): void {
		$notice = new LoginNotice( $this->history, $this->store );

		$notice->register();

		$this->assertNotFalse( has_action( 'auth_cookie_bad_hash', array( $notice, 'on_refused_cookie' ) ) );
		$this->assertNotFalse( has_action( 'auth_cookie_bad_session_token', array( $notice, 'on_refused_cookie' ) ) );
	}
}
