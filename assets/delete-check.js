/**
 * Axle Category & Tag Trash: before a term is deleted, shows what still uses it.
 *
 * On a term list it steps in front of core's row Delete and bulk Delete: it asks
 * the server where the terms are used, and when something uses them it shows
 * those places, with a redirect for their address, before anything is deleted.
 * When nothing uses them, or the check fails, core's own delete runs unchanged.
 *
 * On the term edit screen it lists the places once the screen is shown, and
 * saves a redirect picked under "If this term is deleted" before the Delete link goes.
 */
( function ( $, settings ) {
	'use strict';

	if ( ! settings ) {
		return;
	}

	// Set while a click or submit is handed back to core, so this script lets it through.
	var passing = false;

	function post( action, data ) {
		return $.ajax( {
			url: window.ajaxurl,
			method: 'POST',
			timeout: 15000,
			data: $.extend( { action: action, _ajax_nonce: settings.nonce, taxonomy: settings.taxonomy }, data ),
		} );
	}

	function el( tag, attrs, text ) {
		var $el = $( document.createElement( tag ) );
		if ( attrs ) {
			$el.attr( attrs );
		}
		if ( undefined !== text ) {
			$el.text( text );
		}
		return $el;
	}

	function list( items ) {
		var $list = el( 'ul', { class: 'actt-usage__list' } );
		items.forEach( function ( item ) {
			var $place = item.url ? el( 'a', { href: item.url }, item.place ) : el( 'strong', null, item.place );
			$list.append( el( 'li' ).append( $place, document.createTextNode( ': ' + item.effect ) ) );
		} );
		return $list;
	}

	/**
	 * Builds the box that lists the places, with the redirect and the buttons.
	 *
	 * @param {string}  key    Unique part of the IDs inside.
	 * @param {Object}  data   The server's answer.
	 * @param {boolean} single One term, or a bulk delete.
	 * @return {Object} The box and its parts.
	 */
	function box( key, data, single ) {
		var titleId = 'actt-usage-title-' + key;
		var $box = el( 'div', { class: 'notice notice-warning inline actt-usage', role: 'group', 'aria-labelledby': titleId } );
		var $select = null;

		$box.append( el( 'p', { id: titleId, class: 'actt-usage__title', tabindex: '-1' } ).append( el( 'strong', null, data.title ) ) );
		if ( single ) {
			$box.append( list( data.terms[ 0 ].items ) );
		} else {
			data.terms.forEach( function ( term ) {
				$box.append( el( 'p', { class: 'actt-usage__term' } ).append( el( 'strong', null, term.name ) ) );
				$box.append( list( term.items ) );
			} );
		}
		$box.append( el( 'p', null, single ? settings.i18n.undo : settings.i18n.undoMany ) );
		if ( data.note ) {
			$box.append( el( 'p', { class: 'description' }, data.note ) );
		}

		if ( data.redirect ) {
			var selectId = 'actt-usage-target-' + key;
			$select = el( 'select', { id: selectId } );
			$select.append( el( 'option', { value: '0' }, settings.i18n.noRedirect ) );
			data.choices.forEach( function ( choice ) {
				$select.append( el( 'option', { value: String( choice[ 0 ] ) }, choice[ 1 ] ) );
			} );
			$select.val( String( data.target || 0 ) );
			$box.append(
				el( 'p', { class: 'actt-usage__redirect' } ).append(
					el( 'label', { for: selectId }, single ? settings.i18n.redirectOne : settings.i18n.redirectMany ),
					' ',
					$select
				)
			);
			if ( settings.i18n.follows ) {
				$box.append( el( 'p', { class: 'description' }, settings.i18n.follows ) );
			}
		}

		var $yes = el( 'button', { type: 'button', class: 'button button-primary' }, single ? settings.i18n.deleteOne : settings.i18n.deleteMany );
		var $no = el( 'button', { type: 'button', class: 'button-link' }, settings.i18n.cancel );
		$box.append( el( 'p', { class: 'actt-usage__actions' } ).append( $yes, ' ', $no ) );

		return { $box: $box, $select: $select, $yes: $yes, $no: $no, original: String( data.target || 0 ) };
	}

	// Saves the redirect when one was picked, then goes on.
	function plan( parts, ids ) {
		if ( ! parts.$select || parts.$select.val() === parts.original ) {
			return $.Deferred().resolve().promise();
		}
		return post( settings.planAction, { terms: ids, target: parts.$select.val() } ).then( function ( response ) {
			return response && response.success ? response : $.Deferred().reject().promise();
		} );
	}

	function failed( parts ) {
		parts.$yes.prop( 'disabled', false );
		parts.$box.find( '.actt-usage__error' ).remove();
		parts.$box.find( '.actt-usage__actions' ).before( el( 'p', { class: 'actt-usage__error' }, settings.i18n.planFailed ) );
		wp.a11y.speak( settings.i18n.planFailed, 'assertive' );
	}

	function wire( parts, close, go ) {
		parts.$no.on( 'click', close );
		parts.$box.on( 'keydown', function ( event ) {
			if ( 'Escape' === event.key ) {
				event.preventDefault();
				close();
			}
		} );
		parts.$yes.on( 'click', function () {
			parts.$yes.prop( 'disabled', true );
			go();
		} );
		parts.$box.find( '.actt-usage__title' ).trigger( 'focus' );
	}

	/**
	 * Hands a row's Delete link back to core.
	 *
	 * @param {Element} link      The link.
	 * @param {boolean} confirmed The person already confirmed in the box, so core does not ask again.
	 */
	function passLink( link, confirmed ) {
		var notice = window.showNotice;
		var warn = notice && notice.warn;
		if ( confirmed && warn ) {
			notice.warn = function () {
				return true;
			};
		}
		passing = true;
		try {
			link.click();
		} finally {
			passing = false;
			if ( confirmed && warn ) {
				notice.warn = warn;
			}
		}
	}

	function passForm( form, submitter ) {
		passing = true;
		try {
			if ( form.requestSubmit ) {
				form.requestSubmit( submitter );
			} else {
				form.submit();
			}
		} finally {
			passing = false;
		}
	}

	// One row's Delete.
	function checkRow( link ) {
		var $row = $( link ).closest( 'tr' );
		var id = String( $row.attr( 'id' ) || '' ).replace( 'tag-', '' );
		var $open = $row.next( '.actt-usage-row' );

		if ( $open.length ) {
			$open.find( '.actt-usage__title' ).trigger( 'focus' );
			return;
		}

		$row.attr( 'aria-busy', 'true' );
		wp.a11y.speak( settings.i18n.checking );
		post( settings.usageAction, { terms: [ id ] } )
			.done( function ( response ) {
				$row.removeAttr( 'aria-busy' );
				if ( ! response || ! response.success || ! response.data.terms.length ) {
					passLink( link, false );
					return;
				}

				var parts = box( id, response.data, true );
				var columns = $row.closest( 'table' ).find( 'thead tr' ).first().children().length || 1;
				var $panel = el( 'tr', { class: 'inline-edit-row actt-usage-row' } ).append( el( 'td', { colspan: columns, class: 'colspanchange' } ).append( parts.$box ) );
				$row.after( $panel );
				wp.a11y.speak( response.data.title );

				wire(
					parts,
					function () {
						$panel.remove();
						link.focus();
					},
					function () {
						plan( parts, [ id ] )
							.done( function () {
								$panel.remove();
								passLink( link, true );
							} )
							.fail( function () {
								failed( parts );
							} );
					}
				);
			} )
			.fail( function () {
				$row.removeAttr( 'aria-busy' );
				passLink( link, false );
			} );
	}

	// Bulk Delete.
	function checkBulk( form, submitter, ids ) {
		$( '.actt-usage-bulk' ).remove();
		wp.a11y.speak( settings.i18n.checking );
		post( settings.usageAction, { terms: ids } )
			.done( function ( response ) {
				if ( ! response || ! response.success || ! response.data.terms.length ) {
					passForm( form, submitter );
					return;
				}

				var parts = box( 'bulk', response.data, false );
				var $panel = el( 'div', { class: 'actt-usage-bulk' } ).append( parts.$box );
				var $nav = $( form ).find( '.tablenav.top' ).first();
				if ( $nav.length ) {
					$nav.after( $panel );
				} else {
					$( form ).prepend( $panel );
				}
				wp.a11y.speak( response.data.title );

				wire(
					parts,
					function () {
						$panel.remove();
						submitter.focus();
					},
					function () {
						plan( parts, ids )
							.done( function () {
								$panel.remove();
								passForm( form, submitter );
							} )
							.fail( function () {
								failed( parts );
							} );
					}
				);
			} )
			.fail( function () {
				passForm( form, submitter );
			} );
	}

	// Capture phase on the document, so this runs before core's handlers on the list.
	document.addEventListener(
		'click',
		function ( event ) {
			var link = event.target && event.target.closest ? event.target.closest( '#the-list a.delete-tag' ) : null;
			if ( ! link || passing ) {
				return;
			}
			event.preventDefault();
			event.stopPropagation();
			event.stopImmediatePropagation();
			checkRow( link );
		},
		true
	);

	document.addEventListener(
		'submit',
		function ( event ) {
			var form = event.target;
			var submitter = event.submitter;
			if ( passing || ! form || 'posts-filter' !== form.id || ! submitter || ( 'doaction' !== submitter.id && 'doaction2' !== submitter.id ) ) {
				return;
			}

			var action = $( 'doaction2' === submitter.id ? '#bulk-action-selector-bottom' : '#bulk-action-selector-top' ).val();
			var ids = $( form )
				.find( '#the-list input[type="checkbox"]:checked' )
				.map( function () {
					return this.value;
				} )
				.get();
			if ( 'delete' !== action || ! ids.length ) {
				return;
			}

			event.preventDefault();
			event.stopPropagation();
			event.stopImmediatePropagation();
			checkBulk( form, submitter, ids );
		},
		true
	);

	// The edit screen: the "Where it is used" list is loaded after the screen is shown.
	$( '.actt-usage-field__body' ).each( function () {
		var $body = $( this );
		post( settings.fieldAction, { term: $body.data( 'term' ) } )
			.done( function ( response ) {
				if ( ! response || ! response.success ) {
					$body.empty().append( el( 'p', null, settings.i18n.fieldFailed ) );
					return;
				}
				$body.empty();
				if ( response.data.items.length ) {
					$body.append( list( response.data.items ), el( 'p', { class: 'description' }, settings.i18n.kept ) );
				} else {
					$body.append( el( 'p', null, settings.i18n.nothing ) );
				}
				if ( response.data.note ) {
					$body.append( el( 'p', { class: 'description' }, response.data.note ) );
				}
			} )
			.fail( function () {
				$body.empty().append( el( 'p', null, settings.i18n.fieldFailed ) );
			} );
	} );

	function editScreenFailed( select ) {
		$( select ).siblings( '.actt-usage__error' ).remove();
		$( select ).after( el( 'p', { class: 'actt-usage__error' }, settings.i18n.planFailed ) );
		wp.a11y.speak( settings.i18n.planFailed, 'assertive' );
	}

	// The edit screen: save a redirect picked under "If this term is deleted" before the Delete link goes.
	document.addEventListener(
		'click',
		function ( event ) {
			var link = event.target && event.target.closest ? event.target.closest( '#delete-link a.delete' ) : null;
			var select = document.getElementById( 'axle_category_tag_trash_redirect_to' );
			var shown = document.querySelector( 'input[name="axle_category_tag_trash_redirect_shown"]' );
			if ( ! link || passing || ! select || ! shown || select.value === shown.value ) {
				return;
			}

			event.preventDefault();
			event.stopPropagation();
			event.stopImmediatePropagation();

			// Core's own question first, then the redirect, then the delete.
			if ( window.showNotice && ! window.showNotice.warn() ) {
				return;
			}
			post( settings.planAction, { terms: [ $( 'input[name="tag_ID"]' ).val() ], target: select.value } )
				.done( function ( response ) {
					if ( response && response.success ) {
						window.location.href = link.href;
						return;
					}
					editScreenFailed( select );
				} )
				.fail( function () {
					editScreenFailed( select );
				} );
		},
		true
	);
} )( jQuery, window.axleCategoryTagTrashDeleteCheck );
