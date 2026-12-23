const { test, expect, wp, logInAs } = require( './utils' );

const LOGIN = 'round7approve';
const PASSWORD = 'e2e-password-123';
const CHROME = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.0.0 Safari/537.36';
const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1';

test.describe( 'Approve a new sign-in (round 7)', () => {
	const contexts = [];

	test.beforeEach( () => {
		try {
			wp( 'user', 'delete', LOGIN, '--yes' );
		} catch ( error ) {
			// Not there yet.
		}
		wp( 'user', 'create', LOGIN, `${ LOGIN }@example.com`, '--role=editor', `--user_pass=${ PASSWORD }` );
		wp( 'axle-sessions', 'settings', '--approve-device=on' );
	} );

	test.afterEach( async () => {
		while ( contexts.length ) {
			await contexts.pop().close();
		}
		wp( 'option', 'delete', 'axle_sessions_settings' );
	} );

	const open = async ( browser, userAgent ) => {
		const opened = await logInAs( browser, LOGIN, PASSWORD, { userAgent } );
		contexts.push( opened.context );
		return opened;
	};

	test( 'a new browser waits, the signed-in one approves, and the new one gets in', async ( { browser } ) => {
		const laptop = await open( browser, CHROME );
		await laptop.page.goto( '/wp-admin/profile.php' );
		await expect( laptop.page.locator( '#wp-admin-bar-axle-sessions-approval' ) ).toHaveCount( 0 );

		const phone = await open( browser, IPHONE );
		await expect( phone.page ).toHaveURL( /action=axle_sessions_wait/ );
		await expect( phone.page.locator( '#login' ) ).toContainText( 'Approve this sign-in on a browser that is already signed in' );
		// Nothing past the wait page opens.
		await phone.page.goto( '/wp-admin/profile.php' );
		await expect( phone.page ).toHaveURL( /action=axle_sessions_wait/ );

		await laptop.page.goto( '/wp-admin/profile.php' );
		await expect( laptop.page.locator( '#wp-admin-bar-axle-sessions-approval' ) ).toContainText( 'New sign-in waiting' );
		const card = laptop.page.locator( '.axle-sessions-approval' );
		await expect( card ).toContainText( 'Safari on iOS' );
		await card.getByRole( 'button', { name: 'Approve' } ).click();
		await expect( laptop.page.locator( '.axle-sessions-approval' ) ).toContainText( 'Approved' );

		await phone.page.goto( '/wp-login.php?action=axle_sessions_wait' );
		await expect( phone.page ).toHaveURL( /wp-admin/ );
		await phone.page.goto( '/wp-admin/profile.php' );
		await expect( phone.page ).toHaveURL( /profile\.php/ );
	} );

	test( 'denying ends the new session', async ( { browser } ) => {
		const laptop = await open( browser, CHROME );
		const phone = await open( browser, IPHONE );
		await expect( phone.page ).toHaveURL( /action=axle_sessions_wait/ );

		await laptop.page.goto( '/wp-admin/profile.php' );
		await laptop.page.locator( '.axle-sessions-approval' ).getByRole( 'button', { name: 'Deny' } ).click();
		await expect( laptop.page.locator( '.axle-sessions-approval' ) ).toContainText( 'Denied' );

		await phone.page.goto( '/wp-login.php?action=axle_sessions_wait' );
		await expect( phone.page.locator( '#login' ) ).toContainText( 'The sign-in was denied' );
		const devices = JSON.parse( wp( 'axle-sessions', 'list', `--for=${ LOGIN }`, '--format=json' ) );
		expect( devices ).toHaveLength( 1 );
	} );

	test( 'the only browser of an account is never held', async ( { browser } ) => {
		const only = await open( browser, IPHONE );
		await only.page.goto( '/wp-admin/profile.php' );
		await expect( only.page ).toHaveURL( /profile\.php/ );
	} );
} );
