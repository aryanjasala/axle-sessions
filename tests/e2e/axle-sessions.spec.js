const { test, expect, wp, wpEval, logIn, logInAs, appPasswordClient } = require( './utils' );
const { PASSWORD: ADMIN_PASSWORD } = require( './utils/config' );

const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1';
const FIREFOX = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:128.0) Gecko/20100101 Firefox/128.0';
const CHROME = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.0.0 Safari/537.36';
const ANDROID = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.0.0 Mobile Safari/537.36';

const SESSIONS = '/wp-admin/users.php?page=user-sessions';
const SETTINGS = '/wp-admin/options-general.php?page=axle-sessions';
const PASSWORD = 'e2e-password-123';

// A must-use plugin for the suite: captures email, lets a test force the idle timeout,
// and lets a browser context say which IP address it signs in from (the X-AXLE-SESSIONS-E2E-IP header),
// since every context reaches the Docker site from the same address.
const MU_PLUGIN = `<?php
add_filter( 'wp_is_application_passwords_available', '__return_true' );
if ( ! empty( $_SERVER['HTTP_X_AXLE_SESSIONS_E2E_IP'] ) && filter_var( $_SERVER['HTTP_X_AXLE_SESSIONS_E2E_IP'], FILTER_VALIDATE_IP ) ) {
	$_SERVER['REMOTE_ADDR'] = $_SERVER['HTTP_X_AXLE_SESSIONS_E2E_IP'];
}
add_filter( 'pre_wp_mail', function ( $short, $atts ) {
	$log   = get_option( 'axle_sessions_e2e_mail', array() );
	$log[] = array( 'to' => $atts['to'], 'subject' => $atts['subject'], 'message' => $atts['message'] );
	update_option( 'axle_sessions_e2e_mail', $log, false );
	return true;
}, 10, 2 );
add_filter( 'axle_sessions_idle_timeout', function ( $minutes, $user ) {
	$forced = get_option( 'axle_sessions_e2e_idle', '' );
	// Never the admin: every test shares its session.
	return '' === $forced || 'admin' === $user->user_login ? $minutes : (int) $forced;
}, 10, 2 );
`;

const id = ( login ) => Number( wp( 'user', 'get', login, '--field=ID' ) );
const sessions = ( login ) => JSON.parse( wp( 'axle-sessions', 'list', `--for=${ login }`, '--fields=handle,device,ip,ua,signed_in,last_active,expires', '--format=json' ) );
const raw = ( login ) => JSON.parse( wpEval( `echo wp_json_encode( get_user_meta( ${ id( login ) }, 'session_tokens', true ) ?: new stdClass() );` ) );
const mail = () => JSON.parse( wpEval( `echo wp_json_encode( get_option( 'axle_sessions_e2e_mail', array() ) );` ) );
// The This wasn't me link from the first new device email. Since WordPress 7.2, core also emails the
// user when an application password is created, and that email has a link of its own.
const notMeLink = () => mail().filter( ( sent ) => /New sign-in/.test( sent.subject ) ).map( ( sent ) => sent.message.match( /http\S*axle_sessions_not_me\S*/ ) ).find( Boolean )[ 0 ];
// The link in core's "Application Password Created" email (WordPress 7.2 and later), for a key name.
const keyEmail = ( name ) => mail().find( ( sent ) => /Application Password Created/.test( sent.subject ) && sent.message.includes( `Application password name: ${ name }` ) );
const hasKeyEmail = () => '1' === wpEval( "echo (int) function_exists( 'wp_application_password_created_notification' );" );
// Makes an application password through the REST API from a signed-in screen, as the profile's own form does.
const addKey = ( page, userId, name ) =>
	page.evaluate(
		( [ id, label ] ) => new Promise( ( resolve, reject ) => window.wp.apiRequest( { path: `/wp/v2/users/${ id }/application-passwords`, method: 'POST', data: { name: label } } ).done( resolve ).fail( reject ) ),
		[ userId, name ]
	);
// A field of a form on the page, whatever order WordPress prints its attributes in (7.2 sorts them).
const field = ( page, name ) => page.locator( `input[name="${ name }"]` ).first().getAttribute( 'value' );
const shared = () => JSON.parse( wp( 'axle-sessions', 'shared', '--fields=user,action,sessions,evidence,signed_out', '--format=json' ) );
const flag = ( login ) => JSON.parse( wpEval( `echo wp_json_encode( get_user_meta( ${ id( login ) }, 'axle_sessions_shared', true ) ?: null );` ) );

/**
 * Signs a user in through wp-login.php in a fresh browser context.
 *
 * @param {import('@playwright/test').Browser} browser   Browser.
 * @param {string}                             login     User login.
 * @param {string}                             userAgent User agent for the context.
 * @return {Promise<{context: import('@playwright/test').BrowserContext, page: import('@playwright/test').Page}>}
 */
async function signIn( browser, login, userAgent, ip = '' ) {
	return logInAs( browser, login, PASSWORD, { userAgent, ...( ip ? { extraHTTPHeaders: { 'X-AXLE-SESSIONS-E2E-IP': ip } } : {} ) } );
}

/**
 * Answers the in-place confirm step (.axle-confirm) that a destructive link opens.
 *
 * @param {import('@playwright/test').Page} page  Page.
 * @param {string}                           label Name of the confirming link.
 */
