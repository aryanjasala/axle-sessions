<?php
/**
 * Tests for which keys an incident flags.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\AppPasswords;
use AryanX\Axle\Sessions\AppPasswordVault;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/Stubs/app-passwords.php';

final class IncidentKeysTest extends SessionTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_slash' )->returnArg();
	}

	public function test_an_incident_flags_keys_made_in_the_weeks_before_it(): void {
		\WP_Application_Passwords::$store = array(
			7 => array(
				array( 'uuid' => 'u-old', 'app_id' => '', 'name' => 'Old', 'password' => 'h1', 'created' => time() - 90 * DAY_IN_SECONDS, 'last_used' => null, 'last_ip' => null ),
				array( 'uuid' => 'u-new', 'app_id' => '', 'name' => 'Recent', 'password' => 'h2', 'created' => time() - 3 * DAY_IN_SECONDS, 'last_used' => null, 'last_ip' => null ),
			),
		);

		AppPasswords::revoke_for_user( 7, 'incident', 0, time() );

		$this->assertSame(
			array(
				'u-old' => false,
				'u-new' => true,
			),
			array_column( AppPasswordVault::entries( 7 ), 'suspect', 'uuid' )
		);
	}

	public function test_a_wp_cli_revoke_is_not_flagged_by_age(): void {
		\WP_Application_Passwords::$store = array(
			7 => array( array( 'uuid' => 'u-new', 'app_id' => '', 'name' => 'Recent', 'password' => 'h2', 'created' => time() - 3 * DAY_IN_SECONDS, 'last_used' => null, 'last_ip' => null ) ),
		);

		AppPasswords::revoke_for_user( 7, 'cli' );

		$this->assertFalse( AppPasswordVault::entries( 7 )[0]['suspect'] );
	}

	public function test_the_window_is_a_filter_and_zero_flags_only_keys_made_after_the_job_started(): void {
		Filters\expectApplied( 'axle_sessions_incident_suspect_days' )->once()->andReturn( 0 );
		\WP_Application_Passwords::$store = array(
			7 => array( array( 'uuid' => 'u-new', 'app_id' => '', 'name' => 'Recent', 'password' => 'h2', 'created' => time() - 3 * DAY_IN_SECONDS, 'last_used' => null, 'last_ip' => null ) ),
		);

		AppPasswords::revoke_for_user( 7, 'incident', 0, time() );

		$this->assertFalse( AppPasswordVault::entries( 7 )[0]['suspect'] );
	}
}
