<?php
/**
 * Puts back a change the journal listed, after showing what will happen.
 *
 * @package AryanX\Axle\Sessions
 */

namespace AryanX\Axle\Sessions;

defined( 'ABSPATH' ) || exit;

/**
 * Previews and applies "Put back" for one listed change.
 *
 * Nothing is put back when the value is not what the session left it as: a later change,
 * by the owner or another administrator, is never overwritten. Each kind of change has its
 * own capability check against the object it touches, never only a global one.
 */
final class PutBack {

	/**
	 * The journal.
	 *
	 * @var Journal
	 */
	private Journal $journal;

	/**
	 * Sets up Put back.
	 *
	 * @param Journal $journal The journal.
	 */
	public function __construct( Journal $journal ) {
		$this->journal = $journal;
	}

	/**
	 * A plain sentence for what an entry changed.
	 *
	 * @param array $entry A journal entry.
	 * @return string
	 */
	public static function describe( array $entry ): string {
		$label = (string) ( $entry['label'] ?? '' );
		$from  = self::show( $entry['before'] ?? null );
		$to    = self::show( $entry['after'] ?? null );

		switch ( (string) $entry['type'] ) {
			case 'email':
				/* translators: 1: user login, 2: old email address, 3: new email address. */
				return sprintf( __( 'Changed the email address of %1$s from %2$s to %3$s', 'axle-sessions' ), $label, $from, $to );
			case 'role':
				/* translators: 1: user login, 2: old roles, 3: new roles. */
				return sprintf( __( 'Changed the role of %1$s from %2$s to %3$s', 'axle-sessions' ), $label, $from, $to );
			case 'user_added':
				/* translators: 1: user login, 2: role. */
				return sprintf( __( 'Added the account %1$s with the role %2$s', 'axle-sessions' ), $label, $to );
			case 'app_password':
				/* translators: %s: name of the application password. */
				return sprintf( __( 'Added the application password "%s"', 'axle-sessions' ), '' !== $label ? $label : __( '(no name)', 'axle-sessions' ) );
			case 'plugin':
				/* translators: %s: plugin file. */
				return sprintf( __( 'Turned on the plugin %s', 'axle-sessions' ), $label );
			case 'option':
				/* translators: 1: setting name, 2: old value, 3: new value. */
				return sprintf( __( 'Changed the setting %1$s from %2$s to %3$s', 'axle-sessions' ), $label, $from, $to );
			case 'two_factor':
				/* translators: %s: user login. */
				return sprintf( __( 'Changed the Two Factor settings of %s', 'axle-sessions' ), $label );
		}

		return $label;
	}

	/**
	 * A value as text.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function show( $value ): string {
		if ( is_array( $value ) ) {
			return $value ? implode( ', ', array_map( 'strval', $value ) ) : __( '(none)', 'axle-sessions' );
		}
		if ( null === $value || '' === $value ) {
			return __( '(empty)', 'axle-sessions' );
		}

		return (string) $value;
	}

	/**
	 * What Put back would do, without doing it.
	 *
	 * @param int    $actor The account whose session made the change.
	 * @param string $id    Entry ID.
	 * @return array{entry: array, ok: bool, reason: string, will: string}|null Null for an unknown entry. `ok` is false with the reason when it cannot be put back.
	 */
	public function preview( int $actor, string $id ): ?array {
		$entry = $this->journal->entry( $actor, $id );
		if ( null === $entry ) {
			return null;
		}

		$result = array(
			'entry'  => $entry,
			'ok'     => false,
			'reason' => '',
			'will'   => '',
		);

		if ( ! empty( $entry['done'] ) ) {
			$result['reason'] = __( 'This change was put back already.', 'axle-sessions' );

			return $result;
		}

		$check = $this->check( $entry );
		if ( '' !== $check['reason'] ) {
			$result['reason'] = $check['reason'];

			return $result;
		}

		$result['ok']   = true;
		$result['will'] = $check['will'];

		return $result;
	}

	/**
	 * Puts a change back.
	 *
	 * @param int    $actor The account whose session made the change.
	 * @param string $id    Entry ID.
	 * @return true|\WP_Error
	 */
	public function apply( int $actor, string $id ) {
		$preview = $this->preview( $actor, $id );
		if ( null === $preview ) {
			return new \WP_Error( 'axle_sessions_putback_missing', __( 'That change is no longer listed.', 'axle-sessions' ) );
		}
		if ( ! $preview['ok'] ) {
			return new \WP_Error( 'axle_sessions_putback_refused', $preview['reason'] );
		}

		$entry = $preview['entry'];
		$done  = Journal::silently(
			function () use ( $entry ): bool {
				return $this->undo( $entry );
			}
		);
		if ( ! $done ) {
			return new \WP_Error( 'axle_sessions_putback_failed', __( 'WordPress could not put this back.', 'axle-sessions' ) );
		}

		$this->journal->mark_done( $actor, $id );

		/**
		 * Fires after a change made by a reported session was put back.
		 *
		 * @param array $entry The change: type, label, before and after.
		 * @param int   $actor The account whose session made it.
		 */
		do_action( 'axle_sessions_change_put_back', $entry, $actor );

		return true;
	}

