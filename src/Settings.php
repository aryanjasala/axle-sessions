<?php
/**
 * Saved settings and the policy that applies to each user.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the plugin's settings, and works out the session policy for a user.
 *
 * Sessions belong to users, and users are shared by every site of a network, so
 * the settings are a network option on multisite (a normal option otherwise).
 * Policies are set per role. A user with several roles gets the most generous
 * value of each: no limit beats any limit, and a longer limit beats a shorter one.
 *
 * On multisite a session works on every site of the network, so the policy must
 * not disappear on a site where the user has no role. Super admins always get the
 * Administrator policy, and other users fall back to their roles on their primary
 * site.
 */
final class Settings {

	public const OPTION      = 'axle_sessions_settings';
	public const LIMIT_MODES = array( 'evict_oldest', 'block' );

	/**
	 * What happens when an account looks shared, from least to most strict.
	 * `off` only exists in the settings: it makes the role exempt.
	 */
	public const SHARED_MODES = array( 'off', 'flag', 'notify', 'sign_out_others' );

	/**
	 * Per-role values: 0 means no limit, or the WordPress default for lifetimes.
	 */
	public const POLICY_DEFAULTS = array(
		'max_sessions'   => 0,
		'idle_minutes'   => 0,
		'lifetime_hours' => 0,
		'remember_hours' => 0,
	);

	/**
	 * Highest value each per-role setting accepts.
	 */
	public const POLICY_MAX = array(
		'max_sessions'   => 100,
		'idle_minutes'   => 525600,
		'lifetime_hours' => 8760,
		'remember_hours' => 8760,
	);

	private const DEFAULTS = array(
		'policies'         => array(),
		'shared'           => array(),
		'limit_mode'       => 'evict_oldest',
		'device_swap'      => true,
		'new_device_email' => false,
		'approve_device'   => false,
		'device_days'      => 30,
		'mask_ip'          => false,
		'not_me'           => true,
		'not_me_scope'     => 'all',
		'history_days'     => 90,
		'my_account'       => false,
	);

	/**
	 * What "This wasn't me" signs out: every session of the account, or only the reported one.
	 */
	public const NOT_ME_SCOPES = array( 'all', 'session' );

	private const LAST_SEEN_INTERVAL = 300;

	/**
	 * Settings that stand in for the saved ones, for a preview. Null reads what is saved.
	 *
	 * @var array|null
	 */
	private ?array $proposed = null;

	/**
	 * A copy that works as if these changes were saved, without saving anything.
	 *
	 * Used to see what a policy would do before it takes effect.
	 *
	 * @param array $changes Setting name => value, as save() takes them.
	 * @return Settings
	 */
	public function with( array $changes ): Settings {
		$saved = get_site_option( self::OPTION, array() );
		$copy  = clone $this;

		$copy->proposed = array_merge( is_array( $saved ) ? $saved : array(), array_intersect_key( $changes, self::DEFAULTS ) );

		return $copy;
	}

