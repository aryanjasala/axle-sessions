<?php
/**
 * Tests for who may restore revoked application passwords.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\AppPasswordVault;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/Stubs/app-passwords.php';

final class VaultRestorePermissionTest extends SessionTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_slash' )->returnArg();
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->current_user = 1;
	}

	public function test_an_administrator_may_restore_another_accounts_keys(): void {
		$this->assertTrue( AppPasswordVault::may_restore( 7, 'incident' ) );
	}

	public function test_the_account_that_was_cut_off_may_not_restore_its_own_keys(): void {
		$this->current_user = 7;

		$this->assertFalse( AppPasswordVault::may_restore( 7, 'incident' ) );
		$this->assertFalse( AppPasswordVault::may_restore( 7, 'cli' ) );
	}

	public function test_the_owner_may_restore_a_key_they_reported_themselves(): void {
		$this->current_user = 7;

		$this->assertTrue( AppPasswordVault::may_restore( 7, 'not_me' ) );
	}

	public function test_nobody_signed_out_may_restore_anything(): void {
		$this->current_user = 0;

		$this->assertFalse( AppPasswordVault::may_restore( 7, 'not_me' ) );
	}

	public function test_a_filter_can_bring_back_the_old_rule(): void {
		$this->current_user = 7;
		Filters\expectApplied( 'axle_sessions_can_restore_keys' )->once()->with( false, 7, 'incident' )->andReturn( true );

		$this->assertTrue( AppPasswordVault::may_restore( 7, 'incident' ) );
	}
}
