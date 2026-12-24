<?php
/**
 * The Policies tab on Users > Sessions (Network Admin > Users on multisite).
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Admin;

use AryanX\Axle\Sessions\Access;
use AryanX\Axle\Sessions\PolicyPreview;
use AryanX\Axle\Sessions\Service;
use AryanX\Axle\Sessions\Settings;
use const AryanX\Axle\Sessions\PLUGIN_FILE;
use const AryanX\Axle\Sessions\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * Per-role session policies, what happens over the limit, the new device email and IP shortening.
 */
final class SettingsPage implements Service {

	public const SLUG = 'axle-sessions';

	private const ACTION = 'axle_sessions_settings';

	private const PREVIEW_MORE = 'axle_sessions_preview_more';
	private const PREVIEW_SAVE = 'axle_sessions_preview_save';
	public const PREVIEW_META  = PolicyPreview::META;

	/**
	 * Saved settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * The dry run of a policy change.
	 *
	 * @var PolicyPreview|null
	 */
	private ?PolicyPreview $preview;

	/**
	 * Sets up the screen.
	 *
	 * @param Settings           $settings Saved settings.
	 * @param PolicyPreview|null $preview  The dry run of a policy change.
	 */
	public function __construct( Settings $settings, ?PolicyPreview $preview = null ) {
		$this->settings = $settings;
		$this->preview  = $preview;
	}

	/**
	 * Adds the menu entry, form handler and plugin link.
	 */
	public function register(): void {
		// The menu is built before the "not allowed" check for an unknown page, so redirect from there.
		add_action( is_multisite() ? 'network_admin_menu' : 'admin_menu', array( $this, 'redirect_old_url' ), 999 );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_form' ) );
		add_action( 'admin_post_' . self::PREVIEW_MORE, array( $this, 'handle_preview_more' ) );
		add_action( 'admin_post_' . self::PREVIEW_SAVE, array( $this, 'handle_preview_save' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PLUGIN_FILE ), array( $this, 'add_settings_link' ) );
		add_filter( 'network_admin_plugin_action_links_' . plugin_basename( PLUGIN_FILE ), array( $this, 'add_settings_link' ) );
	}

	/**
	 * URL of the screen.
	 *
	 * @param array $args Query arguments.
	 * @return string
	 */
	public static function url( array $args = array() ): string {
		return SessionsPage::url( array_merge( array( 'tab' => 'policies' ), $args ) );
	}

