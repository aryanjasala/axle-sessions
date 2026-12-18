<?php
/**
 * The row-action rules from DESIGN.md, checked over the plugin's code.
 *
 * Generated from _dev/repo-template. Do not edit it in a plugin.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

/**
 * Row-action keys are never core class names, and each row prints its row
 * actions once.
 */
final class RowActionsRulesTest extends \PHPUnit\Framework\TestCase {

	use AssertsRowActions;

	public function test_the_plugin_follows_the_row_action_rules(): void {
		$problems = self::row_action_problems( dirname( __DIR__, 2 ) . '/src' );

		$this->assertSame( array(), $problems, implode( "\n", $problems ) );
	}

	public function test_the_check_finds_a_core_class_name_used_as_a_key(): void {
		$code = <<<'PHP'
<?php
function my_row_actions( $actions ) {
	$actions['filter'] = '<a href="#">Only this user</a>';
	$actions['sign_out'] = '<a href="#">Sign out</a>';
	return array( 'inline hide-if-no-js' => 'x', 'only_this_user' => 'y' ) + $actions;
}
PHP;

		$this->assertSame(
			array(
				"x.php:3: row-action key 'filter' is a core class name",
				"x.php:5: row-action key 'inline hide-if-no-js' is a core class name",
			),
			self::row_action_problems_in_code( $code, 'x.php' )
		);
	}

	public function test_the_check_reads_arrays_assigned_to_actions(): void {
		$code = "<?php\n\$actions = array(\n\t'edit' => array( 'Edit details', \$url ),\n\t'recheck' => array( 'x', array( 'view' => 1 ) ),\n);\n";

		$this->assertSame( array( "x.php:3: row-action key 'edit' is a core class name" ), self::row_action_problems_in_code( $code, 'x.php' ) );
	}

	public function test_the_check_finds_row_actions_printed_from_a_column(): void {
		$code = <<<'PHP'
<?php
class Things extends \WP_List_Table {
	protected function column_name( $item ) {
		return '<strong>' . $item->name . '</strong>' . $this->row_actions( array( 'sign_out' => 'x' ) );
	}
}
PHP;

		$this->assertCount( 1, self::row_action_problems_in_code( $code, 'x.php' ) );
		$this->assertCount( 0, self::row_action_problems_in_code( str_replace( '}' . "\n" . '}', "}\n\tprotected function handle_row_actions( \$item, \$column, \$primary ) {\n\t\treturn '';\n\t}\n}", $code ), 'x.php' ) );
	}

	public function test_the_row_html_check_counts_toggles(): void {
		$this->assert_one_row_action_block( '<tr><td class="column-primary">x<div class="row-actions">y</div><button type="button" class="toggle-row"></button></td></tr>' );

		$this->expectException( \PHPUnit\Framework\AssertionFailedError::class );
		$this->assert_one_row_action_block( '<tr><td>x<div class="row-actions">y</div><button type="button" class="toggle-row"></button><button type="button" class="toggle-row"></button></td></tr>' );
	}
}
