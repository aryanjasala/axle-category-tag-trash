/**
 * Axle Category & Tag Trash: adds to WooCommerce's "delete this attribute?"
 * question that the attribute can be restored.
 */
( function ( settings ) {
	'use strict';

	document.addEventListener(
		'click',
		function ( event ) {
			if ( ! event.target.closest || ! event.target.closest( 'a.delete' ) ) {
				return;
			}

			// WooCommerce asks with window.confirm() in its own click handler, which runs after this one.
			var ask = window.confirm;
			window.confirm = function ( message ) {
				window.confirm = ask;
				return ask.call( window, message + '\n\n' + settings.note );
			};
			window.setTimeout( function () {
				window.confirm = ask;
			}, 0 );
		},
		true
	);
}( window.axleCategoryTagTrashAttribute || {} ) );
