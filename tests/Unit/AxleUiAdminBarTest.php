<?php
/**
 * Tests for the shared admin-bar helpers: the phone icon and the fold that
 * keeps several Axle items from pushing core's items off a phone's bar.
 *
 * Generated from _dev/repo-template. Do not edit it in a plugin.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

use AryanX\Axle\Sessions\Admin\AxleUi;
use Brain\Monkey;
use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/Stubs/admin-bar.php';

defined( 'AryanX\\Axle\\Sessions\\PLUGIN_FILE' ) || define( 'AryanX\\Axle\\Sessions\\PLUGIN_FILE', dirname( __DIR__, 2 ) . '/axle-sessions.php' );
defined( 'AryanX\\Axle\\Sessions\\VERSION' ) || define( 'AryanX\\Axle\\Sessions\\VERSION', '0.0.0' );

/**
 * AxleUi::admin_bar_mobile() and AxleUi::fold_admin_bar().
 */
final class AxleUiAdminBarTest extends \PHPUnit\Framework\TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubEscapeFunctions();
		Functions\when( 'plugins_url' )->justReturn( 'https://example.com/axle-admin-bar.css' );
		Functions\when( 'sanitize_html_class' )->returnArg();
		Functions\when( 'wp_strip_all_tags' )->alias(
			static function ( $text ) {
				return trim( strip_tags( (string) $text ) );
			}
		);
		Functions\when( 'wp_sprintf_l' )->alias(
			static function ( $pattern, $items ) {
				return implode( ', ', (array) $items );
			}
		);
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		$GLOBALS['wp_admin_bar'] = new \WP_Admin_Bar();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wp_admin_bar'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	private function add_item( string $id, string $title, string $icon ): void {
		$GLOBALS['wp_admin_bar']->add_node(
			array(
				'id'    => $id,
				'title' => $title,
				'href'  => 'https://example.com/' . $id,
			)
		);
		AxleUi::admin_bar_mobile( $id, $icon );
	}

	public function test_one_axle_item_is_not_folded(): void {
		$this->add_item( 'axle-one', 'Staging', 'dashicons-warning' );

		AxleUi::fold_admin_bar();

		$this->assertNull( $GLOBALS['wp_admin_bar']->get_node( AxleUi::FOLD_NODE ) );
		$this->assertStringContainsString( 'axle-ab-mobile', $GLOBALS['wp_admin_bar']->get_node( 'axle-one' )->meta['class'] );
		$this->assertStringNotContainsString( 'axle-ab-folded', $GLOBALS['wp_admin_bar']->get_node( 'axle-one' )->meta['class'] );
	}

	public function test_two_axle_items_fold_into_one_with_their_links(): void {
		$bar = $GLOBALS['wp_admin_bar'];
		$this->add_item( 'axle-one', 'Staging', 'dashicons-warning' );
		$bar->add_node(
			array(
				'id'    => 'new-content',
				'title' => 'New',
			)
		);
		$this->add_item( 'axle-two', 'Frozen until 3 pm', 'dashicons-lock' );
		$bar->add_node(
			array(
				'parent' => 'axle-two',
				'id'     => 'axle-two-unfreeze',
				'title'  => 'Unfreeze now',
				'href'   => 'https://example.com/unfreeze',
			)
		);

		AxleUi::fold_admin_bar();

		$fold = $bar->get_node( AxleUi::FOLD_NODE );
		$this->assertNotNull( $fold );
		$this->assertStringContainsString( 'dashicons-warning', $fold->title, 'The fold shows the first item\'s icon.' );
		$this->assertStringContainsString( 'Staging, Frozen until 3 pm', $fold->title, 'Screen readers hear what is inside.' );

		$this->assertStringContainsString( 'axle-ab-folded', $bar->get_node( 'axle-one' )->meta['class'] );
		$this->assertStringContainsString( 'axle-ab-folded', $bar->get_node( 'axle-two' )->meta['class'] );
		$this->assertStringNotContainsString( 'axle-ab-folded', (string) ( $bar->get_node( 'new-content' )->meta['class'] ?? '' ) );

		$inside = array();
		foreach ( $bar->get_nodes() as $node ) {
			if ( AxleUi::FOLD_NODE === $node->parent ) {
				$inside[] = array( $node->title, $node->href, $node->meta['class'] );
			}
		}
		$this->assertSame(
			array(
				array( 'Staging', 'https://example.com/axle-one', 'axle-ab-more-item' ),
				array( 'Frozen until 3 pm', 'https://example.com/axle-two', 'axle-ab-more-item' ),
				array( 'Unfreeze now', 'https://example.com/unfreeze', 'axle-ab-more-child' ),
			),
			$inside
		);
	}

	public function test_the_fold_is_built_once_when_several_plugins_ask(): void {
		$this->add_item( 'axle-one', 'Staging', 'dashicons-warning' );
		$this->add_item( 'axle-two', 'Frozen', 'dashicons-lock' );

		AxleUi::fold_admin_bar();
		$before = $GLOBALS['wp_admin_bar']->get_nodes();
		AxleUi::fold_admin_bar();

		$this->assertEquals( $before, $GLOBALS['wp_admin_bar']->get_nodes() );
	}
}
