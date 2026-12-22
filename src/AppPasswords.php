<?php
/**
 * Application passwords: the door that stays open after a sign out.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions;

defined( 'ABSPATH' ) || exit;

/**
 * Lists and revokes application passwords for "This wasn't me" and "Sign everyone out".
 *
 * Signing a session out, or changing a password, does nothing to an
 * application password. Someone who made one in a hijacked session keeps REST
 * and XML-RPC access until it is revoked. So every incident revokes them too.
 *
 * Passwords are removed one by one through core's own delete call, so core's
 * `wp_delete_application_password` action fires for each, and other plugins
 * (Elevate, Axle Agent Approvals, audit logs) can listen to either that action or
 * this plugin's `axle_sessions_app_passwords_revoked`.
 */
final class AppPasswords {

	/**
	 * Whether this site can have application passwords at all.
	 *
	 * @return bool
	 */
	public static function is_supported(): bool {
		return class_exists( 'WP_Application_Passwords' );
	}

	/**
	 * A user's application passwords, described without their secrets.
	 *
	 * @param int $user_id User ID.
	 * @param int $since   Only passwords created at or after this time. 0 for all.
	 * @return array<int, array{uuid: string, name: string, created: int, last_used: int}>
	 */
	public static function list_for_user( int $user_id, int $since = 0 ): array {
		if ( $user_id < 1 || ! self::is_supported() ) {
			return array();
		}

		$rows = array();
		foreach ( (array) \WP_Application_Passwords::get_user_application_passwords( $user_id ) as $item ) {
			if ( '' === $item['uuid'] || $item['created'] < $since ) {
				continue;
			}
			$rows[] = array(
				'uuid'      => $item['uuid'],
				'name'      => $item['name'],
				'created'   => $item['created'],
				'last_used' => (int) $item['last_used'],
			);
		}

		return $rows;
	}

	/**
	 * One application password, described without its secret.
	 *
	 * @param int    $user_id User ID.
	 * @param string $uuid    Its UUID.
	 * @return array{uuid: string, name: string, created: int, last_used: int, last_ip: string}|null Null when it does not exist.
	 */
	public static function get( int $user_id, string $uuid ): ?array {
		if ( $user_id < 1 || '' === $uuid || ! self::is_supported() ) {
			return null;
		}

		$item = \WP_Application_Passwords::get_user_application_password( $user_id, $uuid );
		if ( ! is_array( $item ) ) {
			return null;
		}

		return array(
			'uuid'      => (string) $item['uuid'],
			'name'      => (string) $item['name'],
			'created'   => (int) $item['created'],
			'last_used' => (int) ( $item['last_used'] ?? 0 ),
			'last_ip'   => (string) ( $item['last_ip'] ?? '' ),
		);
	}

	/**
	 * One application password with every stored field, hash included. Only the vault keeps this.
	 *
	 * @param int    $user_id User ID.
	 * @param string $uuid    Its UUID.
	 * @return array|null
	 */
	public static function raw( int $user_id, string $uuid ): ?array {
		if ( $user_id < 1 || '' === $uuid || ! self::is_supported() ) {
			return null;
		}

		$item = \WP_Application_Passwords::get_user_application_password( $user_id, $uuid );

		return is_array( $item ) ? $item : null;
	}

	/**
	 * Revokes one application password.
	 *
	 * @param int    $user_id User ID.
	 * @param string $uuid    Its UUID.
	 * @param string $context not_me, or a caller's own.
	 * @return array{uuid: string, name: string, created: int, last_used: int}|null The revoked password, or null when there was none.
	 */
	public static function revoke_one( int $user_id, string $uuid, string $context ): ?array {
		$item = self::get( $user_id, $uuid );
		$raw  = self::raw( $user_id, $uuid );
		if ( null === $item || true !== \WP_Application_Passwords::delete_application_password( $user_id, $uuid ) ) {
			return null;
		}

		// A key somebody reported as not theirs is only ever put back on purpose, one at a time.
		AppPasswordVault::keep( $user_id, $raw, $context, true );

		$row = array(
			'uuid'      => $item['uuid'],
			'name'      => $item['name'],
			'created'   => $item['created'],
			'last_used' => $item['last_used'],
		);

		/** This action is documented in src/AppPasswords.php */
		do_action( 'axle_sessions_app_passwords_revoked', $user_id, array( $row ), $context );

		return $row;
	}

