const { test, expect, wp, logInAs } = require( './utils' );

const LOGIN = 'round8approve';
const PASSWORD = 'e2e-password-123';
const CHROME = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.0.0 Safari/537.36';
const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1';

test( 'a held browser stays on the wait page without its logged-in cookie', async ( { browser } ) => {
	try {
		wp( 'user', 'delete', LOGIN, '--yes' );
	} catch ( error ) {
		// Not there yet.
	}
	wp( 'user', 'create', LOGIN, `${ LOGIN }@example.com`, '--role=editor', `--user_pass=${ PASSWORD }` );
	wp( 'axle-sessions', 'settings', '--approve-device=on' );
	const laptop = await logInAs( browser, LOGIN, PASSWORD, { userAgent: CHROME } );
	const phone = await logInAs( browser, LOGIN, PASSWORD, { userAgent: IPHONE } );
	try {
		await expect( phone.page ).toHaveURL( /action=axle_sessions_wait/ );

		await phone.context.clearCookies( { name: /^wordpress_logged_in_/ } );
		await phone.page.goto( '/wp-admin/profile.php' );
		await expect( phone.page ).toHaveURL( /action=axle_sessions_wait/ );

		await laptop.page.goto( '/wp-admin/profile.php' );
		await expect( laptop.page ).toHaveURL( /profile\.php/ );
	} finally {
		await laptop.context.close();
		await phone.context.close();
		wp( 'option', 'delete', 'axle_sessions_settings' );
	}
} );
