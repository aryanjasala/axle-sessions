<?php
/**
 * The Check accounts tab on Users > Sessions.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Admin;

use AryanX\Axle\Sessions\AccountCheck;
use AryanX\Axle\Sessions\Access;
use AryanX\Axle\Sessions\AppPasswords;
use AryanX\Axle\Sessions\AppPasswordVault;
use AryanX\Axle\Sessions\Service;

defined( 'ABSPATH' ) || exit;

/**
 * Shows what the account check found and revokes a key on request.
 *
 * Looking changes nothing. The Revoke button posts a form with a nonce for that one key, and
 * the handler checks the capability for the account the key belongs to. A revoked key stays
 * restorable for a few days, so acting on a guess is safe.
 */
final class AccountCheckPage implements Service {

	private const REVOKE = 'axle_sessions_check_revoke';

	/**
	 * The check.
	 *
	 * @var AccountCheck
	 */
	private AccountCheck $check;

	/**
	 * Sets up the tab.
	 *
	 * @param AccountCheck $check The check.
	 */
	public function __construct( AccountCheck $check ) {
		$this->check = $check;
	}

	/**
	 * Adds the form handler.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::REVOKE, array( $this, 'handle_revoke' ) );
	}

	/**
	 * URL of the tab.
	 *
	 * @param array $args Query arguments.
	 * @return string
	 */
	public static function url( array $args = array() ): string {
		return SessionsPage::url( array_merge( array( 'tab' => 'check' ), $args ) );
	}

	/**
	 * Revokes one key the check listed.
	 */
	public function handle_revoke(): void {
		check_admin_referer( self::REVOKE );

		$user_id = isset( $_POST['user'] ) ? absint( $_POST['user'] ) : 0;
		$uuid    = isset( $_POST['uuid'] ) ? sanitize_text_field( wp_unslash( $_POST['uuid'] ) ) : '';
		// Not the signed-in person's own account: Undo is for someone else to answer for, and their own keys are on their profile.
		if ( ! Access::can_manage( $user_id ) || get_current_user_id() === $user_id ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to revoke this.', 'axle-sessions' ), 403 );
		}

		$row = '' === $uuid ? null : AppPasswords::revoke_one( $user_id, $uuid, 'check' );

		wp_safe_redirect( self::url( array( 'axle_sessions_check' => null === $row ? 'failed' : 'revoked' ) ) );
		exit;
	}

	/**
	 * Prints the tab, inside the Sessions screen's wrap.
	 */
	public function render_panel(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display-only values; the scan only reads.
		$run    = isset( $_GET['run'] );
		$after  = isset( $_GET['after'] ) ? absint( $_GET['after'] ) : 0;
		$result = isset( $_GET['axle_sessions_check'] ) ? sanitize_key( wp_unslash( $_GET['axle_sessions_check'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		?>
		<div class="axle-sessions-check">
			<p class="axle-intro">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %d: number of days. */
						__( 'Lists accounts with a weak spot: application passwords never used or not used for %d days, a key last used from a network none of the account\'s sessions used, and an administrator signed in on several networks. Nothing is changed until you press a button.', 'axle-sessions' ),
						AccountCheck::stale_days()
					)
				);
				?>
			</p>

			<?php if ( 'revoked' === $result ) : ?>
				<div class="notice notice-success is-dismissible axle-sessions-notice"><p>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: number of days. */
							_n( 'The application password was revoked. You can restore it for %d day from Users > Sessions.', 'The application password was revoked. You can restore it for %d days from Users > Sessions.', max( 1, AppPasswordVault::days() ), 'axle-sessions' ),
							AppPasswordVault::days()
						)
					);
					?>
				</p></div>
			<?php elseif ( 'failed' === $result ) : ?>
				<div class="notice notice-error is-dismissible axle-sessions-notice"><p><?php esc_html_e( 'Nothing was revoked. The key is gone already.', 'axle-sessions' ); ?></p></div>
			<?php endif; ?>

