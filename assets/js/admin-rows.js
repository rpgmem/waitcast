/**
 * Adding and deleting rows on a location's Queues and Desks tabs (#575).
 *
 * The tab is one form, saved by the side column's Save changes. A
 * `data-wc-add` button names a `<template>` and, in `data-wc-into`, where
 * a copy of its `data-wc-new-row` goes; `__KEY__` in the copy's attributes
 * becomes a key no other added row on the page has, so each posts as `new_<kind>s[<key>]`, and whatever says
 * "nothing here yet" for that place (`data-wc-none-for`) leaves. An added
 * row's `data-wc-drop` takes it out again.
 *
 * A saved row's Delete is a checkbox (`data-wc-remove`) that posts its id
 * and applies only on save, so it works with no script; here, ticking it
 * greys the row (`data-wc-removable`) out and disables its other fields, so
 * a required field left empty in it cannot block the save, and a queue's
 * (`data-wc-remove-cascade`) marks its services with it. Unticking undoes
 * both, leaving disabled what the page disabled.
 */
( function ( root ) {
	'use strict';

	var FIELDS = 'input, select, textarea, button';

	/**
	 * The next key for an added row: one above every key on the page.
	 *
	 * @param {Document} doc The document.
	 * @return {number} The key.
	 */
	function nextKey( doc ) {
		var max = 0;
		Array.prototype.forEach.call( doc.querySelectorAll( '[data-wc-new-row]' ), function ( row ) {
			var key = parseInt( row.getAttribute( 'data-wc-new-row' ), 10 );
			if ( key > max ) {
				max = key;
			}
		} );
		return max + 1;
	}

	/**
	 * Add a copy of a template where its button says.
	 *
	 * @param {Document} doc    The document.
	 * @param {Element}  button The `data-wc-add` button.
	 * @return {Element|null} The row added, or null when the page lacks a part.
	 */
	function add( doc, button ) {
		var template = doc.getElementById( button.getAttribute( 'data-wc-add' ) );
		var into = doc.getElementById( button.getAttribute( 'data-wc-into' ) );
		if ( ! template || ! into ) {
			return null;
		}
		var key = String( nextKey( doc ) );
		var row = template.content.querySelector( '[data-wc-new-row]' );
		if ( ! row ) {
			return null;
		}
		row = row.cloneNode( true );
		[ row ].concat( Array.prototype.slice.call( row.querySelectorAll( '*' ) ) ).forEach( function ( node ) {
			Array.prototype.forEach.call( node.attributes, function ( attribute ) {
				if ( -1 !== attribute.value.indexOf( '__KEY__' ) ) {
					node.setAttribute( attribute.name, attribute.value.split( '__KEY__' ).join( key ) );
				}
			} );
		} );
		into.appendChild( row );
		Array.prototype.forEach.call( doc.querySelectorAll( '[data-wc-none-for="' + into.id + '"]' ), function ( none ) {
			none.remove();
		} );
		var first = row.querySelector( 'input:not([type="hidden"])' );
		if ( first ) {
			first.focus();
		}
		return row;
	}

	/**
	 * Take an added row out, with the reasons printed under it.
	 *
	 * @param {Element} button Its `data-wc-drop` button.
	 */
	function drop( button ) {
		var row = button.closest( '[data-wc-new-row]' );
		if ( ! row ) {
			return;
		}
		var errors = row.parentNode.querySelector( '[data-wc-new-error="' + row.getAttribute( 'data-wc-new-row' ) + '"]' );
		if ( errors ) {
			errors.remove();
		}
		row.remove();
	}

	/**
	 * Mark a saved row for deletion, or unmark it.
	 *
	 * @param {Element} box     Its `data-wc-remove` checkbox.
	 * @param {boolean} marked  Whether it is marked.
	 */
	function mark( box, marked ) {
		var row = box.closest( '[data-wc-removable]' );
		if ( ! row ) {
			return;
		}
		row.classList.toggle( 'is-removing', marked );
		Array.prototype.forEach.call( row.querySelectorAll( FIELDS ), function ( field ) {
			if ( field.hasAttribute( 'data-wc-remove' ) ) {
				return;
			}
			if ( marked && ! field.disabled ) {
				field.disabled = true;
				field.setAttribute( 'data-wc-removed', '' );
			} else if ( ! marked && field.hasAttribute( 'data-wc-removed' ) ) {
				field.disabled = false;
				field.removeAttribute( 'data-wc-removed' );
			}
		} );
		if ( box.hasAttribute( 'data-wc-remove-cascade' ) ) {
			Array.prototype.forEach.call( row.querySelectorAll( '[data-wc-remove]' ), function ( inner ) {
				if ( inner !== box ) {
					inner.checked = marked;
					mark( inner, marked );
				}
			} );
		}
	}

	/**
	 * Wire the page.
	 *
	 * @param {Window} win The window.
	 * @return {number} How many Delete checkboxes were found.
	 */
	function init( win ) {
		var doc = win.document;
		doc.addEventListener( 'click', function ( event ) {
			var target = event.target instanceof win.Element ? event.target : null;
			var adder = target ? target.closest( '[data-wc-add]' ) : null;
			if ( adder ) {
				add( doc, adder );
				return;
			}
			var dropper = target ? target.closest( '[data-wc-drop]' ) : null;
			if ( dropper ) {
				drop( dropper );
			}
		} );
		doc.addEventListener( 'change', function ( event ) {
			var box = event.target;
			if ( box instanceof win.Element && box.hasAttribute( 'data-wc-remove' ) ) {
				mark( box, box.checked );
			}
		} );
		// A refused save prints the rows it was told to delete still ticked.
		var boxes = doc.querySelectorAll( '[data-wc-remove]' );
		Array.prototype.forEach.call( boxes, function ( box ) {
			if ( box.checked ) {
				mark( box, true );
			}
		} );
		return boxes.length;
	}

	if ( typeof module === 'object' && module.exports ) {
		module.exports = { init: init, add: add, drop: drop, mark: mark, nextKey: nextKey };
		return;
	}

	if ( 'loading' === root.document.readyState ) {
		root.document.addEventListener( 'DOMContentLoaded', function () {
			init( root );
		} );
	} else {
		init( root );
	}
}( typeof window !== 'undefined' ? window : this ) );
