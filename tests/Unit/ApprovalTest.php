<?php
/**
 * Tests for holding a sign-in from a new device until another session approves it.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\Approval;
use AryanX\Axle\Sessions\NewDevice;
use AryanX\Axle\Sessions\Sessions;
use AryanX\Axle\Sessions\Settings;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class ApprovalTest extends SessionTestCase {

	private const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1';

	private Sessions $store;

	private Approval $approval;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_mail' )->justReturn( true );
		Functions\when( 'get_bloginfo' )->justReturn( 'Example Shop' );
		Functions\when( 'wp_specialchars_decode' )->returnArg();
		Functions\when( 'wp_date' )->justReturn( '23 October 2026 10:00' );
		Functions\when( 'get_dashboard_url' )->justReturn( 'https://example.com/wp-admin/profile.php' );
		$this->options['date_format'] = 'j F Y';
		$this->options['time_format'] = 'H:i';
		$this->policies( array(), array( 'approve_device' => true ) );
		$settings       = new Settings();
		$this->store    = new Sessions( $settings );
		$this->approval = new Approval( $settings, $this->store );
		$this->user( 7, 'alice' );
	}

	/**
	 * Starts a session the way Limits does, and hands it to the new device check.
	 */
	private function sign_in( string $token, string $ua = self::IPHONE, string $ip = '198.51.100.9' ): array {
		$verifier = $this->session( 7, $token, array( 'ua' => $ua, 'ip' => $ip ) );
		$session  = $this->store->get( 7, $verifier ) + array( 'handle' => $this->store->handle( 7, $verifier ) );
		$settings = new Settings();
		( new NewDevice( $settings, $this->store, null, $this->approval ) )->check( $this->users[7], $session );

		return array( $verifier, $session['handle'] );
	}

	public function test_a_first_login_and_a_known_device_are_never_held(): void {
		$this->sign_in( 'first' );
		list( $second ) = $this->sign_in( 'second' );

		$this->assertArrayNotHasKey( Approval::PENDING, $this->stored( 7 )[ $second ] );
	}

	public function test_a_new_device_is_held_when_another_session_can_answer(): void {
		$this->sign_in( 'laptop', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:128.0) Gecko/20100101 Firefox/128.0', '203.0.113.7' );

		Actions\expectDone( 'axle_sessions_device_held' )->once();
		list( $phone ) = $this->sign_in( 'phone' );

		$this->assertGreaterThan( time(), $this->stored( 7 )[ $phone ][ Approval::PENDING ] );
	}

	public function test_an_account_with_no_other_session_is_not_held(): void {
		$this->sign_in( 'laptop', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:128.0) Gecko/20100101 Firefox/128.0', '203.0.113.7' );
		$this->meta[7][ Sessions::META ] = array();
		list( $phone ) = $this->sign_in( 'phone' );

		$this->assertArrayNotHasKey( Approval::PENDING, $this->stored( 7 )[ $phone ] );
	}

	public function test_a_held_session_is_a_signed_out_visitor_and_others_are_not(): void {
		$laptop = $this->session( 7, 'laptop' );
		$this->sign_in( 'laptop', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:128.0) Gecko/20100101 Firefox/128.0', '203.0.113.7' );
		list( $phone ) = $this->sign_in( 'phone' );

		$this->token = 'phone';
		$this->assertFalse( $this->approval->hold( 7 ) );
		$this->token = 'laptop';
		$this->assertSame( 7, $this->approval->hold( 7 ) );
		$this->assertArrayHasKey( $phone, $this->stored( 7 ) );
		$this->assertArrayHasKey( $laptop, $this->stored( 7 ) );
	}

	public function test_approving_clears_the_hold_and_remembers_the_device(): void {
		$this->sign_in( 'laptop', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:128.0) Gecko/20100101 Firefox/128.0', '203.0.113.7' );
		list( $phone, $handle ) = $this->sign_in( 'phone' );
		Actions\expectDone( 'axle_sessions_device_approved' )->once();

		$this->assertSame( 'approved', $this->approval->answer( 7, $handle, true ) );

		$this->assertArrayNotHasKey( Approval::PENDING, $this->stored( 7 )[ $phone ] );
	}

	public function test_denying_ends_the_session(): void {
		$this->sign_in( 'laptop', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:128.0) Gecko/20100101 Firefox/128.0', '203.0.113.7' );
		list( $phone, $handle ) = $this->sign_in( 'phone' );
		Actions\expectDone( 'axle_sessions_device_denied' )->once();

		$this->assertSame( 'denied', $this->approval->answer( 7, $handle, false ) );

		$this->assertArrayNotHasKey( $phone, $this->stored( 7 ) );
	}

	public function test_a_denied_device_is_still_new_next_time(): void {
		$this->sign_in( 'laptop', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:128.0) Gecko/20100101 Firefox/128.0', '203.0.113.7' );
		list( , $handle ) = $this->sign_in( 'phone' );
		$this->approval->answer( 7, $handle, false );

		list( $again ) = $this->sign_in( 'phone-again' );

		$this->assertArrayHasKey( Approval::PENDING, $this->stored( 7 )[ $again ] );
	}

	public function test_the_buttons_name_a_form_that_is_outside_the_profile_form(): void {
		$this->sign_in( 'laptop', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:128.0) Gecko/20100101 Firefox/128.0', '203.0.113.7' );
		list( , $handle ) = $this->sign_in( 'phone' );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'admin_url' )->justReturn( 'https://example.com/wp-admin/admin-post.php' );
		Functions\expect( 'wp_nonce_field' )->once()->with( 'axle_sessions_approval_' . $handle, '_wpnonce', true );

		ob_start();
		$this->approval->render_card( $this->users[7] );
		$card = (string) ob_get_clean();
		ob_start();
		$this->approval->render_forms();
		$forms = (string) ob_get_clean();

		$this->assertStringNotContainsString( '<form', $card );
		$this->assertSame( 2, substr_count( $card, 'form="axle-sessions-approval-1"' ) );
		$this->assertStringContainsString( 'id="axle-sessions-approval-1"', $forms );
		$this->assertStringContainsString( 'value="' . $handle . '"', $forms );
	}

	public function test_nobody_but_the_accounts_own_browser_may_answer(): void {
		$this->user( 8, 'bob' );
		$this->sign_in( 'laptop', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:128.0) Gecko/20100101 Firefox/128.0', '203.0.113.7' );
		list( $phone, $handle ) = $this->sign_in( 'phone' );

		$this->assertSame( 'gone', $this->approval->answer( 8, $handle, true ) );
		$this->assertArrayHasKey( Approval::PENDING, $this->stored( 7 )[ $phone ] );
	}

	public function test_a_hold_that_ran_out_ends_the_session(): void {
		$this->sign_in( 'laptop', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:128.0) Gecko/20100101 Firefox/128.0', '203.0.113.7' );
		list( $phone, $handle ) = $this->sign_in( 'phone' );
		$this->meta[7][ Sessions::META ][ $phone ][ Approval::PENDING ] = time() - 1;

		$this->assertSame( 'gone', $this->approval->answer( 7, $handle, true ) );
		$this->token = 'phone';
		$this->assertFalse( $this->approval->hold( 7 ) );
		$this->assertArrayNotHasKey( $phone, $this->stored( 7 ) );
	}

	public function test_the_hold_is_a_filter_and_the_wait_is_a_filter(): void {
		$this->sign_in( 'laptop', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:128.0) Gecko/20100101 Firefox/128.0', '203.0.113.7' );
		Filters\expectApplied( 'axle_sessions_approval_required' )->once()->andReturn( false );

		list( $phone ) = $this->sign_in( 'phone' );

		$this->assertArrayNotHasKey( Approval::PENDING, $this->stored( 7 )[ $phone ] );
		Filters\expectApplied( 'axle_sessions_approval_minutes' )->andReturn( 500 );
		$this->assertSame( 60, Approval::minutes() );
	}

	public function test_the_setting_off_holds_nothing(): void {
		$this->policies( array(), array( 'approve_device' => false, 'new_device_email' => true ) );
		$this->approval = new Approval( new Settings(), $this->store );
		$this->sign_in( 'laptop', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:128.0) Gecko/20100101 Firefox/128.0', '203.0.113.7' );

		list( $phone ) = $this->sign_in( 'phone' );

		$this->assertArrayNotHasKey( Approval::PENDING, $this->stored( 7 )[ $phone ] );
	}
}
