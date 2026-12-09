<?php
/**
 * Tests for "This wasn't me" in core's "Application Password Created" email.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\NotMe;
use AryanX\Axle\Sessions\Sessions;
use AryanX\Axle\Sessions\Settings;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/Stubs/app-passwords.php';

final class AppPasswordNotMeTest extends SessionTestCase {

	/**
	 * Core's message, as WordPress 7.2 builds it before the filter.
	 */
	private const CORE_MESSAGE = 'Hi ###USERNAME###,

A new application password was added to your account on ###SITENAME###. This password allows access to your account via the REST API.

If you did not expect this, please contact the Site Administrator at
###ADMIN_EMAIL###

Application password name: ###APPLICATION_PASSWORD_NAME###
Site: ###SITEURL###

You can manage your application passwords in your account settings.

This email has been sent to ###EMAIL###

Regards,
All at ###SITENAME###
###SITEURL###';

	/**
	 * Emails handed to wp_mail().
	 *
	 * @var array[]
	 */
	private array $sent = array();

	/**
	 * Users whose password was set.
	 *
	 * @var int[]
	 */
	private array $passwords = array();

	private Sessions $store;

	protected function setUp(): void {
		parent::setUp();
		$this->sent                         = array();
		$this->passwords                    = array();
		$this->store                        = new Sessions( new Settings() );
		\WP_Application_Passwords::$store = array();

		Functions\when( 'wp_mail' )->alias(
			function ( $to, $subject, $message ) {
				$this->sent[] = compact( 'to', 'subject', 'message' );
				return true;
			}
		);
		Functions\when( 'wp_set_password' )->alias(
			function ( $password, $user_id ) {
				$this->passwords[] = (int) $user_id;
			}
		);
		Functions\when( 'get_bloginfo' )->justReturn( 'Example Shop' );
		Functions\when( 'wp_specialchars_decode' )->returnArg();
		Functions\when( 'wp_date' )->alias(
			static function ( $format, $time ) {
				return gmdate( 'Y-m-d H:i', (int) $time );
			}
		);
		Functions\when( 'sanitize_email' )->returnArg();
		Functions\when( 'network_site_url' )->alias(
			static function ( $path = '' ) {
				return 'https://example.com/' . ltrim( (string) $path, '/' );
			}
		);
		Functions\when( 'add_query_arg' )->alias(
			static function ( $args, $url ) {
				if ( ! is_array( $args ) ) {
					$args = array( $args => $url );
					$url  = func_get_arg( 2 );
				}
				return $url . '?' . http_build_query( $args );
			}
		);
		Functions\when( 'admin_url' )->alias(
			static function ( $path = '' ) {
				return 'https://example.com/wp-admin/' . $path;
			}
		);
		Functions\when( 'wp_login_url' )->justReturn( 'https://example.com/wp-login.php' );
		Functions\when( 'wp_lostpassword_url' )->justReturn( 'https://example.com/wp-login.php?action=lostpassword' );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce' );
		// Not signed in with an application password, unless a test says so.
		Functions\when( 'rest_get_authenticated_app_password' )->justReturn( null );
		$this->options['admin_email'] = 'owner@example.com';
		$this->options['date_format'] = 'Y-m-d';
		$this->options['time_format'] = 'H:i';

		$this->user( 7, 'alice' );
		$this->user( 1, 'admin', array( 'administrator' ) );
	}

	protected function tearDown(): void {
		\WP_Application_Passwords::$store = array();
		parent::tearDown();
	}

	private function not_me(): NotMe {
		return new NotMe( new Settings(), $this->store );
	}

	/**
	 * Adds an application password to Alice's account, as core stores it.
	 *
	 * @param string $uuid      UUID.
	 * @param string $name      Name.
	 * @param int    $last_used Last used, or 0.
	 * @return array The item core passes to its email filter.
	 */
	private function key( string $uuid, string $name, int $last_used = 0 ): array {
		$item                                  = array(
			'uuid'      => $uuid,
			'app_id'    => '',
			'name'      => $name,
			'password'  => '$generic$hash',
			'created'   => time() - 30,
			'last_used' => $last_used ? $last_used : null,
			'last_ip'   => $last_used ? '198.51.100.9' : null,
		);
		\WP_Application_Passwords::$store[7][] = $item;

		return $item;
	}

	/**
	 * Runs core's filter as WordPress 7.2 would, and returns the message and the key in it.
	 *
	 * @param array $item The new application password.
	 * @return array{0: string, 1: string} Message and key ("<user>.<token>"), or an empty key when there is no link.
	 */
	private function email_for( array $item ): array {
		$email = $this->not_me()->add_to_app_password_email(
			array(
				'to'      => 'alice@example.com',
				'subject' => '[%s] Application Password Created',
				'message' => self::CORE_MESSAGE,
				'headers' => '',
			),
			$this->users[7],
			$item
		);
		preg_match( '/axle_sessions_key=([0-9]+\.[0-9a-f]+)/', $email['message'], $match );

		return array( $email['message'], $match[1] ?? '' );
	}

	/**
	 * Alice is signed in on her laptop and makes the key there.
	 *
	 * @return string The laptop's handle.
	 */
	private function from_her_laptop(): string {
		$verifier           = $this->session( 7, 'laptop' );
		$this->current_user = 7;
		$this->token        = 'laptop';

		return $this->store->handle( 7, $verifier );
	}

	public function test_the_email_gets_the_link_after_the_line_about_the_administrator(): void {
		$this->from_her_laptop();
		list( $message, $key ) = $this->email_for( $this->key( 'k1', 'Deploy' ) );

		$this->assertNotSame( '', $key );
		$this->assertStringContainsString( "###ADMIN_EMAIL###\n\nIf you did not add it, open this link. It revokes this application password, signs out the browser it was added from and tells a site administrator.", $message );
		$this->assertStringContainsString( 'wp-login.php?action=axle_sessions_not_me&axle_sessions_key=7.', $message );
		$this->assertStringContainsString( "\n\nApplication password name: ###APPLICATION_PASSWORD_NAME###", $message, 'Core\'s own lines stay, with their placeholders.' );
		$this->assertStringEndsWith( "All at ###SITENAME###\n###SITEURL###", $message );

		$stored = array_values( $this->meta[7][ NotMe::META ] );
		$this->assertSame( 'app_password', $stored[0]['kind'] );
		$this->assertSame( 'k1', $stored[0]['uuid'] );
		$this->assertSame( 'session', $stored[0]['via'] );
		$this->assertStringNotContainsString( substr( $key, 2 ), (string) wp_json_encode( $stored ), 'Only a hash of the token is stored.' );
	}

	public function test_a_message_changed_by_another_plugin_gets_the_link_at_the_end(): void {
		$email = $this->not_me()->add_to_app_password_email(
			array(
				'to'      => 'alice@example.com',
				'subject' => 'x',
				'message' => 'A short note.',
				'headers' => '',
			),
			$this->users[7],
			$this->key( 'k1', 'Deploy' )
		);

		$this->assertStringStartsWith( "A short note.\n\nIf you did not add it, open this link. It revokes this application password and tells a site administrator.", $email['message'] );
	}

	public function test_no_link_when_the_feature_is_off_or_the_input_is_not_what_core_sends(): void {
		$item = $this->key( 'k1', 'Deploy' );

		$this->policies( array(), array( 'not_me' => false ) );
		$this->assertSame( array( self::CORE_MESSAGE, '' ), $this->email_for( $item ) );

		$this->policies( array() );
		Filters\expectApplied( 'axle_sessions_app_password_not_me_enabled' )->once()->with( true, $this->users[7], $item )->andReturn( false );
		$this->assertSame( array( self::CORE_MESSAGE, '' ), $this->email_for( $item ) );

		$not_me = $this->not_me();
		$this->assertSame( 'not an array', $not_me->add_to_app_password_email( 'not an array', $this->users[7], $item ) );
		$email = array( 'message' => 'x' );
		$this->assertSame( $email, $not_me->add_to_app_password_email( $email, null, $item ) );
		$this->assertSame( $email, $not_me->add_to_app_password_email( $email, $this->users[7], array( 'name' => 'No uuid' ) ) );
		$this->assertArrayNotHasKey( NotMe::META, $this->meta[7] ?? array() );
	}

	public function test_it_tells_where_the_key_was_made_from(): void {
		$not_me = $this->not_me();

		$this->assertSame( 'other', $not_me->app_password_origin( $this->users[7] )['via'], 'No one signed in: WP-CLI or code.' );

		$this->current_user = 1;
		$origin             = $not_me->app_password_origin( $this->users[7] );
		$this->assertSame( 'admin', $origin['via'] );
		$this->assertSame( 1, $origin['by'] );
		$this->assertSame( '', $origin['handle'], 'Never the administrator\'s own session.' );

		$this->current_user = 7;
		$this->assertSame( 'other', $not_me->app_password_origin( $this->users[7] )['via'], 'Signed in, but no stored session to sign out.' );

		$handle = $this->from_her_laptop();
		$origin = $not_me->app_password_origin( $this->users[7] );
		$this->assertSame( 'session', $origin['via'] );
		$this->assertSame( $handle, $origin['handle'] );
		$this->assertSame( 'Firefox on Windows', $origin['device'] );
		$this->assertSame( '203.0.113.7', $origin['ip'] );

		$this->key( 'k0', 'Old integration' );
		Functions\when( 'rest_get_authenticated_app_password' )->justReturn( 'k0' );
		$origin = $not_me->app_password_origin( $this->users[7] );
		$this->assertSame( 'app_password', $origin['via'], 'A request signed in with a key, even with a cookie too.' );
		$this->assertSame( 'Old integration', $origin['from'] );
		$this->assertSame( '', $origin['handle'] );
	}

	public function test_made_in_her_session_it_revokes_the_key_signs_out_that_browser_and_tells_the_admin(): void {
		$handle = $this->from_her_laptop();
		$this->session( 7, 'phone' );
		$this->key( 'k0', 'Backup' );
		list( , $key ) = $this->email_for( $this->key( 'k1', 'Deploy' ) );
		$this->current_user = 0;
		$this->token        = '';
		$revoked            = array();
		Actions\expectDone( 'axle_sessions_app_passwords_revoked' )->once()->whenHappen(
			static function ( $user_id, $rows, $context ) use ( &$revoked ) {
				$revoked = compact( 'user_id', 'rows', 'context' );
			}
		);
		Actions\expectDone( 'axle_sessions_not_me_reported' )->once();
		$not_me = $this->not_me();

		$report = $not_me->redeem( $not_me->lookup( $key ) );

		$this->assertSame( array( 'k0' ), array_column( \WP_Application_Passwords::$store[7], 'uuid' ), 'Only that key.' );
		$this->assertSame( 7, $revoked['user_id'] );
		$this->assertSame( 'not_me', $revoked['context'] );
		$this->assertSame( 'k1', $revoked['rows'][0]['uuid'] );
		$this->assertArrayNotHasKey( 'password', $revoked['rows'][0] );
		$this->assertNull( $this->store->find( $handle ), 'The laptop is signed out.' );
		$this->assertCount( 1, $this->stored( 7 ), 'The phone is not.' );
		$this->assertSame( array(), $this->passwords, 'The password is left alone.' );

		$this->assertSame( 'app_password', $report['kind'] );
		$this->assertSame( 'key', $report['scope'] );
		$this->assertSame( 1, $report['ended'] );
		$this->assertSame( 'Deploy', $report['key'] );
		$this->assertSame( array( 'Deploy' ), array_column( $report['app_passwords'], 'name' ) );
		$this->assertSame( 'session', $report['via'] );
		$this->assertCount( 1, $not_me->events( 7 ) );

		$this->assertCount( 1, $this->sent, 'Only the administrators: no reset email.' );
		$this->assertSame( array( 'owner@example.com' ), $this->sent[0]['to'] );
		$this->assertStringContainsString( 'said a new application password on the account was not theirs', $this->sent[0]['message'] );
		$this->assertStringContainsString( 'Application password: Deploy', $this->sent[0]['message'] );
		$this->assertStringContainsString( 'In a signed-in browser of the account: Firefox on Windows, from 203.0.113.7. That browser was signed out.', $this->sent[0]['message'] );
		$this->assertStringContainsString( 'It was revoked.', $this->sent[0]['message'] );

		$this->assertNull( $not_me->lookup( $key ), 'The link works once.' );
	}

	public function test_made_by_an_administrator_for_her_it_only_revokes_and_reports(): void {
		$this->session( 1, 'admin-desk' );
		$this->session( 7, 'laptop' );
		$this->current_user = 1;
		$this->token        = 'admin-desk';
		list( $message, $key ) = $this->email_for( $this->key( 'k1', 'Integration' ) );
		$this->assertStringContainsString( 'It revokes this application password and tells a site administrator.', $message );
		$this->current_user = 0;
		$this->token        = '';
		$not_me             = $this->not_me();

		$report = $not_me->redeem( $not_me->lookup( $key ) );

		$this->assertSame( array(), \WP_Application_Passwords::$store[7] );
		$this->assertCount( 1, $this->stored( 1 ), 'The administrator stays signed in.' );
		$this->assertCount( 1, $this->stored( 7 ), 'And so does she.' );
		$this->assertSame( array(), $this->passwords );
		$this->assertSame( 0, $report['ended'] );
		$this->assertSame( 'admin', $report['via'] );
		$this->assertSame( 1, $report['by'] );
		$this->assertStringContainsString( 'By another account: admin. That account was not signed out.', $this->sent[0]['message'] );
	}

	public function test_made_with_another_key_or_without_a_browser_it_only_revokes_and_names_the_other_key(): void {
		$this->current_user = 7;
		$this->key( 'k0', 'Old integration' );
		Functions\when( 'rest_get_authenticated_app_password' )->justReturn( 'k0' );
		list( , $key ) = $this->email_for( $this->key( 'k1', 'Made over REST' ) );
		$this->current_user = 0;
		$not_me             = $this->not_me();

		$report = $not_me->redeem( $not_me->lookup( $key ) );

		$this->assertSame( array( 'k0' ), array_column( \WP_Application_Passwords::$store[7], 'uuid' ) );
		$this->assertSame( 0, $report['ended'] );
		$this->assertStringContainsString( 'With another application password of the account, "Old integration". That one still works.', $this->sent[0]['message'] );

		Functions\when( 'rest_get_authenticated_app_password' )->justReturn( '' );
		list( , $key ) = $this->email_for( $this->key( 'k2', 'From WP-CLI' ) );
		$not_me->redeem( $not_me->lookup( $key ) );
		$this->assertStringContainsString( 'Without a signed-in browser, such as WP-CLI', $this->sent[1]['message'] );
	}

	public function test_a_key_removed_before_the_button_is_reported_and_its_browser_still_signed_out(): void {
		$handle        = $this->from_her_laptop();
		list( , $key ) = $this->email_for( $this->key( 'k1', 'Deploy' ) );
		\WP_Application_Passwords::$store[7] = array();
		$this->current_user                  = 0;
		Actions\expectDone( 'axle_sessions_app_passwords_revoked' )->never();
		$not_me = $this->not_me();

		$report = $not_me->redeem( $not_me->lookup( $key ) );

		$this->assertSame( array(), $report['app_passwords'] );
		$this->assertSame( 1, $report['ended'] );
		$this->assertNull( $this->store->find( $handle ) );
		$this->assertStringContainsString( 'It had already been removed.', $this->sent[0]['message'] );
		$this->assertSame( 'Thank you for telling us', $not_me->app_password_done( $report )['title'] );
	}

	public function test_the_confirm_page_says_what_will_happen_and_changes_nothing(): void {
		$this->from_her_laptop();
		$item          = $this->key( 'k1', 'Deploy', time() - 3600 );
		list( , $key ) = $this->email_for( $item );
		$this->current_user = 0;
		$not_me             = $this->not_me();

		$page         = $not_me->app_password_confirm( $not_me->lookup( $key ), $key );
		$page['body'] = html_entity_decode( $page['body'], ENT_QUOTES );

		$this->assertSame( 'Did you add this application password?', $page['title'] );
		$this->assertStringContainsString( 'An application password named "Deploy" was added to an account on Example Shop on ' . gmdate( 'Y-m-d H:i', $item['created'] ), html_entity_decode( $page['message'], ENT_QUOTES ) );
		$this->assertStringContainsString( 'The application password "Deploy" is revoked.', $page['body'] );
		$this->assertStringContainsString( 'The browser it was added from is signed out: Firefox on Windows.', $page['body'] );
		$this->assertStringContainsString( 'It was last used on ' . gmdate( 'Y-m-d H:i', time() - 3600 ) . ' from 198.51.100.9.', $page['body'] );
		$this->assertStringContainsString( 'Your password is not changed.', $page['body'] );
		$this->assertStringContainsString( 'This wasn\'t me, revoke it', $page['body'] );
		$this->assertStringContainsString( 'name="axle_sessions_key" value="' . $key . '"', $page['body'] );
		$this->assertStringNotContainsString( 'alice', $page['body'] . $page['message'], 'The page does not name the account.' );

		$this->assertCount( 1, \WP_Application_Passwords::$store[7], 'Showing it changed nothing.' );
		$this->assertCount( 1, $this->stored( 7 ) );
		$this->assertNotNull( $not_me->lookup( $key ) );
	}

	public function test_the_confirm_page_for_a_key_an_administrator_made(): void {
		$this->current_user = 1;
		list( , $key )      = $this->email_for( $this->key( 'k1', 'Integration' ) );
		$this->current_user = 0;
		$not_me             = $this->not_me();

		$body = $not_me->app_password_confirm( $not_me->lookup( $key ), $key )['body'];

		$this->assertStringContainsString( 'It was added by another account on this site, so nobody is signed out.', $body );
		$this->assertStringContainsString( 'It has not been used yet.', $body );
		$this->assertStringNotContainsString( 'The browser it was added from is signed out', $body );
	}

	public function test_the_done_page_points_to_a_new_password(): void {
		$page = $this->not_me()->app_password_done(
			array(
				'key'           => 'Deploy',
				'ended'         => 1,
				'app_passwords' => array( array( 'name' => 'Deploy' ) ),
			)
		);

		$this->assertSame( 'The application password is revoked', $page['title'] );
		$this->assertStringContainsString( 'Done. The application password "Deploy" was revoked', html_entity_decode( $page['message'], ENT_QUOTES ) );
		$this->assertStringContainsString( 'The browser it was added from was signed out.', $page['body'] );
		$this->assertSame( 'https://example.com/wp-login.php?action=lostpassword', $page['links'][0][0] );
	}

	public function test_links_for_removed_keys_go_first_and_the_cap_is_filterable(): void {
		$this->from_her_laptop();
		list( , $gone ) = $this->email_for( $this->key( 'gone', 'Removed later' ) );
		\WP_Application_Passwords::$store[7] = array();
		$keys                                = array();
		for ( $i = 1; $i <= 5; $i++ ) {
			list( , $keys[ $i ] ) = $this->email_for( $this->key( "k{$i}", "Key {$i}" ) );
		}
		$not_me = $this->not_me();

		$this->assertNull( $not_me->lookup( $gone ), 'Its key was gone, so its link made room.' );
		foreach ( $keys as $key ) {
			$this->assertNotNull( $not_me->lookup( $key ) );
		}

		Filters\expectApplied( 'axle_sessions_not_me_max_links' )->andReturn( 2 );
		$this->email_for( $this->key( 'k6', 'Key 6' ) );
		$this->assertCount( 2, $this->meta[7][ NotMe::META ] );
	}

	public function test_sign_in_links_and_key_links_live_side_by_side(): void {
		$handle  = $this->from_her_laptop();
		$session = $this->store->find( $handle );
		$not_me  = $this->not_me();
		$link    = $not_me->create_link( $this->users[7], $session['session'] + array( 'handle' => $handle ) );
		preg_match( '/axle_sessions_key=([0-9]+\.[0-9a-f]+)/', $link, $sign_in );
		list( , $key ) = $this->email_for( $this->key( 'k1', 'Deploy' ) );

		$this->assertSame( 'sign_in', NotMe::kind( $not_me->lookup( $sign_in[1] )['link'] ) );
		$this->assertSame( 'app_password', NotMe::kind( $not_me->lookup( $key )['link'] ) );
		$this->assertSame( 'sign_in', NotMe::kind( array( 'handle' => 'x' ) ), 'Links and reports from before have no kind.' );
	}

	public function test_the_filter_is_added_and_older_wordpress_simply_never_runs_it(): void {
		$not_me = $this->not_me();

		$not_me->register();

		$this->assertNotFalse( has_filter( 'wp_application_password_created_email', array( $not_me, 'add_to_app_password_email' ) ) );
		$this->assertFalse( has_action( 'wp_create_application_password', array( $not_me, 'add_to_app_password_email' ) ), 'Nothing is stored when a key is made, only when core builds its email.' );
	}
}
