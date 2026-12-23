<?php
/**
 * The new device email.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions;

defined( 'ABSPATH' ) || exit;

/**
 * Emails a user when they sign in from a browser and network not seen
 * on their account in the last 30 days.
 *
 * Sessions are deleted when they end, so the plugin keeps its own short memory
 * per user: a keyed hash of each browser, system and network (the IPv4 /24 or IPv6 /48),
 * with the browser label and when it was last seen. The IP address itself is not kept.
 * The first login the plugin sees for a user only fills that memory, so turning
 * the email on does not send one to everyone.
 */
final class NewDevice implements Service {

	public const META = 'axle_sessions_devices';

	private const MAX_DEVICES = 50;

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
	 * The "This wasn't me" link.
	 *
	 * @var NotMe|null
	 */
	private ?NotMe $not_me;

	/**
	 * Holds a sign-in from a new device until another session approves it.
	 *
	 * @var Approval|null
	 */
	private ?Approval $approval;

	/**
	 * Sets up the email.
	 *
	 * @param Settings $settings Saved settings.
	 * @param Sessions $sessions Session store.
	 * @param NotMe    $not_me   Makes the "This wasn't me" link. Without it the email has none.
	 * @param Approval $approval Holds a sign-in from a new device until another browser answers. Without it nothing is held.
	 */
	public function __construct( Settings $settings, Sessions $sessions, ?NotMe $not_me = null, ?Approval $approval = null ) {
		$this->settings = $settings;
		$this->sessions = $sessions;
		$this->not_me   = $not_me;
		$this->approval = $approval;
	}

	/**
	 * Adds the hooks.
	 */
	public function register(): void {
		add_action( 'axle_sessions_session_started', array( $this, 'check' ), 10, 2 );
		add_action( 'axle_sessions_device_approved', array( $this, 'remember' ), 10, 2 );
	}

	/**
	 * Remembers the device of a new session and emails the user when it is new.
	 *
	 * @param \WP_User $user    User.
	 * @param array    $session The new session.
	 */
	public function check( \WP_User $user, array $session ): void {
		$email = (bool) $this->settings->get( 'new_device_email' );
		if ( ! $email && ! $this->settings->get( 'approve_device' ) ) {
			return;
		}

		$now     = time();
		$stored  = get_user_meta( $user->ID, self::META, true );
		$first   = ! is_array( $stored );
		$devices = $first ? array() : $this->recent( (array) ( $stored['devices'] ?? array() ), $now );

		if ( $first ) {
			foreach ( $this->sessions->for_user( $user->ID ) as $other_verifier => $other ) {
				// The new sign-in itself says nothing about which devices the account used before.
				if ( $this->sessions->handle( $user->ID, (string) $other_verifier ) === (string) ( $session['handle'] ?? '' ) ) {
					continue;
				}
				$devices[ $this->fingerprint( $other ) ] = array(
					'label' => $this->label( $other ),
					'seen'  => (int) ( $other['last_seen'] ?? $other['login'] ?? $now ),
				);
			}
		}

		$fingerprint = $this->fingerprint( $session );
		// Devices remembered before the network key was coarser were keyed on the full address. They still count.
		$known = isset( $devices[ $fingerprint ] ) || isset( $devices[ $this->fingerprint( $session, true ) ] );

		// A sign-in held for approval is only remembered once it is approved, or a denied one would be known next time.
		$verifier = null === $this->approval || $known ? null : $this->sessions->find( (string) ( $session['handle'] ?? '' ) );
		$held     = null !== $verifier && $this->approval->hold_session( $user, $verifier['verifier'], $session );
		if ( ! $held ) {
			$devices[ $fingerprint ] = array(
				'label' => $this->label( $session ),
				'seen'  => $now,
			);
		}

		uasort(
			$devices,
			static function ( array $a, array $b ): int {
				return $b['seen'] <=> $a['seen'];
			}
		);
		update_user_meta(
			$user->ID,
			self::META,
			array(
				'since'   => $first ? $now : (int) ( $stored['since'] ?? $now ),
				'devices' => array_slice( $devices, 0, $this->max_devices(), true ),
			)
		);

		if ( $known || ( $first && ! $held ) ) {
			return;
		}

		/**
		 * Fires when a user signs in from a browser and network not seen on their account recently.
		 *
		 * @param \WP_User $user    The user.
		 * @param array    $session The new session: expiration, ip, ua, login, last_seen and handle.
		 */
		do_action( 'axle_sessions_new_device_login', $user, $session );

		if ( $email ) {
			$this->send( $user, $session );
		}
	}

