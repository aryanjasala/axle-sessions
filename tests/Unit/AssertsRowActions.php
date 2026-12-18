<?php
/**
 * Assertions for list-table row actions, shared by every Axle plugin.
 *
 * WP_List_Table::row_actions() prints each action as <span class="{key}">, so a
 * key that is also one of core's class names picks up core's styling or
 * scripts: "filter" floats onto its own line, "delete" and "trash" turn red,
 * "inline" and "hide-if-no-js" wire up Quick Edit. And row actions printed
 * from a column_*() method of the primary column come on top of the ones core
 * adds through handle_row_actions(), with a second "Show more details" button.
 *
 * Use assert_row_action_keys_are_safe() on an actions array a test builds, and
 * assert_one_row_action_block() on one row's HTML. RowActionsRulesTest runs
 * row_action_problems() over src/ in every plugin.
 *
 * Generated from _dev/repo-template. Do not edit it in a plugin.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Tests\Unit;

/**
 * Row-action checks for PHPUnit test cases.
 */
trait AssertsRowActions {

	/**
	 * Class names core already gives a meaning to on row actions or list rows.
	 *
	 * @return string[]
	 */
	public static function core_row_action_classes(): array {
		return array( 'filter', 'delete', 'trash', 'view', 'edit', 'inline', 'spam', 'untrash', 'unspam', 'approve', 'unapprove', 'reply', 'quickedit', 'hide-if-no-js' );
	}

	/**
	 * Fails when a row-action key is also a core class name.
	 *
	 * @param array<string, string> $actions Row actions, keyed as passed to row_actions().
	 * @param string                $context What the actions belong to, for the failure message.
	 */
	public function assert_row_action_keys_are_safe( array $actions, string $context = 'Row actions' ): void {
		$taken = array();
		foreach ( array_keys( $actions ) as $key ) {
			if ( array_intersect( preg_split( '/\s+/', (string) $key ), self::core_row_action_classes() ) ) {
				$taken[] = $key;
			}
		}

		$this->assertSame( array(), $taken, $context . ' use core class names as keys: ' . implode( ', ', $taken ) . '. Use a name core does not style, such as sign_out_everywhere.' );
	}

	/**
	 * Fails when one row's HTML holds more than one set of row actions or more
	 * than one "Show more details" button.
	 *
	 * @param string $row_html The HTML of one table row.
	 */
	public function assert_one_row_action_block( string $row_html ): void {
		$this->assertLessThanOrEqual( 1, substr_count( $row_html, 'class="row-actions' ), 'The row prints its row actions more than once.' );
		$this->assertLessThanOrEqual( 1, substr_count( $row_html, 'class="toggle-row' ), 'The row has more than one "Show more details" button.' );
	}

	/**
	 * Reads every PHP file under a folder and lists row-action mistakes.
	 *
	 * @param string $dir Folder to read, usually the plugin's src/.
	 * @return string[] One "file:line: problem" per mistake.
	 */
	public static function row_action_problems( string $dir ): array {
		$problems = array();
		$files    = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );

		foreach ( $files as $file ) {
			if ( 'php' === strtolower( (string) $file->getExtension() ) ) {
				$relative = ltrim( substr( (string) $file->getPathname(), strlen( $dir ) ), '/\\' );
				$problems = array_merge( $problems, self::row_action_problems_in_code( (string) file_get_contents( (string) $file->getPathname() ), $relative ) );
			}
		}

		sort( $problems );

