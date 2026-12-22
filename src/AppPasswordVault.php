<?php
/**
 * A short Undo for revoked application passwords.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps each application password this plugin revokes for a few days, so a wrong click can be undone.
 *
 * "Sign everyone out" and "This wasn't me" revoke application passwords, and the payment
 * webhook, the mobile app or the backup service that used one stops working. Core has no call
 * that puts an existing password back, so the revoked item (with its hash, never the secret
 * itself, which nobody has) is kept in a private user meta for 7 days and written back into
 * the account's own list when someone presses Restore.
 *
 * A key that may have been made by the intruder, one created after the reported session
 * started, is never restored in bulk: it needs its own deliberate click.
 */
final class AppPasswordVault {

	public const META = 'axle_sessions_app_vault';

	public const CURSOR = 'axle_sessions_vault_cursor';

	/**
	 * Whether keys are kept after a revoke.
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		return self::days() > 0;
	}

	/**
	 * Days a revoked key can be restored.
	 *
	 * @return int 0 keeps nothing.
	 */
	public static function days(): int {
		/**
		 * Filters how many days a revoked application password can be restored.
		 *
		 * Nothing is kept for a key when this is 0. The hash of the key is held until then.
		 *
		 * @param int $days Default 7. Kept between 0 and 30.
		 */
		return max( 0, min( 30, (int) apply_filters( 'axle_sessions_app_vault_days', 7 ) ) );
	}

	/**
	 * Keeps a key that was just revoked.
	 *
	 * @param int        $user_id User ID.
	 * @param array|null $item    The key as core stored it, from AppPasswords::raw().
	 * @param string     $context not_me, incident, cli, or a caller's own.
	 * @param bool       $suspect Whether it may have been made by an intruder.
	 */
	public static function keep( int $user_id, ?array $item, string $context, bool $suspect ): void {
		if ( null === $item || ! self::enabled() || '' === (string) ( $item['uuid'] ?? '' ) ) {
			return;
		}

		$vault                  = self::load( $user_id );
		$vault[ $item['uuid'] ] = array(
			'item'    => array(
				'uuid'      => (string) $item['uuid'],
				'app_id'    => (string) ( $item['app_id'] ?? '' ),
				'name'      => (string) ( $item['name'] ?? '' ),
				'password'  => (string) ( $item['password'] ?? '' ),
				'created'   => (int) ( $item['created'] ?? 0 ),
				'last_used' => isset( $item['last_used'] ) ? (int) $item['last_used'] : null,
				'last_ip'   => isset( $item['last_ip'] ) ? (string) $item['last_ip'] : null,
			),
			'revoked' => time(),
			'context' => sanitize_key( $context ),
			'suspect' => $suspect,
		);

		update_user_meta( $user_id, self::META, $vault );
	}

	/**
	 * The keys of an account that can still be restored, without their hashes.
	 *
	 * @param int $user_id User ID.
	 * @return array<int, array{uuid: string, name: string, created: int, last_used: int, last_ip: string, revoked: int, expires: int, context: string, suspect: bool}> Newest first.
	 */
	public static function entries( int $user_id ): array {
		$rows = array();
		foreach ( self::load( $user_id ) as $entry ) {
			$item   = $entry['item'];
			$rows[] = array(
				'uuid'      => $item['uuid'],
				'name'      => $item['name'],
				'created'   => $item['created'],
				'last_used' => (int) $item['last_used'],
				'last_ip'   => (string) $item['last_ip'],
				'revoked'   => $entry['revoked'],
				'expires'   => $entry['revoked'] + self::days() * DAY_IN_SECONDS,
				'context'   => $entry['context'],
				'suspect'   => $entry['suspect'],
			);
		}

		usort(
			$rows,
			static function ( array $a, array $b ): int {
				return $b['revoked'] <=> $a['revoked'];
			}
		);

		return $rows;
	}

