// Runs with the real Two Factor plugin from WordPress.org, pinned below. Two Factor 0.17.0
// needs WordPress 7.0, so on the older legs these tests are skipped.
const { test, expect, wp, wpEval, logInAs } = require( './utils' );

const TWO_FACTOR = '0.17.0';
const LOGIN = 'tess';
const PASSWORD = 'e2e-password-123';
const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1';
const FIREFOX = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:128.0) Gecko/20100101 Firefox/128.0';
const CHROME = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.0.0 Safari/537.36';
const DEVICES = '/wp-login.php?action=axle_sessions_devices';

// Captures email instead of sending it.
const MU_PLUGIN = `<?php
add_filter( 'pre_wp_mail', function ( $short, $atts ) {
	$log   = get_option( 'axle_sessions_e2e_2fa_mail', array() );
	$log[] = array( 'to' => $atts['to'], 'subject' => $atts['subject'], 'message' => $atts['message'] );
	update_option( 'axle_sessions_e2e_2fa_mail', $log, false );
	return true;
}, 10, 2 );
`;

const userId = () => Number( wp( 'user', 'get', LOGIN, '--field=ID' ) );
const sessions = () => JSON.parse( wp( 'axle-sessions', 'list', `--user=${ LOGIN }`, '--fields=handle,ua', '--format=json' ) );
const history = () => JSON.parse( wp( 'axle-sessions', 'history', LOGIN, '--fields=device,state,reason', '--format=json' ) );
const mail = () => JSON.parse( wpEval( `echo wp_json_encode( get_option( 'axle_sessions_e2e_2fa_mail', array() ) );` ) );
const swapToken = () => wpEval( `echo (int) is_array( get_user_meta( ${ userId() }, 'axle_sessions_swap', true ) );` );

/**
 * Turns on Two Factor's recovery codes for the account and returns fresh codes. Each works once.
 *
 * @return {string[]} Codes.
 */
function recoveryCodes() {
	return JSON.parse(
		wpEval( `$user = get_user_by( 'login', '${ LOGIN }' );
			update_user_meta( $user->ID, Two_Factor_Core::ENABLED_PROVIDERS_USER_META_KEY, array( 'Two_Factor_Backup_Codes' ) );
			update_user_meta( $user->ID, Two_Factor_Core::PROVIDER_USER_META_KEY, 'Two_Factor_Backup_Codes' );
			echo wp_json_encode( Two_Factor_Backup_Codes::get_instance()->generate_codes( $user ) );` )
	);
}

/**
 * Whether a context is still signed in.
 *
 * @param {import('@playwright/test').Page} page Page of the context.
 * @return {Promise<boolean>}
 */
async function signedIn( page ) {
	await page.goto( '/wp-admin/profile.php' );
	return ! page.url().includes( 'wp-login.php' );
}

/**
 * Expects Two Factor's code prompt, the page a correct password leads to.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function expectCodePrompt( page ) {
	await expect( page.locator( 'form#loginform[name="validate_2fa_form"]' ) ).toBeVisible();
	await expect( page.locator( '#authcode' ) ).toBeVisible();
	expect( page.url() ).not.toContain( 'axle_sessions_devices' );
}

/**
 * Types a recovery code. Two Factor's script sends the form once the code is complete.
 *
 * @param {import('@playwright/test').Page} page Page showing the prompt.
 * @param {string}                           code Recovery code.
 */
async function enterCode( page, code ) {
	await expectCodePrompt( page );
	await Promise.all( [ page.waitForEvent( 'framenavigated', ( frame ) => frame === page.mainFrame() ), page.locator( '#authcode' ).fill( code ) ] );
	await page.waitForLoadState( 'domcontentloaded' );
}