		return $problems;
	}

	/**
	 * Lists row-action mistakes in one file's code:
	 * - a key that is a core class name, set as $actions['key'] or in an array
	 *   literal assigned to $actions anywhere, or in an array literal returned
	 *   from a function whose name mentions row_action;
	 * - a WP_List_Table subclass printing $this->row_actions() from a
	 *   column_*() method without overriding handle_row_actions(), so core adds
	 *   a second "Show more details" button to the primary column.
	 *
	 * A line with the comment "axle: key is not a class" is skipped: an array
	 * named $actions that row_actions() never prints, or actions printed with
	 * other class names.
	 *
	 * @param string $code PHP code.
	 * @param string $file File name for the messages.
	 * @return string[]
	 */
	public static function row_action_problems_in_code( string $code, string $file ): array {
		$problems = array();
		$reserved = implode( '|', array_map( 'preg_quote', self::core_row_action_classes() ) );
		$lines    = explode( "\n", $code );

		$line_of = static function ( int $offset ) use ( $code ): int {
			return substr_count( substr( $code, 0, $offset ), "\n" ) + 1;
		};
		$skipped = static function ( int $line ) use ( $lines ): bool {
			return false !== strpos( $lines[ $line - 1 ] ?? '', 'axle: key is not a class' );
		};

		$key_pattern = '/\$actions\s*\[\s*([\'"])((?:[^\'"\s]+\s+)*(?:' . $reserved . ')(?:\s+[^\'"\s]+)*)\1\s*\]\s*=(?!=)/';
		if ( preg_match_all( $key_pattern, $code, $matches, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $matches[2] as $match ) {
				$line = $line_of( (int) $match[1] );
				if ( ! $skipped( $line ) ) {
					$problems[] = sprintf( "%s:%d: row-action key '%s' is a core class name", $file, $line, $match[0] );
				}
			}
		}

		$functions = self::functions_in( $code );

		// Array literals assigned to $actions anywhere, and returned from a function named like *row_action*.
		$keys = self::literal_keys( $code, false );
		foreach ( $functions as $function ) {
			if ( false !== stripos( $function['name'], 'row_action' ) ) {
				foreach ( self::literal_keys( '<?php ' . $function['body'], true ) as $key ) {
					$keys[] = array( $key[0], $key[1] - 1 + $function['line'] );
				}
			}
		}

		foreach ( $keys as $key ) {
			if ( array_intersect( preg_split( '/\s+/', $key[0] ), self::core_row_action_classes() ) && ! $skipped( $key[1] ) ) {
				$problems[] = sprintf( "%s:%d: row-action key '%s' is a core class name", $file, $key[1], $key[0] );
			}
		}

		if ( preg_match( '/\bextends\s+\\\\?WP_List_Table\b/', $code ) ) {
			$overrides = false;
			foreach ( $functions as $function ) {
				if ( 'handle_row_actions' === $function['name'] ) {
					$overrides = true;
				}
			}

			foreach ( $functions as $function ) {
				if ( ! $overrides && 0 === strpos( $function['name'], 'column_' ) && false !== strpos( $function['body'], '->row_actions(' ) && ! $skipped( $function['line'] ) ) {
					$problems[] = sprintf( '%s:%d: %s() prints row actions but handle_row_actions() is not overridden, so the row gets two "Show more details" buttons', $file, $function['line'], $function['name'] );
				}
			}
		}

		return $problems;
	}

	/**
	 * The string keys of array literals assigned to $actions, such as
	 * $actions = array( 'edit' => … ), or returned (return array( … )), with
	 * their lines. Keys of nested arrays are left out.
	 *
	 * @param string $code    PHP code.
	 * @param bool   $returns Read returned literals instead of assigned ones.
	 * @return array<int, array{0: string, 1: int}>
	 */
	private static function literal_keys( string $code, bool $returns ): array {
		$tokens = array_values(
			array_filter(
				token_get_all( $code ),
				static function ( $token ): bool {
					return ! is_array( $token ) || ! in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true );
				}
			)
		);
		$count  = count( $tokens );
		$keys   = array();

		for ( $i = 0; $i + 2 < $count; $i++ ) {
			if ( $returns ) {
				if ( ! is_array( $tokens[ $i ] ) || T_RETURN !== $tokens[ $i ][0] ) {
					continue;
				}
				$j = $i + 1;
			} else {
				if ( ! is_array( $tokens[ $i ] ) || T_VARIABLE !== $tokens[ $i ][0] || '$actions' !== $tokens[ $i ][1] || '=' !== $tokens[ $i + 1 ] ) {
					continue;
				}
				$j = $i + 2;
			}

			if ( is_array( $tokens[ $j ] ) && T_ARRAY === $tokens[ $j ][0] ) {
				++$j;
			}
			if ( ! isset( $tokens[ $j ] ) || ( '(' !== $tokens[ $j ] && '[' !== $tokens[ $j ] ) ) {
				continue;
			}

			$depth = 0;
			for ( $k = $j; $k < $count; $k++ ) {
				if ( in_array( $tokens[ $k ], array( '(', '[' ), true ) ) {
					++$depth;
				} elseif ( in_array( $tokens[ $k ], array( ')', ']' ), true ) ) {
					--$depth;
					if ( 0 === $depth ) {
						break;
					}
				} elseif ( 1 === $depth && is_array( $tokens[ $k ] ) && T_CONSTANT_ENCAPSED_STRING === $tokens[ $k ][0] && isset( $tokens[ $k + 1 ] ) && is_array( $tokens[ $k + 1 ] ) && T_DOUBLE_ARROW === $tokens[ $k + 1 ][0] ) {
					$keys[] = array( substr( $tokens[ $k ][1], 1, -1 ), (int) $tokens[ $k ][2] );
				}
			}
		}

		return $keys;
	}

	/**
	 * Named functions and methods with their bodies.
	 *
	 * @param string $code PHP code.
	 * @return array<int, array{name: string, line: int, body: string}>
	 */
	private static function functions_in( string $code ): array {
		$tokens    = token_get_all( $code );
		$count     = count( $tokens );
		$functions = array();

		for ( $i = 0; $i < $count; $i++ ) {
			if ( ! is_array( $tokens[ $i ] ) || T_FUNCTION !== $tokens[ $i ][0] ) {
				continue;
			}

			$name = '';
			$line = (int) $tokens[ $i ][2];
			for ( $j = $i + 1; $j < $count; $j++ ) {
				if ( is_array( $tokens[ $j ] ) && T_STRING === $tokens[ $j ][0] ) {
					$name = $tokens[ $j ][1];
					break;
				}
				if ( '(' === $tokens[ $j ] ) {
					break;
				}
			}
			if ( '' === $name ) {
				continue;
			}

			// Find the body: the first "{" before any ";" (abstract and interface methods have none).
			for ( $j = $i + 1; $j < $count && '{' !== $tokens[ $j ] && ';' !== $tokens[ $j ]; $j++ ) {
				if ( is_array( $tokens[ $j ] ) && T_STRING === $tokens[ $j ][0] && $tokens[ $j ][1] === $name ) {
					$line = (int) $tokens[ $j ][2];
				}
			}
			if ( $j >= $count || ';' === $tokens[ $j ] ) {
				continue;
			}

			$depth = 0;
			$body  = '';
			for ( $k = $j; $k < $count; $k++ ) {
				$token = $tokens[ $k ];
				$text  = is_array( $token ) ? $token[1] : $token;
				if ( '{' === $token || ( is_array( $token ) && in_array( $token[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
					++$depth;
				} elseif ( '}' === $token ) {
					--$depth;
				}
				$body .= $text;
				if ( 0 === $depth ) {
					break;
				}
			}

			$functions[] = array(
				'name' => $name,
				'line' => $line,
				'body' => $body,
			);
		}

		return $functions;
	}
}
