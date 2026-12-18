<?php
/**
 * Slows down wrong tries on the pages that open without a login.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions;

defined( 'ABSPATH' ) || exit;

/**
 * Counts wrong tries per network address on the "Was this you?" page and the device list.
 *
 * The address is only part of a hashed counter name, never stored or shown. Behind
 * a proxy or CDN every visitor arrives from the proxy's address, so a site there
 * should pass the visitor's address through the `axle_sessions_rate_limit_ip`
 * filter. Otherwise a few wrong tries anywhere slow down everyone.
 */
final class RateLimit {

	/**
	 * Whether this address has made too many wrong tries.
	 *
	 * @param string $feature not_me or device_swap.
	 * @param int    $max     Wrong tries allowed in the window.
	 * @return bool
	 */
	public static function is_limited( string $feature, int $max ): bool {
		return (int) get_transient( self::key( $feature ) ) >= $max;
	}

	/**
	 * Counts one wrong try.
	 *
	 * @param string $feature not_me or device_swap.
	 */
	public static function count_failure( string $feature ): void {
		$key = self::key( $feature );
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
	 * Transient name for the caller's address. The address is hashed with a salt.
	 *
	 * @param string $feature not_me or device_swap.
	 * @return string
	 */
	private static function key( string $feature ): string {
		$prefix = 'device_swap' === $feature ? 'axle_sessions_sw_' : 'axle_sessions_nm_';

		return $prefix . substr( hash_hmac( 'sha256', self::address( $feature ), wp_salt( 'auth' ) ), 0, 32 );
	}
}
