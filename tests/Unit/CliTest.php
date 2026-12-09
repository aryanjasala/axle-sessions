<?php
/**
 * Tests for the WP-CLI flags: none clashes with WP-CLI's own, and list takes --for.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\Sessions;
use AryanX\Axle\Sessions\Settings;
use AryanX\Axle\Sessions\SharedLogins;
use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/Stubs/wp-cli.php';

final class CliTest extends SessionTestCase {

	protected function setUp(): void {
		parent::setUp();
		\WP_CLI::reset();
		Functions\when( 'is_email' )->alias(
			static function ( $value ) {
				return false !== strpos( (string) $value, '@' );
			}
		);
	}

	public function test_no_command_declares_a_flag_wp_cli_keeps_for_itself(): void {
		// WP-CLI's global parameters: it takes these flags itself and never passes them to a command.
		$global  = array( 'path', 'url', 'ssh', 'ssh-args', 'http', 'blog', 'user', 'skip-plugins', 'skip-themes', 'skip-packages', 'require', 'exec', 'context', 'color', 'debug', 'prompt', 'quiet', 'allow-root', 'alias', 'assume-https' );
		$clashes = array();
		foreach ( (array) glob( dirname( __DIR__, 2 ) . '/src/Cli/*.php' ) as $file ) {
			preg_match_all( '/^\s*\*\s\[?--(?:no-)?([a-z][a-z0-9-]*)/m', (string) file_get_contents( (string) $file ), $flags );
			foreach ( array_intersect( $flags[1], $global ) as $flag ) {
				$clashes[] = basename( (string) $file ) . ': --' . $flag;
			}
		}

		$this->assertSame( array(), $clashes );
	}

	/**
	 * Alice and Bob, signed in once each, and the command.
	 *
	 * @return \AryanX\Axle\Sessions\Cli\Command
	 */
	private function two_users() {
		$this->user( 7, 'alice' );
		$this->user( 8, 'bob' );
		$this->session( 7, 'alice-laptop' );
		$this->session( 8, 'bob-phone' );
		$settings = new Settings();
		$sessions = new Sessions( $settings );

		return $this->command( $settings, $sessions, new SharedLogins( $settings, $sessions ) );
	}

	public function test_list_for_one_user_by_login_id_or_email(): void {
		$command = $this->two_users();

		foreach ( array( 'alice', '7', 'alice@example.com' ) as $who ) {
			\WP_CLI::reset();
			\WP_User_Query::$made  = array();
			\WP_User_Query::$queue = array( array( 7 ) );
			$command->list_sessions( array(), array( 'for' => $who ) );

			$this->assertSame( array( 7 ), \WP_User_Query::$made[0]['include'], $who );
			$this->assertSame( array( 'alice' ), array_column( \WP_CLI::$formatted[0]['items'], 'user' ), $who );
		}

		$this->expectException( \RuntimeException::class );
		$command->list_sessions( array(), array( 'for' => 'nobody' ) );
	}

	public function test_wp_clis_own_user_flag_only_says_who_runs_it(): void {
		$command = $this->two_users();
		// What `wp axle-sessions list --user=alice` gives the command: WP-CLI takes --user for itself.
		\WP_CLI::$config       = array( 'user' => 'alice' );
		\WP_User_Query::$queue = array( array( 7, 8 ) );

		$command->list_sessions( array(), array() );

		$this->assertArrayNotHasKey( 'include', \WP_User_Query::$made[0] );
		$this->assertSame( array( 'alice', 'bob' ), array_column( \WP_CLI::$formatted[0]['items'], 'user' ) );
		$this->assertStringContainsString( '--for=<user>', \WP_CLI::$lines[0] );
	}

	public function test_without_any_user_flag_it_lists_everyone_quietly(): void {
		$command               = $this->two_users();
		\WP_User_Query::$queue = array( array( 7, 8 ) );

		$command->list_sessions( array(), array() );

		$this->assertCount( 2, \WP_CLI::$formatted[0]['items'] );
		$this->assertSame( array(), \WP_CLI::$lines );
	}
}
