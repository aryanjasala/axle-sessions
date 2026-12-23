<?php
/**
 * Approve a sign-in from a new device on a browser that is already signed in.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions;

use AryanX\Axle\Sessions\Admin\AxleUi;
use AryanX\Axle\Sessions\Admin\ProfileSessions;

defined( 'ABSPATH' ) || exit;

/**
 * Holds a sign-in from a browser and network the account has not used until another session answers.
 *
 * The new session is stored like any other, with a `axle_sessions_pending` time inside it. While that
 * time is set the session is not a login: `determine_current_user` returns nobody for it, so
 * wp-admin, the front end and REST cookie authentication all see a signed-out visitor. The new
 * browser is sent to a page that checks again every few seconds. The answer comes from the same
 * account's other browser, in the admin bar and on its profile, never as a notice on other screens.
 *
 * Approve clears the flag. Deny, or five minutes without an answer, ends the session and the
 * sign-in history records how. An account with no other live session is never held.
 */
final class Approval implements Service {

	public const PENDING = 'axle_sessions_pending';
	public const WAIT    = 'axle_sessions_wait';
	public const APPROVE = 'axle_sessions_approve_device';
	public const DENY    = 'axle_sessions_deny_device';

	/**
	 * Saved settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Session store.
	 *
	 * @var Sessions
	 */
	private Sessions $sessions;

	/**
	 * Handles of the held sessions shown on this page, by the ID of their form.
	 *
	 * @var array<string, string>
	 */
	private array $forms = array();

