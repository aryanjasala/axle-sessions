<?php
/**
 * Tests for when a stored policy preview may be saved.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\Admin\SettingsPage;
use AryanX\Axle\Sessions\Settings;
use Brain\Monkey\Functions;

final class SettingsPreviewTest extends SessionTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
	}

	private function base(): string {
		return hash( 'sha256', (string) json_encode( ( new Settings() )->all() ) );
	}

	public function test_a_fresh_preview_of_the_current_settings_may_be_saved(): void {
		$page = new SettingsPage( new Settings() );

		$this->assertTrue(
			$page->preview_is_current(
				array(
					'time' => time() - 60,
					'base' => $this->base(),
				)
			)
		);
	}

	public function test_a_preview_over_an_hour_old_is_refused(): void {
		$page = new SettingsPage( new Settings() );

		$this->assertFalse(
			$page->preview_is_current(
				array(
					'time' => time() - 2 * HOUR_IN_SECONDS,
					'base' => $this->base(),
				)
			)
		);
	}

	public function test_a_preview_made_before_somebody_else_saved_settings_is_refused(): void {
		$base = $this->base();
		$this->policies( array( 'editor' => array( 'max_sessions' => 2 ) ) );
		$page = new SettingsPage( new Settings() );

		$this->assertFalse(
			$page->preview_is_current(
				array(
					'time' => time(),
					'base' => $base,
				)
			)
		);
	}

	public function test_a_preview_with_no_base_is_refused(): void {
		$page = new SettingsPage( new Settings() );

		$this->assertFalse( $page->preview_is_current( array( 'time' => time() ) ) );
	}
}