			<?php
			if ( ! $run ) {
				?>
				<p><a class="button button-primary" href="<?php echo esc_url( self::url( array( 'run' => 1 ) ) ); ?>"><?php esc_html_e( 'Check accounts', 'axle-sessions' ); ?></a></p>
				<?php
			} else {
				$this->render_result( $this->check->scan( $after ), $after );
			}
			?>
		</div>
		<?php
	}

	/**
	 * Prints one slice of findings.
	 *
	 * @param array $result From AccountCheck::scan().
	 * @param int   $after  The cursor the slice started from.
	 */
	private function render_result( array $result, int $after ): void {
		$findings = $result['findings'];
		?>
		<section class="axle-card" aria-labelledby="axle-sessions-check-title">
			<h2 class="axle-card__title" id="axle-sessions-check-title"><?php esc_html_e( 'What looks wrong', 'axle-sessions' ); ?></h2>
			<div role="status">
				<p>
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: number of accounts looked at, 2: number of findings. */
							_n( 'Looked at %1$s account. %2$s thing to look at.', 'Looked at %1$s accounts. %2$s things to look at.', (int) $result['scanned'], 'axle-sessions' ),
							number_format_i18n( (int) $result['scanned'] ),
							number_format_i18n( count( $findings ) )
						)
					);
					?>
				</p>
			</div>
			<?php if ( $findings ) : ?>
				<div class="axle-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Account check findings', 'axle-sessions' ); ?>">
					<table class="widefat striped axle-sessions-check-table">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'User', 'axle-sessions' ); ?></th>
								<th scope="col"><?php esc_html_e( 'What', 'axle-sessions' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Why', 'axle-sessions' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Action', 'axle-sessions' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $findings as $finding ) : ?>
								<?php $user = get_userdata( (int) $finding['user'] ); ?>
								<tr>
									<td data-colname="<?php esc_attr_e( 'User', 'axle-sessions' ); ?>"><?php echo esc_html( $user ? $user->user_login : (string) $finding['user'] ); ?></td>
									<td data-colname="<?php esc_attr_e( 'What', 'axle-sessions' ); ?>"><?php echo esc_html( '' !== $finding['name'] ? sprintf( /* translators: %s: application password name. */ __( 'Application password "%s"', 'axle-sessions' ), $finding['name'] ) : __( 'Sessions', 'axle-sessions' ) ); ?></td>
									<td data-colname="<?php esc_attr_e( 'Why', 'axle-sessions' ); ?>"><?php echo esc_html( $finding['detail'] ); ?></td>
									<td data-colname="<?php esc_attr_e( 'Action', 'axle-sessions' ); ?>"><?php $this->render_action( $finding ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
			<?php if ( ! $result['done'] ) : ?>
				<p><a class="button" href="
				<?php
				echo esc_url(
					self::url(
						array(
							'run'   => 1,
							'after' => (int) $result['last'],
						) 
					) 
				);
				?>
											"><?php esc_html_e( 'Check the next accounts', 'axle-sessions' ); ?></a></p>
			<?php elseif ( $after > 0 ) : ?>
				<p class="axle-muted"><?php esc_html_e( 'That was the last of the accounts.', 'axle-sessions' ); ?></p>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * The button or link for one finding.
	 *
	 * @param array $finding A finding.
	 */
	private function render_action( array $finding ): void {
		$user_id = (int) $finding['user'];
		if ( get_current_user_id() === $user_id ) {
			esc_html_e( 'Your own account: use your profile', 'axle-sessions' );
			return;
		}

		if ( '' === $finding['id'] ) {
			?>
			<a class="button" href="<?php echo esc_url( SessionsPage::confirm_url( $user_id ) ); ?>"><?php esc_html_e( 'Sign out everywhere', 'axle-sessions' ); ?></a>
			<?php
			return;
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( self::REVOKE ); ?>
			<input type="hidden" name="action" value="<?php echo esc_attr( self::REVOKE ); ?>">
			<input type="hidden" name="user" value="<?php echo esc_attr( (string) $user_id ); ?>">
			<input type="hidden" name="uuid" value="<?php echo esc_attr( (string) $finding['id'] ); ?>">
			<button type="submit" class="button">
				<?php esc_html_e( 'Revoke', 'axle-sessions' ); ?>
				<span class="screen-reader-text"><?php echo esc_html( ' ' . $finding['name'] ); ?></span>
			</button>
		</form>
		<?php
	}
}
