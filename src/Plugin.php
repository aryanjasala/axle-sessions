<?php
/**
 * Plugin bootstrap.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions;

use AryanX\Axle\Sessions\Admin\ProfileSessions;
use AryanX\Axle\Sessions\Admin\AccountCheckPage;
use AryanX\Axle\Sessions\Admin\SessionsPage;
use AryanX\Axle\Sessions\Admin\SettingsPage;
use AryanX\Axle\Sessions\Admin\Undo;
use AryanX\Axle\Sessions\Admin\UsersColumn;
use AryanX\Axle\Sessions\Admin\FamilyLine;
use AryanX\Axle\Sessions\Cli\Command;
use AryanX\Axle\Sessions\Front\Account;
use AryanX\Axle\Sessions\Front\Block;
use AryanX\Axle\Sessions\Front\Controller;
use AryanX\Axle\Sessions\Front\YourDevices;
use AryanX\Axle\Sessions\Health\SiteHealth;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the services once and registers their hooks.
 */
final class Plugin {

	/**
	 * The running instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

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
	 * The clean-up.
	 *
	 * @var Pruner
	 */
	private Pruner $pruner;

	/**
	 * Holds a sign-in from a new device until another browser approves it.
	 *
	 * @var Approval
	 */
	private Approval $approval;

	/**
	 * Device memory for the new device email.
	 *
	 * @var NewDevice
	 */
	private NewDevice $devices;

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
	 * The "This wasn't me" link.
	 *
	 * @var NotMe
	 */
	private NotMe $not_me;

	/**
	 * "Sign everyone out".
	 *
	 * @var Incident
	 */
	private Incident $incident;

	/**
	 * The way out of a refused login.
	 *
	 * @var DeviceSwap
	 */
	private DeviceSwap $swap;

	/**
	 * Starts the plugin. Runs on `plugins_loaded`.
	 */
	public static function boot(): void {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->register();
		}
	}

	/**
	 * The running instance.
	 *
	 * @return Plugin|null
	 */
	public static function instance(): ?Plugin {
		return self::$instance;
	}

	/**
	 * Builds the shared objects.
	 */
	private function __construct() {
		$this->settings = new Settings();
		$this->sessions = new Sessions( $this->settings );
		$this->history  = new History( $this->settings, $this->sessions );
		$this->pruner   = new Pruner( $this->settings, $this->sessions, $this->history );
		$this->not_me   = new NotMe( $this->settings, $this->sessions );
		$this->approval = new Approval( $this->settings, $this->sessions );
		$this->devices  = new NewDevice( $this->settings, $this->sessions, $this->not_me, $this->approval );
		$this->shared   = new SharedLogins( $this->settings, $this->sessions );
		$this->incident = new Incident( $this->sessions );
		$this->swap     = new DeviceSwap( $this->settings, $this->sessions );
	}

	/**
	 * Sign-in history, for other plugins.
	 *
	 * @return History
	 */
	public function history(): History {
		return $this->history;
	}

	/**
	 * "This wasn't me" reports, for other plugins.
	 *
	 * @return NotMe
	 */
	public function not_me(): NotMe {
		return $this->not_me;
	}

	/**
	 * "Sign everyone out", for other plugins.
	 *
	 * @return Incident
	 */
	public function incident(): Incident {
		return $this->incident;
	}

	/**
	 * The session store, for other plugins.
	 *
	 * @return Sessions
	 */
	public function sessions(): Sessions {
		return $this->sessions;
	}

	/**
	 * Saved settings and per-user policy, for other plugins.
	 *
	 * @return Settings
	 */
	public function settings(): Settings {
		return $this->settings;
	}

	/**
	 * Shared login detection, for other plugins.
	 *
	 * @return SharedLogins
	 */
	public function shared(): SharedLogins {
		return $this->shared;
	}

	/**
	 * Registers the services.
	 */
	private function register(): void {
		( new Upgrade() )->register();

		$journal  = new Journal( $this->sessions );
		$put_back = new PutBack( $journal );
		$preview  = new PolicyPreview( $this->settings, $this->sessions );
		$undo     = new Undo( $journal, $put_back );
		$policies = new SettingsPage( $this->settings, $preview );
		$check    = new AccountCheck( $this->sessions );
		$check_ui = new AccountCheckPage( $check );
		$devices  = new YourDevices( new Overview( $this->sessions, $this->history ), $this->sessions );
		$account  = new Account( $this->settings, $devices );
		$services = array(
			$this->sessions,
			$this->history,
			new LoginNotice( $this->history, $this->sessions ),
			$this->not_me,
			new Activity( $this->settings, $this->sessions ),
			$this->swap,
			new Limits( $this->settings, $this->sessions, $this->swap ),
			$this->approval,
			$this->devices,
			$this->shared,
			$this->pruner,
			new Privacy( $this->settings, $this->sessions, $this->devices, $this->shared, $this->history, $this->not_me, $journal ),
			new ProfileSessions( $this->sessions, $this->shared, $this->history, $this->not_me ),
			$policies,
			( new SessionsPage( $this->settings, $this->sessions, $this->shared, $this->not_me, $this->incident, $policies ) )->with_undo( $undo )->with_check( $check_ui ),
			$check_ui,
			$journal,
			$undo,
			new UsersColumn( $this->sessions ),
			new SiteHealth( $this->settings, $this->sessions, $this->not_me, $account ),
			$account,
			new Block( $devices ),
			new Controller( $this->sessions, $devices ),
			new FamilyLine(),
		);

		foreach ( $services as $service ) {
			$service->register();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'axle-sessions', new Command( $this->settings, $this->sessions, $this->pruner, $this->shared, $this->history, $this->not_me, $this->incident, $journal, $put_back, $preview, $check, $account ) );
		}
	}
}