	/**
	 * Remembers the device of a sign-in that was held and then approved.
	 *
	 * @param \WP_User $user    User.
	 * @param array    $session The session.
	 */
	public function remember( \WP_User $user, array $session ): void {
		$stored  = get_user_meta( $user->ID, self::META, true );
		$stored  = is_array( $stored ) ? $stored : array();
		$devices = $this->recent( (array) ( $stored['devices'] ?? array() ), time() );

		$devices[ $this->fingerprint( $session ) ] = array(
			'label' => $this->label( $session ),
			'seen'  => time(),
		);
		uasort(
			$devices,
			static function ( array $a, array $b ): int {
				return $b['seen'] <=> $a['seen'];
			}
		);
		update_user_meta(
			$user->ID,
			self::META,
			array(
				'since'   => (int) ( $stored['since'] ?? time() ),
				'devices' => array_slice( $devices, 0, $this->max_devices(), true ),
			)
		);
	}

	/**
	 * The devices remembered for a user, newest first.
	 *
	 * @param int $user_id User ID.
	 * @return array[] Each with label and seen.
	 */
	public function devices( int $user_id ): array {
		$stored = get_user_meta( $user_id, self::META, true );

		return is_array( $stored ) ? array_values( $this->recent( (array) ( $stored['devices'] ?? array() ), time() ) ) : array();
	}

	/**
	 * Forgets every device of a user.
	 *
	 * @param int $user_id User ID.
	 * @return bool Whether there was anything to forget.
	 */
	public function forget( int $user_id ): bool {
		$had = is_array( get_user_meta( $user_id, self::META, true ) );
		delete_user_meta( $user_id, self::META );

		return $had;
	}

