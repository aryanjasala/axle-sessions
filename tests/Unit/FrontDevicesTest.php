<?php
/**
 * Tests for "Your devices" on the front end.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\Front\Account;
use AryanX\Axle\Sessions\Front\Controller;
use AryanX\Axle\Sessions\Front\YourDevices;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

require_once __DIR__ . '/FrontTestCase.php';

final class FrontDevicesTest extends FrontTestCase {

	/**
	 * Posts a sign out and returns where the browser would go.
	 *
	 * @param array $post Form fields.
	 * @return string
	 */
	private function post( array $post ): string {
		$_POST      = $post + array( YourDevices::NONCE => 'nonce-' . YourDevices::TASK );
		$controller = new class( $this->store, $this->view ) extends Controller {
			public string $went = '';

			protected function go( string $url ): void {
				$this->went = $url;
			}
		};
		$controller->handle();

		return $controller->went;
	}

	public function test_the_page_shows_no_handle_verifier_or_token(): void {
		$this->two_people();
		$here  = $this->add_session( 5, 'maria-here' );
		$there = $this->add_session( 5, 'maria-there', '203.0.113.9' );
		$_SERVER['REQUEST_URI'] = '/devices/';

		$html = $this->view->render( YourDevices::BLOCK );

		self::assertStringContainsString( '203.0.113.9', $html );
		self::assertStringContainsString( 'This device', $html );
		foreach ( array( $here, $there ) as $verifier ) {
			self::assertStringNotContainsString( $verifier, $html );
			self::assertStringNotContainsString( $this->store->handle( 5, $verifier ), $html );
			self::assertStringNotContainsString( substr( $this->store->handle( 5, $verifier ), 2 ), $html );
		}
		self::assertStringNotContainsString( 'maria-there', $html );
		self::assertNotSame( $this->view->reference( 5, $there ), $this->view->reference( 5, $there ) );
	}

	public function test_it_lists_only_the_signed_in_person(): void {
		$this->two_people();
		$this->add_session( 5, 'maria-here', '192.0.2.10' );
		$this->add_session( 6, 'james-own', '198.51.100.7' );
		$_GET['user_id'] = 6;

		$html = $this->view->render( YourDevices::BLOCK );

		self::assertStringContainsString( '192.0.2.10', $html );
		self::assertStringNotContainsString( '198.51.100.7', $html );
	}

	public function test_a_signed_out_visitor_gets_a_sign_in_link_and_nothing_else(): void {
		$this->two_people();
		$this->add_session( 5, 'maria-here' );
		$this->current_user = 0;

		$html = $this->view->render( YourDevices::BLOCK );

		self::assertSame( '<p class="axle-sessions-devices__sign-in"><a href="https://example.com/wp-login.php?redirect_to=https%3A%2F%2Fexample.com%2Fdevices%2F">Sign in to see your devices.</a></p>', $html );
	}

	public function test_signing_out_another_device_ends_it_with_the_front_context(): void {
		$this->two_people();
		$this->add_session( 5, 'maria-here' );
		$there = $this->add_session( 5, 'maria-there' );
		$_SERVER['REQUEST_URI'] = '/devices/';
		Actions\expectDone( 'axle_sessions_session_revoked' )->once()->with( 5, \Mockery::type( 'array' ), 'front' );

		$to = $this->post(
			array(
				YourDevices::TASK => 'revoke',
				YourDevices::REF  => $this->view->reference( 5, $there ),
			)
		);

		self::assertSame( '/devices/?axle_sessions_done=revoked', $to );
		self::assertArrayNotHasKey( $there, $this->meta[5]['session_tokens'] );
	}

	public function test_a_reference_to_someone_elses_session_does_nothing(): void {
		$this->two_people();
		$this->add_session( 5, 'maria-here' );
		$james = $this->add_session( 6, 'james-own' );
		// Even a reference signed for James' account is not found among Maria's sessions.
		$to = $this->post(
			array(
				YourDevices::TASK => 'revoke',
				YourDevices::REF  => $this->view->reference( 6, $james ),
			)
		);

		self::assertStringContainsString( 'axle_sessions_done=gone', $to );
		self::assertArrayHasKey( $james, $this->meta[6]['session_tokens'] );
	}

	public function test_a_reference_made_in_one_browser_is_refused_in_another(): void {
		$this->two_people();
		$this->add_session( 5, 'maria-here' );
		$this->add_session( 5, 'maria-phone' );
		$there     = $this->add_session( 5, 'maria-there' );
		$reference = $this->view->reference( 5, $there );
		$this->token = 'maria-phone';

		$to = $this->post(
			array(
				YourDevices::TASK => 'revoke',
				YourDevices::REF  => $reference,
			)
		);

		self::assertStringContainsString( 'axle_sessions_done=gone', $to );
		self::assertArrayHasKey( $there, $this->meta[5]['session_tokens'] );
	}

	public function test_without_the_nonce_or_signed_out_nothing_happens(): void {
		$this->two_people();
		$this->add_session( 5, 'maria-here' );
		$there = $this->add_session( 5, 'maria-there' );
		$post  = array(
			YourDevices::TASK  => 'others',
			YourDevices::NONCE => 'wrong',
		);

		self::assertStringContainsString( 'axle_sessions_done=stale', $this->post( $post ) );
		$this->current_user = 0;
		self::assertStringContainsString( 'axle_sessions_done=stale', $this->post( array( YourDevices::TASK => 'others' ) ) );
		self::assertArrayHasKey( $there, $this->meta[5]['session_tokens'] );
	}

	public function test_sign_out_others_keeps_this_one(): void {
		$this->two_people();
		$here = $this->add_session( 5, 'maria-here' );
		$this->add_session( 5, 'maria-there' );
		$this->add_session( 6, 'james-own' );

		$this->post( array( YourDevices::TASK => 'others' ) );

		self::assertSame( array( $here ), array_keys( $this->meta[5]['session_tokens'] ) );
		self::assertCount( 1, $this->meta[6]['session_tokens'] );
	}

	public function test_signing_out_this_device_ends_at_the_sign_in_page(): void {
		$this->two_people();
		$here = $this->add_session( 5, 'maria-here' );
		Functions\expect( 'wp_logout' )->once();

		$to = $this->post(
			array(
				YourDevices::TASK => 'revoke',
				YourDevices::REF  => $this->view->reference( 5, $here ),
			)
		);

		self::assertSame( 'https://example.com/wp-login.php?loggedout=true', $to );
	}

	public function test_viewing_as_someone_else_gives_no_buttons_and_no_sign_out(): void {
		$this->two_people();
		$this->add_session( 5, 'maria-here' );
		$there = $this->add_session( 5, 'maria-there' );
		Functions\when( 'current_user_switched' )->justReturn( new \WP_User( 1, 'admin' ) );

		$html = $this->view->render( YourDevices::BLOCK );
		self::assertStringNotContainsString( '<form', $html );

		$to = $this->post( array( YourDevices::TASK => 'others' ) );
		self::assertStringContainsString( 'axle_sessions_done=denied', $to );
		self::assertArrayHasKey( $there, $this->meta[5]['session_tokens'] );
	}

	/**
	 * @dataProvider outside_addresses
	 *
	 * @param string $uri What the request claims its address is.
	 */
	public function test_a_return_address_off_the_site_goes_home( string $uri ): void {
		$this->two_people();
		$this->add_session( 5, 'maria-here' );
		$_SERVER['REQUEST_URI'] = $uri;

		$to = $this->post( array( YourDevices::TASK => 'others' ) );

		self::assertSame( 'https://example.com/?axle_sessions_done=others', $to );
	}

	public function outside_addresses(): array {
		return array(
			'two slashes' => array( '//evil.example/devices/' ),
			'full url'    => array( 'https://evil.example/' ),
		);
	}

	public function test_the_account_page_is_off_until_the_setting_is_on(): void {
		Functions\when( 'sanitize_title' )->returnArg();
		$account = new Account( $this->settings, $this->view );
		$vars    = array( 'orders' => 'orders' );

		self::assertSame( $vars, $account->query_vars( $vars ) );

		$this->settings->update( array( 'my_account' => true ) );
		Functions\when( 'did_action' )->justReturn( 1 );
		self::assertSame( 'devices', $account->query_vars( $vars )[ Account::KEY ] );
	}

	public function test_a_slug_something_else_uses_is_left_alone(): void {
		Functions\when( 'sanitize_title' )->returnArg();
		Functions\when( 'did_action' )->justReturn( 1 );
		$this->settings->update( array( 'my_account' => true ) );
		$account = new Account( $this->settings, $this->view );

		$vars = $account->query_vars( array( 'their-page' => 'devices' ) );

		self::assertArrayNotHasKey( Account::KEY, $vars );
		self::assertSame( 'devices', $vars['their-page'] );
	}
}