	/**
	 * Sets up the approval.
	 *
	 * @param Settings $settings Saved settings.
	 * @param Sessions $sessions Session store.
	 */
	public function __construct( Settings $settings, Sessions $sessions ) {
		$this->settings = $settings;
		$this->sessions = $sessions;
	}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_filter( 'determine_current_user', array( $this, 'hold' ), 99 );
		add_action( 'login_form_login', array( $this, 'send_to_wait_page' ) );
		// wp-admin checks the cookie itself before it asks who is signed in, so a held browser is sent on from here.
		add_action( 'auth_redirect', array( $this, 'send_to_wait_page' ) );
		add_action( 'login_form_' . self::WAIT, array( $this, 'wait_page' ) );
		add_action( 'admin_post_' . self::APPROVE, array( $this, 'handle_approve' ) );
		add_action( 'admin_post_' . self::DENY, array( $this, 'handle_deny' ) );
		add_action( 'admin_bar_menu', array( $this, 'admin_bar' ), 90 );
		add_action( 'show_user_profile', array( $this, 'render_card' ), 0 );
		add_action( 'admin_footer', array( $this, 'render_forms' ) );
	}

	/**
	 * Minutes a held sign-in waits for an answer.
	 *
	 * @return int
	 */
	public static function minutes(): int {
		/**
		 * Filters how many minutes a held sign-in waits for an answer before it ends.
		 *
		 * @param int $minutes Default 5. Kept between 1 and 60.
		 */
		return max( 1, min( 60, (int) apply_filters( 'axle_sessions_approval_minutes', 5 ) ) );
	}

	/**
	 * Holds a new session when the account has another browser to ask.
	 *
	 * @param \WP_User $user     The account.
	 * @param string   $verifier The new session.
	 * @param array    $session  The new session's data.
	 * @return bool Whether it is held.
	 */
	public function hold_session( \WP_User $user, string $verifier, array $session ): bool {
		if ( ! $this->settings->get( 'approve_device' ) || ! $this->sessions->is_supported() ) {
			return false;
		}

		$others = 0;
		foreach ( $this->sessions->for_user( $user->ID ) as $other_verifier => $other ) {
			if ( (string) $other_verifier !== $verifier && empty( $other[ self::PENDING ] ) ) {
				++$others;
			}
		}

		/**
		 * Filters whether a sign-in from a new device is held for approval.
		 *
		 * Only asked when the account has another signed-in browser that can answer.
		 *
		 * @param bool     $hold    Default true.
		 * @param \WP_User $user    The account.
		 * @param array    $session The new session: ip, ua, login and more.
		 */
		if ( 0 === $others || ! apply_filters( 'axle_sessions_approval_required', true, $user, $session ) ) {
			return false;
		}

		$session[ self::PENDING ] = time() + self::minutes() * MINUTE_IN_SECONDS;
		unset( $session['handle'] );
		$this->sessions->update( $user->ID, $verifier, $session );

		/**
		 * Fires when a sign-in from a new device is held for approval.
		 *
		 * @param \WP_User $user    The account.
		 * @param array    $session The held session, with its handle.
		 */
		do_action( 'axle_sessions_device_held', $user, $session + array( 'handle' => $this->sessions->handle( $user->ID, $verifier ) ) );

		return true;
	}

	/**
	 * Makes a held session a signed-out visitor, and ends it when its time ran out.
	 *
	 * @param int|false $user_id The user WordPress found from the cookie.
	 * @return int|false
	 */
	public function hold( $user_id ) {
		if ( ! $user_id || ! $this->sessions->is_supported() ) {
			return $user_id;
		}

		foreach ( $this->sessions->from_cookies( (int) $user_id ) as $verifier => $session ) {
			if ( empty( $session[ self::PENDING ] ) ) {
				continue;
			}
			if ( (int) $session[ self::PENDING ] < time() ) {
				$this->end( (int) $user_id, (string) $verifier, 'approval_expired' );
			}

			return false;
		}

		return $user_id;
	}

	/**
	 * The held sessions of an account that have not run out.
	 *
	 * @param int $user_id The account.
	 * @return array<string, array> Verifier => session.
	 */
	public function pending_for( int $user_id ): array {
		$now     = time();
		$pending = array();
		foreach ( $this->sessions->for_user( $user_id ) as $verifier => $session ) {
			if ( empty( $session[ self::PENDING ] ) ) {
				continue;
			}
			if ( (int) $session[ self::PENDING ] < $now ) {
				$this->end( $user_id, (string) $verifier, 'approval_expired' );
				continue;
			}
			$pending[ (string) $verifier ] = $session;
		}

		return $pending;
	}

	/**
	 * Answers a held session.
	 *
	 * @param int    $user_id The account.
	 * @param string $handle  The held session's handle.
	 * @param bool   $approve Approve, or deny.
	 * @return string approved, denied or gone.
	 */
	public function answer( int $user_id, string $handle, bool $approve ): string {
		$found = $this->sessions->find( $handle );
		if ( null === $found || $found['user_id'] !== $user_id || empty( $found['session'][ self::PENDING ] ) || (int) $found['session'][ self::PENDING ] < time() ) {
			return 'gone';
		}

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return 'gone';
		}

		if ( ! $approve ) {
			$this->end( $user_id, $found['verifier'], 'denied' );

			/**
			 * Fires when a held sign-in was denied from another browser.
			 *
			 * @param \WP_User $user    The account.
			 * @param array    $session The session that was ended.
			 */
			do_action( 'axle_sessions_device_denied', $user, $found['session'] + array( 'handle' => $handle ) );

			return 'denied';
		}

		$session = $found['session'];
		unset( $session[ self::PENDING ] );
		$this->sessions->update( $user_id, $found['verifier'], $session );

		/**
		 * Fires when a held sign-in was approved from another browser.
		 *
		 * @param \WP_User $user    The account.
		 * @param array    $session The session, now a normal login.
		 */
		do_action( 'axle_sessions_device_approved', $user, $session + array( 'handle' => $handle ) );

		return 'approved';
	}

	/**
	 * Ends a held session.
	 *
	 * @param int    $user_id  The account.
	 * @param string $verifier The session.
	 * @param string $context  denied or approval_expired.
	 */
	private function end( int $user_id, string $verifier, string $context ): void {
		$this->sessions->revoke( $user_id, $verifier, $context );
	}

	/**
	 * The user and session behind the login cookies of this request, if there is one. A held session comes first.
	 *
	 * @return array{user_id: int, verifier: string, session: array}|null
	 */
	private function cookie_session(): ?array {
		$first = null;
		foreach ( array( 'logged_in', 'secure_auth', 'auth' ) as $scheme ) {
			$user_id = (int) wp_validate_auth_cookie( '', $scheme );
			if ( $user_id < 1 ) {
				continue;
			}

			foreach ( $this->sessions->from_cookies( $user_id ) as $verifier => $session ) {
				$found = array(
					'user_id'  => $user_id,
					'verifier' => (string) $verifier,
					'session'  => $session,
				);
				if ( ! empty( $session[ self::PENDING ] ) ) {
					return $found;
				}
				$first = $first ?? $found;
			}
		}

		return $first;
	}

	/**
	 * The sign-in form or wp-admin, opened by a browser that is waiting, goes to the wait page.
	 */
	public function send_to_wait_page(): void {
		$found = $this->cookie_session();
		if ( null !== $found && ! empty( $found['session'][ self::PENDING ] ) ) {
			wp_safe_redirect( add_query_arg( 'action', self::WAIT, wp_login_url() ) );
			exit;
		}
	}

	/**
	 * The page the new browser waits on. It checks again every few seconds.
	 */
	public function wait_page(): void {
		$found   = $this->cookie_session();
		$session = null === $found ? array() : $found['session'];
		$links   = array( array( wp_login_url(), __( 'Go to the sign-in page', 'axle-sessions' ) ) );

		if ( null !== $found && ! empty( $session ) && empty( $session[ self::PENDING ] ) ) {
			wp_safe_redirect( admin_url() );
			exit;
		}

		if ( null !== $found && ! empty( $session ) && (int) $session[ self::PENDING ] >= time() ) {
			if ( ! headers_sent() ) {
				header( 'Refresh: 5' );
			}
			AxleUi::guest_page(
				array(
					'title'   => __( 'Waiting for approval', 'axle-sessions' ),
					'message' => esc_html__( 'Approve this sign-in on a browser that is already signed in to your account. Look for the notice in the admin bar, or open your profile. This page checks again every few seconds.', 'axle-sessions' ),
					'body'    => '<p>' . esc_html(
						sprintf(
							/* translators: %d: number of minutes. */
							_n( 'If nobody answers in %d minute, this sign-in ends.', 'If nobody answers in %d minutes, this sign-in ends.', self::minutes(), 'axle-sessions' ),
							self::minutes()
						)
					) . '</p>',
					'links'   => array(),
				)
			);
			exit;
		}

		if ( null !== $found && ! empty( $session ) ) {
			$this->end( $found['user_id'], $found['verifier'], 'approval_expired' );
		}
		AxleUi::guest_page(
			array(
				'title'  => __( 'This sign-in was not approved', 'axle-sessions' ),
				'error'  => esc_html__( 'The sign-in was denied, or nobody answered in time, so it ended.', 'axle-sessions' ),
				'status' => 403,
				'links'  => $links,
			)
		);
		exit;
	}

	/**
	 * Shows the admin bar item to the browsers that can answer.
	 *
	 * @param \WP_Admin_Bar $bar The admin bar.
	 */
	public function admin_bar( $bar ): void {
		$user_id = get_current_user_id();
		if ( $user_id < 1 || ! $this->settings->get( 'approve_device' ) || ! $this->pending_for( $user_id ) ) {
			return;
		}

		$bar->add_node(
			array(
				'id'    => 'axle-sessions-approval',
				'title' => esc_html__( 'New sign-in waiting', 'axle-sessions' ),
				'href'  => self_admin_url( 'profile.php#' . self::WAIT ),
				'meta'  => array( 'class' => 'axle-sessions-approval-node' ),
			)
		);
	}

	/**
	 * The held sign-ins on the person's own profile, with Approve and Deny.
	 *
	 * @param mixed $user The account being edited.
	 */
	public function render_card( $user ): void {
		if ( ! $user instanceof \WP_User || get_current_user_id() !== $user->ID ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only value set by our own redirect.
		$answered = isset( $_GET['axle_sessions_approval'] ) ? sanitize_key( wp_unslash( $_GET['axle_sessions_approval'] ) ) : '';
		$messages = array(
			'approved' => __( 'Approved. The new browser is signed in.', 'axle-sessions' ),
			'denied'   => __( 'Denied. The new sign-in was ended.', 'axle-sessions' ),
			'gone'     => __( 'That sign-in is not waiting any more.', 'axle-sessions' ),
		);
		$pending  = $this->settings->get( 'approve_device' ) ? $this->pending_for( $user->ID ) : array();
		if ( ! $pending && ! isset( $messages[ $answered ] ) ) {
			return;
		}
		?>
		<div class="axle-sessions-approval axle-ui" id="<?php echo esc_attr( self::WAIT ); ?>">
			<h2><?php esc_html_e( 'Sign-ins waiting for approval', 'axle-sessions' ); ?></h2>
			<?php if ( isset( $messages[ $answered ] ) ) : ?>
				<div class="notice notice-success inline" role="status"><p><?php echo esc_html( $messages[ $answered ] ); ?></p></div>
			<?php endif; ?>
			<?php foreach ( $pending as $verifier => $session ) : ?>
				<?php
				$handle = $this->sessions->handle( $user->ID, $verifier );
				$device = UserAgent::parse( isset( $session['ua'] ) && is_string( $session['ua'] ) ? $session['ua'] : '' )['label'];
				$ip     = isset( $session['ip'] ) && is_string( $session['ip'] ) ? $session['ip'] : '';
				$form   = 'axle-sessions-approval-' . ( count( $this->forms ) + 1 );

				$this->forms[ $form ] = $handle;
				?>
				<div class="axle-card">
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: browser and system, 2: IP address. */
								__( 'Someone signed in to your account from %1$s (%2$s). If that was you, approve it. If it was not, deny it, and change your password.', 'axle-sessions' ),
								$device,
								'' !== $ip ? $ip : __( 'unknown address', 'axle-sessions' )
							)
						);
						?>
					</p>
					<p>
						<button type="submit" form="<?php echo esc_attr( $form ); ?>" class="button button-primary" name="action" value="<?php echo esc_attr( self::APPROVE ); ?>"><?php esc_html_e( 'Approve', 'axle-sessions' ); ?></button>
						<button type="submit" form="<?php echo esc_attr( $form ); ?>" class="button" name="action" value="<?php echo esc_attr( self::DENY ); ?>"><?php esc_html_e( 'Deny', 'axle-sessions' ); ?></button>
					</p>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Prints the forms the Approve and Deny buttons send. The card sits inside the profile form, and a
	 * browser drops a form inside a form, so they go in the footer and the buttons name them.
	 */
	public function render_forms(): void {
		foreach ( $this->forms as $form => $handle ) {
			?>
			<form method="post" id="<?php echo esc_attr( $form ); ?>" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" hidden>
				<?php wp_nonce_field( 'axle_sessions_approval_' . $handle, '_wpnonce', true ); ?>
				<input type="hidden" name="handle" value="<?php echo esc_attr( $handle ); ?>">
			</form>
			<?php
		}
	}

	/**
	 * Approves a held sign-in.
	 */
	public function handle_approve(): void {
		$this->handle( true );
	}

	/**
	 * Denies a held sign-in.
	 */
	public function handle_deny(): void {
		$this->handle( false );
	}

	/**
	 * Reads the form, checks the nonce, then the account, and answers.
	 *
	 * @param bool $approve Approve, or deny.
	 */
	private function handle( bool $approve ): void {
		$handle = isset( $_POST['handle'] ) ? sanitize_text_field( wp_unslash( $_POST['handle'] ) ) : '';
		check_admin_referer( 'axle_sessions_approval_' . $handle );

		$user_id = get_current_user_id();
		// Only the account's own signed-in browser may answer. Another person ends a session from Users > Sessions.
		$result = $user_id > 0 ? $this->answer( $user_id, $handle, $approve ) : 'gone';

		wp_safe_redirect( add_query_arg( 'axle_sessions_approval', $result, self_admin_url( 'profile.php#' . self::WAIT ) ) );
		exit;
	}
}
