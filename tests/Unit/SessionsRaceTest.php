<?php
/**
 * Tests for changing one session while another login is being written.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\Sessions;
use AryanX\Axle\Sessions\Settings;
use Brain\Monkey\Functions;

final class SessionsRaceTest extends SessionTestCase {

	private Sessions $store;

	protected function setUp(): void {
		parent::setUp();
		$this->store = new Sessions( new Settings() );
		$this->user( 7, 'alice' );
	}

	/**
	 * Makes the first write fail the way a compare and swap does when core wrote in between,
	 * by adding another login to the stored sessions just before it.
	 */
	private function core_logs_in_first(): void {
		$calls = 0;
		Functions\when( 'update_user_meta' )->alias(
			function ( $user_id, $key, $value, $expected = '' ) use ( &$calls ) {
				++$calls;
				if ( 1 === $calls ) {
					$this->session( 7, 'new-login' );

					return false;
				}
				$this->meta[ $user_id ][ $key ] = $value;

				return true;
			}
		);
	}

	public function test_a_login_written_while_a_session_is_updated_is_kept(): void {
		$old = $this->session( 7, 'old' );
		$this->core_logs_in_first();

		$this->store->update( 7, $old, array( 'expiration' => time() + 3600, 'last_seen' => time() ) );

		$this->assertArrayHasKey( Sessions::verifier( 'new-login' ), $this->stored( 7 ) );
		$this->assertArrayHasKey( $old, $this->stored( 7 ) );
	}

	public function test_a_login_written_while_a_session_is_ended_is_kept(): void {
		$old   = $this->session( 7, 'old' );
		$other = $this->session( 7, 'other' );
		$this->core_logs_in_first();

		$this->assertNotNull( $this->store->forget( 7, $old ) );

		$this->assertSame( array( $other, Sessions::verifier( 'new-login' ) ), array_keys( $this->stored( 7 ) ) );
	}

	public function test_ending_a_session_that_is_not_there_writes_nothing(): void {
		$this->session( 7, 'other' );
		Functions\expect( 'update_user_meta' )->never();

		$this->assertNull( $this->store->forget( 7, 'missing' ) );
	}

	public function test_a_save_with_an_expected_value_reports_whether_it_wrote(): void {
		Functions\when( 'update_user_meta' )->justReturn( false );
		$this->session( 7, 'old' );

		$this->assertFalse( $this->store->save( 7, array( 'x' => array( 'expiration' => time() + 60 ) ), $this->stored( 7 ) ) );
		$this->assertTrue( $this->store->save( 7, array(), null ) );
	}
}
