/**
 * The "Your devices" block in the editor. It is drawn by PHP on the site, and
 * the editor only shows what it is: nobody's devices are listed here.
 */
( function ( blocks, element, blockEditor, components, i18n ) {
	const { createElement } = element;
	const { __ } = i18n;

	blocks.registerBlockType( 'axle-sessions/your-devices', {
		edit: function Edit() {
			return createElement(
				'div',
				blockEditor.useBlockProps(),
				createElement( components.Placeholder, {
					icon: 'desktop',
					label: __( 'Your devices', 'axle-sessions' ),
					instructions: __( 'Each signed-in visitor sees their own devices here and can sign one out. Signed-out visitors see a sign-in link.', 'axle-sessions' ),
				} )
			);
		},
		save: () => null,
	} );
} )( window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components, window.wp.i18n );
