/* ScrapeLock 3.18.0: "No copy protection on this page" in the block editor. */
( function ( wp, texts ) {
	'use strict';
	if ( ! wp || ! wp.plugins || ! texts ) {
		return;
	}
	var FIELD = 'pncp_copy_off';
	// WordPress 6.6 moved the panel from wp.editPost to wp.editor.
	var Panel = ( wp.editor && wp.editor.PluginDocumentSettingPanel ) || ( wp.editPost && wp.editPost.PluginDocumentSettingPanel );
	if ( ! Panel ) {
		return;
	}
	wp.plugins.registerPlugin( 'pncp-copy-off', {
		icon: null,
		render: function () {
			var off = wp.data.useSelect( function ( select ) {
				return select( 'core/editor' ).getEditedPostAttribute( FIELD );
			}, [] );
			var edit = wp.data.useDispatch( 'core/editor' ).editPost;
			if ( undefined === off ) {
				return null;
			}
			return wp.element.createElement(
				Panel,
				{ name: 'pncp-copy-off', title: texts.title },
				wp.element.createElement( wp.components.ToggleControl, {
					label: texts.label,
					help: texts.help,
					checked: !! off,
					disabled: !! texts.locked,
					__nextHasNoMarginBottom: true,
					onChange: function ( value ) {
						var change = {};
						change[ FIELD ] = value;
						edit( change );
					}
				} )
			);
		}
	} );
}( window.wp, window.pncpEditor ) );
