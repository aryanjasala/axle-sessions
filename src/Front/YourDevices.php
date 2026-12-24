<?php
/**
 * "Your devices" on the front end: the list a person sees of their own sessions.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Front;

use AryanX\Axle\Sessions\Admin\AxleUi;
use AryanX\Axle\Sessions\History;
use AryanX\Axle\Sessions\Overview;
use AryanX\Axle\Sessions\Sessions;

defined( 'ABSPATH' ) || exit;

/**
 * Draws the signed-in person's sessions and sign-ins, for My Account and for the block.
 *
 * It only ever reads the current user: no user ID comes from the request. A sign out button
 * carries a reference made for this view and this browser, never a session handle.
 */
final class YourDevices {

	public const TASK    = 'axle_sessions_front';
	public const REF     = 'axle_sessions_ref';
	public const NONCE   = 'axle_sessions_front_nonce';
	public const DONE    = 'axle_sessions_done';
	public const CONFIRM = 'axle_sessions_confirm';

	public const ACCOUNT = 'my-account';
	public const BLOCK   = 'block';

	/**
	 * The shared rows.
	 *
	 * @var Overview
	 */
	private Overview $overview;

	/**
	 * Session store.
	 *
	 * @var Sessions
	 */
	private Sessions $sessions;

	/**
	 * Sets up the view.
	 *
	 * @param Overview $overview The shared rows.
	 * @param Sessions $sessions Session store.
	 */
	public function __construct( Overview $overview, Sessions $sessions ) {
		$this->overview = $overview;
		$this->sessions = $sessions;
	}

	/**
	 * Whether this request is a page a person is looking at. Feeds, REST, cron and the admin never get the list,
	 * so one person's devices cannot end up in something that is stored or sent to someone else.
	 *
	 * @return bool
	 */
	public static function is_page_view(): bool {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || is_feed() ) {
			return false;
		}