	/**
	 * Every restorable key on the site, for the people the current user may manage.
	 *
	 * @param bool $check_caps Leave out accounts the current user may not manage. WP-CLI turns it off.
	 * @return array<int, array> Each entry from entries() plus `user` (the user ID).
	 */
	public static function all_entries( bool $check_caps = true ): array {
		/**
		 * Filters how many accounts with revoked keys the Sessions screen looks at.
		 *
		 * @param int $limit Default 200. Kept between 10 and 2000.
		 */
		$limit = max( 10, min( 2000, (int) apply_filters( 'axle_sessions_app_vault_screen_limit', 200 ) ) );
		$ids   = get_users(
			array(
				'fields'       => 'ID',
				'number'       => $limit,
				'meta_key'     => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_compare' => 'EXISTS',
				'orderby'      => 'ID',
				'blog_id'      => 0,
			)
		);

		$rows = array();
		foreach ( array_map( 'intval', (array) $ids ) as $user_id ) {
			if ( $check_caps && ! Access::can_manage( $user_id ) ) {
				continue;
			}
			foreach ( self::entries( $user_id ) as $row ) {
				if ( $check_caps && ! self::may_restore( $user_id, $row['context'] ) ) {
					continue;
				}
				$rows[] = $row + array( 'user' => $user_id );
			}
		}

		usort(
			$rows,
			static function ( array $a, array $b ): int {
				return $b['revoked'] <=> $a['revoked'];
			}
		);

		return $rows;
	}

	/**
	 * Whether the current user may restore a key that was revoked in this context.
	 *
	 * The account whose keys were cut off must not be able to undo it: whoever signs in as that
	 * account next could be the intruder. The owner may only restore a key they reported
	 * themselves with "This wasn't me".
	 *
	 * @param int    $user_id The account the key belongs to.
	 * @param string $context How it was revoked: not_me, incident, cli, or a caller's own.
	 * @return bool
	 */
	public static function may_restore( int $user_id, string $context ): bool {
		$allowed = Access::can_manage( $user_id ) && ( get_current_user_id() !== $user_id || 'not_me' === $context );

		/**
		 * Filters whether the current user may restore a revoked application password.
		 *
		 * @param bool   $allowed Default: the user may manage the account, and is not the account itself unless the owner reported the key.
		 * @param int    $user_id The account.
		 * @param string $context not_me, incident, cli, or a caller's own.
		 */
		return (bool) apply_filters( 'axle_sessions_can_restore_keys', $allowed, $user_id, $context );
	}

	/**
	 * Puts a revoked key back, with the same secret.
	 *
	 * Writes straight into the account's list, so core's "application password created"
	 * action and its email do not fire again. The caller checks who may do this.
	 *
	 * @param int    $user_id       User ID.
	 * @param string $uuid          The key.
	 * @param bool   $allow_suspect Restore a key that may have been made by an intruder.
	 * @return array{uuid: string, name: string, created: int, last_used: int}|\WP_Error
	 */
	public static function restore( int $user_id, string $uuid, bool $allow_suspect = false ) {
		if ( ! AppPasswords::is_supported() ) {
			return new \WP_Error( 'axle_sessions_vault_unsupported', __( 'This site does not use application passwords.', 'axle-sessions' ) );
		}

		$vault = self::load( $user_id );
		if ( ! isset( $vault[ $uuid ] ) ) {
			return new \WP_Error( 'axle_sessions_vault_missing', __( 'That application password can no longer be restored. It was restored already, or its time ran out.', 'axle-sessions' ) );
		}

		$entry = $vault[ $uuid ];
		if ( $entry['suspect'] && ! $allow_suspect ) {
			return new \WP_Error( 'axle_sessions_vault_suspect', __( 'This application password was made after the reported sign-in started, so it may belong to the intruder. Restore it on its own, once you are sure.', 'axle-sessions' ) );
		}

		if ( function_exists( 'wp_is_application_passwords_available_for_user' ) && ! wp_is_application_passwords_available_for_user( $user_id ) ) {
			return new \WP_Error( 'axle_sessions_vault_unavailable', __( 'Application passwords are turned off for this account.', 'axle-sessions' ) );
		}

		$passwords = get_user_meta( $user_id, \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS, true );
		$passwords = is_array( $passwords ) ? $passwords : array();
		foreach ( $passwords as $existing ) {
			if ( is_array( $existing ) && ( $existing['uuid'] ?? '' ) === $uuid ) {
				return new \WP_Error( 'axle_sessions_vault_exists', __( 'That application password is already on the account.', 'axle-sessions' ) );
			}
		}

		$passwords[] = $entry['item'];
		// update_user_meta() removes slashes, and since WordPress 7.2 core adds them before it saves a key.
		update_user_meta( $user_id, \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS, wp_slash( $passwords ) );

		unset( $vault[ $uuid ] );
		self::save( $user_id, $vault );

		$row = array(
			'uuid'      => $entry['item']['uuid'],
			'name'      => $entry['item']['name'],
			'created'   => $entry['item']['created'],
			'last_used' => (int) $entry['item']['last_used'],
		);

		/**
		 * Fires after a revoked application password was put back.
		 *
		 * Core's own creation action does not fire, so no new email goes out.
		 *
		 * @param int      $user_id The account.
		 * @param array    $row     uuid, name, created and last_used. The secret is never included.
		 * @param string   $context How it was revoked: not_me, incident, cli.
		 * @param bool     $suspect Whether it may have been made by an intruder.
		 */
		do_action( 'axle_sessions_app_password_restored', $user_id, $row, $entry['context'], $entry['suspect'] );

		return $row;
	}

