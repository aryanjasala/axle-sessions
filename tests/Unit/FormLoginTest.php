<?php
/**
 * Which logins may go to the device list.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\DeviceSwap;
use AryanX\Axle\Sessions\Sessions;
use AryanX\Axle\Sessions\Settings;
use Brain\Monkey\Functions;

require_once __DIR__ . '/FrontTestCase.php';

final class FormLoginTest extends FrontTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wc_get_page_permalink' )->justReturn( 'https://example.com/my-account/' );
		Functions\when( 'wc_get_checkout_url' )->justReturn( 'https://example.com/checkout/' );
		Functions\when( 'untrailingslashit' )->alias(
			static function ( $url ) {
				return rtrim( (string) $url, '/' );
			}
		);
		Functions\when( 'doing_action' )->alias(
			static function ( $hook ) {
				return 'wp_loaded' === $hook;
			}
		);
		$_REQUEST = array();
	}

	protected function tearDown(): void {
		$_POST    = array();
		$_REQUEST = array();
		parent::tearDown();
	}

	/**
	 * @dataProvider logins
	 *
	 * @param string $page   The script.
	 * @param string $method Request method.
	 * @param array  $post   Posted fields.
	 * @param bool   $is     Whether it is a form login.
	 */
	public function test_form_login( string $page, string $method, array $post, bool $is ): void {
		$GLOBALS['pagenow']        = $page;
		$_SERVER['REQUEST_METHOD'] = $method;
		$_POST                     = $post;
		$_REQUEST                  = $post;

		self::assertSame( $is, ( new DeviceSwap( new Settings(), new Sessions( new Settings() ) ) )->is_form_login() );
	}

	public function logins(): array {
		$shop = array(
			'login'                   => 'Log in',
			'username'                => 'maria',
			'password'                => 'secret',
			'woocommerce-login-nonce' => 'nonce-woocommerce-login',
		);

		return array(
			'wp-login.php'                => array( 'wp-login.php', 'POST', array(), true ),
			'wp-login.php, not posted'    => array( 'wp-login.php', 'GET', array(), false ),
			'XML-RPC'                     => array( 'xmlrpc.php', 'POST', array(), false ),
			'shop form'                   => array( 'index.php', 'POST', $shop, true ),
			'shop form, wrong nonce'      => array( 'index.php', 'POST', array_merge( $shop, array( 'woocommerce-login-nonce' => 'x' ) ), false ),
			'shop form, no nonce'         => array( 'index.php', 'POST', array_diff_key( $shop, array( 'woocommerce-login-nonce' => 1 ) ), false ),
			'checkout page form'          => array( 'index.php', 'POST', $shop + array( 'redirect' => 'https://example.com/checkout/' ), false ),
			'another plugin posting here' => array( 'index.php', 'POST', array( 'log' => 'maria' ), false ),
		);
	}
}
