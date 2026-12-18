<?php
/**
 * Tests for the row actions on Users > Sessions.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\Admin\SessionsTable;
use Brain\Monkey\Functions;

/**
 * The keys become class names, so none may be one of core's, and the order
 * follows core: the action that changes nothing first.
 */
final class RowActionsTest extends SessionTestCase {

	use AssertsRowActions;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'admin_url' )->alias(
			static function ( $path = '' ) {
				return 'https://example.com/wp-admin/' . $path;
			}
		);
		Functions\when( 'add_query_arg' )->alias(
			static function ( $args, $url ) {
				return $url . '?' . http_build_query( $args );
			}
		);
		Functions\when( 'wp_nonce_url' )->alias(
			static function ( $url ) {
				return $url . '&_wpnonce=abc';
			}
		);
	}

	/**
	 * The row actions of one row, as the table prints them.
	 *
	 * @param array $item Row.
	 */
	private function actions_for( array $item ): string {
		$table  = ( new \ReflectionClass( SessionsTable::class ) )->newInstanceWithoutConstructor();
		$method = new \ReflectionMethod( SessionsTable::class, 'handle_row_actions' );
		$method->setAccessible( true );

		return (string) $method->invoke( $table, $item, 'user', 'user' );
	}

	/**
	 * The class names of the row-action spans, in order.
	 *
	 * @param string $html Row actions HTML.
	 * @return string[]
	 */
	private function keys_in( string $html ): array {
		preg_match_all( "/<span class='([^']+)'>/", $html, $matches );
		return $matches[1];
	}

	public function test_another_persons_row_reads_only_this_user_then_sign_out_then_sign_out_everywhere(): void {
		$this->current_user = 1;
		$this->user( 1, 'admin', array( 'administrator' ) );
		$this->user( 2, 'maria' );

		$html = $this->actions_for(
			array(
				'user_id' => 2,
				'current' => false,
				'handle'  => 'abc123',
				'device'  => 'Chrome on Mac',
			)
		);

		$this->assertSame( array( 'only_this_user', 'sign_out', 'sign_out_everywhere' ), $this->keys_in( $html ) );
		$this->assertStringContainsString( 'Sign out everywhere</a>', $html );
		$this->assert_one_row_action_block( $html );
	}

	public function test_your_own_current_row_has_no_single_sign_out_and_safe_keys(): void {
		$this->current_user = 1;
		$this->user( 1, 'admin', array( 'administrator' ) );

		$html = $this->actions_for(
			array(
				'user_id' => 1,
				'current' => true,
				'handle'  => 'def456',
				'device'  => 'Safari on iPhone',
			)
		);

		$keys = $this->keys_in( $html );
		$this->assertSame( array( 'only_this_user', 'sign_out_everywhere' ), $keys );
		$this->assert_row_action_keys_are_safe( array_flip( $keys ) );
		$this->assertStringContainsString( 'Sign out everywhere else', $html );
	}
}