	/**
	 * Revokes a user's application passwords.
	 *
	 * @param int    $user_id User ID.
	 * @param string $context not_me, incident, cli, or a caller's own.
	 * @param int    $since   Only passwords created at or after this time. 0 revokes all.
	 * @param int    $suspect Passwords created after this time may have been made by the intruder, so they are only put back one at a time. 0 for none. An incident also flags the keys made in the last 30 days.
	 * @return array<int, array{uuid: string, name: string, created: int, last_used: int}> The passwords that were revoked.
	 */
	public static function revoke_for_user( int $user_id, string $context, int $since = 0, int $suspect = 0 ): array {
		$revoked = array();
		$recent  = 0;
		if ( 'incident' === $context ) {
			/**
			 * Filters how many days back a key made before an incident still counts as possibly the intruder's.
			 *
			 * An incident has no reported sign-in to compare against, so a key made in this window is not
			 * restored in bulk. It can still be restored on its own. 0 flags only keys made after the job started.
			 *
			 * @param int $days Default 30. Kept between 0 and 365.
			 */
			$days   = max( 0, min( 365, (int) apply_filters( 'axle_sessions_incident_suspect_days', 30 ) ) );
			$recent = $days > 0 ? time() - $days * DAY_IN_SECONDS : 0;
		}
		foreach ( self::list_for_user( $user_id, $since ) as $row ) {
			$raw = self::raw( $user_id, $row['uuid'] );
			if ( true === \WP_Application_Passwords::delete_application_password( $user_id, $row['uuid'] ) ) {
				$revoked[] = $row;
				$flagged   = ( $suspect > 0 && $row['created'] > $suspect ) || ( $recent > 0 && $row['created'] >= $recent );
				AppPasswordVault::keep( $user_id, $raw, $context, $flagged );
			}
		}

		if ( $revoked ) {
			/**
			 * Fires after application passwords were revoked because of an incident.
			 *
			 * Listen to this to close other doors that depend on the same account, such as an
			 * elevation or requests an agent has waiting.
			 *
			 * @param int      $user_id The account.
			 * @param array[]  $revoked Each revoked password: uuid, name, created and last_used (Unix times). The secret is never included.
			 * @param string   $context not_me, incident, cli.
			 */
			do_action( 'axle_sessions_app_passwords_revoked', $user_id, $revoked, $context );
		}

		return $revoked;
	}

	/**
	 * How many application passwords there are, for the incident preview.
	 *
	 * Counts at most the first 500 accounts that have any, and says when it stopped there.
	 *
	 * @param int[] $skip User IDs the incident leaves alone.
	 * @return array{users: int, passwords: int, truncated: bool}
	 */
	public static function totals( array $skip = array() ): array {
		$out = array(
			'users'     => 0,
			'passwords' => 0,
			'truncated' => false,
		);
		if ( ! self::is_supported() ) {
			return $out;
		}

		/**
		 * Filters how many accounts the incident preview counts application passwords for.
		 *
		 * @param int $limit Default 500. Kept between 50 and 5000.
		 */
		$limit = max( 50, min( 5000, (int) apply_filters( 'axle_sessions_app_password_preview_limit', 500 ) ) );
		$ids   = get_users(
			array(
				'fields'       => 'ID',
				'number'       => $limit + 1,
				'meta_key'     => \WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_compare' => 'EXISTS',
				'orderby'      => 'ID',
				'blog_id'      => 0,
			)
		);

		$out['truncated'] = count( $ids ) > $limit;
		foreach ( array_slice( array_map( 'intval', $ids ), 0, $limit ) as $user_id ) {
			if ( in_array( $user_id, $skip, true ) ) {
				continue;
			}
			$count = count( self::list_for_user( $user_id ) );
			if ( $count > 0 ) {
				++$out['users'];
				$out['passwords'] += $count;
			}
		}

		return $out;
	}
}