	/**
	 * Whether the entry can be put back now, and what that would do.
	 *
	 * @param array $entry Journal entry.
	 * @return array{reason: string, will: string}
	 */
	private function check( array $entry ): array {
		$none   = array(
			'reason' => '',
			'will'   => '',
		);
		$denied = array(
			'reason' => __( 'You are not allowed to change this.', 'axle-sessions' ),
			'will'   => '',
		);
		$moved  = array(
			'reason' => __( 'It has changed again since, so it is left alone.', 'axle-sessions' ),
			'will'   => '',
		);
		$user   = (int) ( $entry['user'] ?? 0 );

		/**
		 * Filters whether the current user may put a listed change back, on top of the checks for that kind of change.
		 *
		 * @param bool  $allowed Default true.
		 * @param array $entry   The change.
		 */
		if ( ! apply_filters( 'axle_sessions_can_put_back', true, $entry ) ) {
			return $denied;
		}

		switch ( (string) $entry['type'] ) {
			case 'email':
				$target = get_userdata( $user );
				if ( ! $target || ! current_user_can( 'edit_user', $user ) ) {
					return $target ? $denied : $moved;
				}
				if ( 0 !== strcasecmp( (string) $target->user_email, (string) $entry['after'] ) ) {
					return $moved;
				}
				if ( function_exists( 'email_exists' ) && email_exists( (string) $entry['before'] ) ) {
					return array(
						'reason' => __( 'Another account uses the old address now.', 'axle-sessions' ),
						'will'   => '',
					);
				}

				return array_merge( $none, array( 'will' => sprintf( /* translators: 1: user login, 2: email address. */ __( 'The email address of %1$s goes back to %2$s.', 'axle-sessions' ), $target->user_login, (string) $entry['before'] ) ) );

			case 'role':
				$target = get_userdata( $user );
				if ( ! $target || ! current_user_can( 'promote_user', $user ) ) {
					return $target ? $denied : $moved;
				}
				if ( $this->sorted( (array) $target->roles ) !== $this->sorted( (array) $entry['after'] ) ) {
					return $moved;
				}
				foreach ( (array) $entry['before'] as $role ) {
					if ( ! wp_roles()->is_role( (string) $role ) ) {
						return array(
							'reason' => __( 'The old role no longer exists.', 'axle-sessions' ),
							'will'   => '',
						);
					}
				}
				// Someone who may not hand out a role must not hand it back either.
				if ( ! function_exists( 'get_editable_roles' ) && defined( 'ABSPATH' ) ) {
					require_once ABSPATH . 'wp-admin/includes/user.php';
				}
				$editable = function_exists( 'get_editable_roles' ) ? get_editable_roles() : array();
				foreach ( (array) $entry['before'] as $role ) {
					if ( ! isset( $editable[ (string) $role ] ) ) {
						return array(
							'reason' => __( 'You are not allowed to give that role.', 'axle-sessions' ),
							'will'   => '',
						);
					}
				}

				return array_merge( $none, array( 'will' => sprintf( /* translators: 1: user login, 2: roles. */ __( 'The role of %1$s goes back to %2$s.', 'axle-sessions' ), $target->user_login, self::show( $entry['before'] ) ) ) );

			case 'user_added':
				$target = get_userdata( $user );
				if ( ! $target ) {
					return $moved;
				}
				if ( ! current_user_can( 'delete_user', $user ) || get_current_user_id() === $user ) {
					return $denied;
				}
				$owned = get_posts(
					array(
						'author'      => $user,
						'post_type'   => 'any',
						'post_status' => 'any',
						'numberposts' => 1,
						'fields'      => 'ids',
					)
				);
				if ( $owned ) {
					return array(
						'reason' => __( 'This account has content now, so it is not removed here. Open the account to decide what happens to it.', 'axle-sessions' ),
						'will'   => '',
					);
				}

				return array_merge( $none, array( 'will' => sprintf( /* translators: %s: user login. */ __( 'The account %s is deleted. It has no posts.', 'axle-sessions' ), $target->user_login ) ) );

			case 'app_password':
				if ( ! current_user_can( 'edit_user', $user ) ) {
					return $denied;
				}
				if ( null === AppPasswords::get( $user, (string) $entry['object'] ) ) {
					return array(
						'reason' => __( 'It is gone already.', 'axle-sessions' ),
						'will'   => '',
					);
				}

				$days = AppPasswordVault::days();

				return array_merge(
					$none,
					array(
						'will' => $days > 0
							? sprintf(
								/* translators: %d: number of days. */
								_n( 'The application password is revoked. Apps that use it stop working. You can restore it for %d day.', 'The application password is revoked. Apps that use it stop working. You can restore it for %d days.', $days, 'axle-sessions' ),
								$days
							)
							: __( 'The application password is revoked. Apps that use it stop working.', 'axle-sessions' ),
					)
				);

			case 'plugin':
				$file = (string) $entry['object'];
				if ( ! current_user_can( 'deactivate_plugin', $file ) ) {
					return $denied;
				}
				if ( ! $this->plugin_active( $file, (bool) $entry['network'] ) ) {
					return $moved;
				}

				return array_merge( $none, array( 'will' => sprintf( /* translators: %s: plugin file. */ __( 'The plugin %s is turned off. Its settings stay.', 'axle-sessions' ), $file ) ) );

			case 'option':
				if ( ! current_user_can( 'manage_options' ) ) {
					return $denied;
				}
				$name = (string) $entry['object'];
				if ( ! in_array( $name, Journal::watched_options(), true ) ) {
					return $denied;
				}
				if ( (string) get_option( $name ) !== (string) $entry['after'] ) {
					return $moved;
				}

				return array_merge( $none, array( 'will' => sprintf( /* translators: 1: setting name, 2: value. */ __( 'The setting %1$s goes back to %2$s.', 'axle-sessions' ), $name, self::show( $entry['before'] ) ) ) );

			case 'two_factor':
				$key = (string) $entry['object'];
				if ( ! current_user_can( 'edit_user', $user ) || ! in_array( $key, Journal::watched_meta(), true ) ) {
					return $denied;
				}
				$now = get_user_meta( $user, $key, true );
				if ( $now != $entry['after'] ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Lists compared by content.
					return $moved;
				}

				return array_merge( $none, array( 'will' => __( 'The Two Factor settings of this account go back to how they were.', 'axle-sessions' ) ) );
		}

		return $denied;
	}