		return ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) && ! ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) && ! ( defined( 'WP_CLI' ) && WP_CLI );
	}

	/**
	 * Whether the person may sign devices out here. Not while an administrator is viewing the site as them.
	 *
	 * @param \WP_User $user The signed-in user.
	 * @return bool
	 */
	public static function can_sign_out( \WP_User $user ): bool {
		// An administrator using User Switching must not end this account's sessions.
		$switched = function_exists( 'current_user_switched' ) && current_user_switched();

		/**
		 * Filters whether the signed-in person gets sign out buttons on the front end.
		 *
		 * @param bool     $can  True, unless someone switched into this account with User Switching.
		 * @param \WP_User $user The account being viewed.
		 */
		return (bool) apply_filters( 'axle_sessions_front_can_sign_out', ! $switched, $user );
	}

	/**
	 * The words on the page.
	 *
	 * @return array<string, string>
	 */
	public static function messages(): array {
		$defaults = array(
			'menu'            => __( 'Your devices', 'axle-sessions' ),
			'intro'           => __( 'Every browser signed in to your account. A device you sign out is signed out the next time it loads a page, and you can sign in on it again.', 'axle-sessions' ),
			'this_device'     => __( 'This device', 'axle-sessions' ),
			'waiting'         => __( 'Waiting for approval', 'axle-sessions' ),
			'sign_out'        => __( 'Sign out', 'axle-sessions' ),
			'sign_out_others' => __( 'Sign out all other devices', 'axle-sessions' ),
			'confirm_others'  => __( 'Every other browser is signed out the next time it loads a page. This one stays signed in. This cannot be undone.', 'axle-sessions' ),
			'cancel'          => __( 'Cancel', 'axle-sessions' ),
			'history'         => __( 'Sign-in history', 'axle-sessions' ),
			'still_signed_in' => __( 'Still signed in', 'axle-sessions' ),
			'sign_in'         => __( 'Sign in to see your devices.', 'axle-sessions' ),
			'unsupported'     => __( 'Your devices cannot be listed on this site.', 'axle-sessions' ),
			'revoked'         => __( 'Device signed out.', 'axle-sessions' ),
			'others'          => __( 'All other devices were signed out.', 'axle-sessions' ),
			'gone'            => __( 'That device had already signed out.', 'axle-sessions' ),
			'stale'           => __( 'The page was open for too long, so nothing was changed. Try again.', 'axle-sessions' ),
			'denied'          => __( 'You cannot sign devices out while viewing this account.', 'axle-sessions' ),
		);

		/**
		 * Filters the words on the "Your devices" page and block.
		 *
		 * @param array $messages Text by key: menu, intro, this_device, waiting, sign_out,
		 *                                        sign_out_others, confirm_others, cancel, history, still_signed_in,
		 *                                        sign_in, unsupported, revoked, others, gone, stale and denied.
		 */
		$filtered = (array) apply_filters( 'axle_sessions_front_messages', $defaults );

		foreach ( $defaults as $key => $text ) {
			if ( isset( $filtered[ $key ] ) && is_string( $filtered[ $key ] ) && '' !== trim( $filtered[ $key ] ) ) {
				$defaults[ $key ] = $filtered[ $key ];
			}
		}

		return $defaults;
	}

	/**
	 * Sign-ins shown below the devices. 0 shows none.
	 *
	 * @return int
	 */
	public static function history_rows(): int {
		/**
		 * Filters how many sign-ins the "Your devices" page and block show.
		 *
		 * @param int $rows Default 10. Kept between 0 and 50.
		 */
		return max( 0, min( 50, (int) apply_filters( 'axle_sessions_front_rows', 10 ) ) );
	}

	/**
	 * A reference to one of the person's sessions, good only for the browser it was printed for.
	 *
	 * @param int    $user_id  User ID.
	 * @param string $verifier The session it points at.
	 * @return string A different string every time.
	 */
	public function reference( int $user_id, string $verifier ): string {
		$salt = bin2hex( random_bytes( 8 ) );

		return $salt . '-' . $this->sign( $salt, $user_id, $verifier );
	}

	/**
	 * The session a reference points at, among this person's sessions.
	 *
	 * @param int    $user_id   User ID.
	 * @param string $reference From reference().
	 * @return string|null The verifier.
	 */
	public function find_reference( int $user_id, string $reference ): ?string {
		if ( ! preg_match( '/^([0-9a-f]{16})-([0-9a-f]{32})$/', $reference, $match ) ) {
			return null;
		}

		foreach ( array_keys( $this->sessions->for_user( $user_id ) ) as $verifier ) {
			if ( hash_equals( $this->sign( $match[1], $user_id, (string) $verifier ), $match[2] ) ) {
				return (string) $verifier;
			}
		}

		return null;
	}

	/**
	 * The signature part of a reference, tied to the session of the browser that asks.
	 *
	 * @param string $salt     Random part.
	 * @param int    $user_id  User ID.
	 * @param string $verifier Session.
	 * @return string
	 */
	private function sign( string $salt, int $user_id, string $verifier ): string {
		$data = 'front|' . $salt . '|' . $user_id . '|' . $this->sessions->current_verifier() . '|' . $verifier;

		return substr( hash_hmac( 'sha256', $data, wp_salt( 'auth' ) ), 0, 32 );
	}

	/**
	 * The page for the current person, or the way to sign in.
	 *
	 * @param string $context "my-account" or "block".
	 * @return string HTML.
	 */
	public function render( string $context ): string {
		$text = self::messages();
		if ( ! is_user_logged_in() ) {
			$permalink = get_permalink();

			return sprintf(
				'<p class="axle-sessions-devices__sign-in"><a href="%1$s">%2$s</a></p>',
				esc_url( wp_login_url( $permalink ? $permalink : home_url( '/' ) ) ),
				esc_html( $text['sign_in'] )
			);
		}

		Controller::keep_out_of_caches();
		if ( ! $this->sessions->is_supported() ) {
			return '<p>' . esc_html( $text['unsupported'] ) . '</p>';
		}

		$user = wp_get_current_user();

		/**
		 * Fires when a person is shown their own devices on the front end.
		 *
		 * @param \WP_User $user    The signed-in user.
		 * @param string   $context "my-account" or "block".
		 */
		do_action( 'axle_sessions_front_viewed', $user, $context );

		$account = self::ACCOUNT === $context;
		$rows    = $this->overview->sessions( $user->ID );
		$can     = self::can_sign_out( $user );
		$history = self::history_rows();
		$history = $history > 0 ? $this->overview->history( $user->ID, $history ) : array();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display-only values: the result of our own redirect and the confirm question.
		$done    = isset( $_GET[ self::DONE ] ) ? sanitize_key( wp_unslash( $_GET[ self::DONE ] ) ) : '';
		$confirm = isset( $_GET[ self::CONFIRM ] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		ob_start();
		if ( isset( $text[ $done ] ) && in_array( $done, array( 'revoked', 'others', 'gone', 'stale', 'denied' ), true ) ) {
			$this->notice( $text[ $done ], in_array( $done, array( 'revoked', 'others' ), true ) ? 'success' : 'notice', $account );
		}
		?>
		<p><?php echo esc_html( $text['intro'] ); ?></p>
		<?php $this->open_table( $account, 'sessions' ); ?>
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Device', 'axle-sessions' ); ?></th>
					<th scope="col"><?php esc_html_e( 'IP address', 'axle-sessions' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Last active', 'axle-sessions' ); ?></th>
					<?php if ( $can ) : ?>
						<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'axle-sessions' ); ?></span></th>
					<?php endif; ?>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<?php $found = $this->sessions->find( (string) $row['handle'] ); ?>
					<tr>
						<td data-title="<?php esc_attr_e( 'Device', 'axle-sessions' ); ?>">
							<strong><?php echo esc_html( Overview::device_label( $row ) ); ?></strong>
							<?php if ( $row['current'] ) : ?>
								<br><small class="axle-sessions-devices__tag"><?php echo esc_html( $text['this_device'] ); ?></small>
							<?php elseif ( $row['pending'] ) : ?>
								<br><small class="axle-sessions-devices__tag"><?php echo esc_html( $text['waiting'] ); ?></small>
							<?php endif; ?>
						</td>
						<td data-title="<?php esc_attr_e( 'IP address', 'axle-sessions' ); ?>"><?php echo esc_html( Overview::ip_label( $row ) ); ?></td>
						<td data-title="<?php esc_attr_e( 'Last active', 'axle-sessions' ); ?>"><?php echo wp_kses( AxleUi::relative_time( (int) $row['last_seen'], __( 'Not recorded', 'axle-sessions' ) ), self::allowed_time() ); ?></td>
						<?php if ( $can && null !== $found ) : ?>
							<td data-title="<?php esc_attr_e( 'Actions', 'axle-sessions' ); ?>">
								<form method="post" class="axle-sessions-devices__form">
									<?php $this->hidden( 'revoke' ); ?>
									<input type="hidden" name="<?php echo esc_attr( self::REF ); ?>" value="<?php echo esc_attr( $this->reference( $user->ID, $found['verifier'] ) ); ?>">
									<?php /* translators: %s: browser and system, such as "Firefox on Windows". */ ?>
									<button type="submit" class="<?php echo esc_attr( self::button_class( $account ) ); ?>" aria-label="<?php echo esc_attr( sprintf( __( 'Sign out %s', 'axle-sessions' ), Overview::device_label( $row ) ) ); ?>"><?php echo esc_html( $text['sign_out'] ); ?></button>
								</form>
							</td>
						<?php endif; ?>
					</tr>
				<?php endforeach; ?>
			</tbody>
		<?php
		$this->close_table( $account );

		if ( $can && count( $rows ) > 1 ) {
			if ( $confirm ) {
				?>
				<div class="axle-sessions-devices__confirm" role="group" aria-label="<?php echo esc_attr( $text['sign_out_others'] ); ?>">
					<p><?php echo esc_html( $text['confirm_others'] ); ?></p>
					<form method="post" class="axle-sessions-devices__form">
						<?php $this->hidden( 'others' ); ?>
						<button type="submit" class="<?php echo esc_attr( self::button_class( $account ) ); ?>"><?php echo esc_html( $text['sign_out_others'] ); ?></button>
						<a href="<?php echo esc_url( remove_query_arg( self::CONFIRM ) ); ?>"><?php echo esc_html( $text['cancel'] ); ?></a>
					</form>
				</div>
				<?php
			} else {
				?>
				<p class="axle-sessions-devices__others">
					<a class="<?php echo esc_attr( self::button_class( $account ) ); ?>" href="<?php echo esc_url( add_query_arg( self::CONFIRM, 'others', remove_query_arg( self::DONE ) ) ); ?>"><?php echo esc_html( $text['sign_out_others'] ); ?></a>
				</p>
				<?php
			}
		}

		if ( $history ) {
			?>
			<h3 class="wp-block-heading"><?php echo esc_html( $text['history'] ); ?></h3>
			<?php $this->open_table( $account, 'history' ); ?>
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Device', 'axle-sessions' ); ?></th>
						<th scope="col"><?php esc_html_e( 'IP address', 'axle-sessions' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Signed in', 'axle-sessions' ); ?></th>
						<th scope="col"><?php esc_html_e( 'How it ended', 'axle-sessions' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $history as $row ) : ?>
						<tr>
							<td data-title="<?php esc_attr_e( 'Device', 'axle-sessions' ); ?>"><?php echo esc_html( Overview::device_label( $row ) ); ?></td>
							<td data-title="<?php esc_attr_e( 'IP address', 'axle-sessions' ); ?>"><?php echo esc_html( Overview::ip_label( $row ) ); ?></td>
							<td data-title="<?php esc_attr_e( 'Signed in', 'axle-sessions' ); ?>"><?php echo wp_kses( AxleUi::relative_time( (int) $row['start'], __( 'Not recorded', 'axle-sessions' ) ), self::allowed_time() ); ?></td>
							<td data-title="<?php esc_attr_e( 'How it ended', 'axle-sessions' ); ?>"><?php echo esc_html( 'active' === $row['state'] ? $text['still_signed_in'] : History::reason_label( '' !== $row['reason'] ? $row['reason'] : 'unknown' ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			<?php
			$this->close_table( $account );
		}

		return '<div class="axle-sessions-devices axle-sessions-devices--' . esc_attr( $context ) . '">' . ob_get_clean() . '</div>';
	}

	/**
	 * Tags relative_time() prints.
	 *
	 * @return array
	 */
	private static function allowed_time(): array {
		return array(
			'time' => array(
				'class'    => true,
				'datetime' => true,
				'title'    => true,
			),
			'span' => array( 'class' => true ),
		);
	}

	/**
	 * The classes WooCommerce or the theme gives its buttons.
	 *
	 * @param bool $account Whether this is My Account.
	 * @return string
	 */
	private static function button_class( bool $account ): string {
		if ( ! $account ) {
			return 'wp-element-button';
		}
		$element = function_exists( 'wc_wp_theme_get_element_class_name' ) ? (string) wc_wp_theme_get_element_class_name( 'button' ) : '';

		return trim( 'woocommerce-button button ' . $element );
	}

	/**
	 * Opens a table: WooCommerce's account table, or core's table block.
	 *
	 * @param bool   $account Whether this is My Account.
	 * @param string $name    Which table.
	 */
	private function open_table( bool $account, string $name ): void {
		if ( $account ) {
			echo '<table class="woocommerce-orders-table shop_table shop_table_responsive account-orders-table axle-sessions-devices__' . esc_attr( $name ) . '">';
			return;
		}
		echo '<figure class="wp-block-table"><table class="axle-sessions-devices__' . esc_attr( $name ) . '">';
	}

	/**
	 * Closes what open_table() opened.
	 *
	 * @param bool $account Whether this is My Account.
	 */
	private function close_table( bool $account ): void {
		echo $account ? '</table>' : '</table></figure>';
	}

	/**
	 * A result of the last action.
	 *
	 * @param string $message Text.
	 * @param string $type    success or notice.
	 * @param bool   $account Whether this is My Account.
	 */
	private function notice( string $message, string $type, bool $account ): void {
		if ( $account && function_exists( 'wc_print_notice' ) ) {
			wc_print_notice( esc_html( $message ), $type );
			return;
		}
		echo '<p class="axle-sessions-devices__notice" role="status">' . esc_html( $message ) . '</p>';
	}

	/**
	 * The fields every form sends.
	 *
	 * @param string $task revoke or others.
	 */
	private function hidden( string $task ): void {
		echo '<input type="hidden" name="' . esc_attr( self::TASK ) . '" value="' . esc_attr( $task ) . '">';
		wp_nonce_field( self::TASK, self::NONCE, false );
	}
}
