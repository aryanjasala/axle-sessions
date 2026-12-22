<?php
/**
 * Undo on Users > Sessions: restore revoked application passwords, and put back what a reported session changed.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Admin;

use AryanX\Axle\Sessions\Access;
use AryanX\Axle\Sessions\AppPasswordVault;
use AryanX\Axle\Sessions\Journal;
use AryanX\Axle\Sessions\PutBack;
use AryanX\Axle\Sessions\Service;

defined( 'ABSPATH' ) || exit;

/**
 * The two Undo cards of the Sessions screen and their form handlers.
 *
 * Every handler checks the nonce first, then the capability for the account it touches.
 * Nothing is put back from a link: Put back shows what it will do, and the button on that
 * page sends the form.
 */
final class Undo implements Service {

	private const RESTORE = 'axle_sessions_restore_key';
	private const PUTBACK = 'axle_sessions_put_back';

	/**
	 * The journal.
	 *
	 * @var Journal
	 */
	private Journal $journal;

	/**
	 * Put back.
	 *
	 * @var PutBack
	 */
	private PutBack $put_back;

	/**
	 * Sets up the screens.
	 *
	 * @param Journal $journal  The journal.
	 * @param PutBack $put_back Put back.
	 */
	public function __construct( Journal $journal, PutBack $put_back ) {
		$this->journal  = $journal;
		$this->put_back = $put_back;
	}

	/**
	 * Adds the form handlers.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::RESTORE, array( $this, 'handle_restore' ) );
		add_action( 'admin_post_' . self::PUTBACK, array( $this, 'handle_put_back' ) );
	}

	/**
	 * Whether the current user may restore keys or put back changes of an account.
	 *
	 * @param int $user_id The account.
	 * @return bool
	 */
	private function allowed( int $user_id ): bool {
		/**
		 * Filters whether the current user may restore revoked application passwords of an account.
		 *
		 * @param bool $allowed Default: the user may see and end that account's sessions (edit_user on it).
		 * @param int  $user_id The account.
		 */
		return (bool) apply_filters( 'axle_sessions_can_restore_keys', Access::can_manage( $user_id ), $user_id );
	}

	/**
	 * Restores one revoked key, or every key that is not flagged.
	 */
	public function handle_restore(): void {
		check_admin_referer( self::RESTORE );

		$user_id = isset( $_POST['user'] ) ? absint( $_POST['user'] ) : 0;
		$uuid    = isset( $_POST['uuid'] ) ? sanitize_text_field( wp_unslash( $_POST['uuid'] ) ) : '';
		$anyway  = ! empty( $_POST['anyway'] );

		$done  = 0;
		$error = '';
		if ( '' !== $uuid ) {
			if ( ! $this->allowed( $user_id ) ) {
				wp_die( esc_html__( 'Sorry, you are not allowed to restore this.', 'axle-sessions' ), 403 );
			}
			$result = AppPasswordVault::restore( $user_id, $uuid, $anyway );
			if ( $result instanceof \WP_Error ) {
				$error = $result->get_error_code();
			} else {
				$done = 1;
			}
		} else {
			foreach ( AppPasswordVault::all_entries() as $row ) {
				if ( $row['suspect'] || ! $this->allowed( (int) $row['user'] ) ) {
					continue;
				}
				if ( ! AppPasswordVault::restore( (int) $row['user'], (string) $row['uuid'] ) instanceof \WP_Error ) {
					++$done;
				}
			}
		}

		wp_safe_redirect(
			SessionsPage::url(
				array(
					'axle_sessions_undo' => '' === $error ? 'keys' : 'keys_error',
					'n'                  => $done,
					'code'               => $error,
				)
			)
		);
		exit;
	}

