<?php
/**
 * A dry run of a policy change: whose sessions it would end, and who it would refuse.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions;

defined( 'ABSPATH' ) || exit;

/**
 * Applies proposed policies to every signed-in user without saving or ending anything.
 *
 * The scan runs in slices for a few seconds each, with a cursor, like "Sign everyone out",
 * so a site with thousands of signed-in users never runs one long request. It uses the
 * same rules as the real thing: the most generous value across a user's roles, per-site
 * roles on multisite, idle timeouts against each session's last activity, evict against
 * refuse, and whether a refused person gets the device list.
 *
 * Only what changes is reported. A session that is already idle under the saved policy
 * is not counted, and neither is someone who is refused today as well.
 */
final class PolicyPreview {

	/**
	 * User meta that holds the preview a person is looking at, for up to an hour.
	 */
	public const META = 'axle_sessions_preview';

	private const SLICE    = 100;
	private const MAX_ROWS = 100;

	/**
	 * Saved settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Session store.
	 *
	 * @var Sessions
	 */
	private Sessions $sessions;

	/**
	 * Sets up the preview.
	 *
	 * @param Settings $settings Saved settings.
	 * @param Sessions $sessions Session store.
	 */
	public function __construct( Settings $settings, Sessions $sessions ) {
		$this->settings = $settings;
		$this->sessions = $sessions;
	}

	/**
	 * Starts a scan.
	 *
	 * @param array $changes The settings as they would be saved (the same array Settings::save() takes).
	 * @return array The state to hand to run().
	 */
	public function start( array $changes ): array {
		return array(
			'changes'  => $changes,
			'after'    => 0,
			'scanned'  => 0,
			'sessions' => 0,
			'idle'     => 0,
			'idle_by'  => 0,
			'evicted'  => 0,
			'refused'  => 0,
			'no_way'   => 0,
			'rows'     => array(),
			'more'     => 0,
			'started'  => time(),
			'done'     => false,
		);
	}

	/**
	 * Scans for a few seconds.
	 *
	 * @param array $state  From start() or an earlier run().
	 * @param float $budget Seconds to work. 0 runs to the end.
	 * @return array The state, with `done` set when every signed-in user was looked at.
	 */
	public function run( array $state, float $budget = 4.0 ): array {
		if ( ! empty( $state['done'] ) ) {
			return $state;
		}

		$proposed = $this->settings->with( (array) $state['changes'] );
		$began    = microtime( true );
		$now      = time();

		/**
		 * Filters how many signed-in users one slice of the preview looks at.
		 *
		 * @param int $size Default 100. Kept between 10 and 1000.
		 */
		$slice = max( 10, min( 1000, (int) apply_filters( 'axle_sessions_policy_preview_slice', self::SLICE ) ) );

		while ( true ) {
			$ids = $this->sessions->user_ids_after( array(), (int) $state['after'], $slice );
			if ( ! $ids ) {
				$state['done'] = true;
				break;
			}

			cache_users( $ids );
			foreach ( $ids as $user_id ) {
				$state          = $this->visit( $state, $proposed, (int) $user_id, $now );
				$state['after'] = (int) $user_id;
				if ( $budget > 0 && microtime( true ) - $began > $budget ) {
					return $state;
				}
			}

			if ( count( $ids ) < $slice ) {
				$state['done'] = true;
				break;
			}
		}

		/**
		 * Fires when a policy preview has looked at every signed-in user.
		 *
		 * @param array $state scanned, sessions, idle (sessions that would end), idle_by (users), evicted (users who would lose a session at their next sign-in), refused (users refused at their next sign-in), no_way (refused with no device list), rows and more.
		 */
		do_action( 'axle_sessions_policy_previewed', $state );

		return $state;
	}

	/**
	 * Runs a whole scan, for WP-CLI.
	 *
	 * @param array $changes Settings as they would be saved.
	 * @return array The finished state.
	 */
	public function run_all( array $changes ): array {
		return $this->run( $this->start( $changes ), 0.0 );
	}

	/**
	 * What the proposed settings do to one user.
	 *
	 * @param array    $state    State.
	 * @param Settings $proposed Settings with the changes applied.
	 * @param int      $user_id  User ID.
	 * @param int      $now      Time.
	 * @return array The state.
	 */
	private function visit( array $state, Settings $proposed, int $user_id, int $now ): array {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return $state;
		}

		++$state['scanned'];
		$sessions = $this->sessions->for_user( $user_id );
		if ( ! $sessions ) {
			return $state;
		}
		$state['sessions'] += count( $sessions );

		$old_minutes = $this->settings->idle_timeout( $user );
		$new_minutes = $proposed->idle_timeout( $user );
		$ends        = 0;
		$active      = 0;
		foreach ( $sessions as $session ) {
			if ( Sessions::is_idle( $session, $new_minutes, $now ) ) {
				if ( ! Sessions::is_idle( $session, $old_minutes, $now ) ) {
					++$ends;
				}
			} else {
				++$active;
			}
		}

		$old_active = 0;
		foreach ( $sessions as $session ) {
			if ( ! Sessions::is_idle( $session, $old_minutes, $now ) ) {
				++$old_active;
			}
		}

		$evict   = $this->over_limit( $proposed, $user, $active ) > $this->over_limit( $this->settings, $user, $old_active );
		$refused = $this->refuses( $proposed, $user, $active ) && ! $this->refuses( $this->settings, $user, $old_active );
		$no_way  = $refused && ! $proposed->device_swap_enabled( $user );

		if ( 0 === $ends && ! $evict && ! $refused ) {
			return $state;
		}

		$state['idle']    += $ends;
		$state['idle_by'] += $ends > 0 ? 1 : 0;
		$state['evicted'] += $evict ? 1 : 0;
		$state['refused'] += $refused ? 1 : 0;
		$state['no_way']  += $no_way ? 1 : 0;

		if ( count( $state['rows'] ) >= self::MAX_ROWS ) {
			++$state['more'];

			return $state;
		}

		$state['rows'][] = array(
			'user'    => $user_id,
			'login'   => (string) $user->user_login,
			'roles'   => array_values( array_map( 'strval', $proposed->policy_roles( $user ) ) ),
			'ends'    => $ends,
			'evict'   => $evict,
			'refused' => $refused,
			'no_way'  => $no_way,
			'max'     => $proposed->max_sessions( $user ),
		);

		return $state;
	}

	/**
	 * How many sessions the next sign-in would sign out under a policy, in evict mode.
	 *
	 * @param Settings $settings Settings to apply.
	 * @param \WP_User $user     The user.
	 * @param int      $active   Sessions that are not idle.
	 * @return int
	 */
	private function over_limit( Settings $settings, \WP_User $user, int $active ): int {
		$max = $settings->max_sessions( $user );
		if ( $max < 1 || 'evict_oldest' !== $settings->limit_mode( $user ) ) {
			return 0;
		}

		return max( 0, $active - $max + 1 );
	}

	/**
	 * Whether the next sign-in is refused under a policy.
	 *
	 * @param Settings $settings Settings to apply.
	 * @param \WP_User $user     The user.
	 * @param int      $active   Sessions that are not idle.
	 * @return bool
	 */
	private function refuses( Settings $settings, \WP_User $user, int $active ): bool {
		$max = $settings->max_sessions( $user );

		return $max > 0 && 'block' === $settings->limit_mode( $user ) && $active >= $max;
	}
}