test.describe( 'With the Two Factor plugin', () => {
	const contexts = [];
	let supported = true;
	let codes = [];

	// Enters the password in a new browser, and stops at the page that follows.
	const signIn = async ( browser, userAgent ) => {
		const opened = await logInAs( browser, LOGIN, PASSWORD, { userAgent } );
		contexts.push( opened.context );
		return opened;
	};

	test.beforeAll( () => {
		supported = Number( wp( 'core', 'version' ).split( '.' )[ 0 ] ) >= 7;
		if ( ! supported ) {
			return;
		}
		wp( 'plugin', 'install', 'two-factor', `--version=${ TWO_FACTOR }`, '--force', '--activate' );
		try {
			wp( 'user', 'delete', LOGIN, '--yes' );
		} catch ( error ) {
			// Not there yet.
		}
		wp( 'user', 'create', LOGIN, `${ LOGIN }@example.com`, '--role=administrator', `--user_pass=${ PASSWORD }`, '--display_name=Tess' );
		wpEval( `wp_mkdir_p( WPMU_PLUGIN_DIR ); file_put_contents( WPMU_PLUGIN_DIR . '/axle-sessions-e2e-2fa.php', base64_decode( '${ Buffer.from( MU_PLUGIN ).toString( 'base64' ) }' ) );` );
	} );

	test.beforeEach( () => {
		test.skip( ! supported, `Two Factor ${ TWO_FACTOR } needs WordPress 7.0 or later.` );
		wp( 'option', 'delete', 'axle_sessions_settings' );
		wpEval( `delete_option( 'axle_sessions_e2e_2fa_mail' );
			$id = get_user_by( 'login', '${ LOGIN }' )->ID;
			foreach ( array( 'session_tokens', 'axle_sessions_devices', 'axle_sessions_shared', 'axle_sessions_history', 'axle_sessions_swap' ) as $key ) { delete_user_meta( $id, $key ); }
			global $wpdb; $wpdb->query( "DELETE FROM $wpdb->options WHERE option_name LIKE '%axle_sessions_sw_%'" );` );
		codes = recoveryCodes();
		expect( wpEval( `echo (int) Two_Factor_Core::is_user_using_two_factor( get_user_by( 'login', '${ LOGIN }' )->ID );` ) ).toBe( '1' );
	} );

	test.afterEach( async () => {
		for ( const context of contexts.splice( 0 ) ) {
			await context.close();
		}
	} );

	test.afterAll( () => {
		if ( ! supported ) {
			return;
		}
		wp( 'option', 'delete', 'axle_sessions_settings' );
		wpEval( `@unlink( WPMU_PLUGIN_DIR . '/axle-sessions-e2e-2fa.php' ); delete_option( 'axle_sessions_e2e_2fa_mail' );` );
		wp( 'user', 'delete', LOGIN, '--yes' );
		wp( 'plugin', 'deactivate', 'two-factor' );
		wp( 'plugin', 'delete', 'two-factor' );
	} );

	test( 'refuse mode: a password alone gets the code prompt, never the device list, and the list works after the code', async ( { browser } ) => {
		wp( 'axle-sessions', 'set-policy', 'administrator', '--max-sessions=1' );
		wp( 'axle-sessions', 'settings', '--limit-mode=block' );

		// The owner signs in with the password and a code.
		const owner = await signIn( browser, IPHONE );
		await enterCode( owner.page, codes[ 0 ] );
		await expect( owner.page ).toHaveURL( /wp-admin/ );
		expect( sessions().map( ( s ) => s.ua ) ).toEqual( [ IPHONE ] );

		// Someone with only the password gets Two Factor's prompt, and nothing else.
		const other = await signIn( browser, FIREFOX );
		await expectCodePrompt( other.page );
		const cookies = await other.context.cookies();
		expect( cookies.some( ( c ) => c.name.startsWith( 'axle_sessions_swap_' ) ) ).toBe( false );
		expect( cookies.some( ( c ) => c.name.startsWith( 'wordpress_logged_in_' ) && c.value ) ).toBe( false );
		expect( swapToken() ).toBe( '0' );
		expect( sessions().map( ( s ) => s.ua ) ).toEqual( [ IPHONE ] );
		expect( ( await other.page.goto( DEVICES ) ).status() ).toBe( 403 );
		expect( await signedIn( owner.page ) ).toBe( true );

		// A token made at the password step, as an older version made it, opens nothing and ends nothing.
		const minted = JSON.parse(
			wpEval( `$_SERVER['HTTP_USER_AGENT'] = '${ FIREFOX }';
				$settings = new AryanX\\Axle\\Sessions\\Settings();
				$swap     = new AryanX\\Axle\\Sessions\\DeviceSwap( $settings, new AryanX\\Axle\\Sessions\\Sessions( $settings ) );
				$token    = $swap->issue( get_user_by( 'login', '${ LOGIN }' ), false, '' );
				echo wp_json_encode( array( 'name' => AryanX\\Axle\\Sessions\\DeviceSwap::cookie_name(), 'value' => ${ userId() } . '.' . $token, 'form' => $swap->form_token( $token ) ) );` )
		);
		const url = new URL( other.page.url() );
		await other.context.addCookies( [ { name: minted.name, value: minted.value, domain: url.hostname, path: '/' } ] );
		const refused = await other.context.request.post( DEVICES, {
			form: { axle_sessions_form: minted.form, axle_sessions_nonce: 'x', axle_sessions_handle: sessions()[ 0 ].handle },
			maxRedirects: 0,
		} );
		expect( refused.status() ).toBe( 403 );
		expect( swapToken() ).toBe( '0' );
		expect( sessions().map( ( s ) => s.ua ) ).toEqual( [ IPHONE ] );
		expect( await signedIn( owner.page ) ).toBe( true );

		// The owner on a new computer: password, then the code, then the list.
		const laptop = await signIn( browser, CHROME );
		await enterCode( laptop.page, codes[ 1 ] );
		await expect( laptop.page ).toHaveURL( /action=axle_sessions_devices/ );
		await expect( laptop.page.locator( '#login' ) ).toContainText( 'Safari on iOS' );
		expect( sessions().map( ( s ) => s.ua ) ).toEqual( [ IPHONE ] );

		await laptop.page.getByRole( 'button', { name: 'Sign out this device and sign in here' } ).click();
		await expect( laptop.page ).toHaveURL( /wp-admin/ );
		expect( await signedIn( laptop.page ) ).toBe( true );
		expect( sessions().map( ( s ) => s.ua ) ).toEqual( [ CHROME ] );
		expect( await signedIn( owner.page ) ).toBe( false );
		expect( swapToken() ).toBe( '0' );

		// The history has the two real sessions only.
		const rows = history();
		expect( rows ).toHaveLength( 2 );
		expect( rows.map( ( row ) => row.reason ) ).not.toContain( 'unknown' );
		expect( rows.map( ( row ) => row.reason ) ).toContain( 'other_device' );
	} );

	test( 'evict mode: a password alone signs no one out and sends no email; the code does both', async ( { browser } ) => {
		wp( 'axle-sessions', 'set-policy', 'administrator', '--max-sessions=1' );
		wp( 'axle-sessions', 'settings', '--new-device-email=on' );

		const owner = await signIn( browser, IPHONE );
		await enterCode( owner.page, codes[ 0 ] );
		await expect( owner.page ).toHaveURL( /wp-admin/ );
		// The first device only fills the memory.
		expect( mail() ).toHaveLength( 0 );

		// Password only: the owner stays signed in, no email, no history row.
		const other = await signIn( browser, FIREFOX );
		await expectCodePrompt( other.page );
		expect( sessions().map( ( s ) => s.ua ) ).toEqual( [ IPHONE ] );
		expect( await signedIn( owner.page ) ).toBe( true );
		expect( mail() ).toHaveLength( 0 );
		expect( history() ).toEqual( [ expect.objectContaining( { state: 'active' } ) ] );

		// The owner with the code on a new computer: the old session goes and the email goes out.
		const laptop = await signIn( browser, CHROME );
		await enterCode( laptop.page, codes[ 1 ] );
		await expect( laptop.page ).toHaveURL( /wp-admin/ );
		expect( sessions().map( ( s ) => s.ua ) ).toEqual( [ CHROME ] );
		expect( await signedIn( owner.page ) ).toBe( false );
		const sent = mail();
		expect( sent ).toHaveLength( 1 );
		expect( sent[ 0 ].subject ).toContain( 'New sign-in to your account' );
		expect( sent[ 0 ].message ).toContain( 'Device: Chrome on macOS' );

		const rows = history();
		expect( rows ).toHaveLength( 2 );
		expect( rows.map( ( row ) => row.reason ).sort() ).toEqual( [ '', 'limit' ] );
	} );
} );