	/**
	 * Puts a change back, after the preview page was confirmed.
	 */
	public function handle_put_back(): void {
		check_admin_referer( self::PUTBACK );

		$actor = isset( $_POST['actor'] ) ? absint( $_POST['actor'] ) : 0;
		$id    = isset( $_POST['entry'] ) ? sanitize_key( wp_unslash( $_POST['entry'] ) ) : '';
		if ( ! Access::can_manage( $actor ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change this.', 'axle-sessions' ), 403 );
		}

		$result = $this->put_back->apply( $actor, $id );

		wp_safe_redirect(
			SessionsPage::url(
				array(
					'axle_sessions_undo' => true === $result ? 'put_back' : 'put_back_error',
					'code'               => true === $result ? '' : $result->get_error_code(),
				)
			)
		);
		exit;
	}

	/**
	 * Says what the last Undo did. Only on this screen, and dismissible.
	 */
	public function render_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display-only values set by our own redirect.
		$what  = isset( $_GET['axle_sessions_undo'] ) ? sanitize_key( wp_unslash( $_GET['axle_sessions_undo'] ) ) : '';
		$count = isset( $_GET['n'] ) ? absint( $_GET['n'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$class = 'notice-success';
		if ( 'keys' === $what ) {
			$text = $count > 0
				? sprintf(
					/* translators: %s: number of application passwords. */
					_n( '%s application password is back. Apps that use it work again with the same secret.', '%s application passwords are back. Apps that use them work again with the same secrets.', $count, 'axle-sessions' ),
					number_format_i18n( $count )
				)
				: __( 'There was nothing to restore. Keys that may belong to an intruder are restored one at a time.', 'axle-sessions' );
		} elseif ( 'put_back' === $what ) {
			$text = __( 'Put back.', 'axle-sessions' );
		} elseif ( 'keys_error' === $what || 'put_back_error' === $what ) {
			$class = 'notice-error';
			$text  = __( 'Nothing was changed. The change cannot be undone any more, or you are not allowed to. Open its preview for the reason.', 'axle-sessions' );
		} else {
			return;
		}
		?>
		<div class="notice <?php echo esc_attr( $class ); ?> is-dismissible axle-sessions-notice"><p><?php echo esc_html( $text ); ?></p></div>
		<?php
	}

	/**
	 * The card with application passwords that can still be restored.
	 */
	public function render_keys(): void {
		$rows = AppPasswordVault::all_entries();
		if ( ! $rows ) {
			return;
		}
		?>
		<section class="axle-card axle-sessions-keys" aria-labelledby="axle-sessions-keys-title">
			<h2 class="axle-card__title" id="axle-sessions-keys-title"><?php esc_html_e( 'Revoked application passwords you can restore', 'axle-sessions' ); ?></h2>
			<p class="description">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %d: number of days. */
						_n( 'A key stays here for %d day after it was revoked. Restoring it brings back the same secret, so the app that used it works again without a new one. A key made after a reported sign-in started, or in the weeks before an incident, may belong to the intruder, so it is only restored on its own.', 'A key stays here for %d days after it was revoked. Restoring it brings back the same secret, so the app that used it works again without a new one. A key made after a reported sign-in started, or in the weeks before an incident, may belong to the intruder, so it is only restored on its own.', AppPasswordVault::days(), 'axle-sessions' ),
						AppPasswordVault::days()
					)
				);
				?>
			</p>
			<div class="axle-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Revoked application passwords', 'axle-sessions' ); ?>">
				<table class="widefat striped axle-sessions-key-table">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Application password', 'axle-sessions' ); ?></th>
							<th scope="col"><?php esc_html_e( 'User', 'axle-sessions' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Made', 'axle-sessions' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Last used', 'axle-sessions' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Last IP address', 'axle-sessions' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Revoked', 'axle-sessions' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Restore until', 'axle-sessions' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Restore', 'axle-sessions' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows as $row ) : ?>
							<?php $user = get_userdata( (int) $row['user'] ); ?>
							<tr>
								<th scope="row">
									<?php echo '' !== $row['name'] ? esc_html( $row['name'] ) : '<span class="axle-muted">' . esc_html__( '(no name)', 'axle-sessions' ) . '</span>'; ?>
									<?php if ( $row['suspect'] ) : ?>
										<br><span class="axle-badge axle-badge--warning"><?php esc_html_e( 'Made after the report', 'axle-sessions' ); ?></span>
									<?php endif; ?>
								</th>
								<td data-colname="<?php esc_attr_e( 'User', 'axle-sessions' ); ?>"><?php echo $user ? esc_html( $user->user_login ) : esc_html__( 'Deleted user', 'axle-sessions' ); ?></td>
								<td data-colname="<?php esc_attr_e( 'Made', 'axle-sessions' ); ?>"><?php echo wp_kses( AxleUi::relative_time( (int) $row['created'] ), Display::ALLOWED ); ?></td>
								<td data-colname="<?php esc_attr_e( 'Last used', 'axle-sessions' ); ?>"><?php echo wp_kses( AxleUi::relative_time( (int) $row['last_used'], __( 'Never', 'axle-sessions' ) ), Display::ALLOWED ); ?></td>
								<td class="axle-sessions-ip" data-colname="<?php esc_attr_e( 'Last IP address', 'axle-sessions' ); ?>"><?php echo '' !== $row['last_ip'] ? esc_html( $row['last_ip'] ) : '<span class="axle-muted">' . esc_html__( 'Unknown', 'axle-sessions' ) . '</span>'; ?></td>
								<td data-colname="<?php esc_attr_e( 'Revoked', 'axle-sessions' ); ?>"><?php echo wp_kses( AxleUi::relative_time( (int) $row['revoked'] ), Display::ALLOWED ); ?></td>
								<td data-colname="<?php esc_attr_e( 'Restore until', 'axle-sessions' ); ?>"><?php echo wp_kses( AxleUi::relative_time( (int) $row['expires'] ), Display::ALLOWED ); ?></td>
								<td data-colname="<?php esc_attr_e( 'Restore', 'axle-sessions' ); ?>">
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
										<?php wp_nonce_field( self::RESTORE ); ?>
										<input type="hidden" name="action" value="<?php echo esc_attr( self::RESTORE ); ?>">
										<input type="hidden" name="user" value="<?php echo esc_attr( (string) $row['user'] ); ?>">
										<input type="hidden" name="uuid" value="<?php echo esc_attr( (string) $row['uuid'] ); ?>">
										<?php if ( $row['suspect'] ) : ?>
											<input type="hidden" name="anyway" value="1">
										<?php endif; ?>
										<button type="submit" class="button">
											<?php echo esc_html( $row['suspect'] ? __( 'Restore it anyway', 'axle-sessions' ) : __( 'Restore', 'axle-sessions' ) ); ?>
											<span class="screen-reader-text"><?php echo esc_html( ' ' . $row['name'] ); ?></span>
										</button>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( self::RESTORE ); ?>
				<input type="hidden" name="action" value="<?php echo esc_attr( self::RESTORE ); ?>">
				<p class="submit"><button type="submit" class="button"><?php esc_html_e( 'Restore all except the ones made after a report', 'axle-sessions' ); ?></button></p>
			</form>
		</section>
		<?php
	}