async function confirmInPlace( page, label ) {
	const box = page.locator( '.axle-sessions-confirm-box' );
	await expect( box ).toBeVisible();
	await box.getByRole( 'link', { name: label } ).click();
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

test.describe( 'Axle Sessions', () => {
	const contexts = [];
	const open = async ( ...args ) => {
		const opened = await signIn( ...args );
		contexts.push( opened.context );
		return opened;
	};

	test.beforeAll( () => {
		for ( const [ login, role ] of [ [ 'alice', 'author' ], [ 'bob', 'editor' ], [ 'sam', 'subscriber' ], [ 'carol', 'administrator' ] ] ) {
			try {
				wp( 'user', 'delete', login, '--yes' );
			} catch ( error ) {
				// Not there yet.
			}
			wp( 'user', 'create', login, `${ login }@example.com`, `--role=${ role }`, `--user_pass=${ PASSWORD }`, `--display_name=${ login[ 0 ].toUpperCase() + login.slice( 1 ) }` );
		}
		wpEval( `wp_mkdir_p( WPMU_PLUGIN_DIR ); file_put_contents( WPMU_PLUGIN_DIR . '/axle-sessions-e2e.php', base64_decode( '${ Buffer.from( MU_PLUGIN ).toString( 'base64' ) }' ) );` );
	} );

	test.beforeEach( () => {
		wp( 'option', 'delete', 'axle_sessions_settings' );
		wpEval( `delete_option( 'axle_sessions_e2e_mail' ); delete_option( 'axle_sessions_e2e_idle' );
			foreach ( array( 'alice', 'bob', 'sam', 'carol' ) as $login ) {
				$user = get_user_by( 'login', $login );
				delete_user_meta( $user->ID, 'session_tokens' );
				delete_user_meta( $user->ID, 'axle_sessions_devices' );
				delete_user_meta( $user->ID, 'axle_sessions_shared' );
				delete_user_meta( $user->ID, 'axle_sessions_history' );
				delete_user_meta( $user->ID, 'axle_sessions_not_me' );
				delete_user_meta( $user->ID, 'axle_sessions_swap' );
				delete_user_meta( $user->ID, '_application_passwords' );
				delete_user_meta( $user->ID, 'axle_sessions_app_vault' );
				delete_user_meta( $user->ID, 'axle_sessions_journal' );
			}
			delete_option( 'axle_sessions_not_me_events' ); delete_option( 'axle_sessions_incidents' );
			delete_user_meta( 1, 'axle_sessions_hide_steps' );
			foreach ( array( 'alice', 'bob', 'sam', 'carol' ) as $login ) { wp_set_password( 'e2e-password-123', get_user_by( 'login', $login )->ID ); }
			global $wpdb; $wpdb->query( "DELETE FROM $wpdb->options WHERE option_name LIKE '%axle_sessions_nm_%' OR option_name LIKE '%axle_sessions_sw_%'" );` );
	} );

	test.afterEach( async () => {
		for ( const context of contexts.splice( 0 ) ) {
			await context.close();
		}
	} );

	test.afterAll( () => {
		wp( 'option', 'delete', 'axle_sessions_settings' );
		wpEval( `@unlink( WPMU_PLUGIN_DIR . '/axle-sessions-e2e.php' ); delete_option( 'axle_sessions_e2e_mail' ); delete_option( 'axle_sessions_e2e_idle' );` );
		for ( const login of [ 'alice', 'bob', 'sam', 'carol' ] ) {
			wp( 'user', 'delete', login, '--yes' );
		}
	} );

	test( 'the profile lists every device, and signing one out bounces it to the login screen', async ( { browser } ) => {
		const phone = await open( browser, 'alice', IPHONE );
		const laptop = await open( browser, 'alice', FIREFOX );

		await laptop.page.goto( '/wp-admin/profile.php' );
		const section = laptop.page.locator( '.axle-sessions-sessions' );
		await expect( laptop.page.getByRole( 'heading', { name: 'Your sessions' } ) ).toBeVisible();
		// Core's own "Log Out Everywhere Else" row would be a second control for the same thing.
		await expect( laptop.page.locator( '.user-sessions-wrap' ) ).toBeHidden();
		await expect( section.locator( '.axle-sessions-session' ) ).toHaveCount( 2 );
		const current = section.locator( '.axle-sessions-session.is-current' );
		await expect( current ).toContainText( 'Firefox on Windows' );
		await expect( current ).toContainText( 'This device' );
		await expect( current.getByRole( 'link', { name: 'Sign out' } ) ).toHaveCount( 0 );
		const other = section.locator( '.axle-sessions-session:not(.is-current)' );
		await expect( other ).toContainText( 'Safari on iOS' );
		await expect( other ).toContainText( 'Phone' );

		// Neither the raw tokens nor the stored verifiers ever reach the page.
		const html = await laptop.page.content();
		for ( const verifier of Object.keys( raw( 'alice' ) ) ) {
			expect( html ).not.toContain( verifier );
		}

		await other.getByRole( 'link', { name: 'Sign out' } ).click();
		// It asks in place first, and Cancel changes nothing.
		await expect( laptop.page.locator( '.axle-sessions-confirm-box' ) ).toContainText( 'cannot be undone' );
		await laptop.page.locator( '.axle-sessions-confirm-box' ).getByRole( 'button', { name: 'Cancel' } ).click();
		expect( sessions( 'alice' ) ).toHaveLength( 2 );
		await other.getByRole( 'link', { name: 'Sign out' } ).click();
		await confirmInPlace( laptop.page, 'Sign out this session' );
		await expect( laptop.page.locator( '.axle-sessions-notice' ) ).toContainText( 'Session signed out.' );
		await expect( section.locator( '.axle-sessions-session' ) ).toHaveCount( 1 );

		const left = sessions( 'alice' );
		expect( left ).toHaveLength( 1 );
		expect( left[ 0 ].ua ).toBe( FIREFOX );
		expect( await signedIn( phone.page ) ).toBe( false );
		expect( await signedIn( laptop.page ) ).toBe( true );
	} );

	test( '"Sign out all other sessions" keeps only this one, and "last active" is saved', async ( { browser } ) => {
		const phone = await open( browser, 'alice', IPHONE );
		const tablet = await open( browser, 'alice', ANDROID );
		const laptop = await open( browser, 'alice', CHROME );
		expect( sessions( 'alice' ) ).toHaveLength( 3 );

		// A request after the 5 minute interval saves a new "last active" time.
		wpEval( `$id = get_user_by( 'login', 'alice' )->ID; $all = get_user_meta( $id, 'session_tokens', true );
			foreach ( $all as $k => $s ) { $all[ $k ]['last_seen'] = time() - 600; } update_user_meta( $id, 'session_tokens', $all );` );
		await laptop.page.goto( '/wp-admin/profile.php' );
		const seen = Object.values( raw( 'alice' ) ).map( ( session ) => session.last_seen ).sort();
		expect( Math.floor( Date.now() / 1000 ) - seen[ 2 ] ).toBeLessThan( 60 );
		expect( Math.floor( Date.now() / 1000 ) - seen[ 0 ] ).toBeGreaterThan( 500 );

		await laptop.page.reload();
		await laptop.page.getByRole( 'link', { name: 'Sign out all other sessions' } ).click();
		await confirmInPlace( laptop.page, 'Sign out all other sessions' );
		await expect( laptop.page.locator( '.axle-sessions-notice' ) ).toContainText( 'Signed out 2 other sessions.' );
		expect( sessions( 'alice' ).map( ( s ) => s.ua ) ).toEqual( [ CHROME ] );
		expect( await signedIn( phone.page ) ).toBe( false );
		expect( await signedIn( tablet.page ) ).toBe( false );
	} );

	test( 'Users > Sessions lists everyone, filters, and signs out one session or a whole user', async ( { page, browser } ) => {
		await open( browser, 'alice', IPHONE );
		await open( browser, 'alice', FIREFOX );
		await open( browser, 'bob', CHROME );
		const aliceUrl = `${ SESSIONS }&user_id=${ id( 'alice' ) }`;

		// The Users list counts sessions and links to them.
		await page.goto( '/wp-admin/users.php' );
		const aliceRow = page.locator( 'tr', { has: page.getByRole( 'link', { name: 'alice', exact: true } ) } );
		await aliceRow.locator( '.column-axle_sessions_sessions a' ).click();
		await expect( page.locator( '.axle-sessions-summary' ) ).toContainText( '2 active sessions for 1 user. Showing alice only.' );
		await expect( page.locator( 'tbody .axle-sessions-session' ) ).toHaveCount( 2 );

		await page.goto( SESSIONS );
		await page.locator( '#axle-sessions-role' ).selectOption( 'editor' );
		await page.getByRole( 'button', { name: 'Filter' } ).click();
		await expect( page.locator( 'tbody .axle-sessions-session' ) ).toHaveCount( 1 );
		await expect( page.locator( 'tbody .axle-sessions-session' ) ).toContainText( 'Chrome on macOS' );

		await page.goto( SESSIONS );
		await page.locator( '#axle-sessions-search-search-input' ).fill( 'alice' );
		await page.locator( '#search-submit' ).click();
		await expect( page.locator( 'tbody .axle-sessions-session' ) ).toHaveCount( 2 );

		// Search by IP address prefix.
		const ip = sessions( 'bob' )[ 0 ].ip;
		await page.goto( `${ SESSIONS }&s=${ ip.split( '.' ).slice( 0, 2 ).join( '.' ) }.` );
		await expect( page.locator( 'tbody .axle-sessions-session' ).filter( { hasText: 'bob' } ) ).toHaveCount( 1 );

		const html = await page.content();
		for ( const verifier of [ ...Object.keys( raw( 'alice' ) ), ...Object.keys( raw( 'bob' ) ) ] ) {
			expect( html ).not.toContain( verifier );
		}

		// Row action: one session. Filtered to alice, so the admin's own sessions from earlier runs never push her rows to page 2.
		await page.goto( aliceUrl );
		const iphoneRow = page.locator( 'tbody .axle-sessions-session', { hasText: 'Safari on iOS' } );
		await iphoneRow.hover();
		await iphoneRow.getByRole( 'link', { name: 'Sign out', exact: true } ).click();
		await confirmInPlace( page, 'Sign out this session' );
		await expect( page.locator( '.axle-sessions-notice' ) ).toContainText( 'Session signed out.' );
		expect( sessions( 'alice' ).map( ( s ) => s.ua ) ).toEqual( [ FIREFOX ] );

		// Bulk: sign bob out everywhere, after a confirmation.
		await page.goto( `${ SESSIONS }&user_id=${ id( 'bob' ) }` );
		await page.locator( 'tbody .axle-sessions-session', { hasText: 'bob' } ).locator( 'input[type=checkbox]' ).check();
		await page.locator( '#bulk-action-selector-top' ).selectOption( 'sign_out' );
		await page.locator( '#doaction' ).click();
		await expect( page.getByRole( 'heading', { name: 'Sign out bob everywhere?' } ) ).toBeVisible();
		expect( sessions( 'bob' ) ).toHaveLength( 1 );
		await page.getByRole( 'button', { name: 'Sign out everywhere', exact: true } ).click();
		await expect( page.locator( '.axle-sessions-notice' ) ).toContainText( '1 session signed out.' );
		expect( sessions( 'bob' ) ).toHaveLength( 0 );

		// Row action: a whole user. It asks first, and Cancel changes nothing.
		await page.goto( aliceUrl );
		const aliceSession = page.locator( 'tbody .axle-sessions-session', { hasText: 'alice' } );
		await aliceSession.hover();
		await aliceSession.getByRole( 'link', { name: 'Sign out everywhere' } ).click();
		await expect( page.getByRole( 'heading', { name: 'Sign out alice everywhere?' } ) ).toBeVisible();
		await expect( page.locator( '.axle-sessions-confirm' ) ).toContainText( 'alice is signed in on 1 device.' );
		await page.getByRole( 'link', { name: 'Cancel' } ).click();
		expect( sessions( 'alice' ) ).toHaveLength( 1 );

		await aliceSession.hover();
		await aliceSession.getByRole( 'link', { name: 'Sign out everywhere' } ).click();
		await page.getByRole( 'button', { name: 'Sign out everywhere', exact: true } ).click();
		await expect( page.locator( '.axle-sessions-notice' ) ).toContainText( 'alice was signed out of 1 session.' );
		expect( sessions( 'alice' ) ).toHaveLength( 0 );
	} );

	test( 'signing yourself out everywhere asks, and keeps this browser unless told otherwise', async ( { browser } ) => {
		const phone = await open( browser, 'carol', IPHONE );
		const laptop = await open( browser, 'carol', CHROME );
		const carolUrl = `${ SESSIONS }&user_id=${ id( 'carol' ) }`;

		// The current session has no checkbox and no "Sign out": a list never signs out the browser in use.
		await laptop.page.goto( carolUrl );
		const current = laptop.page.locator( 'tbody .axle-sessions-session.is-current' );
		await expect( current.locator( 'input[type=checkbox]' ) ).toHaveCount( 0 );
		await current.hover();
		await expect( current.getByRole( 'link', { name: 'Sign out', exact: true } ) ).toHaveCount( 0 );

		// On your own row the action is "Sign out everywhere else", and the question says what happens to this browser.
		await current.getByRole( 'link', { name: 'Sign out everywhere else' } ).click();
		await expect( laptop.page.getByRole( 'heading', { name: 'Sign out your other devices?' } ) ).toBeVisible();
		await expect( laptop.page.locator( '.axle-sessions-confirm' ) ).toContainText( 'You are signed in on 2 devices, this browser included.' );
		await expect( laptop.page.getByRole( 'button', { name: 'Sign out everywhere else' } ) ).toHaveClass( /button-primary/ );
		expect( sessions( 'carol' ) ).toHaveLength( 2 );

		await laptop.page.getByRole( 'button', { name: 'Sign out everywhere else' } ).click();
		await expect( laptop.page.locator( '.axle-sessions-notice' ) ).toContainText( 'Signed out 1 other session.' );
		expect( sessions( 'carol' ).map( ( s ) => s.ua ) ).toEqual( [ CHROME ] );
		expect( await signedIn( phone.page ) ).toBe( false );
		expect( await signedIn( laptop.page ) ).toBe( true );

		// "This browser too" ends every session and lands on the login screen, logged out.
		await open( browser, 'carol', FIREFOX );
		await laptop.page.goto( carolUrl );
		await laptop.page.locator( 'tbody .axle-sessions-session.is-current' ).hover();
		await laptop.page.locator( 'tbody .axle-sessions-session.is-current' ).getByRole( 'link', { name: 'Sign out everywhere else' } ).click();
		await laptop.page.getByRole( 'button', { name: 'Sign out everywhere, this browser too' } ).click();
		await expect( laptop.page ).toHaveURL( /wp-login\.php.*loggedout=true/ );
		expect( sessions( 'carol' ) ).toHaveLength( 0 );
		expect( await signedIn( laptop.page ) ).toBe( false );
	} );

	test( 'signing someone out from their profile asks first, and the counts use the site number format', async ( { page, browser } ) => {
		await open( browser, 'alice', IPHONE );
		await open( browser, 'alice', FIREFOX );

		await page.goto( `/wp-admin/user-edit.php?user_id=${ id( 'alice' ) }` );
		await expect( page.locator( '.user-sessions-wrap' ) ).toBeHidden();
		await page.locator( '.axle-sessions-profile' ).getByRole( 'link', { name: 'Sign out everywhere' } ).click();
		await expect( page.locator( '.axle-sessions-confirm' ) ).toContainText( 'alice is signed in on 2 devices.' );
		expect( sessions( 'alice' ) ).toHaveLength( 2 );
		await page.locator( '.axle-sessions-confirm' ).getByRole( 'link', { name: 'Sign out everywhere' } ).click();
		await expect( page.locator( '.axle-sessions-notice' ) ).toContainText( 'alice was signed out of 2 sessions.' );
		expect( sessions( 'alice' ) ).toHaveLength( 0 );

		// 1,001 sessions read "1,001", like the pagination next to them.
		wpEval( `$id = get_user_by( 'login', 'bob' )->ID; $all = array();
			for ( $i = 0; $i < 1001; $i++ ) { $all[ hash( 'sha256', "axle-sessions-e2e-$i" ) ] = array( 'expiration' => time() + 3600, 'ip' => '203.0.113.9', 'ua' => 'curl/8', 'login' => time() - 60 ); }
			update_user_meta( $id, 'session_tokens', $all );` );
		await page.goto( `${ SESSIONS }&user_id=${ id( 'bob' ) }` );
		await expect( page.locator( '.axle-sessions-summary' ) ).toContainText( '1,001 active sessions for 1 user.' );
	} );

	test( 'the screens fit a phone without sideways scrolling', async ( { browser } ) => {
		const phone = await open( browser, 'carol', IPHONE );
		await open( browser, 'carol', FIREFOX );
		await phone.page.setViewportSize( { width: 375, height: 800 } );
		for ( const url of [ SETTINGS, '/wp-admin/profile.php', `${ SESSIONS }&axle_sessions_incident=1`, `/wp-admin/user-edit.php?user_id=${ id( 'carol' ) }#axle-sessions-history`, `${ SESSIONS }&user_id=${ id( 'carol' ) }` ] ) {
			await phone.page.goto( url );
			expect( await phone.page.evaluate( () => document.documentElement.scrollWidth ), url ).toBeLessThanOrEqual( 375 );
		}
		// One "Show more details" toggle per row, as on core's lists.
		const row = phone.page.locator( 'tbody .axle-sessions-session:not(.is-current)' );
		await expect( row.locator( '.toggle-row' ) ).toHaveCount( 1 );
		await row.locator( '.toggle-row' ).click();
		await expect( row.getByRole( 'link', { name: 'Sign out everywhere else' } ) ).toBeVisible();
	} );

	test( 'a role limit of one signs out the older session', async ( { page, browser } ) => {
		await page.goto( SETTINGS );
		await page.locator( '#axle-sessions-author-max_sessions' ).fill( '1' );
		await page.getByRole( 'button', { name: 'Save settings' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Settings saved.' );
		expect( JSON.parse( wp( 'option', 'get', 'axle_sessions_settings', '--format=json' ) ).policies.author.max_sessions ).toBe( 1 );

		const first = await open( browser, 'alice', IPHONE );
		const second = await open( browser, 'alice', FIREFOX );

		expect( sessions( 'alice' ).map( ( s ) => s.ua ) ).toEqual( [ FIREFOX ] );
		expect( await signedIn( first.page ) ).toBe( false );
		expect( await signedIn( second.page ) ).toBe( true );

		// Other roles are not limited.
		await open( browser, 'bob', IPHONE );
		await open( browser, 'bob', FIREFOX );
		expect( sessions( 'bob' ) ).toHaveLength( 2 );
	} );

	test( 'block mode refuses the new login with a clear message', async ( { browser } ) => {
		wp( 'axle-sessions', 'set-policy', 'author', '--max-sessions=1' );
		wp( 'axle-sessions', 'settings', '--limit-mode=block', '--device-swap=off' );

		const first = await open( browser, 'alice', IPHONE );
		const second = await open( browser, 'alice', FIREFOX );

		await expect( second.page.locator( '#login_error' ) ).toContainText( 'This account can be signed in on 1 device at a time. It already has 1 active session.' );
		expect( sessions( 'alice' ).map( ( s ) => s.ua ) ).toEqual( [ IPHONE ] );
		expect( await signedIn( first.page ) ).toBe( true );
	} );

	test( 'an idle session is signed out on its next request, and by the clean-up', async ( { browser } ) => {
		const phone = await open( browser, 'alice', IPHONE );
		await open( browser, 'alice', FIREFOX );
		wpEval( `update_option( 'axle_sessions_e2e_idle', 1 );` );

		// Both sessions were last active two minutes ago.
		wpEval( `$id = get_user_by( 'login', 'alice' )->ID; $all = get_user_meta( $id, 'session_tokens', true );
			foreach ( $all as $k => $s ) { $all[ $k ]['last_seen'] = time() - 120; } update_user_meta( $id, 'session_tokens', $all );` );

		expect( await signedIn( phone.page ) ).toBe( false );
		expect( sessions( 'alice' ).map( ( s ) => s.ua ) ).toEqual( [ FIREFOX ] );

		expect( wp( 'axle-sessions', 'prune' ) ).toContain( 'Removed 0 expired and 1 idle sessions' );
		expect( sessions( 'alice' ) ).toHaveLength( 0 );
	} );

	test( 'session length follows the role', async ( { page, browser } ) => {
		await page.goto( SETTINGS );
		await page.locator( '#axle-sessions-author-lifetime_hours' ).fill( '1' );
		await page.getByRole( 'button', { name: 'Save settings' } ).click();
		await expect( page.locator( '.notice-success' ) ).toBeVisible();

		await open( browser, 'alice', CHROME );
		await open( browser, 'bob', CHROME );

		const alice = Object.values( raw( 'alice' ) )[ 0 ];
		expect( alice.expiration - alice.login ).toBe( 3600 );
		const bob = Object.values( raw( 'bob' ) )[ 0 ];
		expect( bob.expiration - bob.login ).toBe( 2 * 86400 );
	} );

	test( 'the new device email goes out for a new browser only, and IPs can be shortened', async ( { page, browser } ) => {
		await page.goto( SETTINGS );
		await expect( page ).toHaveURL( /tab=policies/ );
		await page.getByLabel( 'Email users when they sign in from a new browser or network' ).check();
		await page.getByLabel( 'Store shortened IP addresses (the last part set to zero)' ).check();
		await page.getByRole( 'button', { name: 'Save settings' } ).click();
		await expect( page.locator( '.notice-success' ) ).toBeVisible();

		// The first login only fills the memory.
		await open( browser, 'alice', CHROME );
		expect( mail() ).toHaveLength( 0 );

		await open( browser, 'alice', IPHONE );
		const sent = mail();
		expect( sent ).toHaveLength( 1 );
		expect( sent[ 0 ].to ).toBe( 'alice@example.com' );
		expect( sent[ 0 ].subject ).toContain( 'New sign-in to your account' );
		expect( sent[ 0 ].message ).toContain( 'Device: Safari on iOS' );

		// Same browser and network again: no email.
		await open( browser, 'alice', CHROME );
		expect( mail() ).toHaveLength( 1 );

		const remembered = JSON.parse( wpEval( `echo wp_json_encode( get_user_meta( get_user_by( 'login', 'alice' )->ID, 'axle_sessions_devices', true ) );` ) );
		expect( Object.keys( remembered.devices ) ).toHaveLength( 2 );
		expect( JSON.stringify( remembered ) ).not.toContain( sessions( 'alice' )[ 0 ].ip );

		for ( const session of sessions( 'alice' ) ) {
			expect( session.ip ).toMatch( /\.0$|::$/ );
		}
	} );

	test( 'the privacy tools export sessions, and erasing signs the user out everywhere', async ( { browser } ) => {
		const phone = await open( browser, 'alice', IPHONE );
		await open( browser, 'alice', FIREFOX );

		const privacy = ( tool ) =>
			JSON.parse(
				wpEval( `
					$tools = apply_filters( 'wp_privacy_personal_data_${ tool }s', array() );
					echo wp_json_encode( call_user_func( $tools['axle-sessions']['callback'], 'alice@example.com', 1 ) );
				` )
			);

		const exported = privacy( 'exporter' );
		const sessionItems = exported.data.filter( ( item ) => item.group_id === 'axle-sessions-sessions' );
		expect( sessionItems ).toHaveLength( 2 );
		const devices = sessionItems.map( ( item ) => item.data.find( ( field ) => field.name === 'Device' ).value ).sort();
		expect( devices ).toEqual( [ 'Firefox on Windows', 'Safari on iOS' ] );

		expect( privacy( 'eraser' ) ).toMatchObject( { items_removed: true, done: true, messages: [ 'Signed the user out of 2 sessions.' ] } );
		expect( sessions( 'alice' ) ).toHaveLength( 0 );
		expect( await signedIn( phone.page ) ).toBe( false );
	} );

	test( 'Site Health recommends a policy for administrators', async ( { page } ) => {
		await page.goto( '/wp-admin/site-health.php' );
		await expect( page.getByText( 'Administrator sessions have no idle timeout or session limit' ) ).toBeVisible( { timeout: 30_000 } );

		wp( 'axle-sessions', 'set-policy', 'administrator', '--idle-minutes=600' );
		await page.goto( '/wp-admin/site-health.php' );
		await page.getByRole( 'button', { name: 'Passed tests' } ).click();
		await expect( page.getByText( 'Login sessions are managed' ) ).toBeVisible( { timeout: 30_000 } );
	} );

	test( 'WP-CLI lists, signs out and changes policies', async ( { browser } ) => {
		await open( browser, 'alice', IPHONE );
		await open( browser, 'alice', FIREFOX );
		await open( browser, 'bob', CHROME );

		const listed = sessions( 'alice' );
		expect( listed.map( ( s ) => s.device ).sort() ).toEqual( [ 'Firefox on Windows', 'Safari on iOS' ] );
		expect( listed[ 0 ].handle ).toMatch( /^\d+-[0-9a-f]{24}$/ );

		expect( wp( 'axle-sessions', 'revoke', listed[ 0 ].handle ) ).toContain( 'Signed out 1 session.' );
		expect( sessions( 'alice' ) ).toHaveLength( 1 );
		expect( () => wp( 'axle-sessions', 'revoke', listed[ 0 ].handle ) ).toThrow( /No session was signed out/ );

		expect( wp( 'axle-sessions', 'sign-out', 'bob@example.com' ) ).toContain( 'out of 1 session.' );
		expect( sessions( 'bob' ) ).toHaveLength( 0 );

		wp( 'axle-sessions', 'set-policy', 'editor', '--max-sessions=3', '--idle-minutes=45', '--lifetime-hours=8', '--remember-hours=72' );
		const editor = JSON.parse( wp( 'axle-sessions', 'policies', '--format=json' ) ).find( ( row ) => row.role === 'editor' );
		expect( editor ).toEqual( { role: 'editor', max_sessions: 3, idle_minutes: 45, lifetime_hours: 8, remember_hours: 72, shared: 'flag' } );

		wp( 'axle-sessions', 'settings', '--limit-mode=block', '--mask-ip=on' );
		expect( JSON.parse( wp( 'axle-sessions', 'settings', '--format=json' ) ) ).toMatchObject( { limit_mode: 'block', mask_ip: true, new_device_email: false } );
	} );

	test( 'two computers on different networks at once flag the account, with the reasons on both screens', async ( { page, browser } ) => {
		const windows = await open( browser, 'alice', FIREFOX, '192.0.2.10' );
		await open( browser, 'alice', CHROME, '198.51.100.20' );

		// Stored once, with the evidence and a copy of the sessions behind it.
		const stored = flag( 'alice' );
		expect( stored.action ).toBe( 'flag' );
		expect( stored.evidence.map( ( e ) => e.type ) ).toEqual( [ 'same_type' ] );
		expect( Object.values( stored.sessions ).map( ( s ) => s.ip ).sort() ).toEqual( [ '192.0.2.10', '198.51.100.20' ] );
		expect( shared() ).toEqual( [ { user: 'alice', action: 'flag', sessions: 2, evidence: '2 computers on different networks were used at the same time.', signed_out: 0 } ] );
		// Just a flag: nobody is emailed or signed out on a guess.
		expect( mail() ).toHaveLength( 0 );
		expect( sessions( 'alice' ) ).toHaveLength( 2 );

		// Her own profile says so, and marks both sessions.
		await windows.page.goto( '/wp-admin/profile.php' );
		const box = windows.page.locator( '.axle-sessions-shared' );
		await expect( box ).toContainText( 'This account looks shared by more than one person.' );
		await expect( box ).toContainText( '2 computers on different networks were used at the same time.' );
		await expect( box ).toContainText( 'Firefox on Windows, 192.0.2.10, last active' );
		await expect( box ).toContainText( 'Chrome on macOS, 198.51.100.20, last active' );
		await expect( box ).toContainText( 'Nothing was blocked.' );
		await expect( windows.page.locator( '.axle-sessions-sessions .axle-sessions-badge-shared' ) ).toHaveCount( 2 );

		// Users > Sessions: a "Possibly shared" view, the badges, and the reasons for one user.
		await page.goto( SESSIONS );
		await page.locator( '.subsubsub' ).getByRole( 'link', { name: /Possibly shared/ } ).click();
		await expect( page.locator( '.subsubsub .current' ) ).toContainText( 'Possibly shared (1)' );
		await expect( page.locator( 'tbody .axle-sessions-session' ) ).toHaveCount( 2 );
		await expect( page.locator( 'tbody .axle-sessions-session .axle-sessions-badge-shared' ) ).toHaveCount( 2 );
		const row = page.locator( 'tbody .axle-sessions-session' ).first();
		await row.hover();
		await row.getByRole( 'link', { name: 'Only this user' } ).click();
		await expect( page.locator( '.axle-sessions-shared' ) ).toContainText( '2 computers on different networks were used at the same time.' );
	} );

	test( 'a phone and a laptop on two networks are one person, not a shared account', async ( { page, browser } ) => {
		await open( browser, 'alice', CHROME, '192.0.2.10' );
		await open( browser, 'alice', IPHONE, '198.51.100.20' );

		expect( flag( 'alice' ) ).toBeNull();
		expect( shared() ).toEqual( [] );
		await page.goto( SESSIONS );
		await expect( page.locator( '.subsubsub' ) ).toHaveCount( 0 );
	} );

	test( '"Badge and email" emails the user and the administrator, once per new session', async ( { page, browser } ) => {
		await page.goto( SETTINGS );
		await page.getByLabel( 'Author: Account looks shared' ).selectOption( 'notify' );
		await page.getByRole( 'button', { name: 'Save settings' } ).click();
		await expect( page.locator( '.notice-success' ) ).toBeVisible();
		expect( JSON.parse( wp( 'option', 'get', 'axle_sessions_settings', '--format=json' ) ).shared.author ).toBe( 'notify' );
		await expect( page.getByLabel( 'Author: Account looks shared' ) ).toHaveValue( 'notify' );

		const windows = await open( browser, 'alice', FIREFOX, '192.0.2.10' );
		await open( browser, 'alice', CHROME, '198.51.100.20' );

		const sent = mail();
		expect( sent.map( ( m ) => m.to ) ).toEqual( [ 'alice@example.com', 'admin@example.com' ] );
		expect( sent[ 0 ].subject ).toContain( 'Your account was used from several places at once' );
		expect( sent[ 0 ].message ).toContain( '- 2 computers on different networks were used at the same time.' );
		expect( sent[ 1 ].subject ).toContain( 'The account alice may be shared' );
		expect( sent[ 1 ].message ).toContain( `user_id=${ id( 'alice' ) }` );
		expect( flag( 'alice' ).action ).toBe( 'notify' );

		// More activity from the same sessions sends nothing new.
		wpEval( `$id = get_user_by( 'login', 'alice' )->ID; $all = get_user_meta( $id, 'session_tokens', true );
			foreach ( $all as $k => $s ) { $all[ $k ]['last_seen'] = time() - 400; } update_user_meta( $id, 'session_tokens', $all );` );
		await windows.page.goto( '/wp-admin/profile.php' );
		expect( mail() ).toHaveLength( 2 );
		expect( sessions( 'alice' ) ).toHaveLength( 2 );
	} );

	test( '"Keep only the newest session" signs out the rest, and "Do not check" leaves an account alone', async ( { browser } ) => {
		wp( 'axle-sessions', 'set-policy', 'author', '--shared=sign_out_others' );
		wp( 'axle-sessions', 'set-policy', 'editor', '--shared=off' );
		expect( JSON.parse( wp( 'axle-sessions', 'policies', '--format=json' ) ).find( ( r ) => r.role === 'author' ).shared ).toBe( 'sign_out_others' );

		const first = await open( browser, 'alice', FIREFOX, '192.0.2.10' );
		const second = await open( browser, 'alice', CHROME, '198.51.100.20' );

		expect( sessions( 'alice' ).map( ( s ) => s.ua ) ).toEqual( [ CHROME ] );
		expect( await signedIn( first.page ) ).toBe( false );
		expect( await signedIn( second.page ) ).toBe( true );
		expect( shared() ).toEqual( [ expect.objectContaining( { user: 'alice', action: 'sign_out_others', signed_out: 1 } ) ] );
		await second.page.goto( '/wp-admin/profile.php' );
		await expect( second.page.locator( '.axle-sessions-shared' ) ).toContainText( '1 session was signed out. The newest one was kept.' );

		// An editor account meant to be shared, such as a kiosk, is never checked.
		await open( browser, 'bob', FIREFOX, '192.0.2.10' );
		await open( browser, 'bob', CHROME, '198.51.100.20' );
		expect( flag( 'bob' ) ).toBeNull();
		expect( sessions( 'bob' ) ).toHaveLength( 2 );
	} );

	test( 'erasing personal data drops the flag too', async ( { browser } ) => {
		await open( browser, 'alice', FIREFOX, '192.0.2.10' );
		await open( browser, 'alice', CHROME, '198.51.100.20' );
		expect( flag( 'alice' ) ).not.toBeNull();

		const exported = JSON.parse(
			wpEval( `$tools = apply_filters( 'wp_privacy_personal_data_exporters', array() );
				echo wp_json_encode( call_user_func( $tools['axle-sessions']['callback'], 'alice@example.com', 1 ) );` )
		);
		expect( exported.data.filter( ( item ) => item.group_id === 'axle-sessions-shared' ) ).toHaveLength( 2 );

		wpEval( `$tools = apply_filters( 'wp_privacy_personal_data_erasers', array() );
			call_user_func( $tools['axle-sessions']['callback'], 'alice@example.com', 1 );` );
		expect( flag( 'alice' ) ).toBeNull();
		expect( shared() ).toEqual( [] );
	} );
	test( '"This wasn\'t me": the email link signs the account out, retires the password and tells the administrator', async ( { page, browser } ) => {
		wp( 'axle-sessions', 'settings', '--new-device-email=on' );
		await open( browser, 'alice', CHROME );
		await open( browser, 'alice', IPHONE, '198.51.100.20' );
		const sent = mail();
		expect( sent ).toHaveLength( 1 );
		expect( sent[ 0 ].message ).toContain( 'Nothing happens until you confirm' );
		const link = sent[ 0 ].message.match( /http\S*axle_sessions_not_me\S*/ )[ 0 ];

		// Opening the link, as a mail scanner does, shows a page and changes nothing. No login is needed.
		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		contexts.push( visitor );
		const tab = await visitor.newPage();
		const response = await tab.goto( link );
		expect( response.status() ).toBe( 200 );
		await expect( tab.getByRole( 'button', { name: 'This wasn\'t me, secure the account' } ) ).toBeVisible();
		await expect( tab.locator( 'body' ) ).toContainText( 'Safari on iOS' );
		await expect( tab.locator( 'body' ) ).not.toContainText( 'alice' );
		expect( sessions( 'alice' ) ).toHaveLength( 2 );
		expect( mail() ).toHaveLength( 1 );

		// The right key without the page's WordPress nonce changes nothing and shows the page again.
		const noNonce = await tab.context().request.post( link, { form: { axle_sessions_key: new URL( link ).searchParams.get( 'axle_sessions_key' ), axle_sessions_confirm: '1' } } );
		expect( await noNonce.text() ).toContain( 'open for too long' );
		expect( sessions( 'alice' ) ).toHaveLength( 2 );

		await tab.getByRole( 'button', { name: 'This wasn\'t me, secure the account' } ).click();
		await expect( tab.locator( 'body' ) ).toContainText( 'Done. We signed the account out' );
		expect( sessions( 'alice' ) ).toHaveLength( 0 );

		// The old password no longer works.
		const refused = await logInAs( browser, 'alice', PASSWORD );
		contexts.push( refused.context );
		await expect( refused.page.locator( '#login_error' ) ).toBeVisible();

		// A reset link went to the account, and the site administrator was told.
		const all = mail();
		expect( all ).toHaveLength( 3 );
		expect( all[ 1 ].to ).toBe( 'alice@example.com' );
		expect( all[ 1 ].message ).toMatch( /wp-login\.php\?action=rp&key=\S+&login=alice/ );
		const adminEmail = wpEval( "echo get_option( 'admin_email' );" );
		expect( [].concat( all[ 2 ].to ) ).toEqual( [ adminEmail ] );
		expect( all[ 2 ].message ).toContain( 'alice' );

		// Single use, and a wrong key looks exactly the same.
		const again = await tab.goto( link );
		expect( again.status() ).toBe( 404 );
		await expect( tab.locator( 'body' ) ).toContainText( 'This link has expired, or it has already been used' );
		const wrong = await tab.goto( link.replace( /axle_sessions_key=(\d+)\.[0-9a-f]+/, 'axle_sessions_key=$1.' + 'a'.repeat( 48 ) ) );
		expect( wrong.status() ).toBe( 404 );
		await expect( tab.locator( 'body' ) ).toContainText( 'This link has expired, or it has already been used' );

		// The event shows on the profile, on Users > Sessions, in WP-CLI and in the history.
		await page.goto( `/wp-admin/user-edit.php?user_id=${ id( 'alice' ) }` );
		await expect( page.locator( '.axle-sessions-report' ) ).toContainText( 'This wasn\'t me' );
		await expect( page.locator( '.axle-sessions-report' ) ).toContainText( 'Safari on iOS' );
		await expect( page.locator( '.axle-sessions-history-row' ).first() ).toContainText( 'Reported as "This wasn\'t me"' );
		await page.goto( SESSIONS );
		await expect( page.locator( '.axle-sessions-reports' ) ).toContainText( 'alice' );
		const reports = JSON.parse( wp( 'axle-sessions', 'reports', '--format=json' ) );
		expect( reports ).toHaveLength( 1 );
		expect( reports[ 0 ] ).toMatchObject( { user: 'alice', device: 'Safari on iOS', scope: 'all', ended: 2 } );
		const history = JSON.parse( wp( 'axle-sessions', 'history', 'alice', '--format=json' ) );
		expect( history.map( ( row ) => row.reason ) ).toEqual( [ 'not_me', 'not_me' ] );
	} );

	test( '"This wasn\'t me" can be limited to one session, turned off, and rate limited', async ( { request, browser } ) => {
		wp( 'axle-sessions', 'settings', '--new-device-email=on', '--not-me-scope=session' );
		await open( browser, 'alice', CHROME );
		await open( browser, 'alice', IPHONE, '198.51.100.20' );
		const link = notMeLink();
		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		contexts.push( visitor );
		const tab = await visitor.newPage();
		await tab.goto( link );
		await tab.getByRole( 'button', { name: 'This wasn\'t me, secure the account' } ).click();
		// Only the reported session counts as reported. The new password ends the other one too, so it is gone from the list.
		expect( sessions( 'alice' ) ).toEqual( [] );
		const ended = JSON.parse( wp( 'axle-sessions', 'history', 'alice', '--fields=device,reason', '--format=json' ) );
		expect( ended.find( ( row ) => row.device === 'Safari on iOS' ).reason ).toBe( 'not_me' );
		expect( ended.find( ( row ) => row.device === 'Chrome on macOS' ).reason ).toBe( 'password' );
		expect( JSON.parse( wp( 'axle-sessions', 'reports', '--format=json' ) )[ 0 ] ).toMatchObject( { scope: 'session', ended: 2 } );

		// Off: no link in new emails, and a link already sent stops working.
		wp( 'axle-sessions', 'settings', '--not-me=off', '--not-me-scope=all' );
		await open( browser, 'alice', FIREFOX, '198.51.100.30' );
		expect( mail().pop().message ).not.toContain( 'axle_sessions_not_me' );

		// Too many wrong keys from one address slow down.
		const bad = '/wp-login.php?action=axle_sessions_not_me&axle_sessions_key=' + id( 'alice' ) + '.' + 'b'.repeat( 48 );
		for ( let i = 0; i < 10; i++ ) {
			expect( ( await request.get( bad ) ).status() ).toBe( 404 );
		}
		expect( ( await request.get( bad ) ).status() ).toBe( 429 );
	} );

	test( '"This wasn\'t me" never sends the reset link to an address changed after the alert', async ( { browser } ) => {
		wp( 'axle-sessions', 'settings', '--new-device-email=on' );
		await open( browser, 'alice', CHROME );
		await open( browser, 'alice', IPHONE, '198.51.100.20' );
		const link = notMeLink();
		try {
			wp( 'user', 'update', 'alice', '--user_email=alice-new@example.net', '--skip-email' );
			const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
			contexts.push( visitor );
			const tab = await visitor.newPage();
			await tab.goto( link );
			await tab.getByRole( 'button', { name: 'This wasn\'t me, secure the account' } ).click();
			await expect( tab.locator( '#login' ) ).toContainText( 'we did not send a reset link to it' );

			// Signed out and the password retired all the same.
			expect( sessions( 'alice' ) ).toHaveLength( 0 );
			// No reset link anywhere, and the administrators get both addresses.
			const sent = mail();
			expect( sent.filter( ( m ) => /action=rp&/.test( m.message ) ) ).toHaveLength( 0 );
			expect( sent.pop().message ).toContain( 'it was alice@example.com and is now alice-new@example.net' );
			expect( JSON.parse( wp( 'axle-sessions', 'reports', '--format=json' ) )[ 0 ] ).toMatchObject( { ended: 2 } );
		} finally {
			wp( 'user', 'update', 'alice', '--user_email=alice@example.com', '--skip-email' );
		}
	} );

	test( 'a new password ends the sessions made with the old one, says so on their login screen, and keeps yours', async ( { browser } ) => {
		const NEW_PASSWORD = 'e2e-Changed-Passw0rd-1';
		const STRONG_PASSWORD = 'e2e-Str0nger-Passw0rd-2!';
		// An administrator without Two Factor, one session at a time, refused when over.
		wp( 'axle-sessions', 'set-policy', 'administrator', '--max-sessions=1' );
		wp( 'axle-sessions', 'settings', '--limit-mode=block' );
		const laptop = await open( browser, 'carol', IPHONE );
		expect( sessions( 'carol' ) ).toHaveLength( 1 );

		try {
			// The password is reset for Carol. Her old session stops working and no longer counts.
			wp( 'user', 'update', 'carol', `--user_pass=${ NEW_PASSWORD }`, '--skip-email' );
			expect( sessions( 'carol' ) ).toHaveLength( 0 );
			await laptop.page.goto( '/wp-admin/profile.php' );
			await expect( laptop.page ).toHaveURL( /wp-login\.php/ );
			await expect( laptop.page.locator( '.message' ) ).toContainText( 'You were signed out because the password of this account changed, at' );

			// Signing in with the new password is not refused over a dead session.
			const phone = await logInAs( browser, 'carol', NEW_PASSWORD, { userAgent: FIREFOX } );
			contexts.push( phone.context );
			await expect( phone.page.locator( '#login_error' ) ).toHaveCount( 0 );
			expect( await signedIn( phone.page ) ).toBe( true );
			expect( sessions( 'carol' ).map( ( s ) => s.ua ) ).toEqual( [ FIREFOX ] );

			// Changing your own password on your profile keeps you signed in there and ends the rest.
			wp( 'axle-sessions', 'set-policy', 'administrator', '--max-sessions=0' );
			const desk = await logInAs( browser, 'carol', NEW_PASSWORD, { userAgent: CHROME } );
			contexts.push( desk.context );
			expect( sessions( 'carol' ) ).toHaveLength( 2 );
			await phone.page.goto( '/wp-admin/profile.php' );
			await phone.page.getByRole( 'button', { name: 'Set New Password' } ).click();
			await phone.page.locator( '#pass1' ).fill( STRONG_PASSWORD );
			await phone.page.locator( '#submit' ).click();
			await expect( phone.page.locator( '#message, .notice-success' ).first() ).toBeVisible();
			expect( await signedIn( phone.page ) ).toBe( true );
			expect( await signedIn( desk.page ) ).toBe( false );
			expect( sessions( 'carol' ).map( ( s ) => s.ua ) ).toEqual( [ FIREFOX ] );

			// The session in use is still open in the history, so signing out later says so.
			let history = JSON.parse( wp( 'axle-sessions', 'history', 'carol', '--fields=device,state,reason', '--format=json' ) );
			expect( history.find( ( row ) => row.device === 'Firefox on Windows' ).state ).toBe( 'active' );
			expect( history.find( ( row ) => row.device === 'Chrome on macOS' ).reason ).toBe( 'password' );
			expect( history.find( ( row ) => row.device === 'Safari on iOS' ).reason ).toBe( 'password' );
			await phone.page.goto( '/wp-login.php?action=logout' );
			await phone.page.getByRole( 'link', { name: 'log out' } ).click();
			history = JSON.parse( wp( 'axle-sessions', 'history', 'carol', '--fields=device,state,reason', '--format=json' ) );
			expect( history.find( ( row ) => row.device === 'Firefox on Windows' ).reason ).toBe( 'signed_out' );
		} finally {
			wpEval( `wp_set_password( '${ PASSWORD }', get_user_by( 'login', 'carol' )->ID );` );
		}
	} );

	test( 'sign-in history shows how sessions ended, and the login screen says why you were signed out', async ( { page, browser } ) => {
		wp( 'axle-sessions', 'set-policy', 'author', '--max-sessions=1' );
		const phone = await open( browser, 'alice', IPHONE );
		const laptop = await open( browser, 'alice', FIREFOX );

		// The phone was signed out to make room: its next request says so, once, and only to the browser that held the session.
		await phone.page.goto( '/wp-admin/profile.php' );
		await expect( phone.page ).toHaveURL( /wp-login\.php/ );
		await expect( phone.page.locator( '.message' ) ).toContainText( 'You were signed out because this account signed in on another device, at' );
		await phone.page.goto( '/wp-login.php' );
		await expect( phone.page.locator( '.message' ) ).toHaveCount( 0 );
		const stranger = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		contexts.push( stranger );
		const strangerPage = await stranger.newPage();
		await strangerPage.goto( '/wp-admin/' );
		await expect( strangerPage.locator( '.message' ) ).toHaveCount( 0 );

		await page.goto( `/wp-admin/user-edit.php?user_id=${ id( 'alice' ) }#axle-sessions-history` );
		const rows = page.locator( '.axle-sessions-history-row' );
		await expect( rows ).toHaveCount( 2 );
		await expect( rows.filter( { hasText: 'Safari on iOS' } ) ).toContainText( 'Device limit reached' );
		await expect( rows.filter( { hasText: 'Firefox on Windows' } ) ).toContainText( 'Still signed in' );
		await expect( rows.first().locator( 'time.axle-time' ).first() ).toHaveAttribute( 'datetime', /\d{4}-\d\d-\d\dT/ );

		// An administrator signs the laptop out.
		wp( 'axle-sessions', 'revoke', sessions( 'alice' )[ 0 ].handle );
		await laptop.page.goto( '/wp-admin/profile.php' );
		await expect( laptop.page.locator( '.message' ) ).toContainText( 'You were signed out by a site administrator, at' );

		// Idle timeout, and a session that ran out.
		const idle = await open( browser, 'alice', ANDROID );
		wpEval( `update_option( 'axle_sessions_e2e_idle', 1 ); $id = get_user_by( 'login', 'alice' )->ID; $all = get_user_meta( $id, 'session_tokens', true );
			foreach ( $all as $k => $s ) { $all[ $k ]['last_seen'] = time() - 120; } update_user_meta( $id, 'session_tokens', $all );` );
		await idle.page.goto( '/wp-admin/profile.php' );
		await expect( idle.page.locator( '.message' ) ).toContainText( 'You were signed out because you were inactive for a while' );

		wpEval( `delete_option( 'axle_sessions_e2e_idle' );` );
		const expired = await open( browser, 'alice', CHROME );
		wpEval( `$id = get_user_by( 'login', 'alice' )->ID; $all = get_user_meta( $id, 'session_tokens', true );
			foreach ( $all as $k => $s ) { $all[ $k ]['expiration'] = time() - 5; } update_user_meta( $id, 'session_tokens', $all );
			$h = get_user_meta( $id, 'axle_sessions_history', true ); $h[0]['expires'] = time() - 5; update_user_meta( $id, 'axle_sessions_history', $h );` );
		await expired.page.goto( '/wp-admin/profile.php' );
		await expect( expired.page.locator( '.message' ) ).toContainText( 'Your session ended because it reached its time limit' );

		// Your own sign out needs no explanation and is recorded as such.
		const own = await open( browser, 'alice', FIREFOX );
		await own.page.goto( '/wp-login.php?action=logout' );
		await own.page.getByRole( 'link', { name: 'log out' } ).click();
		await expect( own.page.locator( '.message' ) ).toContainText( 'You are now logged out' );
		await expect( own.page.locator( '.message' ) ).not.toContainText( 'You were signed out because' );
		const history = JSON.parse( wp( 'axle-sessions', 'history', 'alice', '--format=json' ) );
		expect( history.map( ( row ) => row.reason ) ).toEqual( expect.arrayContaining( [ 'limit', 'admin', 'idle', 'expired', 'signed_out' ] ) );
		expect( history[ 0 ].reason ).toBe( 'signed_out' );
	} );

	test( 'history follows the retention setting, the privacy tools and the clean-up', async ( { browser } ) => {
		await open( browser, 'alice', IPHONE );
		await open( browser, 'alice', FIREFOX );
		const keep = () => JSON.parse( wpEval( `echo wp_json_encode( get_user_meta( get_user_by( 'login', 'alice' )->ID, 'axle_sessions_history', true ) ?: array() );` ) );
		expect( keep() ).toHaveLength( 2 );

		const exported = JSON.parse(
			wpEval( `$tools = apply_filters( 'wp_privacy_personal_data_exporters', array() );
				echo wp_json_encode( call_user_func( $tools['axle-sessions']['callback'], 'alice@example.com', 1 ) );` )
		);
		expect( exported.data.filter( ( item ) => item.group_id === 'axle-sessions-history' ) ).toHaveLength( 2 );

		// An entry past the retention time goes with the clean-up, even for someone who never comes back.
		wpEval( `$id = get_user_by( 'login', 'alice' )->ID; $h = get_user_meta( $id, 'axle_sessions_history', true );
			$h[1]['start'] = time() - 200 * DAY_IN_SECONDS; $h[1]['seen'] = $h[1]['start']; $h[1]['end'] = $h[1]['start'] + 60; $h[1]['expires'] = $h[1]['end']; $h[1]['reason'] = 'idle';
			update_user_meta( $id, 'axle_sessions_history', $h );` );
		expect( wp( 'axle-sessions', 'prune' ) ).toContain( '1 old sign-in history entries' );
		expect( keep() ).toHaveLength( 1 );

		// Retention 0 keeps none, and the clean-up empties what was there.
		wp( 'axle-sessions', 'settings', '--history-days=0' );
		wp( 'axle-sessions', 'prune' );
		expect( keep() ).toHaveLength( 0 );
		await open( browser, 'alice', CHROME );
		expect( keep() ).toHaveLength( 0 );

		wp( 'axle-sessions', 'settings', '--history-days=90' );
		await open( browser, 'alice', ANDROID );
		expect( keep() ).toHaveLength( 1 );
		wpEval( `$tools = apply_filters( 'wp_privacy_personal_data_erasers', array() );
			call_user_func( $tools['axle-sessions']['callback'], 'alice@example.com', 1 );` );
		expect( keep() ).toHaveLength( 0 );
	} );

	test( 'Sign everyone out asks for the words, keeps you and the chosen roles, and can retire passwords', async ( { page, browser } ) => {
		await open( browser, 'alice', IPHONE );
		await open( browser, 'bob', CHROME );
		await open( browser, 'sam', FIREFOX );
		await open( browser, 'carol', ANDROID );

		await page.goto( SESSIONS );
		await page.getByRole( 'link', { name: 'Sign everyone out' } ).click();
		await expect( page.getByRole( 'heading', { name: 'Sign everyone out?' } ) ).toBeVisible();
		await expect( page.locator( '.axle-sessions-incident-form' ) ).toContainText( 'This cannot be undone' );
		// The count leaves your own sessions out and says so apart.
		await expect( page.locator( '.axle-sessions-incident-form' ) ).toContainText( /Up to \d+ active sessions of \d+ other people will end/ );
		await expect( page.locator( '.axle-sessions-incident-form' ) ).toContainText( /Your own \d+ sessions? ends? too, unless you keep yourself signed in/ );
		const go = page.getByRole( 'button', { name: 'Sign everyone out' } );
		const typed = page.getByLabel( /Type SIGN OUT to confirm/ );
		await expect( go ).toBeDisabled();
		await typed.fill( 'sign out' );
		await expect( go ).toBeDisabled();

		// The server checks the words too, whatever the page says.
		await page.evaluate( () => {
			const button = document.querySelector( '[data-axle-sessions-typed-button]' );
			button.removeAttribute( 'disabled' );
			button.setAttribute( 'aria-disabled', 'false' );
		} );
		await go.click();
		await expect( page.locator( '.notice-error' ) ).toContainText( 'did not match' );
		expect( sessions( 'alice' ) ).toHaveLength( 1 );

		await page.getByLabel( 'Editor' ).check();
		await page.getByLabel( 'Also require new passwords' ).check();
		await page.getByLabel( /Type SIGN OUT to confirm/ ).fill( 'SIGN OUT' );
		await expect( page.getByRole( 'button', { name: 'Sign everyone out' } ) ).toBeEnabled();
		await page.getByRole( 'button', { name: 'Sign everyone out' } ).click();

		await expect( page.locator( '.axle-sessions-notice' ) ).toContainText( 'Everyone was signed out: 3 sessions ended.' );
		await expect( page.locator( '.axle-sessions-notice' ) ).toContainText( 'must now choose a new password' );
		expect( sessions( 'alice' ) ).toHaveLength( 0 );
		expect( sessions( 'sam' ) ).toHaveLength( 0 );
		expect( sessions( 'carol' ) ).toHaveLength( 0 );
		expect( sessions( 'bob' ) ).toHaveLength( 1 );
		expect( await signedIn( page ) ).toBe( true );
		await expect( page.locator( '.axle-sessions-incident-log' ) ).toHaveCount( 0 );

		// Passwords: retired for everyone but you and the left-out role.
		const works = ( login, password ) => {
			try {
				wp( 'user', 'check-password', login, password );
				return true;
			} catch ( error ) {
				return false;
			}
		};
		expect( works( 'alice', PASSWORD ) ).toBe( false );
		expect( works( 'sam', PASSWORD ) ).toBe( false );
		expect( works( 'bob', PASSWORD ) ).toBe( true );
		expect( works( 'admin', ADMIN_PASSWORD ) ).toBe( true );
		await page.goto( SESSIONS );
		await expect( page.locator( '.axle-sessions-incident-log' ) ).toContainText( '3 sessions signed out' );

		// It is in each person's history, and the login screen says why.
		const history = JSON.parse( wp( 'axle-sessions', 'history', 'alice', '--format=json' ) );
		expect( history[ 0 ].reason ).toBe( 'admin' );
	} );

	test( 'Sign everyone out from WP-CLI, with exclusions', async ( { browser } ) => {
		await open( browser, 'alice', IPHONE );
		await open( browser, 'bob', CHROME );
		await open( browser, 'sam', FIREFOX );

		expect( wp( 'axle-sessions', 'sign-out-everyone', '--keep-user=admin', '--exclude-roles=editor', '--yes' ) ).toContain( 'Signed' );
		expect( sessions( 'alice' ) ).toHaveLength( 0 );
		expect( sessions( 'sam' ) ).toHaveLength( 0 );
		expect( sessions( 'bob' ) ).toHaveLength( 1 );
		const log = JSON.parse( wpEval( `echo wp_json_encode( get_option( 'axle_sessions_incidents' ) );` ) );
		expect( log.map( ( entry ) => entry.via ) ).toEqual( [ 'cli' ] );
	} );

	test( 'the settings screen saves the new options, has a Help tab, and the Get started card can be dismissed', async ( { page } ) => {
		await page.goto( SETTINGS );
		await page.getByLabel( 'Sign out only the session the email was about' ).check();
		await page.getByLabel( 'Keep sign-in history for' ).fill( '30' );
		await page.getByRole( 'button', { name: 'Save settings' } ).click();
		await expect( page.locator( '.axle-sessions-notice' ) ).toContainText( 'Settings saved.' );
		const saved = JSON.parse( wp( 'axle-sessions', 'settings', '--format=json' ) );
		expect( saved ).toMatchObject( { not_me: true, not_me_scope: 'session', history_days: 30 } );

		await page.getByRole( 'button', { name: 'Help' } ).click();
		await page.locator( '#tab-link-axle-sessions-history a' ).click();
		await expect( page.locator( '#tab-panel-axle-sessions-history' ) ).toContainText( 'kept for the number of days you set' );

		await page.goto( SESSIONS );
		await expect( page.locator( '.axle-sessions-steps' ) ).toContainText( 'Limit administrator sessions' );
		await page.locator( '.axle-sessions-steps' ).getByRole( 'link', { name: 'Dismiss' } ).click();
		await expect( page.locator( '.axle-sessions-steps' ) ).toHaveCount( 0 );
		await page.reload();
		await expect( page.locator( '.axle-sessions-steps' ) ).toHaveCount( 0 );
	} );

	test( 'other scripts can change the confirm step through wp.hooks', async ( { page, browser } ) => {
		await open( browser, 'alice', IPHONE );
		await page.goto( `/wp-admin/user-edit.php?user_id=${ id( 'alice' ) }` );
		await page.evaluate( () => wp.hooks.addFilter( 'axle_sessions.confirm_message', 'e2e', ( message ) => message + ' Hooked.' ) );
		await page.locator( '.axle-sessions-sessions' ).getByRole( 'link', { name: 'Sign out' } ).click();
		await expect( page.locator( '.axle-sessions-confirm-box' ) ).toContainText( 'Hooked.' );
		// Escape cancels and gives focus back to the link.
		await page.keyboard.press( 'Escape' );
		await expect( page.locator( '.axle-sessions-confirm-box' ) ).toHaveCount( 0 );
		await expect( page.locator( '.axle-sessions-sessions' ).getByRole( 'link', { name: 'Sign out' } ) ).toBeFocused();
		expect( sessions( 'alice' ) ).toHaveLength( 1 );
	} );
	test( 'This wasn\'t me also revokes application passwords: a real key works before and is refused after', async ( { browser } ) => {
		wp( 'axle-sessions', 'settings', '--new-device-email=on' );
		const key = await appPasswordClient( 'alice', 'Deploy script' );
		const other = await appPasswordClient( 'alice', 'Backup job' );
		try {
			// Before: the key reads the account over REST.
			const before = await key.call( 'GET', '/wp/v2/users/me' );
			expect( before.status ).toBe( 200 );
			expect( before.body.slug ).toBe( 'alice' );

			await open( browser, 'alice', CHROME );
			await open( browser, 'alice', IPHONE, '198.51.100.20' );
			const link = notMeLink();
			const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
			contexts.push( visitor );
			const tab = await visitor.newPage();
			await tab.goto( link );

			// The confirm page says which keys will go, and opening it changes nothing.
			await expect( tab.locator( '#login' ) ).toContainText( '2 application passwords are revoked' );
			await expect( tab.locator( '#login' ) ).toContainText( 'Deploy script' );
			expect( ( await key.call( 'GET', '/wp/v2/users/me' ) ).status ).toBe( 200 );

			await tab.getByRole( 'button', { name: 'This wasn\'t me, secure the account' } ).click();
			await expect( tab.locator( '#login' ) ).toContainText( '2 application passwords were revoked' );

			// After: both keys are refused, and none is left.
			expect( ( await key.call( 'GET', '/wp/v2/users/me' ) ).status ).toBe( 401 );
			expect( ( await other.call( 'GET', '/wp/v2/users/me' ) ).status ).toBe( 401 );
			expect( wp( 'user', 'application-password', 'list', 'alice', '--format=count' ) ).toBe( '0' );

			// The report lists them, in the email to the administrators too.
			const reports = JSON.parse( wp( 'axle-sessions', 'reports', '--format=json' ) );
			expect( reports[ 0 ].app_passwords ).toContain( 'Deploy script' );
			expect( reports[ 0 ].app_passwords ).toContain( 'Backup job' );
			expect( mail().pop().message ).toContain( 'Application passwords revoked: Deploy script, Backup job' );
		} finally {
			await key.dispose();
			await other.dispose();
		}
	} );

	test( 'the This wasn\'t me report fires axle_sessions_app_passwords_revoked and not_me_reported with the revoked keys', async ( { browser } ) => {
		wp( 'axle-sessions', 'settings', '--new-device-email=on' );
		wpEval( `add_action( 'axle_sessions_not_me_reported', function ( $user, $report ) { update_option( 'axle_sessions_e2e_seen', array( 'reported', $user->ID, wp_list_pluck( $report['app_passwords'], 'name' ) ), false ); }, 10, 2 );` );
		// The hook above lives only for that eval, so register through a must-use file for the real request.
		wpEval( `file_put_contents( WPMU_PLUGIN_DIR . '/axle-sessions-e2e-listen.php', '<?php add_action( "axle_sessions_not_me_reported", function ( $u, $r ) { update_option( "axle_sessions_e2e_seen", array( "reported" => wp_list_pluck( $r["app_passwords"], "name" ) ), false ); }, 10, 2 ); add_action( "axle_sessions_app_passwords_revoked", function ( $id, $rows, $ctx ) { update_option( "axle_sessions_e2e_seen_apps", array( "ctx" => $ctx, "names" => wp_list_pluck( $rows, "name" ), "has_uuid" => isset( $rows[0]["uuid"] ), "has_secret" => isset( $rows[0]["password"] ) ), false ); }, 10, 3 );' );` );
		const key = await appPasswordClient( 'alice', 'Agent key' );
		try {
			await open( browser, 'alice', CHROME );
			await open( browser, 'alice', IPHONE, '198.51.100.20' );
			const link = notMeLink();
			const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
			contexts.push( visitor );
			const tab = await visitor.newPage();
			await tab.goto( link );
			await tab.getByRole( 'button', { name: 'This wasn\'t me, secure the account' } ).click();
			await expect( tab.locator( '#login' ) ).toContainText( 'application password was revoked' );
			expect( JSON.parse( wpEval( 'echo wp_json_encode( get_option( "axle_sessions_e2e_seen" ) );' ) ) ).toEqual( { reported: [ 'Agent key' ] } );
			expect( JSON.parse( wpEval( 'echo wp_json_encode( get_option( "axle_sessions_e2e_seen_apps" ) );' ) ) ).toEqual( { ctx: 'not_me', names: [ 'Agent key' ], has_uuid: true, has_secret: false } );
		} finally {
			await key.dispose();
			wpEval( `@unlink( WPMU_PLUGIN_DIR . '/axle-sessions-e2e-listen.php' ); delete_option( 'axle_sessions_e2e_seen' ); delete_option( 'axle_sessions_e2e_seen_apps' );` );
		}
	} );

	test( '"This wasn\'t me" in the new application password email revokes that key and signs out the browser that made it', async ( { browser } ) => {
		test.skip( ! hasKeyEmail(), 'WordPress sends this email from 7.2.' );
		const other = await open( browser, 'alice', IPHONE );
		const laptop = await open( browser, 'alice', CHROME );
		await laptop.page.goto( '/wp-admin/profile.php' );
		await addKey( laptop.page, id( 'alice' ), 'Deploy' );
		await addKey( laptop.page, id( 'alice' ), 'Backup' );

		// The link sits under core's line about the administrator, with what it does.
		const sent = keyEmail( 'Deploy' );
		expect( sent.to ).toBe( 'alice@example.com' );
		expect( sent.message ).toMatch( /please contact the Site Administrator at\s+\S+@\S+\n\nIf you did not add it, open this link\. It revokes this application password, signs out the browser it was added from and tells a site administrator\./ );
		const link = sent.message.match( /http\S*axle_sessions_not_me\S*/ )[ 0 ];

		// Opening it, as a mail scanner does, changes nothing.
		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		contexts.push( visitor );
		const tab = await visitor.newPage();
		expect( ( await tab.goto( link ) ).status() ).toBe( 200 );
		await expect( tab ).toHaveTitle( /^Did you add this application password\?/ );
		await expect( tab.locator( '#login' ) ).toContainText( 'An application password named "Deploy" was added' );
		await expect( tab.locator( '#login' ) ).toContainText( 'The browser it was added from is signed out: Chrome on macOS.' );
		await expect( tab.locator( '#login' ) ).toContainText( 'It has not been used yet.' );
		await expect( tab.locator( '#login' ) ).not.toContainText( 'alice' );
		expect( wp( 'user', 'application-password', 'list', 'alice', '--format=count' ) ).toBe( '2' );
		expect( await signedIn( laptop.page ) ).toBe( true );

		await tab.getByRole( 'button', { name: 'This wasn\'t me, revoke it' } ).click();
		await expect( tab.locator( '#login' ) ).toContainText( 'Done. The application password "Deploy" was revoked' );
		await expect( tab.locator( '#login' ) ).toContainText( 'The browser it was added from was signed out.' );

		// Only that key, only that browser, and the password still works.
		expect( JSON.parse( wp( 'user', 'application-password', 'list', 'alice', '--fields=name', '--format=json' ) ) ).toEqual( [ { name: 'Backup' } ] );
		expect( await signedIn( laptop.page ) ).toBe( false );
		expect( await signedIn( other.page ) ).toBe( true );
		wp( 'user', 'check-password', 'alice', PASSWORD );

		// The administrators are told, the report is listed, and the link works once.
		const alert = mail().pop();
		expect( alert.subject ).toContain( '"This wasn\'t me" report for alice' );
		expect( alert.message ).toContain( 'Application password: Deploy' );
		expect( alert.message ).toContain( 'In a signed-in browser of the account: Chrome on macOS' );
		expect( mail().filter( ( m ) => /action=rp&/.test( m.message ) ) ).toHaveLength( 0 );
		expect( JSON.parse( wp( 'axle-sessions', 'reports', '--format=json' ) )[ 0 ] ).toMatchObject( { user: 'alice', kind: 'app_password', scope: 'key', ended: 1, app_passwords: 'Deploy' } );
		const history = JSON.parse( wp( 'axle-sessions', 'history', 'alice', '--fields=device,reason', '--format=json' ) );
		expect( history.find( ( row ) => row.device === 'Chrome on macOS' ).reason ).toBe( 'not_me' );
		expect( ( await tab.goto( link ) ).status() ).toBe( 404 );
	} );

	test( 'a key an administrator made for someone, or one made from WP-CLI, is only revoked and reported', async ( { page, browser } ) => {
		test.skip( ! hasKeyEmail(), 'WordPress sends this email from 7.2.' );
		const own = await open( browser, 'alice', IPHONE );
		await page.goto( `/wp-admin/user-edit.php?user_id=${ id( 'alice' ) }` );
		await addKey( page, id( 'alice' ), 'Made by admin' );
		wp( 'user', 'application-password', 'create', 'alice', 'Made from CLI' );

		const byAdmin = keyEmail( 'Made by admin' );
		expect( byAdmin.message ).toContain( 'It revokes this application password and tells a site administrator.' );
		expect( byAdmin.message ).not.toContain( 'signs out the browser' );
		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		contexts.push( visitor );
		const tab = await visitor.newPage();
		await tab.goto( byAdmin.message.match( /http\S*axle_sessions_not_me\S*/ )[ 0 ] );
		await expect( tab.locator( '#login' ) ).toContainText( 'It was added by another account on this site, so nobody is signed out.' );
		await tab.getByRole( 'button', { name: 'This wasn\'t me, revoke it' } ).click();
		await expect( tab.locator( '#login' ) ).toContainText( 'was revoked' );
		expect( mail().pop().message ).toContain( 'By another account: admin. That account was not signed out.' );
		expect( await signedIn( page ) ).toBe( true );
		expect( await signedIn( own.page ) ).toBe( true );

		await tab.goto( keyEmail( 'Made from CLI' ).message.match( /http\S*axle_sessions_not_me\S*/ )[ 0 ] );
		await expect( tab.locator( '#login' ) ).toContainText( 'It was not added from a signed-in browser, so nobody is signed out.' );
		await tab.getByRole( 'button', { name: 'This wasn\'t me, revoke it' } ).click();
		expect( mail().pop().message ).toContain( 'Without a signed-in browser, such as WP-CLI' );
		expect( wp( 'user', 'application-password', 'list', 'alice', '--format=count' ) ).toBe( '0' );
		expect( await signedIn( own.page ) ).toBe( true );
	} );

	test( 'before WordPress 7.2, or with the link turned off, a new application password gets no link', async () => {
		if ( hasKeyEmail() ) {
			wp( 'axle-sessions', 'settings', '--not-me=off' );
		}
		wp( 'user', 'application-password', 'create', 'alice', 'Plain key' );
		expect( mail().filter( ( m ) => m.message.includes( 'axle_sessions_not_me' ) ) ).toHaveLength( 0 );
		expect( wpEval( `echo (int) is_array( get_user_meta( ${ id( 'alice' ) }, 'axle_sessions_not_me', true ) );` ) ).toBe( '0' );
		expect( wp( 'user', 'application-password', 'list', 'alice', '--format=count' ) ).toBe( '1' );
	} );

	test( 'Sign everyone out revokes application passwords too, previews the count, keeps yours, and can be told not to', async ( { page, browser } ) => {
		const alice = await appPasswordClient( 'alice', 'Alice key' );
		const sam = await appPasswordClient( 'sam', 'Sam key' );
		const mine = await appPasswordClient( 'admin', 'My own key' );
		try {
			await open( browser, 'alice', IPHONE );
			expect( ( await alice.call( 'GET', '/wp/v2/users/me' ) ).status ).toBe( 200 );
			expect( ( await sam.call( 'GET', '/wp/v2/users/me' ) ).status ).toBe( 200 );

			await page.goto( SESSIONS + '&axle_sessions_incident=1' );
			await expect( page.locator( '.axle-sessions-app-preview' ) ).toContainText( 'This revokes 2 application passwords of 2 users.' );
			await expect( page.locator( '.axle-sessions-app-preview' ) ).toContainText( 'Your own are kept' );
			await expect( page.getByLabel( 'Also revoke application passwords' ) ).toBeChecked();

			// Unticked: the keys stay.
			await page.getByLabel( 'Also revoke application passwords' ).uncheck();
			await page.getByLabel( /Type SIGN OUT to confirm/ ).fill( 'SIGN OUT' );
			await page.getByRole( 'button', { name: 'Sign everyone out' } ).click();
			await expect( page.locator( '.axle-sessions-notice' ) ).toContainText( 'Everyone was signed out' );
			await expect( page.locator( '.axle-sessions-notice' ) ).not.toContainText( 'application password' );
			expect( ( await alice.call( 'GET', '/wp/v2/users/me' ) ).status ).toBe( 200 );

			// Ticked (the default): they go, yours stays so the job can finish.
			await page.goto( SESSIONS + '&axle_sessions_incident=1' );
			await page.getByLabel( /Type SIGN OUT to confirm/ ).fill( 'SIGN OUT' );
			await page.getByRole( 'button', { name: 'Sign everyone out' } ).click();
			await expect( page.locator( '.axle-sessions-notice' ) ).toContainText( '2 application passwords were revoked.' );
			expect( ( await alice.call( 'GET', '/wp/v2/users/me' ) ).status ).toBe( 401 );
			expect( ( await sam.call( 'GET', '/wp/v2/users/me' ) ).status ).toBe( 401 );
			expect( ( await mine.call( 'GET', '/wp/v2/users/me' ) ).status ).toBe( 200 );
			await page.goto( SESSIONS );
			await expect( page.locator( '.axle-sessions-incident-log' ) ).toContainText( '2 application passwords revoked' );
			const log = JSON.parse( wpEval( `echo wp_json_encode( get_option( 'axle_sessions_incidents' ) );` ) );
			expect( log[ 0 ] ).toMatchObject( { app_passwords: 2 } );
			expect( log[ 1 ] ).toMatchObject( { app_passwords: 0 } );
		} finally {
			await alice.dispose();
			await sam.dispose();
			await mine.dispose();
		}
	} );

	test( 'Sign everyone out from WP-CLI revokes application passwords unless told not to', async () => {
		const bob = await appPasswordClient( 'bob', 'Bob key' );
		const carol = await appPasswordClient( 'carol', 'Carol key' );
		try {
			expect( wp( 'axle-sessions', 'sign-out-everyone', '--keep-user=admin', '--keep-app-passwords', '--yes' ) ).toContain( '0 application passwords revoked' );
			expect( ( await bob.call( 'GET', '/wp/v2/users/me' ) ).status ).toBe( 200 );
			expect( ( await carol.call( 'GET', '/wp/v2/users/me' ) ).status ).toBe( 200 );

			expect( wp( 'axle-sessions', 'sign-out-everyone', '--keep-user=admin', '--yes' ) ).toContain( '2 application passwords revoked' );
			expect( ( await bob.call( 'GET', '/wp/v2/users/me' ) ).status ).toBe( 401 );
			expect( ( await carol.call( 'GET', '/wp/v2/users/me' ) ).status ).toBe( 401 );
		} finally {
			await bob.dispose();
			await carol.dispose();
		}
	} );

	test( 'a refused login shows the other devices after the password, and ending one signs the person in', async ( { browser } ) => {
		wp( 'axle-sessions', 'set-policy', 'author', '--max-sessions=1' );
		wp( 'axle-sessions', 'settings', '--limit-mode=block' );
		const first = await open( browser, 'alice', IPHONE );
		expect( sessions( 'alice' ) ).toHaveLength( 1 );

		// A wrong password never reaches the list.
		const wrong = await logInAs( browser, 'alice', 'not-the-password', { userAgent: FIREFOX } );
		contexts.push( wrong.context );
		await expect( wrong.page.locator( '#login_error' ) ).toBeVisible();
		expect( wrong.page.url() ).not.toContain( 'axle_sessions_devices' );
		expect( ( await wrong.context.cookies() ).some( ( c ) => c.name.startsWith( 'axle_sessions_swap_' ) ) ).toBe( false );

		// The right password lands on the list. Nothing is signed in yet, and the old device stays.
		const second = await open( browser, 'alice', FIREFOX );
		await expect( second.page ).toHaveURL( /action=axle_sessions_devices/ );
		await expect( second.page.locator( '#login' ) ).toContainText( 'Safari on iOS' );
		await expect( second.page.locator( '#login' ) ).toContainText( 'without typing your password again' );
		expect( sessions( 'alice' ).map( ( s ) => s.ua ) ).toEqual( [ IPHONE ] );
		const cookies = await second.context.cookies();
		expect( cookies.some( ( c ) => c.name.startsWith( 'wordpress_logged_in_' ) && c.value ) ).toBe( false );
		expect( cookies.find( ( c ) => c.name.startsWith( 'axle_sessions_swap_' ) ).httpOnly ).toBe( true );
		expect( await signedIn( second.page ) ).toBe( false );
		await second.page.goBack();
		await second.page.goBack().catch( () => null );
		await second.page.goto( '/wp-login.php?action=axle_sessions_devices' );
		await expect( second.page.locator( '#login' ) ).toContainText( 'Safari on iOS' );

		await second.page.getByRole( 'button', { name: 'Sign out this device and sign in here' } ).click();
		await expect( second.page ).toHaveURL( /wp-admin/ );
		expect( await signedIn( second.page ) ).toBe( true );
		expect( sessions( 'alice' ).map( ( s ) => s.ua ) ).toEqual( [ FIREFOX ] );
		expect( await signedIn( first.page ) ).toBe( false );

		// The ended device is told why, the history says so, and no token is left.
		const history = JSON.parse( wp( 'axle-sessions', 'history', 'alice', '--format=json' ) );
		expect( history.map( ( row ) => row.reason ) ).toContain( 'other_device' );
		expect( wpEval( `echo (int) is_array( get_user_meta( ${ id( 'alice' ) }, 'axle_sessions_swap', true ) );` ) ).toBe( '0' );
	} );

	test( 'an administrator without Two Factor is refused for good: a stolen password alone cannot push out their session', async ( { browser } ) => {
		wp( 'axle-sessions', 'set-policy', 'administrator', '--max-sessions=1' );
		wp( 'axle-sessions', 'settings', '--limit-mode=block' );
		await open( browser, 'carol', IPHONE );
		const second = await open( browser, 'carol', FIREFOX );
		await expect( second.page.locator( '#login_error' ) ).toContainText( 'This account can be signed in on 1 device at a time.' );
		expect( second.page.url() ).not.toContain( 'axle_sessions_devices' );
		expect( ( await second.context.cookies() ).some( ( c ) => c.name.startsWith( 'axle_sessions_swap_' ) ) ).toBe( false );
		expect( sessions( 'carol' ).map( ( s ) => s.ua ) ).toEqual( [ IPHONE ] );
		// A site can widen the rule with the filter.
		wpEval( `file_put_contents( WPMU_PLUGIN_DIR . '/axle-sessions-e2e-widen.php', '<?php add_filter( "axle_sessions_device_swap_enabled", "__return_true" );' );` );
		try {
			const third = await open( browser, 'carol', CHROME );
			await expect( third.page ).toHaveURL( /axle_sessions_devices/ );
		} finally {
			wpEval( `@unlink( WPMU_PLUGIN_DIR . '/axle-sessions-e2e-widen.php' );` );
		}
	} );

	test( 'slowed down on the device list, the person keeps their step and can finish after the wait', async ( { browser } ) => {
		wp( 'axle-sessions', 'set-policy', 'author', '--max-sessions=1' );
		wp( 'axle-sessions', 'settings', '--limit-mode=block' );
		await open( browser, 'alice', IPHONE );
		const second = await open( browser, 'alice', FIREFOX, '198.51.100.77' );
		await expect( second.page ).toHaveURL( /action=axle_sessions_devices/ );
		// Wrong tries from this network have used up its allowance.
		const counter = `'axle_sessions_sw_' . substr( hash_hmac( 'sha256', '198.51.100.77|${ id( 'alice' ) }', wp_salt( 'auth' ) ), 0, 32 )`;
		wpEval( `set_transient( ${ counter }, 99, 900 );` );
		try {
			const limited = await second.page.goto( '/wp-login.php?action=axle_sessions_devices' );
			expect( limited.status() ).toBe( 429 );
			await expect( second.page.locator( '#login' ) ).toContainText( 'Too many tries' );
			expect( ( await second.context.cookies() ).some( ( c ) => c.name.startsWith( 'axle_sessions_swap_' ) ) ).toBe( true );
		} finally {
			wpEval( `delete_transient( ${ counter } );` );
		}
		await second.page.goto( '/wp-login.php?action=axle_sessions_devices' );
		await expect( second.page.locator( '#login' ) ).toContainText( 'Safari on iOS' );
	} );

	test( 'the device list works once, only in the browser that signed in, and only for a few minutes', async ( { browser } ) => {
		wp( 'axle-sessions', 'set-policy', 'author', '--max-sessions=1' );
		wp( 'axle-sessions', 'settings', '--limit-mode=block' );
		await open( browser, 'alice', IPHONE );
		const second = await open( browser, 'alice', FIREFOX );
		await expect( second.page ).toHaveURL( /action=axle_sessions_devices/ );
		const cookie = ( await second.context.cookies() ).find( ( c ) => c.name.startsWith( 'axle_sessions_swap_' ) );
		const handle = await field( second.page, 'axle_sessions_handle' );
		const formToken = await field( second.page, 'axle_sessions_form' );
		const post = ( context, data ) => context.request.post( '/wp-login.php?action=axle_sessions_devices', { form: data, maxRedirects: 0 } );

		// Another browser with the same cookie value but another user agent gets nothing.
		const thief = await browser.newContext( { storageState: { cookies: [], origins: [] }, userAgent: CHROME } );
		contexts.push( thief );
		await thief.addCookies( [ { name: cookie.name, value: cookie.value, url: 'http://localhost:8901' } ] );
		const stolen = await thief.request.get( '/wp-login.php?action=axle_sessions_devices' );
		expect( stolen.status() ).toBe( 403 );
		expect( await stolen.text() ).not.toContain( 'Safari on iOS' );
		const stolenPost = await post( thief, { axle_sessions_form: formToken, axle_sessions_handle: handle } );
		expect( stolenPost.status() ).toBe( 403 );
		expect( sessions( 'alice' ) ).toHaveLength( 1 );

		// No cookie at all: the same page for a wrong, missing or expired token.
		const bare = await browser.newContext( { storageState: { cookies: [], origins: [] }, userAgent: FIREFOX } );
		contexts.push( bare );
		expect( ( await bare.request.get( '/wp-login.php?action=axle_sessions_devices' ) ).status() ).toBe( 403 );

		// A wrong form token ends nothing and uses nothing up.
		const bad = await post( second.context, { axle_sessions_form: 'a'.repeat( 64 ), axle_sessions_handle: handle } );
		expect( bad.status() ).toBe( 403 );
		expect( sessions( 'alice' ) ).toHaveLength( 1 );

		// Expired: the same page, nothing signed out.
		wpEval( `$m = get_user_meta( ${ id( 'alice' ) }, 'axle_sessions_swap', true ); $m['expires'] = time() - 5; update_user_meta( ${ id( 'alice' ) }, 'axle_sessions_swap', $m );` );
		const late = await second.page.goto( '/wp-login.php?action=axle_sessions_devices' );
		expect( late.status() ).toBe( 403 );
		await expect( second.page.locator( '#login' ) ).toContainText( 'expired or was already used' );
		expect( sessions( 'alice' ).map( ( s ) => s.ua ) ).toEqual( [ IPHONE ] );

		// A fresh sign in, then used once: replaying the same request does nothing.
		const third = await open( browser, 'alice', FIREFOX );
		const cookie3 = ( await third.context.cookies() ).find( ( c ) => c.name.startsWith( 'axle_sessions_swap_' ) );
		const handle3 = await field( third.page, 'axle_sessions_handle' );
		const form3 = await field( third.page, 'axle_sessions_form' );
		await third.page.getByRole( 'button', { name: 'Sign out this device and sign in here' } ).click();
		await expect( third.page ).toHaveURL( /wp-admin/ );
		const replayContext = await browser.newContext( { storageState: { cookies: [], origins: [] }, userAgent: FIREFOX } );
		contexts.push( replayContext );
		await replayContext.addCookies( [ { name: cookie3.name, value: cookie3.value, url: 'http://localhost:8901' } ] );
		const replay = await post( replayContext, { axle_sessions_form: form3, axle_sessions_handle: handle3 } );
		expect( replay.status() ).toBe( 403 );
		expect( sessions( 'alice' ).map( ( s ) => s.ua ) ).toEqual( [ FIREFOX ] );
	} );

	test( 'you cannot use the device list to end someone else\'s device, cancel keeps everything, and an old handle starts again', async ( { browser } ) => {
		wp( 'axle-sessions', 'set-policy', 'author', '--max-sessions=1' );
		wp( 'axle-sessions', 'set-policy', 'editor', '--max-sessions=1' );
		wp( 'axle-sessions', 'settings', '--limit-mode=block' );
		await open( browser, 'alice', IPHONE );
		await open( browser, 'bob', CHROME );
		const bobHandle = sessions( 'bob' )[ 0 ].handle;
		const aliceHandle = sessions( 'alice' )[ 0 ].handle;

		const second = await open( browser, 'alice', FIREFOX );
		const formToken = await field( second.page, 'axle_sessions_form' );
		const nonce = await field( second.page, 'axle_sessions_nonce' );
		const post = ( data ) => second.context.request.post( '/wp-login.php?action=axle_sessions_devices', { form: data, maxRedirects: 0 } );

		// Without the WordPress nonce, even a right token and a right handle change nothing, and the step stays open.
		const noNonce = await post( { axle_sessions_form: formToken, axle_sessions_handle: aliceHandle } );
		expect( noNonce.status() ).toBe( 200 );
		expect( await noNonce.text() ).toContain( 'open for too long' );
		expect( sessions( 'alice' ).map( ( s ) => s.handle ) ).toEqual( [ aliceHandle ] );

		// Bob's handle in Alice's step: nothing of Bob's ends, and Alice gets a new step.
		const sneaky = await post( { axle_sessions_form: formToken, axle_sessions_handle: bobHandle, axle_sessions_nonce: nonce } );
		expect( sneaky.status() ).toBe( 302 );
		expect( sneaky.headers().location ).toContain( 'axle_sessions_gone=1' );
		expect( sessions( 'bob' ) ).toHaveLength( 1 );
		expect( sessions( 'alice' ) ).toHaveLength( 1 );
		expect( await signedIn( second.page ) ).toBe( false );

		await second.page.goto( '/wp-login.php?action=axle_sessions_devices&axle_sessions_gone=1' );
		await expect( second.page.locator( '#login_error' ) ).toContainText( 'had already signed out' );
		await second.page.getByRole( 'button', { name: 'Cancel, I will sign in later' } ).click();
		await expect( second.page.locator( '#login' ) ).toContainText( 'Nothing was signed out' );
		expect( sessions( 'alice' ).map( ( s ) => s.handle ) ).toEqual( [ aliceHandle ] );
		expect( await signedIn( second.page ) ).toBe( false );
	} );

	test( 'a lowered limit asks for one more device, and the signed-in person returns to the page they asked for', async ( { browser } ) => {
		wp( 'axle-sessions', 'settings', '--limit-mode=block' );
		await open( browser, 'alice', IPHONE );
		await open( browser, 'alice', CHROME );
		wp( 'axle-sessions', 'set-policy', 'author', '--max-sessions=1' );

		const context = await browser.newContext( { baseURL: 'http://localhost:8901', storageState: { cookies: [], origins: [] }, userAgent: FIREFOX } );
		contexts.push( context );
		const page = await context.newPage();
		await page.goto( '/wp-login.php?redirect_to=' + encodeURIComponent( 'http://localhost:8901/wp-admin/profile.php?from=swap' ) );
		await page.waitForTimeout( 400 );
		await page.locator( '#user_login' ).fill( 'alice' );
		await page.locator( '#user_pass' ).fill( PASSWORD );
		await page.locator( '#wp-submit' ).click();
		await expect( page ).toHaveURL( /axle_sessions_devices/ );
		await expect( page.locator( '#login' ) ).toContainText( 'it is signed in on 2 now' );

		await page.getByRole( 'button', { name: 'Sign out this device and sign in here' } ).first().click();
		await expect( page ).toHaveURL( /axle_sessions_devices/ );
		await expect( page.locator( '#login_error' ) ).toContainText( 'still over its limit' );
		expect( sessions( 'alice' ) ).toHaveLength( 1 );

		await page.getByRole( 'button', { name: 'Sign out this device and sign in here' } ).click();
		await expect( page ).toHaveURL( /profile\.php\?from=swap/ );
		expect( sessions( 'alice' ).map( ( s ) => s.ua ) ).toEqual( [ FIREFOX ] );
	} );

	test( 'the device list can be turned off, and the old Settings address goes to the Policies tab', async ( { page, browser } ) => {
		await page.goto( SETTINGS );
		await expect( page ).toHaveURL( /users\.php\?page=user-sessions&tab=policies/ );
		await expect( page.getByRole( 'link', { name: 'Policies' } ) ).toHaveAttribute( 'aria-current', 'page' );
		await expect( page.locator( '.axle-sessions-policies' ) ).toBeVisible();
		await expect( page.locator( '#adminmenu' ).getByRole( 'link', { name: 'User Sessions' } ) ).toHaveCount( 0 );
		await page.getByLabel( 'Refuse the new login' ).check();
		await expect( page.getByLabel( 'Let a refused person sign out one of their other devices to get in' ) ).toBeChecked();
		await page.getByLabel( 'Let a refused person sign out one of their other devices to get in' ).uncheck();
		await page.getByRole( 'button', { name: 'Save settings' } ).click();
		await expect( page.locator( '.axle-sessions-notice' ) ).toContainText( 'Settings saved.' );
		expect( JSON.parse( wp( 'axle-sessions', 'settings', '--format=json' ) ) ).toMatchObject( { limit_mode: 'block', device_swap: false } );
		await expect( page ).toHaveURL( /tab=policies/ );

		wp( 'axle-sessions', 'set-policy', 'author', '--max-sessions=1' );
		await open( browser, 'alice', IPHONE );
		const refused = await open( browser, 'alice', FIREFOX );
		await expect( refused.page.locator( '#login_error' ) ).toContainText( 'This account can be signed in on 1 device at a time.' );
		expect( refused.page.url() ).not.toContain( 'axle_sessions_devices' );
		expect( sessions( 'alice' ).map( ( s ) => s.ua ) ).toEqual( [ IPHONE ] );
		await refused.page.goto( '/wp-login.php?action=axle_sessions_devices' );
		await expect( refused.page.locator( '#login' ) ).toContainText( 'expired or was already used' );

		await page.goto( SESSIONS );
		await expect( page.getByRole( 'link', { name: 'Sessions' } ).first() ).toHaveAttribute( 'aria-current', 'page' );
	} );

	test( 'the This wasn\'t me pages use the login screen\'s own look', async ( { browser } ) => {
		wp( 'axle-sessions', 'settings', '--new-device-email=on' );
		await open( browser, 'alice', CHROME );
		await open( browser, 'alice', IPHONE, '198.51.100.20' );
		const link = notMeLink();
		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		contexts.push( visitor );
		const tab = await visitor.newPage();
		await tab.goto( link );
		await expect( tab.locator( 'body.login #login .message' ) ).toContainText( 'Was that you?' );
		// The explanation and the button sit inside the white box, not loose on the grey page.
		await expect( tab.locator( '.axle-guest-box' ).getByRole( 'button', { name: 'This wasn\'t me, secure the account' } ) ).toBeVisible();
		await expect( tab.locator( '.axle-guest-box' ) ).toContainText( 'If it was you, close this page' );
	} );
	test( 'a key revoked by Sign everyone out can be restored with the same secret, from the screen', async ( { page } ) => {
		const key = await appPasswordClient( 'alice', 'Payment webhook' );
		try {
			expect( ( await key.call( 'GET', '/wp/v2/users/me' ) ).status ).toBe( 200 );

			wp( 'axle-sessions', 'sign-out-everyone', '--keep-user=admin', '--yes' );
			expect( ( await key.call( 'GET', '/wp/v2/users/me' ) ).status ).toBe( 401 );
			expect( JSON.parse( wp( 'axle-sessions', 'revoked-keys', '--for=alice', '--format=json' ) ) ).toMatchObject( [ { name: 'Payment webhook', flagged: 'yes' } ] );

			await page.goto( SESSIONS );
			const card = page.locator( '.axle-sessions-keys' );
			await expect( card ).toContainText( 'Revoked application passwords you can restore' );
			await expect( card ).toContainText( 'Payment webhook' );
			const mailBefore = mail().length;
			await card.getByRole( 'button', { name: /^Restore it anyway Payment webhook/ } ).click();
			await expect( page.locator( '.axle-sessions-notice' ) ).toContainText( '1 application password is back' );

			// The same secret works again, and core sent no new "Application Password Created" email.
			expect( ( await key.call( 'GET', '/wp/v2/users/me' ) ).status ).toBe( 200 );
			expect( mail() ).toHaveLength( mailBefore );
			await expect( page.locator( '.axle-sessions-keys' ) ).toHaveCount( 0 );
		} finally {
			await key.dispose();
		}
	} );

	test( 'a key past its restore time is gone', async () => {
		const key = await appPasswordClient( 'alice', 'Old key' );
		try {
			wp( 'axle-sessions', 'sign-out-everyone', '--keep-user=admin', '--yes' );
			wpEval( `$id = ${ id( 'alice' ) }; $v = get_user_meta( $id, 'axle_sessions_app_vault', true ); foreach ( $v as $k => $e ) { $v[ $k ]['revoked'] = time() - 8 * DAY_IN_SECONDS; } update_user_meta( $id, 'axle_sessions_app_vault', $v );` );

			expect( JSON.parse( wp( 'axle-sessions', 'revoked-keys', '--for=alice', '--format=json' ) ) ).toEqual( [] );
			expect( ( await key.call( 'GET', '/wp/v2/users/me' ) ).status ).toBe( 401 );
		} finally {
			await key.dispose();
		}
	} );

	test( 'Preview who this affects shows the people a policy would refuse, saves nothing, and Save anyway saves it', async ( { page, browser } ) => {
		await open( browser, 'alice', IPHONE );
		await open( browser, 'alice', FIREFOX, '198.51.100.30' );

		await page.goto( SESSIONS + '&tab=policies' );
		await page.getByLabel( 'Author: Sessions at once' ).fill( '1' );
		await page.getByLabel( 'Refuse the new login' ).check();
		await page.getByRole( 'button', { name: 'Preview who this affects' } ).click();

		const card = page.locator( '.axle-sessions-preview' );
		await expect( card ).toContainText( 'What these policies would do' );
		await expect( card.locator( 'tbody' ) ).toContainText( 'alice' );
		await expect( card.locator( 'tbody' ) ).toContainText( 'Refused' );
		// The form still shows what was typed, and nothing was saved yet.
		await expect( page.getByLabel( 'Author: Sessions at once' ) ).toHaveValue( '1' );
		expect( wpEval( "echo false === get_site_option( 'axle_sessions_settings', false ) ? 'none' : 'saved';" ) ).toBe( 'none' );
		expect( sessions( 'alice' ) ).toHaveLength( 2 );

		await card.getByRole( 'button', { name: 'Save anyway' } ).click();
		await expect( page.locator( '.axle-sessions-notice' ) ).toContainText( 'Settings saved.' );
		expect( JSON.parse( wp( 'axle-sessions', 'policies', '--format=json' ) ).find( ( row ) => 'author' === row.role ).max_sessions ).toBe( 1 );
	} );

	test( 'Preview from WP-CLI reports idle sessions a stricter timeout would end, without ending them', async ( { browser } ) => {
		await open( browser, 'alice', IPHONE );
		wpEval( `$id = ${ id( 'alice' ) }; $all = get_user_meta( $id, 'session_tokens', true );
			foreach ( $all as $k => $s ) { $all[ $k ]['last_seen'] = time() - 3 * HOUR_IN_SECONDS; } update_user_meta( $id, 'session_tokens', $all );` );

		const out = wp( 'axle-sessions', 'policy-preview', '--role=author', '--idle-minutes=30' );
		expect( out ).toContain( 'alice' );
		expect( out ).toMatch( /1 idle session\(s\) would end/ );
		expect( sessions( 'alice' ) ).toHaveLength( 1 );
	} );

	test( 'a reported session lists what it changed, and Put back shows a preview before it restores the email address', async ( { page, browser } ) => {
		wp( 'axle-sessions', 'settings', '--new-device-email=on' );
		await open( browser, 'alice', CHROME );
		const phone = await open( browser, 'alice', IPHONE, '198.51.100.20' );

		// Someone in the second session changes the account's email address through the REST API.
		await phone.page.goto( '/wp-admin/profile.php' );
		await phone.page.evaluate(
			( userId ) => new Promise( ( resolve, reject ) => window.wp.apiRequest( { path: `/wp/v2/users/${ userId }`, method: 'POST', data: { email: 'intruder@example.net' } } ).done( resolve ).fail( reject ) ),
			id( 'alice' )
		);
		expect( wp( 'user', 'get', 'alice', '--field=user_email' ) ).toBe( 'intruder@example.net' );

		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		contexts.push( visitor );
		const tab = await visitor.newPage();
		await tab.goto( notMeLink() );
		await tab.getByRole( 'button', { name: 'This wasn\'t me, secure the account' } ).click();
		await expect( tab.locator( '#login' ) ).toContainText( 'Done' );

		const changes = JSON.parse( wp( 'axle-sessions', 'changes', 'alice', '--format=json' ) );
		expect( changes ).toHaveLength( 1 );
		expect( changes[ 0 ].change ).toContain( 'from alice@example.com to intruder@example.net' );

		await page.goto( SESSIONS );
		const report = page.locator( '.axle-sessions-report-table' );
		await expect( report ).toContainText( 'to intruder@example.net' );
		await report.getByRole( 'link', { name: /Review and put back/ } ).click();

		// The preview says what will happen. Nothing changed yet.
		const box = page.locator( '.axle-sessions-putback' );
		await expect( box ).toContainText( 'The email address of alice goes back to alice@example.com.' );
		expect( wp( 'user', 'get', 'alice', '--field=user_email' ) ).toBe( 'intruder@example.net' );
		await box.getByRole( 'button', { name: 'Put back' } ).click();
		await expect( page.locator( '.axle-sessions-notice' ) ).toContainText( 'Put back.' );
		expect( wp( 'user', 'get', 'alice', '--field=user_email' ) ).toBe( 'alice@example.com' );
		await expect( page.locator( '.axle-sessions-report-table' ) ).toContainText( 'Put back' );
	} );

	test( 'Put back leaves a change alone when it changed again since', async ( { page, browser } ) => {
		wp( 'axle-sessions', 'settings', '--new-device-email=on' );
		await open( browser, 'alice', CHROME );
		const phone = await open( browser, 'alice', IPHONE, '198.51.100.20' );
		await phone.page.goto( '/wp-admin/profile.php' );
		await phone.page.evaluate(
			( userId ) => new Promise( ( resolve, reject ) => window.wp.apiRequest( { path: `/wp/v2/users/${ userId }`, method: 'POST', data: { email: 'intruder@example.net' } } ).done( resolve ).fail( reject ) ),
			id( 'alice' )
		);
		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		contexts.push( visitor );
		const tab = await visitor.newPage();
		await tab.goto( notMeLink() );
		await tab.getByRole( 'button', { name: 'This wasn\'t me, secure the account' } ).click();
		await expect( tab.locator( '#login' ) ).toContainText( 'Done' );

		// The owner already chose another address.
		wp( 'user', 'update', 'alice', '--user_email=alice-new@example.com' );

		await page.goto( SESSIONS );
		await page.locator( '.axle-sessions-report-table' ).getByRole( 'link', { name: /Review and put back/ } ).click();
		await expect( page.locator( '.axle-sessions-putback' ) ).toContainText( 'It has changed again since, so it is left alone.' );
		await expect( page.locator( '.axle-sessions-putback' ).getByRole( 'button', { name: 'Put back' } ) ).toHaveCount( 0 );
		expect( wp( 'user', 'get', 'alice', '--field=user_email' ) ).toBe( 'alice-new@example.com' );
	} );
} );
