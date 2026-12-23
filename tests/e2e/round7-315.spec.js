const { test, expect, wp, wpEval } = require( './utils' );

const SESSIONS = '/wp-admin/users.php?page=user-sessions';
const LOGIN = 'round7check';

const findings = () => JSON.parse( wp( 'axle-sessions', 'check', '--format=json' ) ).filter( ( row ) => row.user === LOGIN );

test.describe( 'Check accounts (round 7)', () => {
	test.beforeEach( () => {
		try {
			wp( 'user', 'delete', LOGIN, '--yes' );
		} catch ( error ) {
			// Not there yet.
		}
		wp( 'user', 'create', LOGIN, `${ LOGIN }@example.com`, '--role=editor', '--user_pass=e2e-password-123' );
		wp( 'user', 'application-password', 'create', LOGIN, 'Forgotten backup', '--porcelain' );
		wp( 'user', 'application-password', 'create', LOGIN, 'Fresh key', '--porcelain' );
		// The first key was made 200 days ago and never used.
		wpEval( `$id = (int) get_user_by( 'login', '${ LOGIN }' )->ID; $keys = get_user_meta( $id, '_application_passwords', true ); $keys[0]['created'] = time() - 200 * DAY_IN_SECONDS; update_user_meta( $id, '_application_passwords', $keys );` );
	} );

	test( 'WP-CLI lists a forgotten key and leaves a fresh one alone', () => {
		const rows = findings();

		expect( rows ).toHaveLength( 1 );
		expect( rows[ 0 ] ).toMatchObject( { type: 'key_unused', key: 'Forgotten backup' } );
	} );

	test( 'the tab lists it and Revoke puts it in the Undo list', async ( { page } ) => {
		await page.goto( SESSIONS + '&tab=check' );
		await page.getByRole( 'link', { name: 'Check accounts' } ).last().click();
		const row = page.locator( '.axle-sessions-check-table tr', { hasText: LOGIN } );
		await expect( row ).toContainText( 'Forgotten backup' );
		await expect( row ).toContainText( 'Never used' );

		await row.getByRole( 'button', { name: /^Revoke/ } ).click();
		await expect( page.locator( '.axle-sessions-notice' ) ).toContainText( 'The application password was revoked' );

		expect( findings() ).toHaveLength( 0 );
		expect( JSON.parse( wp( 'axle-sessions', 'revoked-keys', `--for=${ LOGIN }`, '--format=json' ) ) ).toMatchObject( [ { name: 'Forgotten backup' } ] );
	} );

	test( 'WP-CLI revokes the listed keys only with --yes', () => {
		expect( () => wp( 'axle-sessions', 'check', '--revoke' ) ).toThrow();
		expect( findings() ).toHaveLength( 1 );

		wp( 'axle-sessions', 'check', '--revoke', '--yes' );

		expect( findings() ).toHaveLength( 0 );
	} );
} );
