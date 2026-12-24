<?php
/**
 * Profile > Your sessions.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Admin;

use AryanX\Axle\Sessions\Access;
use AryanX\Axle\Sessions\History;
use AryanX\Axle\Sessions\NotMe;
use AryanX\Axle\Sessions\Overview;
use AryanX\Axle\Sessions\Service;
use AryanX\Axle\Sessions\Sessions;
use AryanX\Axle\Sessions\SharedLogins;
use const AryanX\Axle\Sessions\PLUGIN_FILE;
use const AryanX\Axle\Sessions\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * Lists a user's sessions on their profile, with a sign out link for each.
 *
 * The profile screen is one big form, so the links go to admin-post.php with
 * their own nonce instead of nesting forms. No JavaScript needed.
 */
final class ProfileSessions implements Service {

	public const ACTION = 'axle_sessions';
	public const ANCHOR = 'axle-sessions-sessions';

	/**
	 * Session store.
	 *
	 * @var Sessions
	 */
	private Sessions $sessions;

	/**
	 * Shared login detection.
	 *
	 * @var SharedLogins
	 */
	private SharedLogins $shared;

	/**
	 * Sign-in history.
	 *
	 * @var History
	 */
	private History $history;

	/**
	 * "This wasn't me" reports.
	 *
	 * @var NotMe
	 */
	private NotMe $not_me;

	/**
	 * The rows shown, shared with the front end.
	 *
	 * @var Overview
	 */
	private Overview $overview;

