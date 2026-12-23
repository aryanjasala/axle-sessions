<?php
/**
 * Tests that a command asked for json, csv or yaml prints the rows and nothing else.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\AccountCheck;
use AryanX\Axle\Sessions\Cli\Command;
use AryanX\Axle\Sessions\History;
use AryanX\Axle\Sessions\Incident;
use AryanX\Axle\Sessions\NotMe;
use AryanX\Axle\Sessions\PolicyPreview;
use AryanX\Axle\Sessions\Pruner;
use AryanX\Axle\Sessions\Sessions;
use AryanX\Axle\Sessions\Settings;
use AryanX\Axle\Sessions\SharedLogins;

require_once dirname( __DIR__ ) . '/Stubs/wp-cli.php';

final class Round8CliFormatTest extends SessionTestCase {

	protected function setUp(): void {
		parent::setUp();
		\WP_CLI::reset();
	}

	private function cli(): Command {
		$settings = new Settings();
		$sessions = new Sessions( $settings );

		return new Command( $settings, $sessions, new Pruner( $settings, $sessions ), new SharedLogins( $settings, $sessions ), new History( $settings, $sessions ), new NotMe( $settings, $sessions ), new Incident( $sessions ), null, null, new PolicyPreview( $settings, $sessions ), new AccountCheck( $sessions ) );
	}

	public function test_check_with_revoke_adds_no_line_to_json(): void {
		$this->cli()->check(
			array(),
			array(
				'revoke' => true,
				'yes'    => true,
				'format' => 'json',
			)
		);

		$this->assertSame( array(), \WP_CLI::$lines );
		$this->assertCount( 1, \WP_CLI::$formatted );
	}

	public function test_check_with_revoke_still_says_how_many_under_the_table(): void {
		$this->cli()->check(
			array(),
			array(
				'revoke' => true,
				'yes'    => true,
			)
		);

		$this->assertSame( array( 'Success: 0 application passwords revoked.' ), \WP_CLI::$lines );
	}

	public function test_policy_preview_adds_no_summary_to_csv(): void {
		$this->cli()->policy_preview( array(), array( 'format' => 'csv' ) );

		$this->assertSame( array(), \WP_CLI::$lines );
		$this->assertCount( 1, \WP_CLI::$formatted );
	}

	public function test_policy_preview_keeps_the_summary_under_the_table(): void {
		$this->cli()->policy_preview( array(), array() );

		$this->assertStringContainsString( 'Nothing was changed.', \WP_CLI::$lines[0] );
	}
}