	/**
	 * Sends the old Settings > User Sessions address to the Policies tab.
	 */
	public function redirect_old_url(): void {
		global $pagenow;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only reads the page name to redirect a link.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( self::SLUG !== $page || ! in_array( $pagenow, array( 'options-general.php', 'settings.php' ), true ) || ! current_user_can( Access::settings_capability() ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only flag carried over.
		wp_safe_redirect( self::url( isset( $_GET['axle_sessions_saved'] ) ? array( 'axle_sessions_saved' => 1 ) : array() ) );
		exit;
	}

	/**
	 * The Help tabs for the Policies tab.
	 *
	 * @return array<int, array{id: string, title: string, content: string}>
	 */
	public static function help_tabs_data(): array {
		return array(
			array(
				'id'      => 'policies-overview',
				'title'   => __( 'Policies', 'axle-sessions' ),
				'content' => '<p>' . esc_html__( 'Choose how long sessions last and how many a person may have, what happens when an account looks shared, and what the plugin remembers. Changes apply the next time someone signs in, except the idle timeout, which applies at once.', 'axle-sessions' ) . '</p><p>' . esc_html__( 'Each role has its own limits. Leave a field at 0 for no limit. A person with several roles gets the most generous value of each.', 'axle-sessions' ) . '</p>',
			),
			array(
				'id'      => 'over-the-limit',
				'title'   => __( 'Over the limit', 'axle-sessions' ),
				'content' => '<p>' . esc_html__( 'Signing out the oldest session lets everyone in. Refusing the new login is stricter. When a login is refused, the person can sign out one of their other devices to get in, after their password (and Two Factor, when they use it) was checked. Turn that off if you want a refusal to be final.', 'axle-sessions' ) . '</p>',
			),
			array(
				'id'      => 'emails',
				'title'   => __( 'New sign-in email', 'axle-sessions' ),
				'content' => '<p>' . esc_html__( 'When on, a person gets an email when they sign in from a browser and network they have not used lately. The email has a "This wasn\'t me" link. Opening the link shows a page, and nothing changes until the person presses the button on it. Then the device is signed out, the password stops working, application passwords are revoked, a reset link is emailed to them and the site administrator is told.', 'axle-sessions' ) . '</p>',
			),
			array(
				'id'      => 'history',
				'title'   => __( 'Sign-in history', 'axle-sessions' ),
				'content' => '<p>' . esc_html__( 'The history shows when and where an account signed in and how each session ended. It is kept for the number of days you set, and it is removed with the account\'s personal data. Set it to 0 to keep no history.', 'axle-sessions' ) . '</p>',
			),
		);
	}

	/**
	 * Adds a Settings link on the Plugins screen.
	 *
	 * @param string[] $links Action links.
	 * @return string[]
	 */
	public function add_settings_link( $links ): array {
		$links = (array) $links;
		if ( current_user_can( Access::settings_capability() ) ) {
			array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( self::url() ), esc_html__( 'Settings', 'axle-sessions' ) ) );
		}

		return $links;
	}

