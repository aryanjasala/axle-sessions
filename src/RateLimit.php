<?php
/**
 * Slows down wrong tries on the pages that open without a login.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions;

defined( 'ABSPATH' ) || exit;

/**
 * Counts wrong tries per network address and per account on the "Was this you?" page and the device list.
 *
 * The address and the account are only part of a hashed counter name, never stored or shown.
 * Behind a proxy or CDN every visitor arrives from the proxy's address, so the count is
 * kept per account as well: wrong tries on one account's link never slow down another's.
 * A site behind a proxy can still pass the visitor's address through the
 * `axle_sessions_rate_limit_ip` filter.
 */
final class RateLimit {

	/**
	 * Whether this address has made too many wrong tries.
	 *
	 * @param string $feature not_me or device_swap.
	 * @param int    $max     Wrong tries allowed in the window.
	 * @param int    $user_id The account the link or cookie names, 0 when it names none.
	 * @return bool
	 */
	public static function is_limited( string $feature, int $max, int $user_id = 0 ): bool {
		return (int) get_transient( self::key( $feature, $user_id ) ) >= $max;
	}

	/**
	 * The account a link key or cookie value names, from its leading number.
	 *
	 * @param string $value Something like 12.abcdef.
	 * @return int 0 when it does not start with one.
	 */
	public static function user_in( string $value ): int {
		return preg_match( '/^(\d{1,10})\./', $value, $match ) ? (int) $match[1] : 0;
	}

	/**
	 * Counts one wrong try.
	 *
	 * @param string $feature not_me or device_swap.
	 * @param int    $user_id The account the link or cookie names.
	 */
	public static function count_failure( string $feature, int $user_id = 0 ): void {
		$key = self::key( $feature, $user_id );
		set_transient( $key, (int) get_transient( $key ) + 1, self::window() );
	}

	/**
	 * Seconds wrong tries are counted for.
	 *
	 * @return int
	 */
	public static function window(): int {
		/**
		 * Filters how long wrong tries on the "Was this you?" page and the device list are counted.
		 *
		 * @param int $seconds Default 900 (15 minutes). Kept between 1 minute and 1 day.
		 */
		return max( MINUTE_IN_SECONDS, min( DAY_IN_SECONDS, (int) apply_filters( 'axle_sessions_rate_limit_window', 15 * MINUTE_IN_SECONDS ) ) );
	}

	/**
	 * The address wrong tries are counted by.
	 *
	 * @param string $feature not_me or device_swap.
	 * @return string
	 */
	public static function address( string $feature ): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : ''; // phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__

		/**
		 * Filters the address wrong tries on the "Was this you?" page and the device list are counted by.
		 *
		 * Behind a proxy or CDN, REMOTE_ADDR is the proxy's address for every visitor. Return the
		 * visitor's address from a header your proxy sets, and only when the request came through it.
		 *
		 * @param string $ip      REMOTE_ADDR.
		 * @param string $feature not_me ("Was this you?" page) or device_swap (device list).
		 */
		$filtered = (string) apply_filters( 'axle_sessions_rate_limit_ip', $ip, $feature );

		return '' !== $filtered ? $filtered : $ip;
	}

	/**
	 * Transient name for the caller's address and the account. Both are hashed with a salt.
	 *
	 * @param string $feature not_me or device_swap.
	 * @param int    $user_id The account.
	 * @return string
	 */
	private static function key( string $feature, int $user_id ): string {
		$prefix = 'device_swap' === $feature ? 'axle_sessions_sw_' : 'axle_sessions_nm_';

		return $prefix . substr( hash_hmac( 'sha256', self::address( $feature ) . '|' . $user_id, wp_salt( 'auth' ) ), 0, 32 );
	}

	/**
	 * Whether REMOTE_ADDR looks like a proxy's address and not the visitor's.
	 *
	 * True for an address in Cloudflare's published IPv4 ranges, or a private or reserved address
	 * on a request that carries a proxy's forwarding header. A private address without one is
	 * a visitor on a local or office network. Never true when the site already uses the
	 * `axle_sessions_rate_limit_ip` filter.
	 *
	 * @return bool
	 */
	public static function behind_proxy(): bool {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : ''; // phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__
		if ( '' === $ip || has_filter( 'axle_sessions_rate_limit_ip' ) ) {
			return false;
		}
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) || ! empty( $_SERVER['HTTP_X_REAL_IP'] ) || ! empty( $_SERVER['HTTP_FORWARDED'] ); // phpcs:ignore WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders -- Only whether it is there, the value is never used.
		}

		$long = ip2long( $ip );
		if ( false === $long ) {
			return false;
		}
		foreach ( array( '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22' ) as $range ) {
			list( $base, $bits ) = explode( '/', $range );
			$mask                = -1 << ( 32 - (int) $bits );
			if ( ( $long & $mask ) === ( (int) ip2long( $base ) & $mask ) ) {
				return true;
			}
		}

		return false;
	}
}
