<?php
/**
 * Tests for finding and erasing the changes made to an account by someone else.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\Journal;
use AryanX\Axle\Sessions\Sessions;
use AryanX\Axle\Sessions\Settings;
use Brain\Monkey\Functions;

final class JournalAboutTest extends SessionTestCase {

	private Journal $journal;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_get_current_user' )->justReturn( null );
		$this->journal = new Journal( new Sessions( new Settings() ) );
		$this->user( 7, 'mallory', array( 'administrator' ) );
		$this->user( 8, 'bob', array( 'editor' ) );
		$this->user( 9, 'carol', array( 'editor' ) );
		$this->current_user = 7;
		$this->token        = 'mallory-token';
		$this->session( 7, 'mallory-token' );
		Functions\when( 'get_users' )->alias(
			function () {
				return array_keys( array_filter( $this->meta, static fn( $meta ) => isset( $meta[ Journal::META ] ) ) );
			}
		);

		$old             = new \WP_User( 8, 'bob', array( 'editor' ) );
		$old->user_email = 'old@example.com';
		$this->users[8]->user_email = 'new@example.com';
		$this->journal->on_profile_update( 8, $old, array( 'user_email' => 'new@example.com' ) );
		$this->journal->on_option( 'users_can_register', '0', '1' );
	}

	public function test_a_change_made_to_an_account_is_found_through_the_account_that_made_it(): void {
		$about = $this->journal->about( 8 );

		$this->assertCount( 1, $about );
		$this->assertSame( 'old@example.com', $about[0]['before'] );
		$this->assertSame( 7, $about[0]['actor'] );
		$this->assertSame( array(), $this->journal->about( 9 ) );
	}

	public function test_forgetting_removes_only_the_changes_about_that_account(): void {
		$this->assertTrue( $this->journal->forget_about( 8 ) );

		$this->assertSame( array( 'option' ), array_column( $this->journal->entries( 7 ), 'type' ) );
		$this->assertFalse( $this->journal->forget_about( 8 ) );
	}

	public function test_an_account_does_not_count_its_own_changes_as_changes_about_it(): void {
		$this->assertSame( array(), $this->journal->about( 7 ) );
	}
}
