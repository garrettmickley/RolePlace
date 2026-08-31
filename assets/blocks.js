( function ( blocks, element, i18n, blockEditor ) {
	'use strict';
	var el = element.createElement;
	var useBlockProps = blockEditor.useBlockProps;

	blocks.registerBlockType( 'roleplace/conversation', {
		apiVersion: 3,
		title: i18n.__( 'RolePlace Conversation', 'roleplace' ),
		description: i18n.__( 'Displays the Character’s current conversation batch.', 'roleplace' ),
		icon: 'format-chat',
		category: 'widgets',
		supports: { html: false },
		edit: function () {
			return el( 'div', useBlockProps( { className: 'roleplace roleplace-editor-placeholder' } ),
				el( 'strong', null, i18n.__( 'RolePlace Conversation', 'roleplace' ) ),
				el( 'p', null, i18n.__( 'The current private message batch appears here on the assigned Place page.', 'roleplace' ) )
			);
		},
		save: function () { return null; }
	} );

	blocks.registerBlockType( 'roleplace/interaction', {
		apiVersion: 3,
		title: i18n.__( 'RolePlace Interaction', 'roleplace' ),
		description: i18n.__( 'Displays Character creation or the Action and Dialogue form.', 'roleplace' ),
		icon: 'edit-page',
		category: 'widgets',
		supports: { html: false },
		edit: function () {
			return el( 'div', useBlockProps( { className: 'roleplace roleplace-editor-placeholder' } ),
				el( 'strong', null, i18n.__( 'RolePlace Interaction', 'roleplace' ) ),
				el( 'p', null, i18n.__( 'Character creation or Action and Dialogue inputs appear here.', 'roleplace' ) )
			);
		},
		save: function () { return null; }
	} );
} )( window.wp.blocks, window.wp.element, window.wp.i18n, window.wp.blockEditor );