	/**
	 * Prints the Policies tab, inside the Sessions screen's wrap.
	 */
	public function render_panel(): void {
		$preview  = $this->stored_preview();
		$shown    = null === $preview ? $this->settings : $this->settings->with( (array) $preview['changes'] );
		$settings = $shown->all();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only value set by our own redirect.
		$saved = isset( $_GET['axle_sessions_saved'] );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only value set by our own redirect.
		$stale = isset( $_GET['axle_sessions_stale'] );
		?>
		<div class="axle-sessions-settings">
			<p class="axle-intro"><?php esc_html_e( 'Set how many sessions each role may have and how long they last, and choose what happens when an account looks shared.', 'axle-sessions' ); ?></p>

			<?php if ( $saved ) : ?>
				<div class="notice notice-success is-dismissible axle-sessions-notice"><p><?php esc_html_e( 'Settings saved.', 'axle-sessions' ); ?></p></div>
			<?php endif; ?>
			<?php if ( $stale ) : ?>
				<div class="notice notice-warning is-dismissible axle-sessions-notice"><p><?php esc_html_e( 'Nothing was saved. The preview was over an hour old, or the settings changed after it was made. Preview again to see what the policies would do now.', 'axle-sessions' ); ?></p></div>
			<?php endif; ?>

			<?php
			if ( null !== $preview ) {
				$this->render_preview( $preview );
			}
			?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( self::ACTION ); ?>
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">

				<section class="axle-card">
				<h2 class="axle-card__title"><?php esc_html_e( 'Policies per role', 'axle-sessions' ); ?></h2>
				<p class="description">
					<?php
					esc_html_e( 'Leave a field at 0 for no limit, or for the WordPress default session length (2 days, 14 with "Remember Me"). A user with several roles gets the most generous value of each.', 'axle-sessions' );
					echo ' ';
					if ( is_multisite() ) {
						esc_html_e( 'Super admins get the Administrator policy on every site. On a site where someone has no role, the roles they have on their primary site apply.', 'axle-sessions' );
					} else {
						esc_html_e( 'Users with no role have no limits.', 'axle-sessions' );
					}
					?>
				</p>
				<div class="axle-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Policies per role', 'axle-sessions' ); ?>">
				<table class="widefat striped axle-sessions-policies">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Role', 'axle-sessions' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Sessions at once', 'axle-sessions' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Sign out after idle (minutes)', 'axle-sessions' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Session length (hours)', 'axle-sessions' ); ?></th>
							<th scope="col"><?php esc_html_e( 'With "Remember Me" (hours)', 'axle-sessions' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Account looks shared', 'axle-sessions' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( wp_roles()->get_names() as $role => $name ) : ?>
							<?php $policy = $shown->policy( (string) $role ); ?>
							<tr data-role="<?php echo esc_attr( $role ); ?>">
								<th scope="row"><?php echo esc_html( translate_user_role( $name ) ); ?></th>
								<?php foreach ( Settings::POLICY_DEFAULTS as $key => $default ) : ?>
									<td data-colname="<?php echo esc_attr( $this->field_label( $key ) ); ?>">
										<label class="screen-reader-text" for="<?php echo esc_attr( "axle-sessions-{$role}-{$key}" ); ?>"><?php echo esc_html( translate_user_role( $name ) . ': ' . $this->field_label( $key ) ); ?></label>
										<input type="number" class="small-text" min="0" max="<?php echo esc_attr( (string) Settings::POLICY_MAX[ $key ] ); ?>" step="1" id="<?php echo esc_attr( "axle-sessions-{$role}-{$key}" ); ?>" name="<?php echo esc_attr( "policies[{$role}][{$key}]" ); ?>" value="<?php echo esc_attr( (string) $policy[ $key ] ); ?>">
									</td>
								<?php endforeach; ?>
								<td data-colname="<?php esc_attr_e( 'Account looks shared', 'axle-sessions' ); ?>">
									<label class="screen-reader-text" for="<?php echo esc_attr( "axle-sessions-{$role}-shared" ); ?>"><?php echo esc_html( translate_user_role( $name ) . ': ' . __( 'Account looks shared', 'axle-sessions' ) ); ?></label>
									<select id="<?php echo esc_attr( "axle-sessions-{$role}-shared" ); ?>" name="<?php echo esc_attr( "shared[{$role}]" ); ?>">
										<?php foreach ( $this->shared_labels() as $mode => $label ) : ?>
											<option value="<?php echo esc_attr( $mode ); ?>" <?php selected( $shown->shared_mode( (string) $role ), $mode ); ?>><?php echo esc_html( $label ); ?></option>
										<?php endforeach; ?>
									</select>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				</div>
				<p class="description axle-sessions-shared-help">
					<?php esc_html_e( '"Account looks shared" decides what happens when the sessions of an account look like more than one person: more than two networks at the same time, two computers or two phones on different networks at the same time, or more than four devices in a day. The account always gets a "Possibly shared" badge with the reasons. A login is never refused on this guess. Choose "Do not check" for accounts that are meant to be shared, such as a kiosk.', 'axle-sessions' ); ?>
				</p>
				</section>

				<section class="axle-card">
				<h2 class="axle-card__title"><?php esc_html_e( 'Limits, emails and privacy', 'axle-sessions' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Over the limit', 'axle-sessions' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Over the limit', 'axle-sessions' ); ?></legend>
								<label><input type="radio" name="limit_mode" value="evict_oldest" <?php checked( 'evict_oldest', $settings['limit_mode'] ); ?>> <?php esc_html_e( 'Sign out the oldest session (recommended)', 'axle-sessions' ); ?></label><br>
								<label><input type="radio" name="limit_mode" value="block" <?php checked( 'block', $settings['limit_mode'] ); ?>> <?php esc_html_e( 'Refuse the new login', 'axle-sessions' ); ?></label>
								<p class="description"><?php esc_html_e( 'What happens when someone signs in and already has as many sessions as their role allows. Refusing is stricter.', 'axle-sessions' ); ?></p>
								<p>
									<label><input type="checkbox" name="device_swap" value="1" <?php checked( $settings['device_swap'] ); ?>> <?php esc_html_e( 'Let a refused person sign out one of their other devices to get in', 'axle-sessions' ); ?></label>
								</p>
								<p class="description"><?php esc_html_e( 'Only used when refusing, and only for accounts that use Two Factor or cannot manage options or promote users (never for a super admin without Two Factor), so a stolen password alone cannot push out an administrator. The list of devices appears after the password (and Two Factor, when the person uses it) was accepted, and works once for 10 minutes in the same browser. The person is not asked for the password again. Turn this off if a refusal must be final for everyone.', 'axle-sessions' ); ?></p>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Your devices page', 'axle-sessions' ); ?></th>
						<td>
							<?php if ( class_exists( 'WooCommerce' ) ) : ?>
								<input type="hidden" name="my_account_shown" value="1">
								<label><input type="checkbox" name="my_account" value="1" <?php checked( $settings['my_account'] ); ?>> <?php esc_html_e( 'Show "Your devices" in WooCommerce My Account, where customers see and sign out their own devices', 'axle-sessions' ); ?></label>
							<?php endif; ?>
							<p class="description"><?php esc_html_e( 'Appears in My Account before Log out when the box is ticked (WooCommerce only), and on any page where you add the "Your devices" block.', 'axle-sessions' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Approve new sign-ins', 'axle-sessions' ); ?></th>
						<td>
							<label><input type="checkbox" name="approve_device" value="1" <?php checked( $settings['approve_device'] ); ?>> <?php esc_html_e( 'Hold a sign-in from a new browser or network until the person approves it from a browser that is already signed in', 'axle-sessions' ); ?></label>
							<p class="description"><?php esc_html_e( 'The new browser waits on a page that checks every few seconds. The approval shows in the admin bar and on the profile of the browsers already signed in. A denied sign-in, or one nobody answers in 5 minutes, is ended. An account with no other signed-in browser is not held, and the new device email still goes out when it is on.', 'axle-sessions' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'New device email', 'axle-sessions' ); ?></th>
						<td>
							<label><input type="checkbox" name="new_device_email" value="1" <?php checked( $settings['new_device_email'] ); ?>> <?php esc_html_e( 'Email users when they sign in from a new browser or network', 'axle-sessions' ); ?></label>
							<p>
								<label for="axle-sessions-device-days"><?php esc_html_e( 'Remember browsers and networks for', 'axle-sessions' ); ?></label>
								<input type="number" class="small-text" min="1" max="365" id="axle-sessions-device-days" name="device_days" value="<?php echo esc_attr( (string) $settings['device_days'] ); ?>">
								<?php esc_html_e( 'days', 'axle-sessions' ); ?>
							</p>
							<p class="description"><?php esc_html_e( 'A browser and network (the first three parts of an IPv4 address, or the first three groups of an IPv6 one) not seen on the account for that long counts as new. Only a scrambled fingerprint is kept, not the address. The first login after this is turned on is remembered without an email.', 'axle-sessions' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( '"This wasn\'t me" link', 'axle-sessions' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( '"This wasn\'t me" link', 'axle-sessions' ); ?></legend>
								<label><input type="checkbox" name="not_me" value="1" <?php checked( $settings['not_me'] ); ?>> <?php esc_html_e( 'Add a "This wasn\'t me" link to the new sign-in email and to the new application password email', 'axle-sessions' ); ?></label>
								<p>
									<label><input type="radio" name="not_me_scope" value="all" <?php checked( 'all', $settings['not_me_scope'] ); ?>> <?php esc_html_e( 'Sign the account out everywhere (recommended)', 'axle-sessions' ); ?></label><br>
									<label><input type="radio" name="not_me_scope" value="session" <?php checked( 'session', $settings['not_me_scope'] ); ?>> <?php esc_html_e( 'Sign out only the session the email was about', 'axle-sessions' ); ?></label>
								</p>
								<p class="description">
								<?php
								echo esc_html(
									sprintf(
										/* translators: %d: number of days the link works. */
										__( 'The link works once and expires after %d days. Opening it changes nothing until the person presses the button on the page. For a sign-in, pressing it also makes the password stop working, emails a reset link to the person, and tells the site administrator. For an application password (the email WordPress 7.2 and later send when one is added), it revokes that one, signs out the browser it was added from, and tells the site administrator. Turn this off to remove the link and stop old links from working.', 'axle-sessions' ),
										(int) round( $this->settings->not_me_lifetime() / DAY_IN_SECONDS )
									)
								);
								?>
								</p>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Sign-in history', 'axle-sessions' ); ?></th>
						<td>
							<label for="axle-sessions-history-days"><?php esc_html_e( 'Keep sign-in history for', 'axle-sessions' ); ?></label>
							<input type="number" class="small-text" min="0" max="365" id="axle-sessions-history-days" name="history_days" value="<?php echo esc_attr( (string) $settings['history_days'] ); ?>">
							<?php esc_html_e( 'days', 'axle-sessions' ); ?>
							<p class="description"><?php esc_html_e( 'The history shows on each profile: where and when an account signed in, and how each session ended. It uses the same IP address setting as sessions. Set it to 0 to keep none. Entries older than this are deleted.', 'axle-sessions' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'IP addresses', 'axle-sessions' ); ?></th>
						<td>
							<label><input type="checkbox" name="mask_ip" value="1" <?php checked( $settings['mask_ip'] ); ?>> <?php esc_html_e( 'Store shortened IP addresses (the last part set to zero)', 'axle-sessions' ); ?></label>
							<p class="description"><?php esc_html_e( 'For privacy. Sessions still show roughly where a login came from, but not the exact address. Existing sessions are shortened the next time they are used.', 'axle-sessions' ); ?></p>
						</td>
					</tr>
				</table>
				</section>
				<p class="submit">
					<?php submit_button( __( 'Save settings', 'axle-sessions' ), 'primary', 'submit', false ); ?>
					<?php if ( null !== $this->preview ) : ?>
						<button type="submit" name="axle_sessions_preview" value="1" class="button"><?php esc_html_e( 'Preview who this affects', 'axle-sessions' ); ?></button>
					<?php endif; ?>
				</p>
			</form>
		</div>
		<?php
	}

	/**
	 * Label of a policy field, for screen readers.
	 *
	 * @param string $key Policy setting.
	 * @return string
	 */
	private function field_label( string $key ): string {
		$labels = array(
			'max_sessions'   => __( 'Sessions at once', 'axle-sessions' ),
			'idle_minutes'   => __( 'Sign out after idle (minutes)', 'axle-sessions' ),
			'lifetime_hours' => __( 'Session length (hours)', 'axle-sessions' ),
			'remember_hours' => __( 'With "Remember Me" (hours)', 'axle-sessions' ),
		);

		return $labels[ $key ] ?? $key;
	}

	/**
	 * The choices for an account that looks shared.
	 *
	 * @return array<string, string>
	 */
	private function shared_labels(): array {
		return array(
			'off'             => __( 'Do not check', 'axle-sessions' ),
			'flag'            => __( 'Show a badge', 'axle-sessions' ),
			'notify'          => __( 'Badge and email', 'axle-sessions' ),
			'sign_out_others' => __( 'Keep only the newest session', 'axle-sessions' ),
		);
	}

	/**
	 * Saves the form.
	 */
	public function handle_form(): void {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( Access::settings_capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change these settings.', 'axle-sessions' ), 403 );
		}

		$changes = $this->changes_from_post();

		if ( null !== $this->preview && isset( $_POST['axle_sessions_preview'] ) ) {
			$state = $this->preview->run( $this->preview->start( $changes ) );
			$this->store_preview( $state );
			wp_safe_redirect( self::url( array( 'axle_sessions_preview' => 1 ) ) );
			exit;
		}

		$this->settings->save( $changes );
		delete_user_meta( get_current_user_id(), self::PREVIEW_META );

		wp_safe_redirect( self::url( array( 'axle_sessions_saved' => 1 ) ) );
		exit;
	}

	/**
	 * The settings the form holds, cleaned the way they are saved.
	 *
	 * The caller checked the nonce and the capability.
	 *
	 * @return array
	 */
	private function changes_from_post(): array {
		// phpcs:disable WordPress.Security.NonceVerification -- handle_form() and the preview handlers check the nonce first.
		// Each value is cast to an integer and clamped in Settings::sanitize_policy().
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$submitted = isset( $_POST['policies'] ) && is_array( $_POST['policies'] ) ? wp_unslash( $_POST['policies'] ) : array();
		$policies  = array();
		foreach ( array_keys( wp_roles()->get_names() ) as $role ) {
			if ( isset( $submitted[ $role ] ) && is_array( $submitted[ $role ] ) ) {
				$policies[ $role ] = Settings::sanitize_policy( array_map( 'absint', $submitted[ $role ] ) );
			}
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each value is checked against Settings::SHARED_MODES below.
		$submitted_shared = isset( $_POST['shared'] ) && is_array( $_POST['shared'] ) ? wp_unslash( $_POST['shared'] ) : array();
		$shared           = array();
		foreach ( array_keys( wp_roles()->get_names() ) as $role ) {
			$value = isset( $submitted_shared[ $role ] ) ? sanitize_key( (string) $submitted_shared[ $role ] ) : '';
			if ( in_array( $value, Settings::SHARED_MODES, true ) ) {
				$shared[ $role ] = $value;
			}
		}

		$mode  = isset( $_POST['limit_mode'] ) ? sanitize_key( wp_unslash( $_POST['limit_mode'] ) ) : 'evict_oldest';
		$scope = isset( $_POST['not_me_scope'] ) ? sanitize_key( wp_unslash( $_POST['not_me_scope'] ) ) : 'all';
		$scope = in_array( $scope, Settings::NOT_ME_SCOPES, true ) ? $scope : 'all';

		return array(
			'policies'         => $policies,
			'shared'           => $shared,
			'limit_mode'       => in_array( $mode, Settings::LIMIT_MODES, true ) ? $mode : 'evict_oldest',
			'device_swap'      => ! empty( $_POST['device_swap'] ),
			'new_device_email' => ! empty( $_POST['new_device_email'] ),
			'approve_device'   => ! empty( $_POST['approve_device'] ),
			'device_days'      => isset( $_POST['device_days'] ) ? max( 1, min( 365, absint( $_POST['device_days'] ) ) ) : 30,
			'mask_ip'          => ! empty( $_POST['mask_ip'] ),
			'not_me'           => ! empty( $_POST['not_me'] ),
			'not_me_scope'     => $scope,
			'history_days'     => isset( $_POST['history_days'] ) ? max( 0, min( 365, absint( $_POST['history_days'] ) ) ) : 90,
		)
		// The box is only on the form when WooCommerce is active, so the saved choice is otherwise kept.
		+ ( isset( $_POST['my_account_shown'] ) ? array( 'my_account' => ! empty( $_POST['my_account'] ) ) : array() );
		// phpcs:enable WordPress.Security.NonceVerification
	}

	/**
	 * The preview this person started, while it is fresh.
	 *
	 * @return array|null The state, or null when there is none or it is over an hour old.
	 */
	private function stored_preview(): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only flag set by our own redirect.
		if ( null === $this->preview || ! isset( $_GET['axle_sessions_preview'] ) ) {
			return null;
		}

		$stored = get_user_meta( get_current_user_id(), self::PREVIEW_META, true );
		if ( ! is_array( $stored ) || ! isset( $stored['state']['changes'] ) || (int) ( $stored['time'] ?? 0 ) < time() - HOUR_IN_SECONDS ) {
			return null;
		}

		return (array) $stored['state'];
	}

	/**
	 * Keeps the preview for this person, to carry on scanning or to save what it was about.
	 *
	 * @param array       $state The preview state.
	 * @param string|null $base  The hash of the saved settings the preview started from. Null for the settings as they are now.
	 */
	private function store_preview( array $state, ?string $base = null ): void {
		update_user_meta(
			get_current_user_id(),
			self::PREVIEW_META,
			array(
				'time'  => time(),
				'base'  => $base ?? $this->saved_hash(),
				'state' => $state,
			)
		);
	}

	/**
	 * Whether a stored preview is under an hour old and made from the settings as saved now.
	 *
	 * @param array $stored The stored preview: time, base and state.
	 * @return bool
	 */
	public function preview_is_current( array $stored ): bool {
		return (int) ( $stored['time'] ?? 0 ) >= time() - HOUR_IN_SECONDS && hash_equals( $this->saved_hash(), (string) ( $stored['base'] ?? '' ) );
	}

	/**
	 * A hash of the settings as saved now, to tell whether they changed under a preview.
	 *
	 * @return string
	 */
	private function saved_hash(): string {
		return hash( 'sha256', (string) wp_json_encode( $this->settings->all() ) );
	}

	/**
	 * Scans the next slice of users.
	 */
	public function handle_preview_more(): void {
		check_admin_referer( self::PREVIEW_MORE );
		if ( null === $this->preview || ! current_user_can( Access::settings_capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change these settings.', 'axle-sessions' ), 403 );
		}

		$stored = get_user_meta( get_current_user_id(), self::PREVIEW_META, true );
		if ( is_array( $stored ) && isset( $stored['state']['changes'] ) ) {
			$this->store_preview( $this->preview->run( (array) $stored['state'] ), (string) ( $stored['base'] ?? '' ) );
		}

		wp_safe_redirect( self::url( array( 'axle_sessions_preview' => 1 ) ) );
		exit;
	}

	/**
	 * Saves the settings the preview was about.
	 */
	public function handle_preview_save(): void {
		check_admin_referer( self::PREVIEW_SAVE );
		if ( ! current_user_can( Access::settings_capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change these settings.', 'axle-sessions' ), 403 );
		}

		$stored = get_user_meta( get_current_user_id(), self::PREVIEW_META, true );
		$args   = array();
		if ( is_array( $stored ) && isset( $stored['state']['changes'] ) && is_array( $stored['state']['changes'] ) ) {
			// An old preview, or one made before somebody else saved settings, would overwrite their change.
			if ( ! $this->preview_is_current( $stored ) ) {
				$args = array( 'axle_sessions_stale' => 1 );
			} else {
				$this->settings->save( $stored['state']['changes'] );
				$args = array( 'axle_sessions_saved' => 1 );
			}
		}
		delete_user_meta( get_current_user_id(), self::PREVIEW_META );

		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	/**
	 * Prints what the policies in the form would do.
	 *
	 * @param array $state The preview state.
	 */
	private function render_preview( array $state ): void {
		$more = ! empty( $state['done'] ) ? '' : '1';
		?>
		<section class="axle-card axle-sessions-preview" aria-labelledby="axle-sessions-preview-title">
			<h2 class="axle-card__title" id="axle-sessions-preview-title"><?php esc_html_e( 'What these policies would do', 'axle-sessions' ); ?></h2>
			<div role="status">
				<p>
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: number of sessions that would be signed out for being idle, 2: number of people with them. */
							_n( '%1$s session would be signed out right away for being idle, belonging to %2$s person.', '%1$s sessions would be signed out right away for being idle, belonging to %2$s people.', (int) $state['idle'], 'axle-sessions' ),
							number_format_i18n( (int) $state['idle'] ),
							number_format_i18n( (int) $state['idle_by'] )
						)
					);
					?>
				</p>
				<p>
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: number of people who lose their oldest session at their next sign-in, 2: number of people who are refused at their next sign-in, 3: how many of those have no device list. */
							__( 'At their next sign-in, %1$s would lose their oldest session and %2$s would be refused (%3$s of them without a device list to sign out another device).', 'axle-sessions' ),
							number_format_i18n( (int) $state['evicted'] ),
							number_format_i18n( (int) $state['refused'] ),
							number_format_i18n( (int) $state['no_way'] )
						)
					);
					?>
				</p>
				<p class="description">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: number of people looked at, 2: number of sessions looked at. */
							_n( 'Looked at %1$s signed-in person (%2$s sessions). Nothing was changed.', 'Looked at %1$s signed-in people (%2$s sessions). Nothing was changed.', (int) $state['scanned'], 'axle-sessions' ),
							number_format_i18n( (int) $state['scanned'] ),
							number_format_i18n( (int) $state['sessions'] )
						)
					);
					if ( '' !== $more ) {
						echo ' ' . esc_html__( 'Not every signed-in person was looked at yet.', 'axle-sessions' );
					}
					?>
				</p>
			</div>

			<?php if ( $state['rows'] ) : ?>
				<div class="axle-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'People affected', 'axle-sessions' ); ?>">
					<table class="widefat striped axle-sessions-preview-table">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'User', 'axle-sessions' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Signed out now (idle)', 'axle-sessions' ); ?></th>
								<th scope="col"><?php esc_html_e( 'At the next sign-in', 'axle-sessions' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( (array) $state['rows'] as $row ) : ?>
								<tr>
									<th scope="row"><?php echo esc_html( (string) $row['login'] ); ?></th>
									<td data-colname="<?php esc_attr_e( 'Signed out now (idle)', 'axle-sessions' ); ?>"><?php echo esc_html( number_format_i18n( (int) $row['ends'] ) ); ?></td>
									<td data-colname="<?php esc_attr_e( 'At the next sign-in', 'axle-sessions' ); ?>">
										<?php
										if ( $row['refused'] ) {
											echo esc_html( $row['no_way'] ? __( 'Refused, and no device list to get in', 'axle-sessions' ) : __( 'Refused, can sign out another device', 'axle-sessions' ) );
										} elseif ( $row['evict'] ) {
											esc_html_e( 'Oldest session signed out', 'axle-sessions' );
										} else {
											echo '<span class="axle-muted">' . esc_html__( 'Nothing', 'axle-sessions' ) . '</span>';
										}
										?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
				<?php if ( (int) $state['more'] > 0 ) : ?>
					<p class="description">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: number of people not listed. */
								_n( 'and %s more person.', 'and %s more people.', (int) $state['more'], 'axle-sessions' ),
								number_format_i18n( (int) $state['more'] )
							)
						);
						?>
					</p>
				<?php endif; ?>
			<?php else : ?>
				<p class="axle-muted"><?php esc_html_e( 'No one looked at so far would be affected.', 'axle-sessions' ); ?></p>
			<?php endif; ?>

			<p class="description"><?php esc_html_e( 'The form below holds the policies you previewed. Change them and preview again, or save them as they are.', 'axle-sessions' ); ?></p>
			<div class="axle-sessions-preview-actions">
				<?php if ( '' !== $more ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( self::PREVIEW_MORE ); ?>
						<input type="hidden" name="action" value="<?php echo esc_attr( self::PREVIEW_MORE ); ?>">
						<button type="submit" class="button"><?php esc_html_e( 'Keep scanning', 'axle-sessions' ); ?></button>
					</form>
				<?php endif; ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( self::PREVIEW_SAVE ); ?>
					<input type="hidden" name="action" value="<?php echo esc_attr( self::PREVIEW_SAVE ); ?>">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Save anyway', 'axle-sessions' ); ?></button>
				</form>
			</div>
		</section>
		<?php
	}
}