	/**
	 * Restores every key of an account that is not flagged, for the "Restore all" button and WP-CLI.
	 *
	 * @param int $user_id User ID.
	 * @return array<int, array> The keys that came back.
	 */
	public static function restore_safe( int $user_id ): array {
		$back = array();
		foreach ( self::entries( $user_id ) as $row ) {
			if ( $row['suspect'] ) {
				continue;
			}
			$result = self::restore( $user_id, $row['uuid'] );
			if ( ! $result instanceof \WP_Error ) {
				$back[] = $result;
			}
		}

		return $back;
	}

	/**
	 * Forgets an account's revoked keys.
	 *
	 * @param int $user_id User ID.
	 * @return bool Whether there was anything.
	 */
	public static function forget( int $user_id ): bool {
		$had = is_array( get_user_meta( $user_id, self::META, true ) );
		delete_user_meta( $user_id, self::META );

		return $had;
	}

	/**
	 * Removes keys whose time ran out, for a batch of accounts.
	 *
	 * @param Sessions $sessions Session store, for its paged user query.
	 * @param int      $after    Start after this user ID.
	 * @param int      $limit    Accounts to look at.
	 * @return array{users: int, removed: int, last: int, done: bool}
	 */
	public static function prune( Sessions $sessions, int $after, int $limit ): array {
		$result = array(
			'users'   => 0,
			'removed' => 0,
			'last'    => $after,
			'done'    => true,
		);

		$ids = $sessions->user_ids_after(
			array( 'meta_key' => self::META ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			$after,
			$limit
		);

		foreach ( $ids as $user_id ) {
			$stored = get_user_meta( $user_id, self::META, true );
			$before = is_array( $stored ) ? count( $stored ) : 0;
			$kept   = self::load( $user_id );
			self::save( $user_id, $kept );

			++$result['users'];
			$result['removed'] += max( 0, $before - count( $kept ) );
			$result['last']     = $user_id;
		}

		$result['done'] = count( $ids ) < $limit;

		return $result;
	}

	/**
	 * A user's live vault: expired and malformed entries are left out.
	 *
	 * @param int $user_id User ID.
	 * @return array<string, array{item: array, revoked: int, context: string, suspect: bool}>
	 */
	private static function load( int $user_id ): array {
		$stored = $user_id > 0 ? get_user_meta( $user_id, self::META, true ) : array();
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$cutoff = time() - self::days() * DAY_IN_SECONDS;
		$live   = array();
		foreach ( $stored as $uuid => $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['item'], $entry['revoked'] ) || ! is_array( $entry['item'] ) || (int) $entry['revoked'] < $cutoff ) {
				continue;
			}
			$live[ (string) $uuid ] = array(
				'item'    => $entry['item'],
				'revoked' => (int) $entry['revoked'],
				'context' => (string) ( $entry['context'] ?? '' ),
				'suspect' => ! empty( $entry['suspect'] ),
			);
		}

		return $live;
	}

	/**
	 * Saves a user's vault, or removes it when it is empty.
	 *
	 * @param int   $user_id User ID.
	 * @param array $vault   From load().
	 */
	private static function save( int $user_id, array $vault ): void {
		if ( $vault ) {
			update_user_meta( $user_id, self::META, $vault );
		} else {
			delete_user_meta( $user_id, self::META );
		}
	}
}
