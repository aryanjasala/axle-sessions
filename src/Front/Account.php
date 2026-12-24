<?php
/**
 * "Your devices" in WooCommerce's My Account.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Front;

use AryanX\Axle\Sessions\Service;
use AryanX\Axle\Sessions\Settings;
use const AryanX\Axle\Sessions\PLUGIN_FILE;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the endpoint and its menu item to My Account, when the site owner turned the page on.
 */
final class Account implements Service {

	/**
	 * The query var key WooCommerce knows the page by. The address uses the endpoint slug.
	 */
	public const KEY = 'axle-sessions-devices';

	/**
	 * The endpoint slug the rewrite rules were last flushed for. Empty when there is no page.
	 */
	public const FLUSHED = 'axle_sessions_front_flushed';

	/**
	 * Saved settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * The view.
	 *
	 * @var YourDevices
	 */
	private YourDevices $view;

	/**
	 * Whether something else already uses the slug. Null until looked up.
	 *
	 * @var bool|null
	 */
	private ?bool $taken = null;

	/**
	 * Sets up the page.
	 *
	 * @param Settings    $settings Saved settings.
	 * @param YourDevices $view     The view.
	 */
	public function __construct( Settings $settings, YourDevices $view ) {
		$this->settings = $settings;
		$this->view     = $view;
	}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_filter( 'woocommerce_get_query_vars', array( $this, 'query_vars' ), 100 );
		add_filter( 'woocommerce_account_menu_items', array( $this, 'menu_items' ), 20 );
		add_filter( 'woocommerce_endpoint_' . self::KEY . '_title', array( $this, 'title' ) );
		add_action( 'woocommerce_account_' . self::KEY . '_endpoint', array( $this, 'content' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'styles' ) );
		add_action( 'init', array( $this, 'maybe_flush' ), 99 );
		register_deactivation_hook( PLUGIN_FILE, array( self::class, 'forget_flush' ) );
	}

	/**
	 * Whether the owner wants the page.
	 *
	 * @return bool
	 */
	public function enabled(): bool {
		/**
		 * Filters whether "Your devices" is shown.
		 *
		 * @param bool   $enabled For "my-account" the setting, off by default. For "block" true.
		 * @param string $context "my-account" or "block".
		 */
		return (bool) apply_filters( 'axle_sessions_front_enabled', (bool) $this->settings->get( 'my_account' ), YourDevices::ACCOUNT );
	}

	/**
	 * The endpoint's address part.
	 *
	 * @return string
	 */
	public static function slug(): string {
		/**
		 * Filters the address of the My Account page: /my-account/devices/.
		 *
		 * @param string $slug Default devices.
		 */
		$slug = sanitize_title( (string) apply_filters( 'axle_sessions_front_endpoint', 'devices' ) );

		return '' !== $slug ? $slug : 'devices';
	}

	/**
	 * Where the page stands.
	 *
	 * @return string on, off, taken or no-woocommerce.
	 */
	public function state(): string {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return 'no-woocommerce';
		}
		if ( ! $this->enabled() ) {
			return 'off';
		}
		// Asking WooCommerce for its endpoints runs query_vars(), which looks for a clash.
		if ( null === $this->taken && function_exists( 'WC' ) && isset( WC()->query ) ) {
			WC()->query->get_query_vars();
		}

		return $this->taken ? 'taken' : 'on';
	}

	/**
	 * Registers the endpoint with WooCommerce, unless the slug belongs to something else.
	 *
	 * @param mixed $vars WooCommerce's endpoints.
	 * @return mixed
	 */
	public function query_vars( $vars ) {
		if ( ! is_array( $vars ) || ! $this->enabled() ) {
			return $vars;
		}

		$slug = self::slug();
		if ( null === $this->taken && did_action( 'init' ) ) {
			global $wp_rewrite;
			$others = $vars;
			unset( $others[ self::KEY ] );
			$rewrites    = isset( $wp_rewrite->endpoints ) ? array_column( (array) $wp_rewrite->endpoints, 1 ) : array();
			$this->taken = in_array( $slug, $others, true ) || in_array( $slug, $rewrites, true );
		}
		if ( ! $this->taken ) {
			$vars[ self::KEY ] = $slug;
		}

		return $vars;
	}

	/**
	 * Adds the menu item before Log out.
	 *
	 * @param mixed $items Menu items.
	 * @return mixed
	 */
	public function menu_items( $items ) {
		if ( ! is_array( $items ) || 'on' !== $this->state() ) {
			return $items;
		}

		$logout = array();
		if ( isset( $items['customer-logout'] ) ) {
			$logout = array( 'customer-logout' => $items['customer-logout'] );
			unset( $items['customer-logout'] );
		}

		return $items + array( self::KEY => YourDevices::messages()['menu'] ) + $logout;
	}

	/**
	 * The page's heading.
	 *
	 * @return string
	 */
	public function title(): string {
		return YourDevices::messages()['menu'];
	}

	/**
	 * Prints the page.
	 */
	public function content(): void {
		if ( 'on' === $this->state() && is_user_logged_in() && YourDevices::is_page_view() ) {
			// Each value is escaped where the view builds it.
			echo $this->view->render( YourDevices::ACCOUNT ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	/**
	 * Loads the small layout stylesheet on the page.
	 */
	public function styles(): void {
		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( self::KEY ) ) {
			wp_enqueue_style( Block::STYLE );
		}
	}

	/**
	 * Rewrite rules are rebuilt once when the page appears, moves or goes away.
	 */
	public function maybe_flush(): void {
		$wanted = 'on' === $this->state() ? self::slug() : '';
		if ( get_option( self::FLUSHED, '' ) === $wanted ) {
			return;
		}

		flush_rewrite_rules( false ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.flush_rewrite_rules_flush_rewrite_rules -- Once, when the endpoint changes.
		update_option( self::FLUSHED, $wanted, true );
	}

	/**
	 * On deactivation: the next activation builds the rules again.
	 */
	public static function forget_flush(): void {
		delete_option( self::FLUSHED );
	}
}
