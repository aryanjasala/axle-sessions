<?php
/**
 * Tests for two presses of "This wasn't me" at the same moment.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\NotMe;
use AryanX\Axle\Sessions\Sessions;
use AryanX\Axle\Sessions\Settings;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

final class NotMeDoublePressTest extends SessionTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'sanitize_email' )->returnArg();
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'network_site_url' )->alias(
			static function ( $path = '' ) {
				return 'https://example.com/' . ltrim( (string) $path, '/' );
			}
		);
		Functions\when( 'add_query_arg' )->alias(
			static function ( $args, $url ) {
				return $url . '?' . http_build_query( $args );
			}
		);
	}

	public function test_only_the_press_that_takes_the_link_out_acts(): void {
		$store    = new Sessions( new Settings() );
		$not_me   = new NotMe( new Settings(), $store );
		$user     = $this->user( 7, 'alice' );
		$verifier = $this->session( 7, 'laptop' );
		$link     = $not_me->create_link( $user, $store->get( 7, $verifier ) + array( 'handle' => $store->handle( 7, $verifier ) ) );
		parse_str( (string) parse_url( $link, PHP_URL_QUERY ), $query );
		$found = $not_me->lookup( (string) $query['axle_sessions_key'] );

		// The other request deleted the link between the read and the write.
		Functions\when( 'update_user_meta' )->justReturn( false );
		Functions\when( 'delete_user_meta' )->justReturn( false );
		Actions\expectDone( 'axle_sessions_not_me_reported' )->never();

		$this->assertSame( array(), $not_me->redeem( $found ) );
		$this->assertNotSame( array(), $this->stored( 7 ), 'The second press did not sign anyone out.' );
	}
}
