<?php
/**
 * The "Your devices" block, for sites without WooCommerce.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Front;

use AryanX\Axle\Sessions\Service;
use const AryanX\Axle\Sessions\PLUGIN_FILE;
use const AryanX\Axle\Sessions\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * A dynamic block with no settings beyond alignment. It shows the visitor their own devices,
 * or a sign-in link. The editor shows a placeholder, never anyone's list.
 */
final class Block implements Service {

	public const NAME  = 'axle-sessions/your-devices';
	public const STYLE = 'axle-sessions-your-devices';

	/**
	 * The view.
	 *
	 * @var YourDevices
	 */
	private YourDevices $view;

	/**
	 * Sets up the block.
	 *
	 * @param YourDevices $view The view.
	 */
	public function __construct( YourDevices $view ) {
		$this->view = $view;
	}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_block' ) );
	}

	/**
	 * Registers the block and its two assets.
	 */
	public function register_block(): void {
		wp_register_style( self::STYLE, plugins_url( 'assets/your-devices.css', PLUGIN_FILE ), array(), VERSION );
		wp_register_script( self::STYLE . '-editor', plugins_url( 'assets/your-devices-block.js', PLUGIN_FILE ), array( 'wp-block-editor', 'wp-blocks', 'wp-components', 'wp-element', 'wp-i18n' ), VERSION, true );
		wp_set_script_translations( self::STYLE . '-editor', 'axle-sessions' );

		register_block_type( dirname( PLUGIN_FILE ) . '/assets/your-devices', array( 'render_callback' => array( $this, 'render' ) ) );
	}

	/**
	 * The block on the front end.
	 *
	 * @return string HTML.
	 */
	public function render(): string {
		/** This filter is documented in src/Front/Account.php */
		if ( ! apply_filters( 'axle_sessions_front_enabled', true, YourDevices::BLOCK ) || ! YourDevices::is_page_view() ) {
			return '';
		}

		// Core's table block styles, which the list borrows.
		wp_enqueue_style( 'wp-block-table' );

		return sprintf( '<div %1$s>%2$s</div>', get_block_wrapper_attributes(), $this->view->render( YourDevices::BLOCK ) );
	}
}