	/**
	 * Sends the email.
	 *
	 * @param \WP_User $user    User.
	 * @param array    $session The new session.
	 */
	private function send( \WP_User $user, array $session ): void {
		$site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$ip   = isset( $session['ip'] ) && is_string( $session['ip'] ) && '' !== $session['ip'] ? $session['ip'] : __( 'unknown', 'axle-sessions' );

		$link = null === $this->not_me ? '' : $this->not_me->create_link( $user, $session );
		$note = '' === $link ? '' : "\n\n" . sprintf(
			/* translators: 1: link, 2: number of days the link works. */
			__(
				'If this was not you, open this link. It signs that device out, makes the account choose a new password and tells a site administrator. Nothing happens until you confirm on the page it opens. The link works for %2$d days:
%1$s',
				'axle-sessions'
			),
			$link,
			(int) round( $this->settings->not_me_lifetime() / DAY_IN_SECONDS )
		);

		$email = array(
			'to'      => $user->user_email,
			/* translators: %s: site name. */
			'subject' => sprintf( __( '[%s] New sign-in to your account', 'axle-sessions' ), $site ),
			'message' => sprintf(
				/* translators: 1: user's display name, 2: site name, 3: number of days, 4: browser and system, 5: IP address, 6: date and time, 7: profile URL. */
				__(
					'Hi %1$s,

Someone just signed in to your account on %2$s from a browser or network not seen on your account in the last %3$d days.

Device: %4$s
IP address: %5$s
Time: %6$s

If this was you, there is nothing to do. If it was not, change your password and sign out the sessions you do not recognise on your profile:
%7$s',
					'axle-sessions'
				),
				$user->display_name,
				$site,
				$this->settings->device_days(),
				$this->label( $session ),
				$ip,
				wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) ( $session['login'] ?? time() ) ),
				get_dashboard_url( $user->ID, 'profile.php' ) . '#axle-sessions-sessions'
			) . $note,
			'headers' => array(),
		);

		/**
		 * Filters the new device email. Return false, or an empty `to`, to skip it.
		 *
		 * @param array|false $email   to, subject, message and headers, as wp_mail() takes them.
		 * @param \WP_User    $user    The user.
		 * @param array       $session The new session.
		 */
		$email = apply_filters( 'axle_sessions_new_device_email', $email, $user, $session );
		if ( ! is_array( $email ) || empty( $email['to'] ) ) {
			return;
		}

		// One email per login from a new device, never in bulk.
		wp_mail( $email['to'], (string) ( $email['subject'] ?? '' ), (string) ( $email['message'] ?? '' ), $email['headers'] ?? array() ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_mail_wp_mail
	}

	/**
	 * Keyed hash of a session's browser, system and network.
	 *
	 * The network is the IPv4 /24 or the IPv6 /48, so a phone moving between Wi-Fi and
	 * cellular addresses of one provider, or an address that rotates inside its prefix,
	 * is not a new device every time.
	 *
	 * @param array $session Session data.
	 * @param bool  $legacy  Key on the full address, as before 1.2.1. Only used to recognise devices remembered then.
	 * @return string
	 */
	private function fingerprint( array $session, bool $legacy = false ): string {
		$parsed = UserAgent::parse( isset( $session['ua'] ) && is_string( $session['ua'] ) ? $session['ua'] : '' );
		$ip     = isset( $session['ip'] ) && is_string( $session['ip'] ) ? $session['ip'] : '';
		$net    = $legacy ? $ip : $this->network( $ip );
		$hash   = substr( hash_hmac( 'sha256', strtolower( $parsed['browser'] . '|' . $parsed['os'] ) . '|' . $net, wp_salt( 'auth' ) ), 0, 32 );
		if ( $legacy ) {
			return $hash;
		}

		/**
		 * Filters the fingerprint that decides whether a sign-in comes from a new device.
		 *
		 * Two sign-ins with the same fingerprint are the same device. Return a different value to
		 * be stricter or looser, for example to ignore the network altogether.
		 *
		 * @param string $hash    A 32 character keyed hash of browser, system and network.
		 * @param array  $session The session: ip, ua, login and more.
		 */
		$filtered = (string) apply_filters( 'axle_sessions_device_fingerprint', $hash, $session );

		return '' !== $filtered ? $filtered : $hash;
	}

	/**
	 * The network of an address: the IPv4 /24 or the IPv6 /48, as text.
	 *
	 * @param string $ip IP address.
	 * @return string The input when it is not an address.
	 */
	private function network( string $ip ): string {
		$packed = filter_var( $ip, FILTER_VALIDATE_IP ) ? inet_pton( $ip ) : false;
		if ( false === $packed ) {
			return $ip;
		}

		$size = strlen( $packed );
		$bits = 4 === $size ? 24 : 48;
		/**
		 * Filters how many leading bits of the IP address tell one network from another.
		 *
		 * @param int    $bits Default 24 for IPv4 and 48 for IPv6. Kept between 8 and the full length.
		 * @param string $ip   The address.
		 */
		$bits = max( 8, min( $size * 8, (int) apply_filters( 'axle_sessions_device_network_bits', $bits, $ip ) ) );
		$mask = '';
		for ( $i = 0; $i < $size; $i++ ) {
			$left  = max( 0, min( 8, $bits - $i * 8 ) );
			$mask .= chr( ( 0xFF << ( 8 - $left ) ) & 0xFF );
		}

		return bin2hex( $packed & $mask );
	}

	/**
	 * "Chrome on macOS" for a session.
	 *
	 * @param array $session Session data.
	 * @return string
	 */
	private function label( array $session ): string {
		return UserAgent::parse( isset( $session['ua'] ) && is_string( $session['ua'] ) ? $session['ua'] : '' )['label'];
	}

	/**
	 * Devices seen within the memory window.
	 *
	 * @param array $devices Fingerprint => label and seen.
	 * @param int   $now     Current time.
	 * @return array
	 */
	private function recent( array $devices, int $now ): array {
		$cutoff = $now - $this->settings->device_days() * DAY_IN_SECONDS;

		return array_filter(
			$devices,
			static function ( $device ) use ( $cutoff ): bool {
				return is_array( $device ) && (int) ( $device['seen'] ?? 0 ) >= $cutoff;
			}
		);
	}

	/**
	 * Most devices remembered per user.
	 *
	 * @return int
	 */
	private function max_devices(): int {
		/**
		 * Filters how many browser and network pairs are remembered per user.
		 *
		 * @param int $max Default 50.
		 */
		return max( 1, min( 500, (int) apply_filters( 'axle_sessions_device_limit', self::MAX_DEVICES ) ) );
	}
}
