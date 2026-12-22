<?php
/**
 * Tests for the account check.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\AccountCheck;
use AryanX\Axle\Sessions\Sessions;
use AryanX\Axle\Sessions\Settings;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/Stubs/app-passwords.php';

final class AccountCheckTest extends SessionTestCase {

	private AccountCheck $check;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'user_can' )->alias(
			static function ( $user ) {
				return in_array( 'administrator', $user->roles, true );
			}
		);
		Functions\when( 'human_time_diff' )->justReturn( '4 months' );
		$this->check        = new AccountCheck( new Sessions( new Settings() ) );
		$this->current_user = 1;
		$this->user( 1, 'admin', array( 'administrator' ) );
		$this->user( 7, 'alice', array( 'editor' ) );
		$this->user( 8, 'carol', array( 'administrator' ) );
	}

	private function key( string $uuid, int $created, ?int $used, ?string $ip ): array {
		return array(
			'uuid'      => $uuid,
			'app_id'    => '',
			'name'      => 'Key ' . $uuid,
			'password'  => 'hash',
			'created'   => $created,
			'last_used' => $used,
			'last_ip'   => $ip,
		);
	}

	private function types( int $user_id ): array {
		return array_column( $this->check->for_user( $user_id ), 'type', 'id' );
	}

	public function test_a_key_never_used_or_unused_for_months_is_listed_and_a_fresh_one_is_not(): void {
		\WP_Application_Passwords::$store = array(
			7 => array(
				$this->key( 'never', time() - 200 * DAY_IN_SECONDS, null, null ),
				$this->key( 'old', time() - 300 * DAY_IN_SECONDS, time() - 120 * DAY_IN_SECONDS, null ),
				$this->key( 'new', time() - DAY_IN_SECONDS, null, null ),
				$this->key( 'used', time() - 300 * DAY_IN_SECONDS, time() - DAY_IN_SECONDS, null ),
			),
		);

		$this->assertSame(
			array(
				'never' => AccountCheck::KEY_UNUSED,
				'old'   => AccountCheck::KEY_UNUSED,
			),
			$this->types( 7 )
		);
	}

	public function test_a_key_used_from_a_network_no_session_used_is_listed(): void {
		$this->session( 7, 'laptop', array( 'ip' => '203.0.113.7' ) );
		\WP_Application_Passwords::$store = array(
			7 => array(
				$this->key( 'same', time() - DAY_IN_SECONDS, time() - 60, '203.0.113.99' ),
				$this->key( 'other', time() - DAY_IN_SECONDS, time() - 60, '198.51.100.4' ),
			),
		);

		$this->assertSame( array( 'other' => AccountCheck::KEY_OTHER_ADDRESS ), $this->types( 7 ) );
	}

	public function test_without_sessions_there_is_nothing_to_compare_a_key_address_with(): void {
		\WP_Application_Passwords::$store = array(
			7 => array( $this->key( 'other', time() - DAY_IN_SECONDS, time() - 60, '198.51.100.4' ) ),
		);

		$this->assertSame( array(), $this->types( 7 ) );
	}

	public function test_an_administrator_on_two_networks_is_listed_and_an_editor_is_not(): void {
		$this->session( 8, 'one', array( 'ip' => '203.0.113.7' ) );
		$this->session( 8, 'two', array( 'ip' => '198.51.100.7' ) );
		$this->session( 7, 'one', array( 'ip' => '203.0.113.7' ) );
		$this->session( 7, 'two', array( 'ip' => '198.51.100.7' ) );

		$this->assertSame( array( '' => AccountCheck::ADMIN_NETWORKS ), $this->types( 8 ) );
		$this->assertSame( array(), $this->types( 7 ) );
	}

	public function test_an_account_the_person_may_not_manage_is_never_listed(): void {
		Functions\when( 'current_user_can' )->alias(
			static function ( $cap, $id = 0 ) {
				return 'edit_user' !== $cap || 7 !== $id;
			}
		);
		\WP_Application_Passwords::$store = array(
			7 => array( $this->key( 'never', time() - 200 * DAY_IN_SECONDS, null, null ) ),
		);

		$this->assertSame( array(), $this->check->for_user( 7 ) );
	}

	public function test_the_stale_window_is_a_filter(): void {
		Filters\expectApplied( 'axle_sessions_check_stale_days' )->andReturn( 400 );
		\WP_Application_Passwords::$store = array(
			7 => array( $this->key( 'never', time() - 200 * DAY_IN_SECONDS, null, null ) ),
		);

		$this->assertSame( array(), $this->types( 7 ) );
	}

	public function test_a_scan_slice_reports_the_cursor_and_whether_it_is_done(): void {
		\WP_User_Query::$queue            = array( array( 7, 8 ) );
		\WP_Application_Passwords::$store = array(
			7 => array( $this->key( 'never', time() - 200 * DAY_IN_SECONDS, null, null ) ),
		);

		$result = $this->check->scan( 0 );

		$this->assertSame( 8, $result['last'] );
		$this->assertSame( 2, $result['scanned'] );
		$this->assertTrue( $result['done'] );
		$this->assertCount( 1, $result['findings'] );
	}
}
