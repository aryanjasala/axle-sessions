<?php
/**
 * Tests for putting a role back.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\Journal;
use AryanX\Axle\Sessions\PutBack;
use AryanX\Axle\Sessions\Sessions;
use AryanX\Axle\Sessions\Settings;
use Brain\Monkey\Functions;

final class PutBackRoleTest extends SessionTestCase {

	private Journal $journal;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_get_current_user' )->justReturn( null );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_roles' )->justReturn(
			new class() {
				public function is_role( $role ) {
					return in_array( $role, array( 'administrator', 'editor' ), true );
				}
			}
		);
		$sessions      = new Sessions( new Settings() );
		$this->journal = new Journal( $sessions );
		$this->user( 7, 'mallory', array( 'administrator' ) );
		$this->user( 8, 'bob', array( 'administrator' ) );
		$this->current_user = 7;
		$this->token        = 'mallory-token';
		$this->session( 7, 'mallory-token' );
		$this->journal->on_role( 8, 'administrator', array( 'editor' ) );
	}

	public function test_a_role_the_person_may_assign_can_be_put_back(): void {
		Functions\when( 'get_editable_roles' )->justReturn(
			array(
				'editor' => array(),
			)
		);

		$preview = ( new PutBack( $this->journal ) )->preview( 7, $this->journal->entries( 7 )[0]['id'] );

		$this->assertTrue( $preview['ok'] );
	}

	public function test_a_role_the_person_may_not_assign_is_refused(): void {
		Functions\when( 'get_editable_roles' )->justReturn( array() );
		$id = $this->journal->entries( 7 )[0]['id'];

		$put = new PutBack( $this->journal );

		$this->assertFalse( $put->preview( 7, $id )['ok'] );
		$this->assertInstanceOf( \WP_Error::class, $put->apply( 7, $id ) );
		$this->assertSame( array( 'administrator' ), $this->users[8]->roles );
	}
}
