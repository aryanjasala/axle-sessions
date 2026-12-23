<?php
/**
 * Tests that a Two Factor provider with a namespaced class name survives the list and Put back.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\Journal;
use AryanX\Axle\Sessions\PutBack;
use AryanX\Axle\Sessions\Sessions;
use AryanX\Axle\Sessions\Settings;
use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/Stubs/app-passwords.php';

final class Round8PutBackSlashesTest extends SessionTestCase {

	public function test_put_back_restores_a_provider_with_a_namespace(): void {
		Functions\when( 'wp_get_current_user' )->justReturn( null );
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->user( 7, 'mallory', array( 'administrator' ) );
		$this->user( 8, 'bob', array( 'editor' ) );
		$this->current_user = 7;
		$this->token        = 'mallory-token';
		$this->session( 7, 'mallory-token' );

		$journal  = new Journal( new Sessions( new Settings() ) );
		$key      = '_two_factor_enabled_providers';
		$provider = 'Vendor\\Plugin\\Security_Key_Provider';

		$this->meta[8][ $key ] = array( $provider );
		$journal->on_user_meta( 1, 8, $key, array() );
		$this->meta[8][ $key ] = array();

		$entry = $journal->entries( 7 )[0];
		$this->assertSame( array( $provider ), $entry['before'] );

		$this->assertTrue( ( new PutBack( $journal ) )->apply( 7, $entry['id'] ) );
		$this->assertSame( array( $provider ), $this->meta[8][ $key ] );
		$this->assertSame( array( $provider ), $journal->entries( 7 )[0]['before'], 'Marking it done keeps the name.' );
	}
}
