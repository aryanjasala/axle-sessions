<?php
/**
 * Tests for Undo on revoked application passwords.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\AppPasswords;
use AryanX\Axle\Sessions\AppPasswordVault;
use AryanX\Axle\Sessions\Sessions;
use AryanX\Axle\Sessions\Settings;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/Stubs/app-passwords.php';

final class AppPasswordVaultTest extends SessionTestCase {

	private const KEY = '_application_passwords';

	private function key( string $uuid, string $name, int $created ): array {
		return array(
			'uuid'      => $uuid,
			'app_id'    => '',
			'name'      => $name,
			'password'  => 'hash-' . $uuid,
			'created'   => $created,
			'last_used' => 9000,
			'last_ip'   => '203.0.113.5',
		);
	}

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_slash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		\WP_Application_Passwords::$store = array(
			7 => array( $this->key( 'u-old', 'Backup', 1000 ), $this->key( 'u-new', 'Strange', 5000 ) ),
		);
	}

	public function test_a_revoked_key_is_kept_without_being_listed_as_live(): void {
		AppPasswords::revoke_one( 7, 'u-old', 'not_me' );

		$this->assertCount( 1, AppPasswords::list_for_user( 7 ) );
		$entries = AppPasswordVault::entries( 7 );
		$this->assertCount( 1, $entries );
		$this->assertSame( 'Backup', $entries[0]['name'] );
		$this->assertArrayNotHasKey( 'password', $entries[0] );
		$this->assertSame( 'not_me', $entries[0]['context'] );
	}

	public function test_restore_writes_the_same_hash_back_and_does_not_announce_a_new_key(): void {
		AppPasswords::revoke_for_user( 7, 'incident' );
		$this->meta[7][ self::KEY ] = array();

		Actions\expectDone( 'wp_create_application_password' )->never();
		Actions\expectDone( 'axle_sessions_app_password_restored' )->once()->with( 7, \Mockery::type( 'array' ), 'incident', false );

		$row = AppPasswordVault::restore( 7, 'u-old' );

		$this->assertSame( 'Backup', $row['name'] );
		$this->assertSame( 'hash-u-old', $this->meta[7][ self::KEY ][0]['password'] );
		$this->assertCount( 1, AppPasswordVault::entries( 7 ), 'The other key is still waiting.' );
	}

	public function test_a_key_made_after_the_report_is_never_restored_in_bulk(): void {
		AppPasswords::revoke_for_user( 7, 'not_me', 0, 3000 );
		$this->meta[7][ self::KEY ] = array();

		$entries = array_column( AppPasswordVault::entries( 7 ), 'suspect', 'uuid' );
		$this->assertSame(
			array(
				'u-old' => false,
				'u-new' => true,
			),
			$entries
		);

		$back = AppPasswordVault::restore_safe( 7 );
		$this->assertSame( array( 'Backup' ), array_column( $back, 'name' ) );

		$refused = AppPasswordVault::restore( 7, 'u-new' );
		$this->assertInstanceOf( \WP_Error::class, $refused );
		$this->assertSame( 'axle_sessions_vault_suspect', $refused->get_error_code() );

		$this->assertIsArray( AppPasswordVault::restore( 7, 'u-new', true ) );
	}

	public function test_a_reported_key_is_always_flagged(): void {
		AppPasswords::revoke_one( 7, 'u-old', 'not_me' );

		$this->assertTrue( AppPasswordVault::entries( 7 )[0]['suspect'] );
	}

	public function test_an_expired_entry_cannot_come_back(): void {
		AppPasswords::revoke_one( 7, 'u-old', 'incident' );
		$this->meta[7][ AppPasswordVault::META ]['u-old']['revoked'] = time() - 8 * DAY_IN_SECONDS;

		$this->assertSame( array(), AppPasswordVault::entries( 7 ) );
		$result = AppPasswordVault::restore( 7, 'u-old' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'axle_sessions_vault_missing', $result->get_error_code() );
	}

	public function test_the_window_is_a_filter_and_zero_keeps_nothing(): void {
		Filters\expectApplied( 'axle_sessions_app_vault_days' )->andReturn( 0 );

		AppPasswords::revoke_one( 7, 'u-old', 'incident' );

		$this->assertFalse( AppPasswordVault::enabled() );
		$this->assertArrayNotHasKey( AppPasswordVault::META, $this->meta[7] ?? array() );
	}

	public function test_a_key_that_is_already_back_is_not_added_twice(): void {
		AppPasswords::revoke_one( 7, 'u-old', 'incident' );
		$this->meta[7][ self::KEY ] = array( $this->key( 'u-old', 'Backup', 1000 ) );

		$result = AppPasswordVault::restore( 7, 'u-old', true );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'axle_sessions_vault_exists', $result->get_error_code() );
		$this->assertCount( 1, $this->meta[7][ self::KEY ] );
	}

	public function test_pruning_drops_only_what_expired(): void {
		AppPasswords::revoke_for_user( 7, 'incident' );
		$this->meta[7][ AppPasswordVault::META ]['u-old']['revoked'] = time() - 9 * DAY_IN_SECONDS;
		\WP_User_Query::$queue                                       = array( array( 7 ) );

		$result = AppPasswordVault::prune( new Sessions( new Settings() ), 0, 50 );

		$this->assertSame( 1, $result['removed'] );
		$this->assertTrue( $result['done'] );
		$this->assertSame( array( 'u-new' ), array_keys( $this->meta[7][ AppPasswordVault::META ] ) );
	}

	public function test_forget_removes_the_vault(): void {
		AppPasswords::revoke_one( 7, 'u-old', 'incident' );

		$this->assertTrue( AppPasswordVault::forget( 7 ) );
		$this->assertFalse( AppPasswordVault::forget( 7 ) );
	}
}
