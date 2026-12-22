const { test, expect, wp, wpEval } = require( './utils' );

test.describe( 'Uninstall (round 7)', () => {
	test( 'the wrong-tries counters and incident jobs are removed, other transients are not', () => {
		wpEval( `
			set_transient( 'axle_sessions_nm_round7', 3, 900 );
			set_transient( 'axle_sessions_sw_round7', 2, 900 );
			set_site_transient( 'axle_sessions_incident_round7', array( 'a' => 1 ), 3600 );
			set_transient( 'another_plugin_round7', 1, 900 );
		` );

		// The file WordPress runs when the plugin is deleted. Deleting the plugin itself would delete its source here.
		wpEval( `define( 'WP_UNINSTALL_PLUGIN', 'axle-sessions/axle-sessions.php' ); include WP_PLUGIN_DIR . '/axle-sessions/uninstall.php';` );

		const left = wp( 'db', 'query', "SELECT option_name FROM wp_options WHERE option_name LIKE '%axle_sessions_%round7%' OR option_name LIKE '%another_plugin_round7%'", '--skip-column-names' );
		expect( left ).not.toContain( 'axle_sessions' );
		expect( left ).toContain( 'another_plugin_round7' );
	} );
} );