	/**
	 * Does the change back. The caller checked everything with check().
	 *
	 * @param array $entry Journal entry.
	 * @return bool
	 */
	private function undo( array $entry ): bool {
		$user = (int) ( $entry['user'] ?? 0 );

		switch ( (string) $entry['type'] ) {
			case 'email':
				$done = wp_update_user(
					array(
						'ID'         => $user,
						'user_email' => (string) $entry['before'],
					)
				);

				return ! $done instanceof \WP_Error;

			case 'role':
				$target = get_userdata( $user );
				$roles  = array_values( array_map( 'strval', (array) $entry['before'] ) );
				if ( ! $target || ! $roles ) {
					return false;
				}
				$target->set_role( (string) array_shift( $roles ) );
				foreach ( $roles as $role ) {
					$target->add_role( $role );
				}

				return true;

			case 'user_added':
				if ( ! function_exists( 'wp_delete_user' ) ) {
					require_once ABSPATH . 'wp-admin/includes/user.php';
				}

				return (bool) wp_delete_user( $user );

			case 'app_password':
				return null !== AppPasswords::revoke_one( $user, (string) $entry['object'], 'put_back' );

			case 'plugin':
				if ( ! function_exists( 'deactivate_plugins' ) ) {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
				}
				deactivate_plugins( (string) $entry['object'], false, (bool) $entry['network'] );

				return ! $this->plugin_active( (string) $entry['object'], (bool) $entry['network'] );

			case 'option':
				// update_option() returns false when the value is the same, which cannot be the case here.
				return (bool) update_option( (string) $entry['object'], (string) $entry['before'] );

			case 'two_factor':
				if ( null === $entry['before'] || '' === $entry['before'] || array() === $entry['before'] ) {
					return (bool) delete_user_meta( $user, (string) $entry['object'] );
				}

				return (bool) update_user_meta( $user, (string) $entry['object'], wp_slash( $entry['before'] ) );
		}

		return false;
	}

	/**
	 * Whether a plugin is active.
	 *
	 * @param string $file    Plugin file.
	 * @param bool   $network Whether to look at the network.
	 * @return bool
	 */
	private function plugin_active( string $file, bool $network ): bool {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		return $network && is_multisite() ? is_plugin_active_for_network( $file ) : is_plugin_active( $file );
	}

	/**
	 * A list of strings in a fixed order, to compare lists.
	 *
	 * @param array $values Values.
	 * @return string[]
	 */
	private function sorted( array $values ): array {
		$values = array_values( array_map( 'strval', $values ) );
		sort( $values );

		return $values;
	}
}
