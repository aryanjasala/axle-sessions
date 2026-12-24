// "Your devices" in WooCommerce's My Account and as a block, with real WooCommerce.
const { test, expect, wp, wpEval, logInAs, expectNoSeriousA11yViolations } = require( './utils' );

const PASSWORD = 'e2e-password-123';
const CUSTOMER = 'shopper';
const PHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1';
const FIREFOX = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:128.0) Gecko/20100101 Firefox/128.0';
const CHROME = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.0.0 Safari/537.36';

// The newest WooCommerce that still runs on the WordPress of this leg.
const woocommerce = () => {
	const [ major, minor ] = wp( 'core', 'version' ).split( '.' ).map( Number );
	if ( major === 6 && minor < 7 ) {
		return [ '--version=9.8.5' ];
	}
	return major < 7 ? [ '--version=10.3.0' ] : [];
};

const sessionCount = () => Number( wpEval( `echo count( array_filter( (array) get_user_meta( get_user_by( 'login', '${ CUSTOMER }' )->ID, 'session_tokens', true ) ) );` ) );

test.describe( 'Your devices', () => {
	const contexts = [];
	let blockUrl = '';

	test.beforeAll( async () => {
		test.setTimeout( 300000 );
		wp( 'plugin', 'install', 'woocommerce', ...woocommerce(), '--force', '--activate' );
		wpEval( "WC_Install::create_pages(); update_option( 'woocommerce_coming_soon', 'no' ); flush_rewrite_rules( false );" );
		try {
			wp( 'user', 'delete', CUSTOMER, '--yes' );
		} catch ( error ) {
			// Not there yet.
		}
		wp( 'user', 'create', CUSTOMER, `${ CUSTOMER }@example.com`, '--role=customer', `--user_pass=${ PASSWORD }` );
		// Not called "Devices": WordPress would send the switched-off /my-account/devices/ to it.
		const id = wp( 'post', 'create', '--post_type=page', '--post_status=publish', '--post_title=Block page', '--post_content=<!-- wp:axle-sessions/your-devices /-->', '--porcelain' );
		blockUrl = `/?page_id=${ id }`;
	} );

	test.beforeEach( () => {
		wp( 'option', 'delete', 'axle_sessions_settings' );
		wp( 'axle-sessions', 'settings', '--my-account=on', '--limit-mode=block' );
		wp( 'axle-sessions', 'set-policy', 'customer', '--max-sessions=2' );
		wpEval( `$id = get_user_by( 'login', '${ CUSTOMER }' )->ID;
			foreach ( array( 'session_tokens', 'axle_sessions_history', 'axle_sessions_swap' ) as $key ) { delete_user_meta( $id, $key ); }` );
	} );

	test.afterEach( async () => {
		for ( const context of contexts.splice( 0 ) ) {
			await context.close();
		}
	} );

	test.afterAll( () => {
		wp( 'option', 'delete', 'axle_sessions_settings' );
		wp( 'user', 'delete', CUSTOMER, '--yes' );
		wp( 'plugin', 'deactivate', 'woocommerce' );
	} );

	/**
	 * A browser signed in through WooCommerce's own form.
	 *
	 * @param {import('@playwright/test').Browser} browser   Browser.
	 * @param {string}                             userAgent User agent.
	 * @param {string}                             password  Password.
	 * @return {Promise<import('@playwright/test').Page>} Page.
	 */
	const shopLogin = async ( browser, userAgent, password = PASSWORD ) => {
		const context = await browser.newContext( { userAgent, storageState: { cookies: [], origins: [] } } );
		contexts.push( context );
		const page = await context.newPage();
		await page.goto( '/my-account/' );
		await page.locator( '#username' ).fill( CUSTOMER );
		await page.locator( '#password' ).fill( password );
		await page.locator( 'button[name="login"]' ).click();
		await page.waitForLoadState( 'load' );
		return page;
	};
	const signedIn = async ( page ) => {
		await page.goto( '/my-account/' );
		return 0 === await page.locator( '#username' ).count();
	};

	test( 'a login over the limit on the shop form ends another device and lands in My Account', async ( { browser } ) => {
		const phone = await shopLogin( browser, PHONE );
		await shopLogin( browser, FIREFOX );

		const wrong = await shopLogin( browser, CHROME, 'not-the-password' );
		await expect( wrong ).toHaveURL( /my-account/ );

		const third = await shopLogin( browser, CHROME );
		await expect( third ).toHaveURL( /action=axle_sessions_devices/ );
		await third.locator( '.axle-sessions-swap-device', { hasText: 'iOS' } ).locator( 'button' ).click();

		await expect( third ).toHaveURL( /my-account/ );
		expect( sessionCount() ).toBe( 2 );
		expect( await signedIn( phone ) ).toBe( false );
		await expect( third.locator( '.woocommerce-MyAccount-navigation li' ).nth( -2 ) ).toHaveText( 'Your devices' );
	} );

	test( 'My Account lists devices, signs one out, and signing out this one ends at the login page', async ( { browser } ) => {
		const firefox = await shopLogin( browser, FIREFOX );
		const chrome = await shopLogin( browser, CHROME );

		const response = await chrome.goto( '/my-account/devices/' );
		expect( response.headers()[ 'cache-control' ] ).toContain( 'no-store' );
		expect( await chrome.content() ).not.toMatch( /\b\d+-[0-9a-f]{24}\b/ );
		await expectNoSeriousA11yViolations( chrome, { name: 'My Account, Your devices', include: [ '.axle-sessions-devices' ] } );

		await chrome.locator( '.axle-sessions-devices__sessions tr', { hasText: 'Firefox' } ).getByRole( 'button' ).click();
		await expect( chrome.getByText( 'Device signed out.' ) ).toBeVisible();
		expect( sessionCount() ).toBe( 1 );
		expect( await signedIn( firefox ) ).toBe( false );

		await chrome.goto( '/my-account/devices/' );
		await chrome.locator( '.axle-sessions-devices__sessions tr', { hasText: 'This device' } ).getByRole( 'button' ).click();
		await expect( chrome ).toHaveURL( /wp-login\.php\?loggedout=true/ );
		expect( sessionCount() ).toBe( 0 );
	} );

	test( 'the block shows a sign-in link to visitors and each person their own devices', async ( { browser } ) => {
		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		contexts.push( visitor );
		const out = await visitor.newPage();
		await out.goto( blockUrl );
		await expect( out.getByRole( 'link', { name: 'Sign in to see your devices.' } ) ).toBeVisible();
		await expect( out.locator( '.axle-sessions-devices' ) ).toHaveCount( 0 );
		await expectNoSeriousA11yViolations( out, { name: 'Block, signed out', include: [ '.wp-block-axle-sessions-your-devices' ] } );

		await shopLogin( browser, FIREFOX );
		const chrome = await shopLogin( browser, CHROME );
		const response = await chrome.goto( blockUrl );
		expect( response.headers()[ 'cache-control' ] ).toContain( 'no-store' );
		await expect( chrome.locator( '.axle-sessions-devices__sessions tbody tr' ) ).toHaveCount( 2 );
		await expectNoSeriousA11yViolations( chrome, { name: 'Block, signed in', include: [ '.axle-sessions-devices' ] } );

		await chrome.getByRole( 'link', { name: 'Sign out all other devices' } ).click();
		await chrome.getByRole( 'button', { name: 'Sign out all other devices' } ).click();
		await expect( chrome.getByText( 'All other devices were signed out.' ) ).toBeVisible();
		expect( sessionCount() ).toBe( 1 );

		await chrome.setViewportSize( { width: 360, height: 780 } );
		expect( await chrome.evaluate( () => document.documentElement.scrollWidth - document.documentElement.clientWidth ) ).toBeLessThanOrEqual( 1 );
	} );

	test( 'turned off, My Account has no page and no menu item', async ( { browser } ) => {
		wp( 'axle-sessions', 'settings', '--my-account=off' );
		const page = await shopLogin( browser, CHROME );
		await expect( page.locator( '.woocommerce-MyAccount-navigation' ) ).not.toContainText( 'Your devices' );
		await page.goto( '/my-account/devices/' );
		await expect( page.locator( '.axle-sessions-devices' ) ).toHaveCount( 0 );
	} );
} );