	/**
	 * All settings, with defaults filled in.
	 *
	 * @return array{policies: array<string, array<string, int>>, shared: array<string, string>, limit_mode: string, device_swap: bool, new_device_email: bool, approve_device: bool, device_days: int, mask_ip: bool, not_me: bool, not_me_scope: string, history_days: int, my_account: bool}
	 */
	public function all(): array {
		$saved = $this->proposed ?? get_site_option( self::OPTION, array() );
		$all   = array_merge( self::DEFAULTS, is_array( $saved ) ? array_intersect_key( $saved, self::DEFAULTS ) : array() );

		$policies = array();
		foreach ( (array) $all['policies'] as $role => $policy ) {
			$policies[ sanitize_key( (string) $role ) ] = self::sanitize_policy( (array) $policy );
		}

		$shared = array();
		foreach ( (array) $all['shared'] as $role => $mode ) {
			if ( in_array( $mode, self::SHARED_MODES, true ) ) {
				$shared[ sanitize_key( (string) $role ) ] = (string) $mode;
			}
		}

		return array(
			'policies'         => $policies,
			'shared'           => $shared,
			'limit_mode'       => in_array( $all['limit_mode'], self::LIMIT_MODES, true ) ? (string) $all['limit_mode'] : 'evict_oldest',
			'device_swap'      => (bool) $all['device_swap'],
			'new_device_email' => (bool) $all['new_device_email'],
			'approve_device'   => (bool) $all['approve_device'],
			'device_days'      => max( 1, min( 365, (int) $all['device_days'] ) ),
			'mask_ip'          => (bool) $all['mask_ip'],
			'not_me'           => (bool) $all['not_me'],
			'not_me_scope'     => in_array( $all['not_me_scope'], self::NOT_ME_SCOPES, true ) ? (string) $all['not_me_scope'] : 'all',
			'history_days'     => max( 0, min( 365, (int) $all['history_days'] ) ),
			'my_account'       => (bool) $all['my_account'],
		);
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting name.
	 * @return mixed
	 */
	public function get( string $key ) {
		return $this->all()[ $key ] ?? null;
	}

	/**
	 * Changes some settings and keeps the rest.
	 *
	 * @param array $changes Setting name => value.
	 */
	public function update( array $changes ): void {
		$saved = get_site_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();

		update_site_option( self::OPTION, array_merge( $saved, array_intersect_key( $changes, self::DEFAULTS ) ) );
	}

	/**
	 * Saves changes from the screen or WP-CLI, and announces them.
	 *
	 * @param array $changes Setting name => value.
	 */
	public function save( array $changes ): void {
		$old = $this->all();
		$this->update( $changes );

		/**
		 * Fires after the session policies or settings changed, from the screen or WP-CLI.
		 *
		 * @param array $settings The settings now.
		 * @param array $old      The settings before.
		 */
		do_action( 'axle_sessions_settings_saved', $this->all(), $old );
	}

	/**
	 * The saved policy of a role, with defaults.
	 *
	 * @param string $role Role name.
	 * @return array<string, int>
	 */
	public function policy( string $role ): array {
		return $this->all()['policies'][ $role ] ?? self::POLICY_DEFAULTS;
	}

	/**
	 * What happens when an account with a role looks shared. Default flag.
	 *
	 * @param string $role Role name.
	 * @return string off, flag, notify or sign_out_others.
	 */
	public function shared_mode( string $role ): string {
		return $this->all()['shared'][ $role ] ?? 'flag';
	}

	/**
	 * What happens when a user's account looks shared, from their roles.
	 *
	 * The most generous role wins, the same as the other policies: a role set to
	 * off makes the user exempt. Users with no role on the site are flagged.
	 *
	 * @param \WP_User $user User.
	 * @return string off, flag, notify or sign_out_others.
	 */
	public function shared_mode_for( \WP_User $user ): string {
		$rank = count( self::SHARED_MODES );
		foreach ( $this->policy_roles( $user ) as $role ) {
			$rank = min( $rank, (int) array_search( $this->shared_mode( (string) $role ), self::SHARED_MODES, true ) );
		}

		return self::SHARED_MODES[ $rank ] ?? 'flag';
	}

	/**
	 * Cleans one role's policy.
	 *
	 * @param array $policy Submitted values.
	 * @return array<string, int>
	 */
	public static function sanitize_policy( array $policy ): array {
		$clean = array();
		foreach ( self::POLICY_DEFAULTS as $key => $default ) {
			$value         = isset( $policy[ $key ] ) && is_numeric( $policy[ $key ] ) ? (int) $policy[ $key ] : $default;
			$clean[ $key ] = max( 0, min( self::POLICY_MAX[ $key ], $value ) );
		}

		return $clean;
	}

	/**
	 * Most sessions a user may have at once. 0 means no limit.
	 *
	 * @param \WP_User $user User.
	 * @return int
	 */
	public function max_sessions( \WP_User $user ): int {
		/**
		 * Filters how many sessions a user may have at once.
		 *
		 * @param int      $max  From the user's roles. 0 means no limit.
		 * @param \WP_User $user The user.
		 */
		return max( 0, (int) apply_filters( 'axle_sessions_max_sessions', $this->most_generous( $user, 'max_sessions' ), $user ) );
	}

	/**
	 * What happens when a login would go over the limit.
	 *
	 * @param \WP_User $user User.
	 * @return string evict_oldest or block.
	 */
	public function limit_mode( \WP_User $user ): string {
		/**
		 * Filters what happens when a login would go over the session limit.
		 *
		 * @param string   $mode evict_oldest signs out the oldest session, block refuses the new login.
		 * @param \WP_User $user The user.
		 */
		$mode = apply_filters( 'axle_sessions_limit_mode', $this->get( 'limit_mode' ), $user );

		return in_array( $mode, self::LIMIT_MODES, true ) ? (string) $mode : 'evict_oldest';
	}

	/**
	 * Whether a person refused over the session limit may end one of their other devices to sign in.
	 *
	 * @param \WP_User $user The user who was refused.
	 * @return bool
	 */
	public function device_swap_enabled( \WP_User $user ): bool {
		$allowed = (bool) $this->get( 'device_swap' ) && self::swap_allowed_for( $user );

		/**
		 * Filters whether a login refused over the session limit offers the person's other devices.
		 *
		 * The offer only appears after the password (and Two Factor, when the user has it) was checked.
		 * The default rule keeps a stolen password alone from pushing out an administrator: it is
		 * offered when the account uses Two Factor, or when the account cannot manage options or
		 * promote users (and on multisite is not a super admin). Return true or false to widen or narrow it.
		 *
		 * @param bool     $enabled The setting and the rule above.
		 * @param \WP_User $user    The user who was refused.
		 */
		return (bool) apply_filters( 'axle_sessions_device_swap_enabled', $allowed, $user );
	}

	/**
	 * The default rule for who may use the device list.
	 *
	 * @param \WP_User $user The user who was refused.
	 * @return bool True with Two Factor, or for an account that is not a powerful one.
	 */
	private static function swap_allowed_for( \WP_User $user ): bool {
		if ( DeviceSwap::uses_two_factor( $user ) ) {
			return true;
		}
		if ( is_multisite() && is_super_admin( $user->ID ) ) {
			return false;
		}

		return ! user_can( $user, 'manage_options' ) && ! user_can( $user, 'promote_users' );
	}

	/**
	 * Seconds the device list stays open after the password was checked.
	 *
	 * @return int
	 */
	public function device_swap_lifetime(): int {
		/**
		 * Filters how long a refused person has to pick a device to end.
		 *
		 * @param int $seconds Default 600 (10 minutes). Kept between 1 and 30 minutes.
		 */
		return max( MINUTE_IN_SECONDS, min( 30 * MINUTE_IN_SECONDS, (int) apply_filters( 'axle_sessions_device_swap_lifetime', 10 * MINUTE_IN_SECONDS ) ) );
	}

	/**
	 * Minutes a session may sit unused before it ends. 0 means never.
	 *
	 * @param \WP_User $user User.
	 * @return int
	 */
	public function idle_timeout( \WP_User $user ): int {
		/**
		 * Filters how many minutes a session may sit unused before it is signed out.
		 *
		 * @param int      $minutes From the user's roles. 0 turns the idle timeout off.
		 * @param \WP_User $user    The user.
		 */
		return max( 0, (int) apply_filters( 'axle_sessions_idle_timeout', $this->most_generous( $user, 'idle_minutes' ), $user ) );
	}

	/**
	 * Seconds a new session lasts.
	 *
	 * @param \WP_User $user     User.
	 * @param bool     $remember Whether "Remember Me" was ticked.
	 * @param int      $fallback What WordPress would use.
	 * @return int
	 */
	public function lifetime( \WP_User $user, bool $remember, int $fallback ): int {
		$hours   = $this->most_generous( $user, $remember ? 'remember_hours' : 'lifetime_hours' );
		$seconds = $hours > 0 ? $hours * HOUR_IN_SECONDS : $fallback;

		/**
		 * Filters how long a new session lasts.
		 *
		 * @param int      $seconds  From the user's roles, or the WordPress default (2 days, 14 with Remember Me).
		 * @param \WP_User $user     The user.
		 * @param bool     $remember Whether "Remember Me" was ticked.
		 */
		$seconds = (int) apply_filters( 'axle_sessions_session_lifetime', $seconds, $user, $remember );

		return $seconds > 0 ? $seconds : $fallback;
	}

	/**
	 * Seconds between two "last active" writes for the same session.
	 *
	 * @return int
	 */
	public function last_seen_interval(): int {
		/**
		 * Filters how often "last active" is saved, at most, for one session.
		 *
		 * @param int $seconds Default 300 (5 minutes). 0 saves it on every request.
		 */
		return max( 0, min( DAY_IN_SECONDS, (int) apply_filters( 'axle_sessions_last_seen_interval', self::LAST_SEEN_INTERVAL ) ) );
	}

	/**
	 * Whether to store a shortened IP address.
	 *
	 * @param string $ip      Full address.
	 * @param int    $user_id User the session belongs to.
	 * @return bool
	 */
	public function mask_ip( string $ip, int $user_id ): bool {
		/**
		 * Filters whether a session stores a shortened IP address (the last part set to zero).
		 *
		 * @param bool   $mask    From the setting. Default false.
		 * @param string $ip      The full address.
		 * @param int    $user_id The user.
		 */
		return (bool) apply_filters( 'axle_sessions_mask_ip', $this->get( 'mask_ip' ), $ip, $user_id );
	}

	/**
	 * Days a browser and network stay known for the new device email.
	 *
	 * @return int
	 */
	public function device_days(): int {
		/**
		 * Filters how many days a browser and IP address stay known, for the new device email.
		 *
		 * @param int $days From the setting. Default 30.
		 */
		return max( 1, min( 365, (int) apply_filters( 'axle_sessions_device_memory_days', $this->get( 'device_days' ) ) ) );
	}

	/**
	 * Whether the new device email carries a "This wasn't me" link, and the link works.
	 *
	 * @return bool
	 */
	public function not_me_enabled(): bool {
		/**
		 * Filters whether the "This wasn't me" link is on.
		 *
		 * @param bool $enabled From the setting. Default true.
		 */
		return (bool) apply_filters( 'axle_sessions_not_me_enabled', $this->get( 'not_me' ) );
	}

	/**
	 * What "This wasn't me" signs out.
	 *
	 * @param \WP_User $user The account that was reported.
	 * @return string all (every session) or session (only the reported one).
	 */
	public function not_me_scope( \WP_User $user ): string {
		/**
		 * Filters what "This wasn't me" signs out.
		 *
		 * @param string   $scope all signs the account out everywhere, session only the reported session.
		 * @param \WP_User $user  The account that was reported.
		 */
		$scope = apply_filters( 'axle_sessions_not_me_scope', $this->get( 'not_me_scope' ), $user );

		return in_array( $scope, self::NOT_ME_SCOPES, true ) ? (string) $scope : 'all';
	}

	/**
	 * Seconds a "This wasn't me" link stays valid.
	 *
	 * @return int
	 */
	public function not_me_lifetime(): int {
		/**
		 * Filters how long a "This wasn't me" link stays valid.
		 *
		 * @param int $seconds Default 7 days. Kept between 1 hour and 30 days.
		 */
		return max( HOUR_IN_SECONDS, min( 30 * DAY_IN_SECONDS, (int) apply_filters( 'axle_sessions_not_me_lifetime', 7 * DAY_IN_SECONDS ) ) );
	}

	/**
	 * Days sign-in history is kept. 0 keeps none.
	 *
	 * @return int
	 */
	public function history_days(): int {
		/**
		 * Filters how many days sign-in history is kept.
		 *
		 * @param int $days From the setting. Default 90. 0 turns history off.
		 */
		return max( 0, min( 365, (int) apply_filters( 'axle_sessions_history_days', $this->get( 'history_days' ) ) ) );
	}

	/**
	 * The roles whose policies apply to a user.
	 *
	 * On a single site these are the user's roles. On multisite a super admin gets the
	 * Administrator policy on every site, and a user with no role on the current site
	 * gets the roles they have on their primary site. Without that, a session reused on
	 * such a site would have no limit and no idle timeout there.
	 *
	 * @param \WP_User $user User.
	 * @return string[]
	 */
	public function policy_roles( \WP_User $user ): array {
		$roles = array_values( array_map( 'strval', (array) $user->roles ) );

		if ( is_multisite() ) {
			if ( is_super_admin( $user->ID ) ) {
				$roles = array( 'administrator' );
			} elseif ( ! $roles ) {
				$roles = self::primary_site_roles( $user );
			}
		}

		/**
		 * Filters the roles whose session policies apply to a user.
		 *
		 * @param string[] $roles Roles on the current site. On multisite: administrator for super admins, and the
		 *                        roles on the primary site for users with no role on the current one.
		 * @param \WP_User $user  The user.
		 */
		$filtered = (array) apply_filters( 'axle_sessions_policy_roles', $roles, $user );

		return array_values( array_filter( array_map( 'strval', $filtered ) ) );
	}

	/**
	 * A user's roles on their primary site, read from user meta without switching sites.
	 *
	 * @param \WP_User $user User.
	 * @return string[]
	 */
	private static function primary_site_roles( \WP_User $user ): array {
		global $wpdb;

		$site = (int) get_user_meta( $user->ID, 'primary_blog', true );
		$site = $site > 0 ? $site : (int) get_main_site_id();
		if ( $site < 1 || get_current_blog_id() === $site ) {
			return array();
		}

		$caps  = get_user_meta( $user->ID, $wpdb->get_blog_prefix( $site ) . 'capabilities', true );
		$roles = array();
		foreach ( is_array( $caps ) ? $caps : array() as $name => $granted ) {
			// Capabilities given to the user directly sit in the same list. Only roles have a policy.
			if ( $granted && wp_roles()->is_role( (string) $name ) ) {
				$roles[] = (string) $name;
			}
		}

		return $roles;
	}

	/**
	 * The most generous value of one policy setting across a user's roles.
	 *
	 * @param \WP_User $user User.
	 * @param string   $key  Policy setting.
	 * @return int 0 when any role has no limit, or the user has no role.
	 */
	private function most_generous( \WP_User $user, string $key ): int {
		$values = array();
		foreach ( $this->policy_roles( $user ) as $role ) {
			$values[] = (int) $this->policy( (string) $role )[ $key ];
		}

		if ( ! $values || in_array( 0, $values, true ) ) {
			return 0;
		}

		return max( $values );
	}
}