	/**
	 * Sets up the section.
	 *
	 * @param Sessions     $sessions Session store.
	 * @param SharedLogins $shared   Shared login detection.
	 * @param History      $history  Sign-in history.
	 * @param NotMe        $not_me   "This wasn't me" reports.
	 */
	public function __construct( Sessions $sessions, SharedLogins $shared, History $history, NotMe $not_me ) {
		$this->sessions = $sessions;
		$this->shared   = $shared;
		$this->history  = $history;
		$this->not_me   = $not_me;
		$this->overview = new Overview( $sessions, $history );
	}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'show_user_profile', array( $this, 'render' ), 1 );
		add_action( 'edit_user_profile', array( $this, 'render' ), 1 );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
		add_action( 'network_admin_notices', array( $this, 'notice' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_styles' ) );
	}

	/**
	 * Styles on the profile screens.
	 *
	 * @param string $hook_suffix Screen.
	 */
	public function enqueue_styles( $hook_suffix ): void {
		if ( ! in_array( $hook_suffix, array( 'profile.php', 'user-edit.php' ), true ) ) {
			return;
		}

		AxleUi::enqueue();
		wp_enqueue_style( 'axle-sessions', plugins_url( 'assets/admin.css', PLUGIN_FILE ), array( AxleUi::HANDLE ), VERSION );
		Display::enqueue_script();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The user being edited, read-only.
		$user_id = 'profile.php' === $hook_suffix ? get_current_user_id() : ( isset( $_GET['user_id'] ) ? absint( $_GET['user_id'] ) : 0 );
		if ( $this->hides_core_row( $user_id ) ) {
			wp_add_inline_style( 'axle-sessions', '.user-sessions-wrap{display:none}' );
		}
	}

	/**
	 * Whether core's own "Sessions" row is hidden on a profile, since this section does the same and more.
	 *
	 * @param int $user_id User being edited.
	 * @return bool
	 */
	public function hides_core_row( int $user_id ): bool {
		if ( $user_id < 1 || ! $this->sessions->is_supported() || ! Access::can_manage( $user_id ) ) {
			return false;
		}

		/**
		 * Filters whether core's "Log Out Everywhere Else" row is hidden on profiles that show the sessions table.
		 *
		 * @param bool $hide    Default true.
		 * @param int  $user_id User being edited.
		 */
		return (bool) apply_filters( 'axle_sessions_hide_core_sessions', true, $user_id );
	}

	/**
	 * A link that runs a task through admin-post.php.
	 *
	 * @param string $task     revoke, sign_out_others or sign_out.
	 * @param string $target   Handle or user ID.
	 * @param string $redirect Where to come back to.
	 * @return string URL.
	 */
	public static function url( string $task, string $target, string $redirect ): string {
		$key = 'revoke' === $task ? 'handle' : 'user';

		return wp_nonce_url(
			add_query_arg(
				array(
					'action'      => self::ACTION,
					'task'        => $task,
					$key          => $target,
					'redirect_to' => rawurlencode( $redirect ),
				),
				admin_url( 'admin-post.php' )
			),
			self::nonce_action( $task, $target )
		);
	}

	/**
	 * Nonce action for one task on one target.
	 *
	 * @param string $task   Task.
	 * @param string $target Handle or user ID.
	 * @return string
	 */
	private static function nonce_action( string $task, string $target ): string {
		return self::ACTION . '_' . $task . '_' . $target;
	}

	/**
	 * Prints the sessions section.
	 *
	 * @param mixed $user User being edited, a WP_User.
	 */
	public function render( $user ): void {
		if ( ! $user instanceof \WP_User || ! Access::can_manage( $user->ID ) ) {
			return;
		}

		$own    = get_current_user_id() === $user->ID;
		$rows   = $this->overview->sessions( $user->ID );
		$flag   = $this->shared->get( $user->ID );
		$shared = $this->shared->handles( $user->ID );
		$back   = $own ? self_admin_url( 'profile.php' ) : add_query_arg( 'user_id', $user->ID, self_admin_url( 'user-edit.php' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only shows the question; the sign out itself has a nonce.
		$confirm = isset( $_GET['axle_sessions_confirm'] ) && 'sign_out' === sanitize_key( wp_unslash( $_GET['axle_sessions_confirm'] ) );
		?>
		<div class="axle-sessions-profile axle-ui">
		<h2 id="<?php echo esc_attr( self::ANCHOR ); ?>"><?php echo $own ? esc_html__( 'Your sessions', 'axle-sessions' ) : esc_html__( 'Sessions', 'axle-sessions' ); ?></h2>
		<?php if ( ! $this->sessions->is_supported() ) : ?>
			<p><?php esc_html_e( 'Another plugin stores sessions outside WordPress user data, so they cannot be listed here.', 'axle-sessions' ); ?></p>
			</div>
			<?php
			return;
		endif;
		?>
		<p class="description">
			<?php
			echo $own
				? esc_html__( 'Every browser signed in to your account. Signing one out logs it out the next time it loads a page.', 'axle-sessions' )
				: esc_html__( 'Every browser signed in to this account. Signing one out logs it out the next time it loads a page.', 'axle-sessions' );
			?>
		</p>
		<?php $this->render_reports( $user ); ?>
		<?php if ( $flag ) : ?>
			<?php echo wp_kses( Display::shared_evidence( $flag ), Display::ALLOWED ); ?>
		<?php endif; ?>
		<?php if ( ! $rows ) : ?>
			<div class="axle-empty axle-sessions-empty"><p><?php esc_html_e( 'No active sessions. Sessions show up here when this account signs in.', 'axle-sessions' ); ?></p></div>
		<?php else : ?>
			<div class="axle-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Active sessions', 'axle-sessions' ); ?>">
			<table class="widefat striped axle-sessions-sessions">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Device', 'axle-sessions' ); ?></th>
						<th scope="col"><?php esc_html_e( 'IP address', 'axle-sessions' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Signed in', 'axle-sessions' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Last active', 'axle-sessions' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Expires', 'axle-sessions' ); ?></th>
						<th scope="col" class="axle-sessions-actions"><?php esc_html_e( 'Sign out', 'axle-sessions' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $rows as $row ) : ?>
						<tr class="axle-sessions-session<?php echo $row['current'] ? ' is-current' : ''; ?>" data-handle="<?php echo esc_attr( $row['handle'] ); ?>">
							<td class="axle-sessions-device-cell"><?php echo wp_kses( Display::device( $row, in_array( $row['handle'], $shared, true ) ), Display::ALLOWED ); ?></td>
							<td class="axle-sessions-ip" data-colname="<?php esc_attr_e( 'IP address', 'axle-sessions' ); ?>"><?php echo esc_html( Overview::ip_label( $row ) ); ?></td>
							<td data-colname="<?php esc_attr_e( 'Signed in', 'axle-sessions' ); ?>"><?php echo wp_kses( Display::time( $row['login'] ), Display::ALLOWED ); ?></td>
							<td data-colname="<?php esc_attr_e( 'Last active', 'axle-sessions' ); ?>"><?php echo wp_kses( Display::time( $row['last_seen'] ), Display::ALLOWED ); ?></td>
							<td data-colname="<?php esc_attr_e( 'Expires', 'axle-sessions' ); ?>"><?php echo wp_kses( Display::time( $row['expiration'] ), Display::ALLOWED ); ?></td>
							<td class="axle-sessions-actions">
								<?php if ( ! $row['current'] ) : ?>
									<a class="button button-small" href="<?php echo esc_url( self::url( 'revoke', $row['handle'], $back ) ); ?>" data-axle-sessions-confirm="<?php echo esc_attr( __( 'That browser is signed out the next time it loads a page. This cannot be undone, but the person can sign in again.', 'axle-sessions' ) ); ?>" data-axle-sessions-confirm-title="<?php echo esc_attr( $row['device'] ); ?>" data-axle-sessions-confirm-button="<?php esc_attr_e( 'Sign out this session', 'axle-sessions' ); ?>"><?php esc_html_e( 'Sign out', 'axle-sessions' ); ?></a>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			</div>
			<p class="axle-sessions-bulk">
				<?php if ( $own && count( $rows ) > 1 ) : ?>
					<a class="button" href="<?php echo esc_url( self::url( 'sign_out_others', (string) $user->ID, $back ) ); ?>" data-axle-sessions-confirm="<?php echo esc_attr( __( 'Every other browser is signed out the next time it loads a page. This browser stays signed in. This cannot be undone.', 'axle-sessions' ) ); ?>" data-axle-sessions-confirm-title="<?php esc_attr_e( 'Sign out all other sessions?', 'axle-sessions' ); ?>" data-axle-sessions-confirm-button="<?php esc_attr_e( 'Sign out all other sessions', 'axle-sessions' ); ?>"><?php esc_html_e( 'Sign out all other sessions', 'axle-sessions' ); ?></a>
				<?php elseif ( ! $own && ! $confirm ) : ?>
					<a class="button" href="<?php echo esc_url( add_query_arg( 'axle_sessions_confirm', 'sign_out', $back ) . '#' . self::ANCHOR ); ?>"><?php esc_html_e( 'Sign out everywhere', 'axle-sessions' ); ?></a>
				<?php endif; ?>
				<?php if ( ! $own && Access::can_view_all() ) : ?>
					<a href="<?php echo esc_url( SessionsPage::url( array( 'user_id' => $user->ID ) ) ); ?>"><?php esc_html_e( 'All sessions', 'axle-sessions' ); ?></a>
				<?php endif; ?>
			</p>
			<?php if ( ! $own && $confirm ) : ?>
				<div class="axle-confirm axle-confirm--danger axle-sessions-confirm axle-sessions-confirm-inline" role="group" aria-labelledby="axle-sessions-confirm-title">
					<p class="axle-card__title axle-confirm__title" id="axle-sessions-confirm-title">
						<?php
						/* translators: %s: user login. */
						echo esc_html( sprintf( __( 'Sign out %s everywhere?', 'axle-sessions' ), $user->user_login ) );
						?>
					</p>
					<p><?php echo wp_kses_post( SessionsPage::confirm_message( array( $user->ID ), count( $rows ), false ) ); ?></p>
					<p><?php esc_html_e( 'Signing out cannot be undone. The person can sign in again with their password.', 'axle-sessions' ); ?></p>
					<p class="axle-actions">
						<a class="button axle-button--danger" href="<?php echo esc_url( self::url( 'sign_out', (string) $user->ID, $back ) ); ?>"><?php esc_html_e( 'Sign out everywhere', 'axle-sessions' ); ?></a>
						<a class="button-link" href="<?php echo esc_url( $back . '#' . self::ANCHOR ); ?>"><?php esc_html_e( 'Cancel', 'axle-sessions' ); ?></a>
					</p>
				</div>
			<?php endif; ?>
		<?php endif; ?>
		<?php $this->render_history( $user ); ?>
		</div>
		<?php
	}

	/**
	 * "This wasn't me" reports for the account, from the last 30 days.
	 *
	 * @param \WP_User $user User being edited.
	 */
	private function render_reports( \WP_User $user ): void {
		foreach ( $this->not_me->events( $user->ID, 30 ) as $event ) {
			$key = 'app_password' === NotMe::kind( $event );
			?>
			<div class="notice notice-error inline axle-sessions-report">
				<p>
					<span class="axle-badge axle-badge--error"><?php esc_html_e( 'Reported', 'axle-sessions' ); ?></span>
					<strong><?php echo esc_html( $key ? __( 'A new application password was reported as "This wasn\'t me".', 'axle-sessions' ) : __( 'A sign-in was reported as "This wasn\'t me".', 'axle-sessions' ) ); ?></strong>
				</p>
				<p>
					<?php
					if ( $key ) {
						echo wp_kses(
							sprintf(
								/* translators: 1: name of the application password, 2: relative time, such as "2 hours ago". */
								esc_html__( '"%1$s", reported %2$s.', 'axle-sessions' ),
								esc_html( '' !== (string) ( $event['key'] ?? '' ) ? (string) $event['key'] : __( '(no name)', 'axle-sessions' ) ),
								AxleUi::relative_time( (int) $event['time'] )
							),
							Display::ALLOWED
						);
						echo ' ';
						echo esc_html( $event['app_passwords'] ? __( 'It was revoked.', 'axle-sessions' ) : __( 'It had already been removed.', 'axle-sessions' ) );
						if ( (int) $event['ended'] > 0 ) {
							echo ' ';
							echo esc_html(
								sprintf(
									/* translators: 1: browser and system, 2: IP address. */
									__( 'The browser it was added from (%1$s, %2$s) was signed out.', 'axle-sessions' ),
									(string) $event['device'],
									'' !== $event['ip'] ? (string) $event['ip'] : __( 'an unknown address', 'axle-sessions' )
								)
							);
						}
					} else {
						echo wp_kses(
							sprintf(
								/* translators: 1: browser and system, 2: IP address, 3: relative time, such as "2 hours ago". */
								esc_html__( '%1$s from %2$s, reported %3$s.', 'axle-sessions' ),
								esc_html( (string) $event['device'] ),
								esc_html( '' !== $event['ip'] ? (string) $event['ip'] : __( 'an unknown address', 'axle-sessions' ) ),
								AxleUi::relative_time( (int) $event['time'] )
							),
							Display::ALLOWED
						);
						echo ' ';
						echo esc_html(
							sprintf(
								/* translators: %s: number of sessions. */
								_n( '%s session was signed out and the password stopped working.', '%s sessions were signed out and the password stopped working.', (int) $event['ended'], 'axle-sessions' ),
								number_format_i18n( (int) $event['ended'] )
							)
						);
						if ( '' !== NotMe::app_password_names( $event ) ) {
							echo ' ';
							echo esc_html(
								sprintf(
									/* translators: %s: names of the application passwords. */
									__( 'Application passwords revoked: %s.', 'axle-sessions' ),
									NotMe::app_password_names( $event )
								)
							);
						}
					}
					?>
				</p>
			</div>
			<?php
		}
	}

	/**
	 * Sign-in history: when and where the account signed in, and how each session ended.
	 *
	 * @param \WP_User $user User being edited.
	 */
	private function render_history( \WP_User $user ): void {
		$days = $this->history->days();
		?>
		<h3 id="axle-sessions-history"><?php esc_html_e( 'Sign-in history', 'axle-sessions' ); ?></h3>
		<?php
		if ( $days < 1 ) {
			?>
			<div class="axle-empty axle-sessions-empty"><p><?php esc_html_e( 'Sign-in history is turned off. An administrator can turn it on in the Policies tab of the Sessions screen to see when and where this account signs in.', 'axle-sessions' ); ?></p></div>
			<?php
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only choice.
		$all  = isset( $_GET['axle_sessions_history'] ) && 'all' === sanitize_key( wp_unslash( $_GET['axle_sessions_history'] ) );
		$show = $this->history_rows_shown();
		$rows = $this->overview->history( $user->ID, $all ? 0 : $show );
		$more = ! $all && count( $this->history->entries( $user->ID ) ) > $show;
		?>
		<p class="description">
			<?php
			echo esc_html(
				sprintf(
					/* translators: %s: number of days. */
					_n( 'Sign-ins from the last %s day, and how each session ended.', 'Sign-ins from the last %s days, and how each session ended.', $days, 'axle-sessions' ),
					number_format_i18n( $days )
				)
			);
			?>
		</p>
		<?php if ( ! $rows ) : ?>
			<div class="axle-empty axle-sessions-empty"><p><?php esc_html_e( 'No sign-ins recorded yet. They show up here the next time this account signs in.', 'axle-sessions' ); ?></p></div>
			<?php return; ?>
		<?php endif; ?>
		<div class="axle-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Sign-in history', 'axle-sessions' ); ?>">
		<table class="widefat striped axle-sessions-sessions axle-sessions-history">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Device', 'axle-sessions' ); ?></th>
					<th scope="col"><?php esc_html_e( 'IP address', 'axle-sessions' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Signed in', 'axle-sessions' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Last active', 'axle-sessions' ); ?></th>
					<th scope="col"><?php esc_html_e( 'How it ended', 'axle-sessions' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<tr class="axle-sessions-history-row" data-state="<?php echo esc_attr( $row['state'] ); ?>">
						<td><strong><?php echo esc_html( Overview::device_label( $row ) ); ?></strong></td>
						<td class="axle-sessions-ip" data-colname="<?php esc_attr_e( 'IP address', 'axle-sessions' ); ?>"><?php echo esc_html( Overview::ip_label( $row ) ); ?></td>
						<td data-colname="<?php esc_attr_e( 'Signed in', 'axle-sessions' ); ?>"><?php echo wp_kses( Display::time( $row['start'] ), Display::ALLOWED ); ?></td>
						<td data-colname="<?php esc_attr_e( 'Last active', 'axle-sessions' ); ?>"><?php echo wp_kses( Display::time( $row['seen'] ), Display::ALLOWED ); ?></td>
						<td data-colname="<?php esc_attr_e( 'How it ended', 'axle-sessions' ); ?>"><?php echo wp_kses( Display::ending( $row ), Display::ALLOWED ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		<?php if ( $more ) : ?>
			<p><a href="<?php echo esc_url( add_query_arg( 'axle_sessions_history', 'all' ) . '#axle-sessions-history' ); ?>"><?php esc_html_e( 'Show all sign-ins', 'axle-sessions' ); ?></a></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Rows of history shown before "Show all".
	 *
	 * @return int
	 */
	private function history_rows_shown(): int {
		/**
		 * Filters how many sign-ins the profile shows before "Show all sign-ins".
		 *
		 * @param int $rows Default 20. Kept between 5 and 200.
		 */
		return max( 5, min( 200, (int) apply_filters( 'axle_sessions_history_rows', 20 ) ) );
	}

	/**
	 * Runs a task from a profile link.
	 */
	public function handle(): void {
		$task   = isset( $_GET['task'] ) ? sanitize_key( wp_unslash( $_GET['task'] ) ) : '';
		$target = '';
		if ( 'revoke' === $task ) {
			$target = isset( $_GET['handle'] ) ? sanitize_text_field( wp_unslash( $_GET['handle'] ) ) : '';
		} elseif ( in_array( $task, array( 'sign_out_others', 'sign_out' ), true ) ) {
			$target = isset( $_GET['user'] ) ? (string) absint( $_GET['user'] ) : '';
		}

		check_admin_referer( self::nonce_action( $task, $target ) );

		$user_id = 'revoke' === $task ? (int) strtok( $target, '-' ) : (int) $target;
		if ( '' === $target || ! Access::can_manage( $user_id ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to sign out these sessions.', 'axle-sessions' ), 403 );
		}

		$args = array();
		switch ( $task ) {
			case 'revoke':
				$args['axle_sessions_message'] = $this->sessions->revoke_handle( $target, 'profile' ) ? 'revoked' : 'not_found';
				break;

			case 'sign_out_others':
				$args['axle_sessions_message'] = 'signed_out_others';
				$args['axle_sessions_count']   = get_current_user_id() === $user_id ? $this->sessions->revoke_others( $user_id, $this->sessions->current_verifier(), 'profile' ) : 0;
				break;

			case 'sign_out':
				$args['axle_sessions_message'] = 'signed_out_user';
				$args['axle_sessions_count']   = $this->sessions->sign_out_everywhere( $user_id, 'profile' );
				$args['axle_sessions_user']    = $user_id;
				break;
		}

		$fallback = self_admin_url( 'profile.php' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked by wp_validate_redirect().
		$redirect = isset( $_GET['redirect_to'] ) ? wp_validate_redirect( wp_unslash( $_GET['redirect_to'] ), $fallback ) : $fallback;

		wp_safe_redirect( add_query_arg( $args, $redirect ) . '#' . self::ANCHOR );
		exit;
	}

	/**
	 * Whether the current admin screen is one of the plugin's own: a profile, or Users > Sessions.
	 *
	 * @return bool
	 */
	private static function on_own_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen instanceof \WP_Screen ) {
			return false;
		}

		$id = preg_replace( '/-network$/', '', (string) $screen->id );

		return in_array( $id, array( 'profile', 'user-edit', 'users_page_' . SessionsPage::SLUG ), true );
	}

	/**
	 * Says what the last task did, on the screens it redirects to. Never anywhere else.
	 */
	public function notice(): void {
		if ( ! self::on_own_screen() ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display-only values set by our own redirect.
		$message = isset( $_GET['axle_sessions_message'] ) ? sanitize_key( wp_unslash( $_GET['axle_sessions_message'] ) ) : '';
		$count   = isset( $_GET['axle_sessions_count'] ) ? absint( $_GET['axle_sessions_count'] ) : 0;
		$user    = isset( $_GET['axle_sessions_user'] ) ? get_userdata( absint( $_GET['axle_sessions_user'] ) ) : false;
		$extra   = isset( $_GET['axle_sessions_extra'] ) ? absint( $_GET['axle_sessions_extra'] ) : 0;
		$apps    = isset( $_GET['axle_sessions_apps'] ) ? absint( $_GET['axle_sessions_apps'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		// The address can be typed by anyone, so a name only shows to someone who may manage that user.
		if ( $user && ! Access::can_manage( $user->ID ) ) {
			$user = false;
		}

		$text = self::message( $message, $count, $user ? $user->user_login : '', $extra, $apps );
		if ( '' === $text ) {
			return;
		}

		printf( '<div class="notice notice-%1$s is-dismissible axle-sessions-notice"><p>%2$s</p></div>', 'not_found' === $message ? 'warning' : 'success', esc_html( $text ) );
	}

	/**
	 * Text for a result code.
	 *
	 * @param string $message Result code.
	 * @param int    $count   Sessions affected.
	 * @param string $user    Login of the user signed out, for signed_out_user.
	 * @param int    $extra   Accounts that must choose a new password, for incident.
	 * @param int    $apps    Application passwords revoked, for incident.
	 * @return string
	 */
	public static function message( string $message, int $count, string $user = '', int $extra = 0, int $apps = 0 ): string {
		$number = number_format_i18n( $count );
		switch ( $message ) {
			case 'revoked':
				$text = __( 'Session signed out.', 'axle-sessions' );
				break;
			case 'not_found':
				$text = __( 'That session had already ended.', 'axle-sessions' );
				break;
			case 'signed_out_others':
				/* translators: %s: number of sessions. */
				$text = sprintf( _n( 'Signed out %s other session.', 'Signed out %s other sessions.', $count, 'axle-sessions' ), $number );
				break;
			case 'signed_out_user':
				$text = '' !== $user
					/* translators: 1: user login, 2: number of sessions. */
					? sprintf( _n( '%1$s was signed out of %2$s session.', '%1$s was signed out of %2$s sessions.', $count, 'axle-sessions' ), $user, $number )
					/* translators: %s: number of sessions. */
					: sprintf( _n( 'Signed out of %s session.', 'Signed out of %s sessions.', $count, 'axle-sessions' ), $number );
				break;
			case 'bulk':
				/* translators: %s: number of sessions. */
				$text = sprintf( _n( '%s session signed out.', '%s sessions signed out.', $count, 'axle-sessions' ), $number );
				break;
			case 'incident':
				/* translators: %s: number of sessions. */
				$text = sprintf( _n( 'Everyone was signed out: %s session ended.', 'Everyone was signed out: %s sessions ended.', $count, 'axle-sessions' ), $number );
				if ( $extra > 0 ) {
					/* translators: %s: number of accounts. */
					$text .= ' ' . sprintf( _n( '%s account must now choose a new password with "Lost your password?". This cannot be undone.', '%s accounts must now choose a new password with "Lost your password?". This cannot be undone.', $extra, 'axle-sessions' ), number_format_i18n( $extra ) );
				}
				if ( $apps > 0 ) {
					/* translators: %s: number of application passwords. */
					$text .= ' ' . sprintf( _n( '%s application password was revoked.', '%s application passwords were revoked.', $apps, 'axle-sessions' ), number_format_i18n( $apps ) );
				}
				break;
			default:
				return '';
		}

		/**
		 * Filters the notice after sessions were signed out from a screen.
		 *
		 * @param string $text    Notice text.
		 * @param string $message Result code: revoked, not_found, signed_out_others, signed_out_user, bulk or incident.
		 * @param int    $count   Sessions affected.
		 * @param string $user    Login of the user signed out, for signed_out_user.
		 */
		$filtered = (string) apply_filters( 'axle_sessions_notice', $text, $message, $count, $user );

		return '' !== trim( $filtered ) ? $filtered : $text;
	}
}
