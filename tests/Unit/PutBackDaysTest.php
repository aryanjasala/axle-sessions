<?php
/**
 * Tests for the number of days named in Put back text.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\Journal;
use AryanX\Axle\Sessions\PutBack;
use AryanX\Axle\Sessions\Sessions;
use AryanX\Axle\Sessions\Settings;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/Stubs/app-passwords.php';

final class PutBackDaysTest extends SessionTestCase {

	private Journal $journal;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_get_current_user' )->justReturn( null );
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->journal = new Journal( new Sessions( new Settings() ) );
		$this->user( 7, 'mallory', array( 'administrator' ) );
		$this->user( 8, 'bob', array( 'editor' ) );
		$this->current_user = 7;
		$this->token        = 'mallory-token';
		$this->session( 7, 'mallory-token' );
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
	}

	public function test_the_preview_names_the_days_the_vault_keeps_a_key(): void {
		Filters\expectApplied( 'axle_sessions_app_vault_days' )->andReturn( 3 );

		$preview = ( new PutBack( $this->journal ) )->preview( 7, $this->journal->entries( 7 )[0]['id'] );

		$this->assertStringContainsString( 'restore it for 3 days', $preview['will'] );
	}

	public function test_the_preview_promises_nothing_when_the_vault_is_off(): void {
		Filters\expectApplied( 'axle_sessions_app_vault_days' )->andReturn( 0 );

		$preview = ( new PutBack( $this->journal ) )->preview( 7, $this->journal->entries( 7 )[0]['id'] );

		$this->assertStringNotContainsString( 'restore it', $preview['will'] );
	}
}
