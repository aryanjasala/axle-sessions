const { test, expect, wp, wpEval } = require( './utils' );

const run = ( code ) => wpEval( `${ code }` ).trim();

test.describe( 'Restoring revoked application passwords (round 7)', () => {
	test.beforeAll( () => {
		try {
			wp( 'user', 'delete', 'round7dana', '--yes' );
		} catch ( error ) {
			// Not there yet.
		}
		wp( 'user', 'create', 'round7dana', 'round7dana@example.com', '--role=administrator', '--user_pass=e2e-password-123' );
	} );

	test( 'the account that was cut off may not restore its own keys, and an administrator may', () => {
		const dana = Number( wp( 'user', 'get', 'round7dana', '--field=ID' ) );
		const check = ( who, context ) =>
			run( `wp_set_current_user( ${ who } ); echo \\AryanX\\Axle\\Sessions\\AppPasswordVault::may_restore( ${ dana }, '${ context }' ) ? 'yes' : 'no';` );

		expect( check( dana, 'incident' ) ).toBe( 'no' );
		expect( check( dana, 'cli' ) ).toBe( 'no' );
		expect( check( dana, 'not_me' ) ).toBe( 'yes' );
		expect( check( 1, 'incident' ) ).toBe( 'yes' );
	} );
} );
