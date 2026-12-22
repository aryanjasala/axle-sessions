<?php
/**
 * Finds sessions and application passwords that look wrong.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the accounts a person may manage, a slice at a time, and lists what looks like a weak spot.
 *
 * It only reads. Three rules, none of which needs a location database:
 *
 * - key_unused: an application password never used, or not used for 90 days.
 * - key_other_address: an application password last used from a network no session of that account used,
 *   for an account that has sessions to compare with.
 * - admin_networks: an administrator with live sessions on more than one network.
 *
 * Every row names a revoke that goes through Undo (a key stays restorable for a few days) or
 * through a plain sign out. A person only sees accounts they may manage.
 */
final class AccountCheck {

	public const KEY_UNUSED         = 'key_unused';
	public const KEY_OTHER_ADDRESS  = 'key_other_address';
	public const ADMIN_NETWORKS     = 'admin_networks';
	public const DEFAULT_STALE_DAYS = 90;
	private const SLICE             = 100;

	/**
	 * Session store.
	 *
	 * @var Sessions
	 */
	private Sessions $sessions;

	/**
	 * Sets up the check.
	 *
	 * @param Sessions $sessions Session store.
	 */
	public function __construct( Sessions $sessions ) {
		$this->sessions = $sessions;
	}

	/**
	 * Days without use after which a key looks forgotten.
	 *
	 * @return int
	 */
	public static function stale_days(): int {
		/**
		 * Filters how many days without use make an application password look forgotten.
		 *
		 * @param int $days Default 90. Kept between 7 and 3650.
		 */
		return max( 7, min( 3650, (int) apply_filters( 'axle_sessions_check_stale_days', self::DEFAULT_STALE_DAYS ) ) );
	}

	/**
	 * Looks at the next slice of accounts.
	 *
	 * @param int  $after      Only accounts with a higher ID. 0 starts from the first.
	 * @param bool $check_caps Leave out accounts the current user may not manage. WP-CLI turns it off.
	 * @return array{findings: array<int, array>, last: int, scanned: int, done: bool} `last` is the cursor for the next call.
	 */
	public function scan( int $after = 0, bool $check_caps = true ): array {
		/**
		 * Filters how many accounts one slice of the account check looks at.
		 *
		 * @param int $size Default 100. Kept between 10 and 1000.
		 */
		$slice = max( 10, min( 1000, (int) apply_filters( 'axle_sessions_check_slice', self::SLICE ) ) );
		$ids   = $this->sessions->user_ids_after( array( 'meta_key' => false ), $after, $slice );
		cache_users( $ids );

		$findings = array();
		foreach ( $ids as $user_id ) {
			foreach ( $this->for_user( $user_id, $check_caps ) as $finding ) {
				$findings[] = $finding;
			}
		}

		return array(
			'findings' => $findings,
			'last'     => $ids ? (int) end( $ids ) : $after,
			'scanned'  => count( $ids ),
			'done'     => count( $ids ) < $slice,
		);
	}

	/**
	 * What looks wrong on one account.
	 *
	 * @param int  $user_id    User ID.
	 * @param bool $check_caps Return nothing for an account the current user may not manage.
	 * @return array<int, array{type: string, user: int, id: string, name: string, detail: string}> `id` is the key UUID, empty for a finding about the whole account.
	 */
	public function for_user( int $user_id, bool $check_caps = true ): array {
		$user = get_userdata( $user_id );
		if ( ! $user || ( $check_caps && ! Access::can_manage( $user_id ) ) ) {
			return array();
		}

		$now      = time();
		$stale    = self::stale_days() * DAY_IN_SECONDS;
		$sessions = $this->sessions->for_user( $user_id );
		$nets     = array();
		foreach ( $sessions as $session ) {
			$net = self::network( isset( $session['ip'] ) && is_string( $session['ip'] ) ? $session['ip'] : '' );
			if ( '' !== $net ) {
				$nets[ $net ] = true;
			}
		}

		$found = array();
		foreach ( AppPasswords::list_for_user( $user_id ) as $listed ) {
			$key  = AppPasswords::get( $user_id, $listed['uuid'] ) ?? $listed + array( 'last_ip' => '' );
			$used = (int) $key['last_used'];
			if ( 0 === $used && $key['created'] < $now - $stale ) {
				$found[] = $this->row( self::KEY_UNUSED, $user_id, $key['uuid'], $key['name'], __( 'Never used', 'axle-sessions' ) );
			} elseif ( $used > 0 && $used < $now - $stale ) {
				$found[] = $this->row(
					self::KEY_UNUSED,
					$user_id,
					$key['uuid'],
					$key['name'],
					sprintf(
						/* translators: %s: how long ago, such as "4 months". */
						__( 'Not used for %s', 'axle-sessions' ),
						human_time_diff( $used, $now )
					)
				);
			}

			$net = self::network( (string) $key['last_ip'] );
			if ( $used > 0 && '' !== $net && $nets && ! isset( $nets[ $net ] ) ) {
				$found[] = $this->row(
					self::KEY_OTHER_ADDRESS,
					$user_id,
					$key['uuid'],
					$key['name'],
					sprintf(
						/* translators: %s: IP address. */
						__( 'Last used from %s, a network none of the sessions on this account used', 'axle-sessions' ),
						(string) $key['last_ip']
					)
				);
			}
		}

		if ( count( $nets ) > 1 && user_can( $user, 'manage_options' ) ) {
			$found[] = $this->row(
				self::ADMIN_NETWORKS,
				$user_id,
				'',
				'',
				sprintf(
					/* translators: %d: number of networks. */
					_n( 'An administrator signed in on %d network', 'An administrator signed in on %d different networks at once', count( $nets ), 'axle-sessions' ),
					count( $nets )
				)
			);
		}

		/**
		 * Filters what the account check found on one account.
		 *
		 * @param array[]  $found   Each with type, user, id, name and detail.
		 * @param \WP_User $user    The account.
		 * @param array    $sessions The account's live sessions, keyed by verifier.
		 */
		return array_values( (array) apply_filters( 'axle_sessions_check_findings', $found, $user, $sessions ) );
	}

	/**
	 * One finding.
	 *
	 * @param string $type    A rule.
	 * @param int    $user_id User ID.
	 * @param string $id      Key UUID, empty for a finding about the account.
	 * @param string $name    Key name.
	 * @param string $detail  Why it was listed.
	 * @return array{type: string, user: int, id: string, name: string, detail: string}
	 */
	private function row( string $type, int $user_id, string $id, string $name, string $detail ): array {
		return array(
			'type'   => $type,
			'user'   => $user_id,
			'id'     => $id,
			'name'   => $name,
			'detail' => $detail,
		);
	}

	/**
	 * The network of an address: the IPv4 /24 or the IPv6 /48, as text. Empty when it is not an address.
	 *
	 * @param string $ip IP address.
	 * @return string
	 */
	public static function network( string $ip ): string {
		$packed = filter_var( $ip, FILTER_VALIDATE_IP ) ? inet_pton( $ip ) : false;
		if ( false === $packed ) {
			return '';
		}

		return bin2hex( substr( $packed, 0, ( 4 === strlen( $packed ) ) ? 3 : 6 ) );
	}
}
