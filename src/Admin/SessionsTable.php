<?php
/**
 * The list table on Users > Sessions.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Admin;

use AryanX\Axle\Sessions\Access;
use AryanX\Axle\Sessions\Sessions;
use AryanX\Axle\Sessions\SharedLogins;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Every active session across users, with search, a role filter, sorting and paging.
 */
final class SessionsTable extends \WP_List_Table {

	private const PER_PAGE = 20;

	/**
	 * Session store.
	 *
	 * @var Sessions
	 */
	private Sessions $sessions;

	/**
	 * Signed-in users in the current result.
	 *
	 * @var int
	 */
	public int $users = 0;

	/**
	 * Whether the scan stopped at the user limit.
	 *
	 * @var bool
	 */
	public bool $truncated = false;

	/**
	 * Whether only accounts that look shared are listed.
	 *
	 * @var bool
	 */
	public bool $shared_view = false;

	/**
	 * Shared login detection.
	 *
	 * @var SharedLogins
	 */
	private SharedLogins $shared;

	/**
	 * Flagged accounts, user ID => flag, read once per request.
	 *
	 * @var array<int, array>|null
	 */
	private ?array $flagged = null;

	/**
	 * Sets up the table.
	 *
	 * @param Sessions     $sessions Session store.
	 * @param SharedLogins $shared   Shared login detection.
	 */
	public function __construct( Sessions $sessions, SharedLogins $shared ) {
		$this->sessions = $sessions;
		$this->shared   = $shared;

		parent::__construct(
			array(
				'singular' => 'session',
				'plural'   => 'sessions',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Rows per page.
	 *
	 * @return int
	 */
	public static function per_page(): int {
		/**
		 * Filters how many sessions Users > Sessions shows per page.
		 *
		 * @param int $per_page Default 20.
		 */
		return max( 1, min( 500, (int) apply_filters( 'axle_sessions_list_per_page', self::PER_PAGE ) ) );
	}

	/**
	 * Loads the sessions for the current request.
	 */
	public function prepare_items(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list arguments.
		$args              = array(
			'search'        => isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '',
			'role'          => isset( $_REQUEST['role'] ) && ! is_network_admin() ? sanitize_key( wp_unslash( $_REQUEST['role'] ) ) : '',
			'user_id'       => isset( $_REQUEST['user_id'] ) ? absint( $_REQUEST['user_id'] ) : 0,
			'orderby'       => isset( $_REQUEST['orderby'] ) ? sanitize_key( wp_unslash( $_REQUEST['orderby'] ) ) : 'last_seen',
			'order'         => isset( $_REQUEST['order'] ) && 'asc' === strtolower( sanitize_key( wp_unslash( $_REQUEST['order'] ) ) ) ? 'asc' : 'desc',
			'paged'         => $this->get_pagenum(),
			'per_page'      => self::per_page(),
			// Only people the current user may edit: a global capability alone is not enough.
			'editable_only' => true,
		);
		$this->shared_view = ! empty( $_REQUEST['shared'] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( $this->shared_view ) {
			$args['user_ids'] = array_keys( $this->flagged() );
		}

		$found           = $this->sessions->query( $args );
		$this->items     = $found['rows'];
		$this->users     = $found['users'];
		$this->truncated = $found['truncated'];

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'user' );
		$this->set_pagination_args(
			array(
				'total_items' => $found['total'],
				'per_page'    => $args['per_page'],
			)
		);
	}

	/**
	 * The columns of the sessions list.
	 *
	 * @return array<string, string>
	 */
	public function get_columns() {
		return array(
			'cb'         => '<input type="checkbox" />',
			'user'       => __( 'User', 'axle-sessions' ),
			'device'     => __( 'Device', 'axle-sessions' ),
			'ip'         => __( 'IP address', 'axle-sessions' ),
			'login'      => __( 'Signed in', 'axle-sessions' ),
			'last_seen'  => __( 'Last active', 'axle-sessions' ),
			'expiration' => __( 'Expires', 'axle-sessions' ),
		);
	}

	/**
	 * User, Signed in, Last active and Expires sort the list.
	 *
	 * @return array<string, array>
	 */
	protected function get_sortable_columns() {
		return array(
			'user'       => array( 'user', false ),
			'login'      => array( 'login', true ),
			'last_seen'  => array( 'last_seen', true ),
			'expiration' => array( 'expiration', true ),
		);
	}

	/**
	 * Accounts that look shared.
	 *
	 * @return array<int, array>
	 */
	private function flagged(): array {
		if ( null === $this->flagged ) {
			$this->flagged = array_filter(
				$this->shared->flagged(),
				static function ( $flag, $user_id ): bool {
					return Access::can_manage( (int) $user_id );
				},
				ARRAY_FILTER_USE_BOTH
			);
		}

		return $this->flagged;
	}

	/**
	 * "All sessions" and "Possibly shared", once any account looks shared.
	 *
	 * @return array<string, string>
	 */
	protected function get_views() {
		$count = count( $this->flagged() );
		if ( ! $count && ! $this->shared_view ) {
			return array();
		}

		return array(
			'all'    => sprintf(
				'<a href="%1$s"%2$s>%3$s</a>',
				esc_url( SessionsPage::url() ),
				$this->shared_view ? '' : ' class="current" aria-current="page"',
				esc_html__( 'All sessions', 'axle-sessions' )
			),
			'shared' => sprintf(
				'<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
				esc_url( SessionsPage::url( array( 'shared' => 1 ) ) ),
				$this->shared_view ? ' class="current" aria-current="page"' : '',
				esc_html__( 'Possibly shared', 'axle-sessions' ),
				esc_html( number_format_i18n( $count ) )
			),
		);
	}

	/**
	 * Sign out and Sign out everywhere, for the checked sessions.
	 *
	 * @return array<string, string>
	 */
	protected function get_bulk_actions() {
		return array(
			'revoke'   => __( 'Sign out', 'axle-sessions' ),
			'sign_out' => __( 'Sign out everywhere', 'axle-sessions' ),
		);
	}

	/**
	 * Text when there is nothing to list.
	 */
	public function no_items(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list arguments.
		$filtered = ! empty( $_REQUEST['s'] ) || ! empty( $_REQUEST['role'] ) || ! empty( $_REQUEST['user_id'] ) || ! empty( $_REQUEST['shared'] );
		echo '<div class="axle-empty"><p>' . esc_html__( 'No active sessions found. Sessions show up here when someone signs in, and disappear when they sign out or expire.', 'axle-sessions' ) . '</p>';
		if ( $filtered ) {
			printf( '<a class="button" href="%s">%s</a>', esc_url( SessionsPage::url() ), esc_html__( 'Show every session', 'axle-sessions' ) );
		} elseif ( current_user_can( Access::settings_capability() ) ) {
			printf( '<a class="button" href="%s">%s</a>', esc_url( SettingsPage::url() ), esc_html__( 'Open session policies', 'axle-sessions' ) );
		}
		echo '</div>';
	}

	/**
	 * Role filter above the table.
	 *
	 * @param string $which top or bottom.
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which || is_network_admin() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter value.
		$current = isset( $_REQUEST['role'] ) ? sanitize_key( wp_unslash( $_REQUEST['role'] ) ) : '';
		?>
		<div class="alignleft actions">
			<label for="axle-sessions-role" class="screen-reader-text"><?php esc_html_e( 'Filter by role', 'axle-sessions' ); ?></label>
			<select name="role" id="axle-sessions-role">
				<option value=""><?php esc_html_e( 'All roles', 'axle-sessions' ); ?></option>
				<?php foreach ( wp_roles()->get_names() as $role => $name ) : ?>
					<option value="<?php echo esc_attr( $role ); ?>" <?php selected( $current, $role ); ?>><?php echo esc_html( translate_user_role( $name ) ); ?></option>
				<?php endforeach; ?>
			</select>
			<?php submit_button( __( 'Filter', 'axle-sessions' ), '', 'filter_action', false ); ?>
		</div>
		<?php
	}

	/**
	 * Checkbox column.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_cb( $item ) {
		// The browser in use is never signed out from a list, the same as its row actions.
		if ( $item['current'] ) {
			return '';
		}

		return sprintf(
			'<label class="screen-reader-text" for="axle-sessions-cb-%1$s">%2$s</label><input type="checkbox" id="axle-sessions-cb-%1$s" name="handles[]" value="%1$s" />',
			esc_attr( $item['handle'] ),
			esc_html__( 'Select session', 'axle-sessions' )
		);
	}

	/**
	 * User column, with the row actions.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_user( $item ): string {
		$user = get_userdata( $item['user_id'] );
		if ( ! $user ) {
			return esc_html( (string) $item['user_id'] );
		}

		$name = sprintf( '<strong>%s</strong>', esc_html( $user->user_login ) );
		if ( current_user_can( 'edit_user', $user->ID ) ) {
			$name = sprintf( '<strong><a href="%1$s">%2$s</a></strong>', esc_url( add_query_arg( 'user_id', $user->ID, self_admin_url( 'user-edit.php' ) ) . '#' . ProfileSessions::ANCHOR ), esc_html( $user->user_login ) );
		}

		return sprintf(
			'<span class="axle-sessions-user">%1$s<span>%2$s<br><small>%3$s</small></span></span>',
			get_avatar( $user->ID, 32 ),
			$name,
			esc_html( $user->display_name !== $user->user_login ? $user->display_name : $user->user_email )
		);
	}

	/**
	 * Row actions under the user, with core's one "Show more details" toggle for small screens.
	 *
	 * @param array  $item        Row.
	 * @param string $column_name Column.
	 * @param string $primary     Primary column.
	 * @return string
	 */
	protected function handle_row_actions( $item, $column_name, $primary ) {
		$user = $column_name === $primary ? get_userdata( $item['user_id'] ) : false;
		if ( ! $user ) {
			return parent::handle_row_actions( $item, $column_name, $primary );
		}

		// Keys become class names, so none is one of core's ("filter" floats, "delete" turns red).
		// The action that changes nothing comes first, as in core.
		$actions = array(
			'only_this_user' => sprintf( '<a href="%1$s">%2$s</a>', esc_url( SessionsPage::url( array( 'user_id' => $user->ID ) ) ), esc_html__( 'Only this user', 'axle-sessions' ) ),
		);
		if ( Access::can_manage( $user->ID ) && ! $item['current'] ) {
			$actions['sign_out'] = sprintf(
				'<a href="%1$s" data-axle-sessions-confirm="%3$s" data-axle-sessions-confirm-title="%4$s" data-axle-sessions-confirm-button="%5$s">%2$s</a>',
				esc_url( SessionsPage::action_url( 'revoke', $item['handle'] ) ),
				esc_html__( 'Sign out', 'axle-sessions' ),
				esc_attr__( 'That browser is signed out the next time it loads a page. This cannot be undone, but the person can sign in again.', 'axle-sessions' ),
				esc_attr( $item['device'] ),
				esc_attr__( 'Sign out this session', 'axle-sessions' )
			);
		}
		if ( Access::can_manage( $user->ID ) ) {
			// Both ask first. On your own row the default keeps this browser signed in.
			$actions['sign_out_everywhere'] = sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( SessionsPage::confirm_url( $user->ID ) ),
				get_current_user_id() === $user->ID ? esc_html__( 'Sign out everywhere else', 'axle-sessions' ) : esc_html__( 'Sign out everywhere', 'axle-sessions' )
			);
		}

		return $this->row_actions( $actions );
	}

	/**
	 * The Device column: browser and system, marked when the account looks shared.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	protected function column_device( $item ): string {
		return wp_kses( Display::device( $item, in_array( $item['handle'], $this->shared->handles( (int) $item['user_id'] ), true ) ), Display::ALLOWED );
	}

	/**
	 * Other columns.
	 *
	 * @param array  $item        Row.
	 * @param string $column_name Column.
	 * @return string
	 */
	protected function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'ip':
				return esc_html( '' !== $item['ip'] ? $item['ip'] : __( 'Unknown', 'axle-sessions' ) );
			case 'login':
			case 'last_seen':
			case 'expiration':
				return wp_kses( Display::time( (int) $item[ $column_name ] ), Display::ALLOWED );
		}

		return '';
	}

	/**
	 * Row CSS class, so the current session stands out.
	 *
	 * @param array $item Row.
	 */
	public function single_row( $item ): void {
		printf( '<tr class="axle-sessions-session%s">', $item['current'] ? ' is-current' : '' );
		$this->single_row_columns( $item );
		echo '</tr>';
	}
}
