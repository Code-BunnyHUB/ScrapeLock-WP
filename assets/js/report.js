/**
 * ScrapeLock – Report tab (3.14.0).
 *
 * - "Print / Save as PDF": the browser's print window (the print style sheet leaves only the report).
 * - The logo: chosen from the media library (an image), shown, or removed.
 *
 * @package ScrapeLock
 */

( function ( $ ) {
	'use strict';

	var i18n = window.pncpReport || {};

	$( function () {
		$( '#pncp-report-print' ).on( 'click', function () {
			window.print();
		} );

		var frame   = null;
		var $id     = $( '#pncp-report-logo-id' );
		var $img    = $( '#pncp-report-logo-preview' );
		var $remove = $( '#pncp-report-logo-remove' );

		$( '#pncp-report-logo-choose' ).on( 'click', function ( event ) {
			event.preventDefault();
			if ( ! window.wp || ! window.wp.media ) {
				return;
			}
			if ( ! frame ) {
				frame = window.wp.media( {
					title: i18n.choose || '',
					button: { text: i18n.use || '' },
					library: { type: 'image' },
					multiple: false
				} );
				frame.on( 'select', function () {
					var item = frame.state().get( 'selection' ).first().toJSON();
					var size = item.sizes && item.sizes.medium ? item.sizes.medium : item;
					$id.val( item.id );
					$img.attr( 'src', size.url ).prop( 'hidden', false );
					$remove.prop( 'hidden', false );
				} );
			}
			frame.open();
		} );

		$remove.on( 'click', function ( event ) {
			event.preventDefault();
			$id.val( '0' );
			$img.attr( 'src', '' ).prop( 'hidden', true );
			$remove.prop( 'hidden', true );
		} );
	} );
}( jQuery ) );
