<?php
/**
 * What each browser session changed that matters for security.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a short list of security changes, tagged with the session that made them.
 *
 * When someone presses "This wasn't me", the next question is what that session did
 * before it was signed out: did it change an email address, add an administrator, turn
 * Two Factor off? Each entry holds the value before and after, so the report can offer to
 * put it back (see PutBack).
 *
 * Only changes made from a browser session are listed. Requests with an application
 * password, WP-CLI and cron have no session and are not tagged. Entries are kept 30 days
 * and at most 100 per account, in the account whose session made the change.
 */
final class Journal implements Service {

	public const META = 'axle_sessions_journal';

	private const MAX = 100;

	/**
	 * Session store.
	 *
	 * @var Sessions
	 */
	private Sessions $sessions;

	/**
	 * Set while a change is being put back, so it is not listed as a new change.
	 *
	 * @var bool
	 */
	private static bool $muted = false;

	/**
	 * Sets up the journal.
	 *
	 * @param Sessions $sessions Session store.
	 */
	public function __construct( Sessions $sessions ) {
		$this->sessions = $sessions;
	}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'profile_update', array( $this, 'on_profile_update' ), 10, 3 );
		add_action( 'set_user_role', array( $this, 'on_role' ), 10, 3 );
		add_action( 'user_register', array( $this, 'on_user_register' ), 10, 1 );
		add_action( 'wp_create_application_password', array( $this, 'on_app_password' ), 20, 2 );
		add_action( 'activated_plugin', array( $this, 'on_plugin' ), 10, 2 );
		add_action( 'updated_option', array( $this, 'on_option' ), 10, 3 );
		add_action( 'update_user_meta', array( $this, 'on_user_meta' ), 10, 4 );
		add_action( 'delete_user_meta', array( $this, 'on_user_meta_deleted' ), 10, 4 );
	}

	/**
	 * Runs a callback without listing what it changes.
	 *
	 * @param callable $callback What to run.
	 * @return mixed What the callback returns.
	 */
	public static function silently( callable $callback ) {
		$before      = self::$muted;
		self::$muted = true;
		try {
			return $callback();
		} finally {
			self::$muted = $before;
		}
	}

	/**
	 * Options whose change is listed.
	 *
	 * @return string[]
	 */
	public static function watched_options(): array {
		/**
		 * Filters the options whose change is listed for the session that made it.
		 *
		 * Only options that Put back can restore with a plain update make sense here.
		 *
		 * @param string[] $options Default admin_email, users_can_register and default_role.
		 */
		$options = (array) apply_filters( 'axle_sessions_journal_options', array( 'admin_email', 'users_can_register', 'default_role' ) );

		return array_values( array_filter( array_map( 'sanitize_key', $options ) ) );
	}

	/**
	 * Account meta whose change is listed: Two Factor's own settings.
	 *
	 * @return string[]
	 */
	public static function watched_meta(): array {
		/**
		 * Filters the user meta keys whose change is listed, such as the ones Two Factor keeps its providers in.
		 *
		 * @param string[] $keys Default _two_factor_enabled_providers and _two_factor_provider.
		 */
		return array_values( array_map( 'strval', (array) apply_filters( 'axle_sessions_journal_meta', array( '_two_factor_enabled_providers', '_two_factor_provider' ) ) ) );
	}

	/**
	 * An email address was changed.
	 *
	 * @param mixed $user_id  User ID.
	 * @param mixed $old_user The user before the update.
	 * @param mixed $userdata The data that was saved.
	 */
	public function on_profile_update( $user_id, $old_user = null, $userdata = array() ): void {
		if ( ! is_object( $old_user ) || ! isset( $old_user->user_email ) ) {
			return;
		}

		$user = get_userdata( (int) $user_id );
		$new  = is_array( $userdata ) && isset( $userdata['user_email'] ) ? (string) $userdata['user_email'] : ( $user ? (string) $user->user_email : '' );
		if ( '' === $new || 0 === strcasecmp( (string) $old_user->user_email, $new ) ) {
			return;
		}

		$this->record(
			array(
				'type'   => 'email',
				'user'   => (int) $user_id,
				'label'  => $user ? (string) $user->user_login : '',
				'before' => (string) $old_user->user_email,
				'after'  => $new,
			)
		);
	}

	/**
	 * A user's role was changed.
	 *
	 * @param mixed $user_id   User ID.
	 * @param mixed $role      The new role.
	 * @param mixed $old_roles The roles before.
	 */
	public function on_role( $user_id, $role = '', $old_roles = array() ): void {
		$old = array_values( array_map( 'strval', (array) $old_roles ) );
		if ( ! $old || array( (string) $role ) === $old ) {
			// A new account gets its role while it is created, and that is listed as a new user.
			return;
		}

		$user = get_userdata( (int) $user_id );
		$this->record(
			array(
				'type'   => 'role',
				'user'   => (int) $user_id,
				'label'  => $user ? (string) $user->user_login : '',
				'before' => $old,
				'after'  => $user ? array_values( array_map( 'strval', (array) $user->roles ) ) : array( (string) $role ),
			)
		);
	}

	/**
	 * An account was added.
	 *
	 * @param mixed $user_id User ID.
	 */
	public function on_user_register( $user_id ): void {
		$user = get_userdata( (int) $user_id );
		if ( ! $user ) {
			return;
		}

		$this->record(
			array(
				'type'   => 'user_added',
				'user'   => (int) $user_id,
				'label'  => (string) $user->user_login,
				'before' => null,
				'after'  => array_values( array_map( 'strval', (array) $user->roles ) ),
			)
		);
	}

	/**
	 * An application password was made, from a browser session.
	 *
	 * @param mixed $user_id  The account the key belongs to.
	 * @param mixed $new_item The key.
	 */
	public function on_app_password( $user_id, $new_item = array() ): void {
		if ( ! is_array( $new_item ) || '' === (string) ( $new_item['uuid'] ?? '' ) ) {
			return;
		}

		$this->record(
			array(
				'type'   => 'app_password',
				'user'   => (int) $user_id,
				'label'  => (string) ( $new_item['name'] ?? '' ),
				'object' => (string) $new_item['uuid'],
				'before' => null,
				'after'  => (string) $new_item['uuid'],
			)
		);
	}

	/**
	 * A plugin was turned on.
	 *
	 * @param mixed $plugin       Plugin file.
	 * @param mixed $network_wide Whether it was turned on for the network.
	 */
	public function on_plugin( $plugin, $network_wide = false ): void {
		$this->record(
			array(
				'type'    => 'plugin',
				'label'   => (string) $plugin,
				'object'  => (string) $plugin,
				'network' => (bool) $network_wide,
				'before'  => false,
				'after'   => true,
			)
		);
	}

	/**
	 * One of the watched options changed.
	 *
	 * @param mixed $option    Option name.
	 * @param mixed $old_value Value before.
	 * @param mixed $value     Value now.
	 */
	public function on_option( $option, $old_value = null, $value = null ): void {
		if ( ! in_array( (string) $option, self::watched_options(), true ) || ! is_scalar( $old_value ) || ! is_scalar( $value ) || (string) $old_value === (string) $value ) {
			return;
		}

		$this->record(
			array(
				'type'   => 'option',
				'label'  => (string) $option,
				'object' => (string) $option,
				'before' => (string) $old_value,
				'after'  => (string) $value,
			)
		);
	}

	/**
	 * Two Factor's settings were changed. Runs before core saves the value.
	 *
	 * @param mixed $meta_id   Meta ID.
	 * @param mixed $user_id   User ID.
	 * @param mixed $meta_key  Meta key.
	 * @param mixed $meta_value The new value.
	 */
	public function on_user_meta( $meta_id, $user_id = 0, $meta_key = '', $meta_value = null ): void {
		if ( ! in_array( (string) $meta_key, self::watched_meta(), true ) ) {
			return;
		}

		$before = get_user_meta( (int) $user_id, (string) $meta_key, true );
		if ( $before === $meta_value || ( is_array( $before ) && is_array( $meta_value ) && $before == $meta_value ) ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Lists compared by content.
			return;
		}

		$this->record_meta( (int) $user_id, (string) $meta_key, $before, $meta_value );
	}

	/**
	 * Two Factor's settings were removed. Runs before core deletes the value.
	 *
	 * @param mixed $meta_ids   Meta IDs.
	 * @param mixed $user_id    User ID.
	 * @param mixed $meta_key   Meta key.
	 * @param mixed $meta_value Value filter.
	 */
	public function on_user_meta_deleted( $meta_ids, $user_id = 0, $meta_key = '', $meta_value = null ): void {
		if ( ! in_array( (string) $meta_key, self::watched_meta(), true ) ) {
			return;
		}

		$before = get_user_meta( (int) $user_id, (string) $meta_key, true );
		if ( '' === $before || array() === $before ) {
			return;
		}

		$this->record_meta( (int) $user_id, (string) $meta_key, $before, '' );
	}

	/**
	 * Lists a change to an account's Two Factor settings.
	 *
	 * @param int    $user_id  The account.
	 * @param string $meta_key Meta key.
	 * @param mixed  $before   Value before.
	 * @param mixed  $after    Value after.
	 */
	private function record_meta( int $user_id, string $meta_key, $before, $after ): void {
		$user = get_userdata( $user_id );
		$this->record(
			array(
				'type'   => 'two_factor',
				'user'   => $user_id,
				'label'  => $user ? (string) $user->user_login : '',
				'object' => $meta_key,
				'before' => $before,
				'after'  => $after,
			)
		);
	}

	/**
	 * Adds an entry for the session making this request.
	 *
	 * @param array $entry type, label, before, after, and user, object or network where they apply.
	 * @return string The entry's ID, or an empty string when nothing was listed.
	 */
	public function record( array $entry ): string {
		$actor  = get_current_user_id();
		$handle = $this->current_handle( $actor );
		if ( self::$muted || '' === $handle ) {
			return '';
		}

		$entry = array_merge(
			array(
				'user'    => 0,
				'object'  => '',
				'network' => false,
				'before'  => null,
				'after'   => null,
			),
			$entry,
			array(
				'id'     => substr( bin2hex( random_bytes( 6 ) ), 0, 10 ),
				'handle' => $handle,
				'time'   => time(),
				'done'   => 0,
			)
		);

		/**
		 * Filters a security change before it is listed for its session. Return false to leave it out.
		 *
		 * @param array|false $entry  id, handle, time, type (email, role, user_added, app_password, plugin, option, two_factor), label, user, object, network, before and after.
		 * @param int         $actor  The account whose session made the change.
		 */
		$entry = apply_filters( 'axle_sessions_journal_entry', $entry, $actor );
		if ( ! is_array( $entry ) ) {
			return '';
		}

		$list = $this->load( $actor );
		array_unshift( $list, $entry );

		/**
		 * Filters how many security changes are kept per account.
		 *
		 * @param int $max Default 100. Kept between 10 and 500.
		 */
		$max = max( 10, min( 500, (int) apply_filters( 'axle_sessions_journal_max', self::MAX ) ) );
		// update_user_meta() removes slashes, and a value kept here may hold a PHP class name.
		update_user_meta( $actor, self::META, wp_slash( array_slice( $list, 0, $max ) ) );

		/**
		 * Fires when a security change was listed for the session that made it.
		 *
		 * @param array $entry The entry.
		 * @param int   $actor The account whose session made it.
		 */
		do_action( 'axle_sessions_journal_recorded', $entry, $actor );

		return (string) $entry['id'];
	}

	/**
	 * The handle of the session making this request.
	 *
	 * @param int $actor Signed-in user.
	 * @return string Empty without a browser session.
	 */
	private function current_handle( int $actor ): string {
		if ( $actor < 1 ) {
			return '';
		}
		$verifier = $this->sessions->current_verifier();

		return '' === $verifier ? '' : $this->sessions->handle( $actor, $verifier );
	}

	/**
	 * An account's entries that have not expired.
	 *
	 * @param int $actor The account whose sessions made them.
	 * @return array[]
	 */
	private function load( int $actor ): array {
		$stored = $actor > 0 ? get_user_meta( $actor, self::META, true ) : array();
		if ( ! is_array( $stored ) ) {
			return array();
		}

		/**
		 * Filters how many days a listed change is kept.
		 *
		 * @param int $days Default 30. Kept between 1 and 365.
		 */
		$cutoff = time() - max( 1, min( 365, (int) apply_filters( 'axle_sessions_journal_days', 30 ) ) ) * DAY_IN_SECONDS;

		return array_values(
			array_filter(
				$stored,
				static function ( $entry ) use ( $cutoff ): bool {
					return is_array( $entry ) && isset( $entry['id'], $entry['type'], $entry['time'] ) && (int) $entry['time'] >= $cutoff;
				}
			)
		);
	}

	/**
	 * The changes one session made, newest first.
	 *
	 * @param int    $actor  The account whose session it was.
	 * @param string $handle Session handle. Empty for every session of the account.
	 * @return array[]
	 */
	public function entries( int $actor, string $handle = '' ): array {
		return array_values(
			array_filter(
				$this->load( $actor ),
				static function ( array $entry ) use ( $handle ): bool {
					return '' === $handle || ( $entry['handle'] ?? '' ) === $handle;
				}
			)
		);
	}

	/**
	 * One entry.
	 *
	 * @param int    $actor The account whose session made it.
	 * @param string $id    Entry ID.
	 * @return array|null
	 */
	public function entry( int $actor, string $id ): ?array {
		foreach ( $this->load( $actor ) as $entry ) {
			if ( (string) $entry['id'] === $id ) {
				return $entry;
			}
		}

		return null;
	}

	/**
	 * Marks an entry as put back.
	 *
	 * @param int    $actor The account whose session made it.
	 * @param string $id    Entry ID.
	 */
	public function mark_done( int $actor, string $id ): void {
		$list = $this->load( $actor );
		foreach ( $list as $index => $entry ) {
			if ( (string) $entry['id'] === $id ) {
				$list[ $index ]['done'] = time();
			}
		}
		update_user_meta( $actor, self::META, wp_slash( $list ) );
	}

	/**
	 * Removes an account's entries.
	 *
	 * @param int $actor User ID.
	 * @return bool Whether there was anything.
	 */
	public function forget( int $actor ): bool {
		$had = is_array( get_user_meta( $actor, self::META, true ) );
		delete_user_meta( $actor, self::META );

		return $had;
	}

	/**
	 * The changes other accounts made to one account, such as a new email address.
	 *
	 * The list is kept on the account that made the change, so these are not found by looking
	 * at the account they are about.
	 *
	 * @param int $user_id The account the changes are about.
	 * @return array[] The entries, each with the account that made it as `actor`.
	 */
	public function about( int $user_id ): array {
		$found = array();
		foreach ( $this->actors() as $actor ) {
			if ( $actor === $user_id ) {
				continue;
			}
			foreach ( $this->load( $actor ) as $entry ) {
				if ( (int) ( $entry['user'] ?? 0 ) === $user_id ) {
					$found[] = $entry + array( 'actor' => $actor );
				}
			}
		}

		return $found;
	}

	/**
	 * Removes the changes other accounts made to one account.
	 *
	 * @param int $user_id The account the changes are about.
	 * @return bool Whether there was anything.
	 */
	public function forget_about( int $user_id ): bool {
		$had = false;
		foreach ( $this->actors() as $actor ) {
			if ( $actor === $user_id ) {
				continue;
			}
			$list = $this->load( $actor );
			$keep = array_values(
				array_filter(
					$list,
					static function ( array $entry ) use ( $user_id ): bool {
						return (int) ( $entry['user'] ?? 0 ) !== $user_id;
					}
				)
			);
			if ( count( $keep ) === count( $list ) ) {
				continue;
			}
			$had = true;
			if ( $keep ) {
				update_user_meta( $actor, self::META, wp_slash( $keep ) );
			} else {
				delete_user_meta( $actor, self::META );
			}
		}

		return $had;
	}

	/**
	 * The accounts that have a list of changes.
	 *
	 * @return int[]
	 */
	private function actors(): array {
		/**
		 * Filters how many accounts with a list of security changes are looked at for a privacy request.
		 *
		 * @param int $limit Default 500. Kept between 10 and 5000.
		 */
		$limit = max( 10, min( 5000, (int) apply_filters( 'axle_sessions_journal_scan_limit', 500 ) ) );

		return array_map(
			'intval',
			(array) get_users(
				array(
					'fields'       => 'ID',
					'number'       => $limit,
					'meta_key'     => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_compare' => 'EXISTS',
					'orderby'      => 'ID',
					'blog_id'      => 0,
				)
			)
		);
	}
}
