/**
 * Axle Category & Tag Trash: shows an Undo notice after a term is deleted from a term list.
 *
 * Core deletes terms over admin-ajax (action "delete-tag") and answers "1" on
 * success. This listens for that response instead of replacing core's handler,
 * then asks the server whether the term really went to the trash: a filter can
 * let a term go for good, and only a term in the trash gets an Undo.
 */
( function ( $, settings ) {
	'use strict';

	var lastName = '';

	function format( template, value ) {
		return template.replace( '%s', value );
	}

	// The "View Category & Tag Trash (N)" link under the table is rendered on page load, so keep it in step.
	function bumpTrashCount() {
		$( '.axle-category-tag-trash-note a' ).text( function ( index, text ) {
			return text.replace( /\((\d+)\)/, function ( match, count ) {
				return '(' + ( Number( count ) + 1 ) + ')';
			} );
		} );
	}

	function addNotice( $notice ) {
		$( '.axle-category-tag-trash-undo' ).remove();
		$( '.wp-header-end' ).first().after( $notice );
		$( document ).trigger( 'wp-updates-notice-added' );
	}

	// The term did not go to the trash, so say so instead of offering an Undo that cannot work.
	function showGone( name ) {
		var $notice = $( '<div class="notice notice-warning is-dismissible axle-category-tag-trash-undo"><p></p></div>' );
		$notice.find( 'p' ).text( format( settings.i18n.gone, name ) );
		addNotice( $notice );
		wp.a11y.speak( $notice.text() );
	}

	function showNotice( itemId, name, canUndo, note ) {
		var $notice = $( '<div class="notice notice-success is-dismissible axle-category-tag-trash-undo"><p></p></div>' );
		var $text = $( '<span></span>' ).text( format( settings.i18n.moved, name ) + ' ' + ( note ? note + ' ' : '' ) );
		// Looks like core's Undo link; a button, because it restores over Ajax.
		var $button = $( '<button type="button" class="button-link"></button>' ).text( settings.i18n.undo );

		$notice.find( 'p' ).append( $text, canUndo ? $button : null );
		addNotice( $notice );
		wp.a11y.speak( $text.text() );

		$button.on( 'click', function () {
			$button.prop( 'disabled', true ).text( settings.i18n.restoring );
			$notice.attr( 'aria-busy', 'true' );
			$button.after( $( '<span class="spinner is-active actt-spinner"></span>' ) );

			$.post( window.ajaxurl, {
				action: settings.action,
				_ajax_nonce: settings.nonce,
				item: itemId,
			} )
				.done( function ( response ) {
					$text.text( format( settings.i18n.restored, response.data.name ) );
					$button.remove();
					wp.a11y.speak( $text.text() );
					// Reload so the term, its count and its children show in the table again.
					window.location.reload();
				} )
				.fail( function ( xhr ) {
					var message = xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data.message : settings.i18n.failed;
					$notice.removeClass( 'notice-success' ).addClass( 'notice-error' ).attr( 'aria-busy', 'false' ).find( '.spinner' ).remove();
					$text.text( message + ' ' + settings.i18n.retry );
					$button.remove();
					wp.a11y.speak( $text.text(), 'assertive' );
				} );
		} );
	}

	$( '#the-list' ).on( 'click', '.delete-tag', function () {
		lastName = $( this ).closest( 'tr' ).find( '.row-title' ).text();
	} );

	$( document ).on( 'ajaxSuccess', function ( event, xhr, ajaxSettings ) {
		if ( typeof ajaxSettings.data !== 'string' || ajaxSettings.data.indexOf( 'action=delete-tag' ) === -1 ) {
			return;
		}
		if ( String( xhr.responseText ).trim() !== '1' ) {
			return;
		}

		var params = new URLSearchParams( ajaxSettings.data );
		var name = lastName;

		$.post( window.ajaxurl, {
			action: settings.keptAction,
			_ajax_nonce: settings.keptNonce,
			term_id: params.get( 'tag_ID' ),
			taxonomy: params.get( 'taxonomy' ),
		} ).done( function ( response ) {
			if ( ! response || ! response.success ) {
				return;
			}
			if ( ! response.data.kept ) {
				showGone( name );
				return;
			}
			showNotice( response.data.item, name, response.data.undo, response.data.note );
			bumpTrashCount();
		} );
	} );
} )( jQuery, window.axleCategoryTagTrashScreen );
