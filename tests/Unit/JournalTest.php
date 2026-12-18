<?php
/**
 * Tests for the list of changes each session made, and Put back.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\Journal;
use AryanX\Axle\Sessions\PutBack;
use AryanX\Axle\Sessions\Sessions;
use AryanX\Axle\Sessions\Settings;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/Stubs/app-passwords.php';

final class JournalTest extends SessionTestCase {

	private Sessions $sessions;

	private Journal $journal;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_get_current_user' )->justReturn( null );
		$this->sessions = new Sessions( new Settings() );
		$this->journal  = new Journal( $this->sessions );

		$this->user( 7, 'mallory', array( 'administrator' ) );
		$this->user( 8, 'bob', array( 'editor' ) );
		$this->current_user = 7;
		$this->token        = 'mallory-token';
		$this->session( 7, 'mallory-token' );
	}

	private function handle(): string {
		return $this->sessions->handle( 7, Sessions::verifier( 'mallory-token' ) );
	}

	public function test_an_email_change_is_listed_for_the_session_that_made_it(): void {
		$old             = new \WP_User( 8, 'bob', array( 'editor' ) );
		$old->user_email = 'old@example.com';
		$this->users[8]->user_email = 'new@evil.test';

		$this->journal->on_profile_update( 8, $old, array( 'user_email' => 'new@evil.test' ) );

		$entries = $this->journal->entries( 7, $this->handle() );
		$this->assertCount( 1, $entries );
		$this->assertSame( 'email', $entries[0]['type'] );
		$this->assertSame( 'old@example.com', $entries[0]['before'] );
		$this->assertSame( 'new@evil.test', $entries[0]['after'] );
		$this->assertSame( array(), $this->journal->entries( 7, '7-' . str_repeat( 'a', 24 ) ) );
	}

	public function test_a_request_without_a_browser_session_lists_nothing(): void {
		$this->token = '';

		$this->journal->on_option( 'admin_email', 'a@example.com', 'b@example.com' );

		$this->assertSame( array(), $this->journal->entries( 7 ) );
	}

	public function test_only_watched_options_that_changed_are_listed(): void {
		$this->journal->on_option( 'blogname', 'A', 'B' );
		$this->journal->on_option( 'default_role', 'subscriber', 'subscriber' );
		$this->journal->on_option( 'default_role', 'subscriber', 'administrator' );

		$entries = $this->journal->entries( 7 );
		$this->assertCount( 1, $entries );
		$this->assertSame( 'default_role', $entries[0]['object'] );
	}

	public function test_a_new_account_is_one_entry_not_two(): void {
		$this->journal->on_role( 8, 'editor', array() );
		$this->journal->on_user_register( 8 );

		$this->assertSame( array( 'user_added' ), array_column( $this->journal->entries( 7 ), 'type' ) );
	}

	public function test_turning_two_factor_off_is_listed_with_the_old_value(): void {
		$this->meta[8]['_two_factor_enabled_providers'] = array( 'Two_Factor_Totp' );

		$this->journal->on_user_meta( 1, 8, '_two_factor_enabled_providers', array() );
		$this->journal->on_user_meta( 1, 8, 'nickname', 'x' );

		$entries = $this->journal->entries( 7 );
		$this->assertCount( 1, $entries );
		$this->assertSame( array( 'Two_Factor_Totp' ), $entries[0]['before'] );
	}

	public function test_old_entries_expire_and_the_list_is_capped(): void {
		$this->journal->on_option( 'admin_email', 'a@example.com', 'b@example.com' );
		$this->meta[7][ Journal::META ][0]['time'] = time() - 31 * DAY_IN_SECONDS;

		$this->assertSame( array(), $this->journal->entries( 7 ) );
	}

	public function test_a_listed_change_is_announced(): void {
		Actions\expectDone( 'axle_sessions_journal_recorded' )->once();

		$this->journal->on_option( 'users_can_register', '0', '1' );
	}

	public function test_put_back_restores_an_option_and_does_not_list_itself(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->options['users_can_register'] = '1';
		$this->journal->on_option( 'users_can_register', '0', '1' );
		$id = $this->journal->entries( 7 )[0]['id'];
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->options[ $name ] = $value;
				$this->journal->on_option( $name, '1', $value );
				return true;
			}
		);

		$put = new PutBack( $this->journal );
		$this->assertTrue( $put->preview( 7, $id )['ok'] );
		$this->assertTrue( $put->apply( 7, $id ) );

		$this->assertSame( '0', $this->options['users_can_register'] );
		$this->assertCount( 1, $this->journal->entries( 7 ), 'Put back is not listed as a new change.' );
		$this->assertNotEmpty( $this->journal->entry( 7, $id )['done'] );
		$this->assertFalse( $put->preview( 7, $id )['ok'], 'It cannot be put back twice.' );
	}

	public function test_put_back_refuses_when_the_value_changed_again(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->options['default_role'] = 'editor';
		$this->journal->on_option( 'default_role', 'subscriber', 'administrator' );
		$id = $this->journal->entries( 7 )[0]['id'];

		$result = ( new PutBack( $this->journal ) )->apply( 7, $id );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'editor', $this->options['default_role'] );
	}

	public function test_put_back_needs_the_capability_for_that_account(): void {
		Functions\when( 'current_user_can' )->alias(
			static function ( $cap ) {
				return 'edit_user' !== $cap;
			}
		);
		$old             = new \WP_User( 8, 'bob', array( 'editor' ) );
		$old->user_email = 'old@example.com';
		$this->users[8]->user_email = 'new@evil.test';
		$this->journal->on_profile_update( 8, $old, array( 'user_email' => 'new@evil.test' ) );

		$preview = ( new PutBack( $this->journal ) )->preview( 7, $this->journal->entries( 7 )[0]['id'] );

		$this->assertFalse( $preview['ok'] );
	}

	public function test_an_application_password_is_revoked_into_the_vault(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		\WP_Application_Passwords::$store = array(
			8 => array(
				array(
					'uuid'      => 'u-1',
					'app_id'    => '',
					'name'      => 'Backdoor',
					'password'  => 'hash',
					'created'   => 1,
					'last_used' => null,
					'last_ip'   => null,
				),
			),
		);
		$this->journal->on_app_password( 8, \WP_Application_Passwords::$store[8][0] );
		$id = $this->journal->entries( 7 )[0]['id'];

		$this->assertTrue( ( new PutBack( $this->journal ) )->apply( 7, $id ) );

		$this->assertSame( array(), \WP_Application_Passwords::$store[8] );
		$this->assertSame( 'Backdoor', \AryanX\Axle\Sessions\AppPasswordVault::entries( 8 )[0]['name'] );
	}

	public function test_a_new_account_with_content_is_not_deleted_here(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_posts' )->justReturn( array( 5 ) );
		$this->journal->on_user_register( 8 );

		$preview = ( new PutBack( $this->journal ) )->preview( 7, $this->journal->entries( 7 )[0]['id'] );

		$this->assertFalse( $preview['ok'] );
	}
}
