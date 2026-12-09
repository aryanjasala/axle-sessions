<?php
/**
 * Tests for settings and the per-user policy.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\Access;
use AryanX\Axle\Sessions\Settings;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class SettingsTest extends SessionTestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	public function test_defaults_when_nothing_is_saved(): void {
		$all = ( new Settings() )->all();

		$this->assertSame( array(), $all['policies'] );
		$this->assertSame( 'evict_oldest', $all['limit_mode'] );
		$this->assertFalse( $all['new_device_email'] );
		$this->assertSame( 30, $all['device_days'] );
		$this->assertFalse( $all['mask_ip'] );
		$this->assertSame( Settings::POLICY_DEFAULTS, ( new Settings() )->policy( 'editor' ) );
	}

	public function test_policies_are_cast_and_clamped(): void {
		$this->assertSame(
			array(
				'max_sessions'   => 100,
				'idle_minutes'   => 0,
				'lifetime_hours' => 8,
				'remember_hours' => 0,
			),
			Settings::sanitize_policy(
				array(
					'max_sessions'   => '5000',
					'idle_minutes'   => -3,
					'lifetime_hours' => '8',
					'remember_hours' => 'soon',
					'extra'          => 1,
				)
			)
		);
	}

	public function test_a_user_with_several_roles_gets_the_most_generous_value(): void {
		$this->policies(
			array(
				'author' => array(
					'max_sessions' => 2,
					'idle_minutes' => 30,
				),
				'editor' => array(
					'max_sessions' => 5,
					'idle_minutes' => 0,
				),
			)
		);
		$settings = new Settings();
		$both     = new \WP_User( 3, 'pat', array( 'author', 'editor' ) );

		$this->assertSame( 5, $settings->max_sessions( $both ) );
		$this->assertSame( 0, $settings->idle_timeout( $both ), 'No timeout on one role beats a timeout on another.' );
		$this->assertSame( 2, $settings->max_sessions( new \WP_User( 4, 'al', array( 'author' ) ) ) );
		$this->assertSame( 0, $settings->max_sessions( new \WP_User( 5, 'nobody', array() ) ), 'Users without a role have no limit.' );
	}

	/**
	 * A network: the current site is 3, the main site 1. Bob is an editor on site 2, his primary site.
	 */
	private function network(): void {
		$this->policies(
			array(
				'administrator' => array(
					'max_sessions' => 1,
					'idle_minutes' => 30,
				),
				'editor'        => array( 'max_sessions' => 3 ),
			)
		);
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'get_current_blog_id' )->justReturn( 3 );
		Functions\when( 'get_main_site_id' )->justReturn( 1 );
		Functions\when( 'is_super_admin' )->alias(
			static function ( $user_id ) {
				return 1 === (int) $user_id;
			}
		);
		Functions\when( 'wp_roles' )->justReturn(
			new class() {
				public function is_role( $role ) {
					return in_array( $role, array( 'administrator', 'editor', 'author' ), true );
				}
			}
		);
		$GLOBALS['wpdb'] = new class() {
			public function get_blog_prefix( $site ) {
				return 1 === (int) $site ? 'wp_' : 'wp_' . (int) $site . '_';
			}
		};
		$this->user( 1, 'root', array() );
		$this->user( 2, 'bob', array() );
		$this->meta[2]['primary_blog']        = 2;
		$this->meta[2]['wp_2_capabilities']   = array(
			'editor'       => true,
			'edit_widgets' => true,
		);
		$this->meta[5]['wp_capabilities']     = array( 'author' => true );
		$this->user( 5, 'nina', array() );
	}

	public function test_a_super_admin_gets_the_administrator_policy_on_every_site(): void {
		$this->network();
		$settings = new Settings();

		$this->assertSame( array( 'administrator' ), $settings->policy_roles( $this->users[1] ) );
		$this->assertSame( 1, $settings->max_sessions( $this->users[1] ), 'No role on this site, still limited.' );
		$this->assertSame( 30, $settings->idle_timeout( $this->users[1] ), 'And the idle timeout still applies.' );

		$this->users[1]->roles = array( 'editor' );
		$this->assertSame( 1, $settings->max_sessions( $this->users[1] ), 'The same policy wherever they are.' );
	}

	public function test_a_user_with_no_role_here_gets_the_policy_of_their_primary_site(): void {
		$this->network();
		$settings = new Settings();

		$this->assertSame( array( 'editor' ), $settings->policy_roles( $this->users[2] ), 'Only roles, not capabilities given directly.' );
		$this->assertSame( 3, $settings->max_sessions( $this->users[2] ) );
		$this->assertSame( array( 'author' ), $settings->policy_roles( $this->users[5] ), 'No primary site: the main site.' );

		$this->users[2]->roles = array( 'author' );
		$this->assertSame( array( 'author' ), $settings->policy_roles( $this->users[2] ), 'A role on this site wins.' );
	}

	public function test_the_policy_roles_are_filterable_and_a_single_site_is_unchanged(): void {
		$settings = new Settings();
		$this->assertSame( array(), $settings->policy_roles( new \WP_User( 9, 'nobody', array() ) ) );

		Filters\expectApplied( 'axle_sessions_policy_roles' )->once()->andReturn( array( 'editor', '' ) );
		$this->assertSame( array( 'editor' ), $settings->policy_roles( new \WP_User( 9, 'nobody', array() ) ) );
	}

	public function test_the_max_sessions_filter_gets_the_user_and_cannot_go_negative(): void {
		$this->policies( array( 'author' => array( 'max_sessions' => 2 ) ) );
		$user = new \WP_User( 3, 'pat', array( 'author' ) );

		Filters\expectApplied( 'axle_sessions_max_sessions' )->once()->with( 2, $user )->andReturn( -4 );

		$this->assertSame( 0, ( new Settings() )->max_sessions( $user ) );
	}

	public function test_the_limit_mode_filter_falls_back_on_unknown_values(): void {
		$this->policies( array(), array( 'limit_mode' => 'block' ) );
		$user = new \WP_User( 3, 'pat' );

		Filters\expectApplied( 'axle_sessions_limit_mode' )->once()->with( 'block', $user )->andReturn( 'explode' );

		$this->assertSame( 'evict_oldest', ( new Settings() )->limit_mode( $user ) );
	}

	public function test_the_idle_timeout_filter_can_set_minutes_per_user(): void {
		$user = new \WP_User( 3, 'pat' );

		Filters\expectApplied( 'axle_sessions_idle_timeout' )->once()->with( 0, $user )->andReturn( '15' );

		$this->assertSame( 15, ( new Settings() )->idle_timeout( $user ) );
	}

	public function test_lifetime_comes_from_the_role_with_a_safe_fallback(): void {
		$this->policies(
			array(
				'author' => array(
					'lifetime_hours' => 8,
					'remember_hours' => 0,
				),
			)
		);
		$settings = new Settings();
		$user     = new \WP_User( 3, 'pat', array( 'author' ) );

		$this->assertSame( 8 * HOUR_IN_SECONDS, $settings->lifetime( $user, false, 2 * DAY_IN_SECONDS ) );
		$this->assertSame( 14 * DAY_IN_SECONDS, $settings->lifetime( $user, true, 14 * DAY_IN_SECONDS ), '0 keeps the WordPress default.' );

		Filters\expectApplied( 'axle_sessions_session_lifetime' )->once()->with( 8 * HOUR_IN_SECONDS, $user, false )->andReturn( -1 );
		$this->assertSame( 2 * DAY_IN_SECONDS, $settings->lifetime( $user, false, 2 * DAY_IN_SECONDS ) );
	}

	public function test_last_seen_interval_is_five_minutes_and_clamped(): void {
		$settings = new Settings();
		$this->assertSame( 300, $settings->last_seen_interval() );

		Filters\expectApplied( 'axle_sessions_last_seen_interval' )->twice()->andReturn( 10 * DAY_IN_SECONDS, -5 );
		$this->assertSame( DAY_IN_SECONDS, $settings->last_seen_interval() );
		$this->assertSame( 0, $settings->last_seen_interval() );
	}

	public function test_mask_ip_and_device_days_filters(): void {
		$this->policies(
			array(),
			array(
				'mask_ip'     => true,
				'device_days' => 45,
			)
		);
		$settings = new Settings();

		Filters\expectApplied( 'axle_sessions_mask_ip' )->once()->with( true, '203.0.113.7', 9 )->andReturn( false );
		$this->assertFalse( $settings->mask_ip( '203.0.113.7', 9 ) );

		Filters\expectApplied( 'axle_sessions_device_memory_days' )->once()->with( 45 )->andReturn( 9999 );
		$this->assertSame( 365, $settings->device_days() );
	}

	public function test_save_announces_the_new_and_old_settings(): void {
		$this->policies( array(), array( 'limit_mode' => 'evict_oldest' ) );

		Actions\expectDone( 'axle_sessions_settings_saved' )
			->once()
			->with(
				\Mockery::on(
					static function ( $now ) {
						return 'block' === $now['limit_mode'];
					}
				),
				\Mockery::on(
					static function ( $old ) {
						return 'evict_oldest' === $old['limit_mode'];
					}
				)
			);

		( new Settings() )->save( array( 'limit_mode' => 'block' ) );
	}

	public function test_capability_filters_fall_back_when_empty(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Filters\expectApplied( 'axle_sessions_capability' )->once()->with( 'edit_users' )->andReturn( '' );
		Filters\expectApplied( 'axle_sessions_settings_capability' )->once()->with( 'manage_network_options' )->andReturn( 'manage_sessions' );

		$this->assertSame( 'edit_users', Access::capability() );
		$this->assertSame( 'manage_sessions', Access::settings_capability() );
	}

	public function test_people_manage_their_own_sessions_and_others_need_the_capabilities(): void {
		$this->current_user = 2;
		$caps               = array();
		Functions\when( 'current_user_can' )->alias(
			static function ( $cap, ...$args ) use ( &$caps ) {
				return in_array( $cap, $caps, true );
			}
		);

		$this->assertTrue( Access::can_manage( 2 ) );
		$this->assertFalse( Access::can_manage( 3 ) );
		$this->assertFalse( Access::can_manage( 0 ) );

		$caps = array( 'list_users', 'edit_users' );
		$this->assertFalse( Access::can_manage( 3 ), 'edit_user for that person is needed too.' );

		$caps[] = 'edit_user';
		$this->assertTrue( Access::can_manage( 3 ) );
	}
}
