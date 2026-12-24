<?php
/**
 * Site Health check.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions\Health;

use AryanX\Axle\Sessions\Admin\SessionsPage;
use AryanX\Axle\Sessions\Front\Account;
use AryanX\Axle\Sessions\NotMe;
use AryanX\Axle\Sessions\RateLimit;
use AryanX\Axle\Sessions\Admin\SettingsPage;
use AryanX\Axle\Sessions\Service;
use AryanX\Axle\Sessions\Sessions;
use AryanX\Axle\Sessions\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a Axle Sessions test to Tools > Site Health.
 *
 * It flags sessions kept outside user meta (nothing can be listed or ended),
 * and administrator sessions with neither a limit nor an idle timeout.
 */
final class SiteHealth implements Service {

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
	 * "This wasn't me" reports.
	 *
	 * @var NotMe|null
	 */
	private ?NotMe $not_me;

	/**
	 * The My Account page.
	 *
	 * @var Account|null
	 */
	private ?Account $account;

	/**
	 * Sets up the check.
	 *
	 * @param Settings $settings Saved settings.
	 * @param Sessions $sessions Session store.
	 * @param NotMe    $not_me   "This wasn't me" reports. Without it the check skips them.
	 * @param Account  $account  The My Account page. Without it the check skips it.
	 */
	public function __construct( Settings $settings, Sessions $sessions, ?NotMe $not_me = null, ?Account $account = null ) {
		$this->settings = $settings;
		$this->sessions = $sessions;
		$this->not_me   = $not_me;
		$this->account  = $account;
	}

	/**
	 * Registers the test.
	 */
	public function register(): void {
		add_filter( 'site_status_tests', array( $this, 'add_test' ) );
	}

	/**
	 * Adds the test to the direct tests.
	 *
	 * @param array $tests Site Health tests.
	 * @return array
	 */
	public function add_test( $tests ): array {
		$tests                            = (array) $tests;
		$tests['direct']['axle_sessions'] = array(
			'label' => __( 'Axle Sessions', 'axle-sessions' ),
			'test'  => array( $this, 'run' ),
		);

		return $tests;
	}

	/**
	 * Runs the test.
	 *
	 * @return array Site Health result.
	 */
	public function run(): array {
		$actions = sprintf( '<p><a href="%s">%s</a></p>', esc_url( SettingsPage::url() ), esc_html__( 'Open session policies', 'axle-sessions' ) );

		if ( ! $this->sessions->is_supported() ) {
			return $this->result(
				'recommended',
				__( 'Login sessions are stored where Axle Sessions cannot see them', 'axle-sessions' ),
				__( 'Another plugin moved login sessions out of user meta (the session_token_manager filter). Sessions cannot be listed, signed out, limited or timed out until that plugin is turned off.', 'axle-sessions' ),
				$actions
			);
		}

		$reports = null === $this->not_me ? array() : $this->not_me->events( 0, 7 );
		if ( $reports ) {
			return $this->result(
				'recommended',
				__( 'Someone reported a sign-in as "This wasn\'t me"', 'axle-sessions' ),
				sprintf(
					/* translators: %d: number of reports. */
					_n( '%d sign-in or new application password was reported in the last 7 days by the owner of the account. Check the report, and ask the person how someone else could have got in.', '%d sign-ins or new application passwords were reported in the last 7 days by the owners of the accounts. Check the reports, and ask the people how someone else could have got in.', count( $reports ), 'axle-sessions' ),
					count( $reports )
				),
				sprintf( '<p><a href="%s">%s</a></p>', esc_url( SessionsPage::url() ), esc_html__( 'See the reports', 'axle-sessions' ) )
			);
		}

		if ( null !== $this->account && 'taken' === $this->account->state() ) {
			return $this->result(
				'recommended',
				__( '"Your devices" is not in My Account', 'axle-sessions' ),
				sprintf(
					/* translators: %s: endpoint slug, such as "devices". */
					__( 'Another page or plugin already uses the "%s" address in My Account, so the page was not added. Use the axle_sessions_front_endpoint filter to give it another address, or turn off what uses it.', 'axle-sessions' ),
					Account::slug()
				),
				$actions
			);
		}

		$admin = $this->settings->policy( 'administrator' );
		if ( 0 === $admin['max_sessions'] && 0 === $admin['idle_minutes'] ) {
			return $this->result(
				'recommended',
				__( 'Administrator sessions have no idle timeout or session limit', 'axle-sessions' ),
				__( 'A forgotten administrator login on a shared or lost computer stays signed in until it expires. Set an idle timeout or a session limit for administrators.', 'axle-sessions' ),
				$actions
			);
		}

		if ( RateLimit::behind_proxy() ) {
			return $this->result(
				'recommended',
				__( 'Visitors may share one network address', 'axle-sessions' ),
				__( 'This request reached the site from a private or Cloudflare address, so every visitor may look like they come from the same place. Wrong tries on the "This wasn\'t me" and device list pages are counted per account as well, so nobody is locked out by someone else. To count them per visitor, return the visitor\'s address from your proxy\'s header in the axle_sessions_rate_limit_ip filter.', 'axle-sessions' ),
				$actions
			);
		}

		$totals = $this->sessions->totals();

		return $this->result(
			'good',
			__( 'Login sessions are managed', 'axle-sessions' ),
			sprintf(
				/* translators: 1: number of sessions, such as "3 active sessions", 2: number of users, such as "2 users". */
				__( '%1$s across %2$s. Administrator sessions are limited or time out when idle.', 'axle-sessions' ),
				sprintf(
					/* translators: %s: number of sessions. */
					_n( '%s active session', '%s active sessions', $totals['sessions'], 'axle-sessions' ),
					number_format_i18n( $totals['sessions'] )
				),
				sprintf(
					/* translators: %s: number of users. */
					_n( '%s user', '%s users', $totals['users'], 'axle-sessions' ),
					number_format_i18n( $totals['users'] )
				)
			),
			sprintf( '<p><a href="%s">%s</a></p>', esc_url( SessionsPage::url() ), esc_html__( 'See all sessions', 'axle-sessions' ) )
		);
	}

	/**
	 * Builds a Site Health result.
	 *
	 * @param string $status      good, recommended or critical.
	 * @param string $label       Heading.
	 * @param string $description Explanation.
	 * @param string $actions     Action links HTML.
	 * @return array
	 */
	private function result( string $status, string $label, string $description, string $actions ): array {
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Security', 'axle-sessions' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'actions'     => $actions,
			'test'        => 'axle_sessions',
		);
	}
}
