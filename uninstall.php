<?php
/**
 * Removes the settings, device memory, sign-in history, reports, shared login flags and schedule of Axle Sessions, on every site.
 *
 * The `last_seen` time the plugin adds inside core's `session_tokens` user meta
 * is left alone: core ignores it, and it goes away with each session.
 *
 * @package AryanX\Axle\Sessions
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Names the plugin has stored, under its current prefix and the one it had before it was renamed.
 *
 * @return array{options: string[], user_meta: string[], events: string[]}
 */
function axle_sessions_stored_names(): array {
	$options   = array( 'settings', 'prune_cursor', 'history_cursor', 'not_me_events', 'incidents', 'vault_cursor', 'db_version', 'front_flushed' );
	$user_meta = array( 'devices', 'shared', 'history', 'not_me', 'swap', 'hide_steps', 'app_vault', 'journal', 'preview' );
	$events    = array( 'prune' );
	$names     = array(
		'options'   => array(),
		'user_meta' => array(),
		'events'    => array(),
	);

	foreach ( array( 'axle_sessions_', 'user_session_manager_' ) as $prefix ) {
		foreach ( $options as $name ) {
			$names['options'][] = $prefix . $name;
		}
		foreach ( $user_meta as $name ) {
			$names['user_meta'][] = $prefix . $name;
		}
		foreach ( $events as $name ) {
			$names['events'][] = $prefix . $name;
		}
	}

	return $names;
}

/**
 * Removes Axle Sessions data from the current site.
 */
function axle_sessions_uninstall_site(): void {
	$names = axle_sessions_stored_names();

	foreach ( $names['events'] as $hook ) {
		wp_clear_scheduled_hook( $hook );
	}
	foreach ( $names['options'] as $option ) {
		delete_option( $option );
	}

	// The wrong-tries counters and the "Sign everyone out" jobs are transients. They expire on their own, but only
	// without a persistent object cache do they sit in the options table until something reads them.
	global $wpdb;
	$like = array(
		$wpdb->esc_like( '_transient_axle_sessions_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_axle_sessions_' ) . '%',
		$wpdb->esc_like( '_site_transient_axle_sessions_' ) . '%',
		$wpdb->esc_like( '_site_transient_timeout_axle_sessions_' ) . '%',
	);
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall, to remove leftovers that have no API.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $like[0], $like[1], $like[2], $like[3] ) );
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}

if ( is_multisite() ) {
	$axle_sessions_offset = 0;
	do {
		$axle_sessions_sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 100,
				'offset' => $axle_sessions_offset,
			)
		);

		foreach ( $axle_sessions_sites as $axle_sessions_site ) {
			switch_to_blog( $axle_sessions_site );
			axle_sessions_uninstall_site();
			restore_current_blog();
		}

		$axle_sessions_offset += 100;
	} while ( $axle_sessions_sites );

	// Settings are network-wide on multisite, and so are the site transients.
	foreach ( axle_sessions_stored_names()['options'] as $axle_sessions_option ) {
		delete_site_option( $axle_sessions_option );
	}
	global $wpdb;
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall, to remove leftovers that have no API.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s OR meta_key LIKE %s", $wpdb->esc_like( '_site_transient_axle_sessions_' ) . '%', $wpdb->esc_like( '_site_transient_timeout_axle_sessions_' ) . '%' ) );
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
} else {
	axle_sessions_uninstall_site();
}

// Device memory for the new device email, shared login flags, sign-in history, "This wasn't me" links,
// a pending "sign out another device" step, the dismissed "Get started" card, revoked application passwords kept for Undo,
// the list of changes each session made and a policy preview in progress are user meta, shared across a network.
foreach ( axle_sessions_stored_names()['user_meta'] as $axle_sessions_meta_key ) {
	delete_metadata( 'user', 0, $axle_sessions_meta_key, '', true );
}
