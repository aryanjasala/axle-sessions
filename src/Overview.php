<?php
/**
 * One account's sessions and sign-ins, as people see them.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions;

defined( 'ABSPATH' ) || exit;

/**
 * The rows behind the profile section, the My Account page and the block, so the three cannot drift apart.
 */
final class Overview {

	/**
	 * Session store.
	 *
	 * @var Sessions
	 */
	private Sessions $sessions;

	/**
	 * Sign-in history.
	 *
	 * @var History
	 */
	private History $history;

	/**
	 * Sets up the rows.
	 *
	 * @param Sessions $sessions Session store.
	 * @param History  $history  Sign-in history.
	 */
	public function __construct( Sessions $sessions, History $history ) {
		$this->sessions = $sessions;
		$this->history  = $history;
	}

	/**
	 * A user's sessions, most recently active first.
	 *
	 * @param int $user_id User ID.
	 * @return array[] Rows of Sessions::describe(), each with "pending": whether it still waits for approval.
	 */
	public function sessions( int $user_id ): array {
		$stored = $this->sessions->for_user( $user_id );
		$rows   = array();
		foreach ( $stored as $verifier => $session ) {
			$rows[] = $this->sessions->describe( $user_id, (string) $verifier, $session )
				+ array( 'pending' => ! empty( $session[ Approval::PENDING ] ) );
		}

		return Sessions::sort( $rows, 'last_seen', 'desc' );
	}

	/**
	 * A user's sign-ins, newest first.
	 *
	 * @param int $user_id User ID.
	 * @param int $limit   Most rows. 0 for all.
	 * @return array[] Rows of History::rows(), or none when history is off.
	 */
	public function history( int $user_id, int $limit ): array {
		return $this->history->enabled() ? $this->history->rows( $user_id, $limit ) : array();
	}

	/**
	 * The device's name for a person.
	 *
	 * @param array $row A session or history row.
	 * @return string
	 */
	public static function device_label( array $row ): string {
		return '' !== (string) ( $row['device'] ?? '' ) ? (string) $row['device'] : __( 'Unknown device', 'axle-sessions' );
	}

	/**
	 * The address for a person.
	 *
	 * @param array $row A session or history row.
	 * @return string
	 */
	public static function ip_label( array $row ): string {
		return '' !== (string) ( $row['ip'] ?? '' ) ? (string) $row['ip'] : __( 'Unknown', 'axle-sessions' );
	}
}
