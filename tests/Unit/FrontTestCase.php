<?php
/**
 * Base class for the front-end tests.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\History;
use AryanX\Axle\Sessions\Overview;
use AryanX\Axle\Sessions\Sessions;
use AryanX\Axle\Sessions\Settings;
use AryanX\Axle\Sessions\Front\YourDevices;
use Brain\Monkey\Functions;

/**
 * Stubs what the front end calls, the way WordPress behaves.
 */
abstract class FrontTestCase extends SessionTestCase {

	protected Settings $settings;

	protected Sessions $store;

	protected YourDevices $view;

	protected function setUp(): void {
		parent::setUp();

		$this->settings = new Settings();
		$this->store    = new Sessions( $this->settings );
		$this->view     = new YourDevices( new Overview( $this->store, new History( $this->settings, $this->store ) ), $this->store );
		$_GET           = array();
		$_POST          = array();

		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'is_user_logged_in' )->alias(
			function () {
				return $this->current_user > 0;
			}
		);
		Functions\when( 'wp_get_current_user' )->alias(
			function () {
				return $this->users[ $this->current_user ] ?? new \WP_User();
			}
		);
		Functions\when( 'get_permalink' )->justReturn( 'https://example.com/devices/' );
		Functions\when( 'home_url' )->alias(
			static function ( $path = '' ) {
				return 'https://example.com' . $path;
			}
		);
		Functions\when( 'wp_login_url' )->alias(
			static function ( $redirect = '' ) {
				return 'https://example.com/wp-login.php' . ( '' !== $redirect ? '?redirect_to=' . rawurlencode( $redirect ) : '' );
			}
		);
		Functions\when( 'add_query_arg' )->alias(
			static function ( $key, $value = '', $url = '' ) {
				if ( is_array( $key ) ) {
					return $value . ( false === strpos( (string) $value, '?' ) ? '?' : '&' ) . http_build_query( $key );
				}
				return $url . ( false === strpos( (string) $url, '?' ) ? '?' : '&' ) . rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $value );
			}
		);
		Functions\when( 'remove_query_arg' )->alias(
			static function ( $keys, $url = '' ) {
				foreach ( (array) $keys as $key ) {
					$url = (string) preg_replace( '/([?&])' . preg_quote( $key, '/' ) . '=[^&]*&?/', '$1', (string) $url );
				}
				return rtrim( $url, '?&' );
			}
		);
		// As core does: another host, or an address that starts with two slashes, gets the fallback.
		Functions\when( 'wp_validate_redirect' )->alias(
			static function ( $url, $fallback = '' ) {
				$url = trim( (string) $url );
				if ( 0 === strpos( $url, '//' ) ) {
					return $fallback;
				}
				$host = wp_parse_url( $url, PHP_URL_HOST );
				return '' === $url || ( null !== $host && 'example.com' !== $host ) ? $fallback : $url;
			}
		);
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_nonce_field' )->alias(
			static function ( $action, $name ) {
				echo '<input type="hidden" name="' . $name . '" value="nonce-' . $action . '">';
			}
		);
		Functions\when( 'wp_verify_nonce' )->alias(
			static function ( $nonce, $action ) {
				return 'nonce-' . $action === $nonce;
			}
		);
		Functions\when( 'human_time_diff' )->justReturn( '5 minutes' );
		Functions\when( 'wp_date' )->justReturn( '1 January 2030' );
		Functions\when( 'nocache_headers' )->justReturn( null );
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'is_feed' )->justReturn( false );
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'current_user_switched' )->justReturn( false );
	}

	/**
	 * Gives a user a session.
	 *
	 * @param int    $user_id User.
	 * @param string $token   Raw token.
	 * @param string $ip      Address.
	 * @return string The verifier.
	 */
	protected function add_session( int $user_id, string $token, string $ip = '192.0.2.1' ): string {
		$verifier = Sessions::verifier( $token );

		$this->meta[ $user_id ][ Sessions::META ][ $verifier ] = array(
			'expiration' => time() + 3600,
			'ip'         => $ip,
			'ua'         => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:128.0) Gecko/20100101 Firefox/128.0',
			'login'      => time() - 60,
			'last_seen'  => time() - 30,
		);

		return $verifier;
	}

	/**
	 * Makes two people, signed in as the first with the given token.
	 */
	protected function two_people(): void {
		foreach ( array(
			5 => 'maria',
			6 => 'james',
		) as $id => $login ) {
			$this->users[ $id ] = new \WP_User( $id, $login, array( 'subscriber' ) );
		}
		$this->current_user = 5;
		$this->token        = 'maria-here';
	}
}
