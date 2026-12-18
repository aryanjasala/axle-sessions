<?php
/**
 * Tests for the wording and choices on the screens: sign out notices, the
 * question before a sign out everywhere, core's sessions row and Site Health.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\Admin\ProfileSessions;
use AryanX\Axle\Sessions\Admin\SessionsPage;
use AryanX\Axle\Sessions\Health\SiteHealth;
use AryanX\Axle\Sessions\Sessions;
use AryanX\Axle\Sessions\Settings;
use AryanX\Axle\Sessions\SharedLogins;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class ScreensTest extends SessionTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'current_user_can' )->justReturn( true );
	}

	public function test_signing_one_user_out_names_them_in_the_notice(): void {
		Filters\expectApplied( 'axle_sessions_notice' )->once()->with( 'alice was signed out of 6 sessions.', 'signed_out_user', 6, 'alice' )->andReturnFirstArg();

		$this->assertSame( 'alice was signed out of 6 sessions.', ProfileSessions::message( 'signed_out_user', 6, 'alice' ) );
	}

	public function test_notice_numbers_use_the_site_format_and_the_filter_can_change_them(): void {
		$this->assertSame( '2,002 sessions signed out.', ProfileSessions::message( 'bulk', 2002 ) );
		$this->assertSame( '', ProfileSessions::message( 'unknown', 1 ) );

		Filters\expectApplied( 'axle_sessions_notice' )->once()->andReturn( 'Done.' );
		$this->assertSame( 'Done.', ProfileSessions::message( 'revoked', 1 ) );
	}

	/**
	 * Prints the result notice for a query string, on a screen.
	 *
	 * @param string $screen Screen ID, or empty for none.
	 * @param array  $query  $_GET values.
	 * @return string
	 */
	private function notice_on( string $screen, array $query ): string {
		Functions\when( 'get_current_screen' )->justReturn( '' === $screen ? null : new \WP_Screen( $screen ) );
		Functions\when( 'number_format_i18n' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_key' )->alias( 'strtolower' );
		Functions\when( 'absint' )->alias( 'intval' );
		$_GET = $query;
		$settings = new Settings();
		$sessions = new Sessions( $settings );
		$page     = $this->profile( $settings, $sessions, new SharedLogins( $settings, $sessions ) );

		ob_start();
		$page->notice();
		$html = (string) ob_get_clean();
		$_GET = array();

		return $html;
	}

	public function test_the_result_notice_only_shows_on_the_plugins_own_screens(): void {
		$query = array(
			'axle_sessions_message' => 'bulk',
			'axle_sessions_count'   => '3',
		);

		foreach ( array( 'profile', 'user-edit', 'users_page_user-sessions', 'users_page_user-sessions-network', 'profile-network' ) as $id ) {
			$this->assertStringContainsString( '3 sessions signed out.', $this->notice_on( $id, $query ), $id );
		}
		foreach ( array( 'dashboard', 'plugins', 'users', 'options-general', '' ) as $id ) {
			$this->assertSame( '', $this->notice_on( $id, $query ), $id );
		}
		$this->assertStringContainsString( 'is-dismissible', $this->notice_on( 'profile', $query ) );
	}

	public function test_a_made_up_address_does_not_reveal_a_user_name(): void {
		$this->user( 1, 'admin' );
		$this->user( 7, 'alice' );
		$this->current_user = 1;
		$query              = array(
			'axle_sessions_message' => 'signed_out_user',
			'axle_sessions_count'   => '2',
			'axle_sessions_user'    => '7',
		);

		Functions\when( 'current_user_can' )->justReturn( false );
		$this->assertStringNotContainsString( 'alice', $this->notice_on( 'profile', $query ) );

		Functions\when( 'current_user_can' )->justReturn( true );
		$this->assertStringContainsString( 'alice was signed out of 2 sessions.', $this->notice_on( 'profile', $query ) );
	}

	public function test_the_question_says_this_browser_stays_unless_you_choose_otherwise(): void {
		$this->user( 1, 'admin', array( 'administrator' ) );
		Filters\expectApplied( 'axle_sessions_confirm_message' )->once()->with( \Mockery::type( 'string' ), array( 1 ), 3, true )->andReturnFirstArg();

		$message = SessionsPage::confirm_message( array( 1 ), 3, true );

		$this->assertStringContainsString( 'this browser included', $message );
		$this->assertStringContainsString( 'Sign out everywhere else keeps you signed in here', $message );
		$this->assertStringContainsString( 'also signs out this browser', $message );
	}

	public function test_the_question_about_someone_else_names_them_and_counts_their_devices(): void {
		$this->user( 7, 'alice' );

		$this->assertSame( 'alice is signed in on 2 devices. Each one is signed out the next time it loads a page.', SessionsPage::confirm_message( array( 7 ), 2, false ) );
		$this->assertStringContainsString( 'You are one of them', SessionsPage::confirm_message( array( 1, 7 ), 5, true ) );

		Filters\expectApplied( 'axle_sessions_confirm_message' )->once()->andReturn( ' ' );
		$this->assertStringStartsWith( 'alice is signed in', SessionsPage::confirm_message( array( 7 ), 2, false ) );
	}

	public function test_users_of_reads_each_user_once_from_the_handles(): void {
		$this->assertSame( array( 7, 9 ), SessionsPage::users_of( array( '7-aaa', '9-bbb', '7-ccc', 'junk' ) ) );
	}

	public function test_core_sessions_row_is_hidden_only_where_the_table_shows(): void {
		$this->current_user = 1;
		$this->user( 1, 'admin', array( 'administrator' ) );
		$settings = new Settings();
		$sessions = new Sessions( $settings );
		$profile  = $this->profile( $settings, $sessions, new SharedLogins( $settings, $sessions ) );

		Filters\expectApplied( 'axle_sessions_hide_core_sessions' )->once()->with( true, 1 )->andReturn( true );
		$this->assertTrue( $profile->hides_core_row( 1 ) );
		$this->assertFalse( $profile->hides_core_row( 0 ) );

		Filters\expectApplied( 'session_token_manager' )->andReturn( 'Some_Other_Store' );
		$this->assertFalse( $profile->hides_core_row( 1 ) );
	}

	public function test_site_health_title_matches_what_it_describes(): void {
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'admin_url' )->alias(
			static function ( $path = '' ) {
				return 'http://example.org/wp-admin/' . $path;
			}
		);
		Functions\when( 'add_query_arg' )->justReturn( 'http://example.org/wp-admin/options-general.php?page=axle-sessions' );
		$settings = new Settings();
		$result   = ( new SiteHealth( $settings, new Sessions( $settings ) ) )->run();

		$this->assertSame( 'recommended', $result['status'] );
		$this->assertSame( 'Administrator sessions have no idle timeout or session limit', $result['label'] );
		$this->assertStringContainsString( 'stays signed in until it expires', $result['description'] );
	}

	public function test_site_health_counts_sessions_and_users_each_with_its_own_plural(): void {
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'admin_url' )->alias(
			static function ( $path = '' ) {
				return 'http://example.org/wp-admin/' . $path;
			}
		);
		Functions\when( 'add_query_arg' )->justReturn( 'http://example.org/wp-admin/users.php?page=user-sessions' );
		$this->policies( array( 'administrator' => array( 'idle_minutes' => 30 ) ) );
		$this->user( 7, 'alice' );
		$this->session( 7, 'one' );
		$settings = new Settings();
		$health   = new SiteHealth( $settings, new Sessions( $settings ) );

		\WP_User_Query::$queue = array( array( 7 ) );
		$this->assertStringContainsString( '1 active session across 1 user.', $health->run()['description'] );

		$this->session( 7, 'two' );
		$this->user( 8, 'bob' );
		$this->session( 8, 'three' );
		\WP_User_Query::$queue = array( array( 7, 8 ) );
		$this->assertStringContainsString( '3 active sessions across 2 users.', $health->run()['description'] );
	}
}
