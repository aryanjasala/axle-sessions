<?php
/**
 * The sign out buttons on the front end, and keeping those pages out of caches.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Front;

use AryanX\Axle\Sessions\Service;
use AryanX\Axle\Sessions\Sessions;

defined( 'ABSPATH' ) || exit;

/**
 * Handles a sign out posted from "Your devices", and marks pages that show it as private.
 */
class Controller implements Service {

	/**
	 * Session store.
	 *
	 * @var Sessions
	 */
	private Sessions $sessions;

	/**
	 * The view, which made the references.
	 *
	 * @var YourDevices
	 */
	private YourDevices $view;

	/**
	 * Sets up the handler.
	 *
	 * @param Sessions    $sessions Session store.
	 * @param YourDevices $view     The view.
	 */
	public function __construct( Sessions $sessions, YourDevices $view ) {
		$this->sessions = $sessions;
		$this->view     = $view;
	}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'handle' ), 5 );
		add_action( 'template_redirect', array( $this, 'maybe_keep_out_of_caches' ), 5 );
	}

	/**
	 * Tells page caches and browsers not to keep this response.
	 */
	public static function keep_out_of_caches(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- The constant page caches and WooCommerce use.
		}
		if ( ! headers_sent() ) {
			nocache_headers();
		}
	}

	/**
	 * Before anything is printed: a page that will list the visitor's devices is private.
	 */
	public function maybe_keep_out_of_caches(): void {
		if ( ! is_user_logged_in() ) {
			return;
		}

		$on_account = function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( Account::KEY );
		$on_page    = is_singular() && has_block( Block::NAME, get_queried_object() );
		if ( $on_account || $on_page ) {
			self::keep_out_of_caches();
		}
	}

	/**
	 * Runs a posted sign out: the nonce first, then who is signed in, then whether the session is theirs.
	 */
	public function handle(): void {
		if ( ! isset( $_POST[ YourDevices::TASK ] ) ) {
			return;
		}

		$task  = sanitize_key( wp_unslash( $_POST[ YourDevices::TASK ] ) );
		$nonce = isset( $_POST[ YourDevices::NONCE ] ) ? sanitize_text_field( wp_unslash( $_POST[ YourDevices::NONCE ] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, YourDevices::TASK ) ) {
			$this->back( 'stale' );
			return;
		}
		if ( ! is_user_logged_in() ) {
			$this->back( 'stale' );
			return;
		}

		$user    = wp_get_current_user();
		$current = $this->sessions->current_verifier();
		if ( '' === $current || ! YourDevices::can_sign_out( $user ) ) {
			$this->back( 'denied' );
			return;
		}

		if ( 'others' === $task ) {
			$this->sessions->revoke_others( $user->ID, $current, 'front' );
			$this->back( 'others' );
			return;
		}

		$reference = isset( $_POST[ YourDevices::REF ] ) ? sanitize_text_field( wp_unslash( $_POST[ YourDevices::REF ] ) ) : '';
		$verifier  = 'revoke' === $task ? $this->view->find_reference( $user->ID, $reference ) : null;
		if ( null === $verifier ) {
			$this->back( 'gone' );
			return;
		}

		if ( $verifier === $current ) {
			// Signing this device out is an ordinary logout, and ends at the sign-in page.
			wp_logout();
			$this->go( add_query_arg( 'loggedout', 'true', wp_login_url() ) );
			return;
		}

		$this->back( $this->sessions->revoke( $user->ID, $verifier, 'front' ) ? 'revoked' : 'gone' );
	}

	/**
	 * Returns to the page the button was on, with what happened.
	 *
	 * @param string $done revoked, others, gone, stale or denied.
	 */
	private function back( string $done ): void {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Cleaned by esc_url_raw() and checked by wp_validate_redirect().
		$here = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$here = wp_validate_redirect( $here, home_url( '/' ) );

		$this->go( add_query_arg( YourDevices::DONE, $done, remove_query_arg( array( YourDevices::DONE, YourDevices::CONFIRM ), $here ) ) );
	}

	/**
	 * Redirects and stops. A method of its own so tests can see where a request would go.
	 *
	 * @param string $url Where to go.
	 */
	protected function go( string $url ): void {
		wp_safe_redirect( $url, 303 );
		exit;
	}
}