	/**
	 * The changes a reported session made, for one row of the reports table.
	 *
	 * @param array $event A "This wasn't me" report.
	 */
	public function render_changes( array $event ): void {
		$handle  = (string) ( $event['handle'] ?? '' );
		$actor   = (int) ( $event['user'] ?? 0 );
		$entries = '' === $handle ? array() : $this->journal->entries( $actor, $handle );
		if ( ! $entries ) {
			echo '<span class="axle-muted">' . esc_html__( 'None listed', 'axle-sessions' ) . '</span>';
			return;
		}
		?>
		<ul class="axle-sessions-changes">
			<?php foreach ( $entries as $entry ) : ?>
				<li>
					<?php echo esc_html( PutBack::describe( $entry ) ); ?>
					<?php if ( ! empty( $entry['done'] ) ) : ?>
						<span class="axle-badge axle-badge--neutral"><?php esc_html_e( 'Put back', 'axle-sessions' ); ?></span>
					<?php else : ?>
						<a href="
						<?php
						echo esc_url(
							SessionsPage::url(
								array(
									'axle_sessions_putback' => (string) $entry['id'],
									'axle_sessions_actor' => $actor,
								) 
							) 
						);
						?>
									"><?php esc_html_e( 'Review and put back', 'axle-sessions' ); ?><span class="screen-reader-text"><?php echo esc_html( ': ' . PutBack::describe( $entry ) ); ?></span></a>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php
	}

	/**
	 * The page that shows what Put back would do, with its button. Showing it changes nothing.
	 */
	public function render_put_back_preview(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only shows what would happen. The button sends a form with a nonce.
		$id    = isset( $_GET['axle_sessions_putback'] ) ? sanitize_key( wp_unslash( $_GET['axle_sessions_putback'] ) ) : '';
		$actor = isset( $_GET['axle_sessions_actor'] ) ? absint( $_GET['axle_sessions_actor'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( '' === $id || ! Access::can_manage( $actor ) ) {
			return;
		}

		$preview = $this->put_back->preview( $actor, $id );
		if ( null === $preview ) {
			echo '<div class="notice notice-warning inline axle-sessions-notice"><p>' . esc_html__( 'That change is no longer listed.', 'axle-sessions' ) . '</p></div>';
			return;
		}
		?>
		<section class="axle-card axle-sessions-putback" aria-labelledby="axle-sessions-putback-title">
			<h2 class="axle-card__title" id="axle-sessions-putback-title"><?php esc_html_e( 'Put this back?', 'axle-sessions' ); ?></h2>
			<dl>
				<dt><?php esc_html_e( 'What the session did', 'axle-sessions' ); ?></dt>
				<dd><?php echo esc_html( PutBack::describe( $preview['entry'] ) ); ?></dd>
				<dt><?php esc_html_e( 'What Put back does', 'axle-sessions' ); ?></dt>
				<dd><?php echo esc_html( $preview['ok'] ? $preview['will'] : $preview['reason'] ); ?></dd>
			</dl>
			<div class="axle-sessions-preview-actions">
				<?php if ( $preview['ok'] ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( self::PUTBACK ); ?>
						<input type="hidden" name="action" value="<?php echo esc_attr( self::PUTBACK ); ?>">
						<input type="hidden" name="actor" value="<?php echo esc_attr( (string) $actor ); ?>">
						<input type="hidden" name="entry" value="<?php echo esc_attr( $id ); ?>">
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Put back', 'axle-sessions' ); ?></button>
					</form>
				<?php endif; ?>
				<a class="button" href="<?php echo esc_url( SessionsPage::url() ); ?>"><?php esc_html_e( 'Cancel', 'axle-sessions' ); ?></a>
			</div>
		</section>
		<?php
	}
}
