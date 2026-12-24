<?php
/**
 * Functions of other plugins that PHPStan needs to know about. The code only calls them
 * behind function_exists(), or on a request that only that plugin makes.
 *
 * @package AryanX\Axle\Sessions
 */

// phpcs:disable
if ( ! function_exists( 'wc_get_raw_referer' ) ) {
	/** @return string|false */
	function wc_get_raw_referer() {
		return false;
	}
	/** @return string */
	function wc_get_page_permalink( string $page ) {
		return '';
	}
	/** @return string */
	function wc_get_checkout_url() {
		return '';
	}
	function wc_print_notice( string $message, string $type = 'success' ): void {}
	/** @return string */
	function wc_wp_theme_get_element_class_name( string $element ) {
		return '';
	}
	function is_wc_endpoint_url( string $endpoint = '' ): bool {
		return false;
	}
	/** @return \stdClass */
	function WC() {
		return new \stdClass();
	}
	/** @return \WP_User|false */
	function current_user_switched() {
		return false;
	}
}
