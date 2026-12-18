<?php
/**
 * Tests for seeing whom a policy affects before it is saved.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\PolicyPreview;
use AryanX\Axle\Sessions\Sessions;
use AryanX\Axle\Sessions\Settings;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

final class PolicyPreviewTest extends SessionTestCase {

	private function preview(): PolicyPreview {
		$settings = new Settings();

		return new PolicyPreview( $settings, new Sessions( $settings ) );
	}

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'user_can' )->justReturn( false );
	}

	public function test_a_stricter_idle_timeout_ends_only_sessions_it_newly_catches(): void {
		$this->user( 7, 'alice', array( 'editor' ) );
		$this->session( 7, 'old', array( 'last_seen' => time() - 3 * HOUR_IN_SECONDS ) );
		$this->session( 7, 'fresh', array( 'last_seen' => time() - 60 ) );
		\WP_User_Query::$queue = array( array( 7 ) );

		$state = $this->preview()->run_all( array( 'policies' => array( 'editor' => array( 'idle_minutes' => 30 ) ) ) );

		$this->assertSame( 1, $state['idle'] );
		$this->assertSame( 1, $state['idle_by'] );
		$this->assertSame( 2, $state['sessions'] );
		$this->assertSame( 'alice', $state['rows'][0]['login'] );
		$this->assertSame( 1, $state['rows'][0]['ends'] );
	}

	public function test_a_session_already_idle_today_is_not_counted(): void {
		$this->user( 7, 'alice', array( 'editor' ) );
		$this->policies( array( 'editor' => array( 'idle_minutes' => 30 ) ) );
		$this->session( 7, 'old', array( 'last_seen' => time() - 3 * HOUR_IN_SECONDS ) );
		\WP_User_Query::$queue = array( array( 7 ) );

		$state = $this->preview()->run_all( array( 'policies' => array( 'editor' => array( 'idle_minutes' => 20 ) ) ) );

		$this->assertSame( 0, $state['idle'] );
		$this->assertSame( array(), $state['rows'] );
	}

	public function test_refuse_mode_reports_who_is_refused_and_who_has_no_device_list(): void {
		Functions\when( 'user_can' )->justReturn( true );
		$this->user( 7, 'admin', array( 'administrator' ) );
		$this->session( 7, 'laptop' );
		\WP_User_Query::$queue = array( array( 7 ) );

		$state = $this->preview()->run_all(
			array(
				'policies'    => array( 'administrator' => array( 'max_sessions' => 1 ) ),
				'limit_mode'  => 'block',
				'device_swap' => true,
			)
		);

		$this->assertSame( 1, $state['refused'] );
		$this->assertSame( 1, $state['no_way'], 'An administrator without Two Factor gets no device list.' );
		$this->assertTrue( $state['rows'][0]['refused'] );
	}

	public function test_evict_mode_reports_the_oldest_session_that_would_go(): void {
		$this->user( 7, 'alice', array( 'editor' ) );
		$this->session( 7, 'a' );
		$this->session( 7, 'b' );
		\WP_User_Query::$queue = array( array( 7 ) );

		$state = $this->preview()->run_all( array( 'policies' => array( 'editor' => array( 'max_sessions' => 2 ) ) ) );

		$this->assertSame( 1, $state['evicted'] );
		$this->assertSame( 0, $state['refused'] );
	}

	public function test_nothing_is_saved_or_ended(): void {
		$this->user( 7, 'alice', array( 'editor' ) );
		$this->session( 7, 'old', array( 'last_seen' => time() - 3 * HOUR_IN_SECONDS ) );
		\WP_User_Query::$queue = array( array( 7 ) );

		$this->preview()->run_all( array( 'policies' => array( 'editor' => array( 'idle_minutes' => 30 ) ) ) );

		$this->assertArrayNotHasKey( Settings::OPTION, $this->options );
		$this->assertCount( 1, $this->stored( 7 ) );
	}

	public function test_a_big_site_is_scanned_in_slices(): void {
		$ids = range( 1, 150 );
		foreach ( $ids as $id ) {
			$this->user( $id, 'user' . $id, array( 'editor' ) );
		}
		\WP_User_Query::$queue = array( array_slice( $ids, 0, 100 ), array_slice( $ids, 100 ) );

		$preview = $this->preview();
		$state   = $preview->run( $preview->start( array() ), 0.0000001 );

		$this->assertFalse( $state['done'] );
		$this->assertGreaterThan( 0, $state['after'] );

		$state = $preview->run( $state, 0.0 );
		$this->assertTrue( $state['done'] );
		$this->assertSame( 51, $state['scanned'], 'The first user of the first slice, then the second slice.' );
	}

	public function test_the_end_of_a_scan_is_announced(): void {
		Actions\expectDone( 'axle_sessions_policy_previewed' )->once();
		\WP_User_Query::$queue = array( array() );

		$this->assertTrue( $this->preview()->run_all( array() )['done'] );
	}

	public function test_settings_with_changes_does_not_touch_the_saved_ones(): void {
		$settings = new Settings();
		$copy     = $settings->with( array( 'limit_mode' => 'block' ) );

		$this->assertSame( 'block', $copy->get( 'limit_mode' ) );
		$this->assertSame( 'evict_oldest', $settings->get( 'limit_mode' ) );
	}
}
