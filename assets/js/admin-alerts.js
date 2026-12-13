/**
 * WaitCast → Alerts (#286): the kind switch, the Where tree, the durations,
 * the preview, the confirmation before an emergency and Use again.
 *
 * Every part of the form works without this script: it only hides what the
 * chosen kind does not use (and disables its fields, so they do not post),
 * and asks once more before an emergency notice goes. The strings live in
 * the template, so the script holds none.
 */
( function ( root ) {
	'use strict';

	/**
	 * Whether an element is for a kind: its `data-wc-alerts-only` lists the
	 * kinds, separated by spaces.
	 *
	 * @param {Element} el   The element.
	 * @param {string}  kind The kind.
	 * @return {boolean} Whether it shows for that kind.
	 */
	function isFor( el, kind ) {
		return ( el.getAttribute( 'data-wc-alerts-only' ) || '' ).split( ' ' ).indexOf( kind ) !== -1;
	}

	/**
	 * Wire the form.
	 *
	 * @param {Window} win The window.
	 * @return {{kind: function(): string, sync: function(): void, reuse: function(Element): void}|null} The controls, or null without the form.
	 */
	function init( win ) {
		var doc = win.document;
		var form = doc.querySelector( '[data-wc-alerts]' );
		if ( ! form ) {
			return null;
		}
		var all = form.querySelector( '[data-wc-alerts-all]' );
		var title = form.querySelector( '[data-wc-alerts-title]' );
		var body = form.querySelector( '[data-wc-alerts-body]' );
		var other = form.querySelector( '[data-wc-alerts-other]' );
		var custom = form.querySelector( '[data-wc-alerts-custom]' );
		var preview = form.querySelector( '[data-wc-alerts-preview]' );
		var screen = form.querySelector( '[data-wc-alerts-screen]' );
		var confirmBox = form.querySelector( '[data-wc-alerts-confirm]' );
		var submit = form.querySelector( '[data-wc-alerts-submit]' );
		var confirmed = false;

		function kind() {
			var checked = form.querySelector( '[data-wc-alerts-kind]:checked' );
			return checked ? checked.value : 'message';
		}

		function level() {
			return form.querySelector( '[data-wc-alerts-level]:checked' );
		}

		function show( name, text ) {
			var el = form.querySelector( '[data-wc-alerts-show="' + name + '"]' );
			if ( el ) {
				el.textContent = text;
			}
		}

		function setOnly( current ) {
			form.querySelectorAll( '[data-wc-alerts-only]' ).forEach( function ( el ) {
				var on = isFor( el, current );
				el.hidden = ! on;
				el.querySelectorAll( 'input, textarea, select' ).forEach( function ( field ) {
					field.disabled = ! on;
				} );
				if ( el.matches( 'input' ) ) {
					el.disabled = ! on;
				}
			} );
		}

		function durations( current ) {
			var checked = form.querySelector( 'input[name="minutes"]:checked' );
			if ( checked && ! checked.disabled ) {
				return;
			}
			var fallback = Array.prototype.find.call( form.querySelectorAll( '[data-wc-alerts-default]' ), function ( input ) {
				return ( input.getAttribute( 'data-wc-alerts-default' ) || '' ).split( ' ' ).indexOf( current ) !== -1;
			} );
			if ( fallback ) {
				fallback.checked = true;
			}
		}

		function customField() {
			if ( ! custom ) {
				return;
			}
			var on = !! ( other && other.checked );
			custom.hidden = ! on;
			var input = custom.querySelector( 'input' );
			if ( input ) {
				input.required = on;
				input.disabled = ! on;
			}
		}

		/**
		 * The tree: every location holds the rest; a location holds its
		 * panels, which show it by being ticked with it.
		 */
		function tree() {
			var everywhere = !! ( all && all.checked && ! all.disabled );
			form.querySelectorAll( '[data-wc-alerts-location]' ).forEach( function ( item ) {
				var parent = item.querySelector( '[data-wc-alerts-parent]' );
				var children = item.querySelectorAll( '[data-wc-alerts-child]' );
				parent.disabled = everywhere;
				var ticked = 0;
				children.forEach( function ( child ) {
					child.disabled = everywhere || parent.checked;
					if ( parent.checked ) {
						child.checked = true;
					}
					if ( child.checked ) {
						ticked++;
					}
				} );
				parent.indeterminate = ! parent.checked && ticked > 0 && ticked < children.length;
			} );
		}

		function where() {
			var names = [];
			if ( all && all.checked && ! all.disabled ) {
				return [ all.getAttribute( 'data-wc-alerts-label' ) ];
			}
			form.querySelectorAll( '[data-wc-alerts-parent], [data-wc-alerts-child]' ).forEach( function ( input ) {
				if ( input.checked && ! input.disabled ) {
					names.push( input.getAttribute( 'data-wc-alerts-label' ) );
				}
			} );
			return names;
		}

		function minutes() {
			var checked = form.querySelector( 'input[name="minutes"]:checked' );
			if ( ! checked ) {
				return '';
			}
			if ( 'other' === checked.value ) {
				var input = custom ? custom.querySelector( 'input' ) : null;
				return input ? input.value : '';
			}
			return checked.value;
		}

		function draw() {
			if ( ! preview || ! screen ) {
				return;
			}
			var current = kind();
			var chosen = level();
			preview.hidden = false;
			screen.className = 'wc-alerts-screen ' + ( 'emergency' === current ? 'is-level-' + ( chosen ? chosen.value : 'red' ) : 'is-message' );
			show( 'level', 'emergency' === current && chosen ? chosen.getAttribute( 'data-wc-alerts-label' ) : '' );
			show( 'title', title ? title.value : '' );
			show( 'body', body ? body.value : '' );
		}

		function ask( open ) {
			if ( ! confirmBox ) {
				return;
			}
			confirmBox.hidden = ! open;
			if ( submit ) {
				submit.hidden = open;
			}
			if ( open ) {
				var chosen = level();
				confirmBox.querySelector( '[data-wc-alerts-sum="level"]' ).textContent = chosen ? chosen.getAttribute( 'data-wc-alerts-label' ) : '';
				confirmBox.querySelector( '[data-wc-alerts-sum="where"]' ).textContent = where().join( ', ' );
				confirmBox.querySelector( '[data-wc-alerts-sum="minutes"]' ).textContent = minutes();
				var yes = confirmBox.querySelector( '[data-wc-alerts-yes]' );
				if ( yes ) {
					yes.focus();
				}
			}
		}

		/**
		 * Show the rest of the form only once it has somewhere to go
		 * (#419): until a location, a panel or every location is ticked,
		 * a prompt stands in for the level, the text, the duration and
		 * Send, so nothing is written for a target nobody chose.
		 */
		function target() {
			var rest = form.querySelector( '[data-wc-alerts-rest]' );
			var prompt = form.querySelector( '[data-wc-alerts-prompt]' );
			var none = 0 === where().length;
			if ( rest ) {
				rest.hidden = none;
			}
			if ( prompt ) {
				prompt.hidden = ! none;
			}
		}

		function sync() {
			var current = kind();
			setOnly( current );
			durations( current );
			customField();
			tree();
			target();
			draw();
			ask( false );
		}

		/**
		 * Fill the form with an alert sent before.
		 *
		 * @param {Element} button The Use again button.
		 */
		function reuse( button ) {
			var want = button.getAttribute( 'data-kind' );
			var radio = form.querySelector( '[data-wc-alerts-kind][value="' + want + '"]' );
			if ( radio ) {
				radio.checked = true;
			}
			var slug = button.getAttribute( 'data-level' );
			var choice = slug ? form.querySelector( '[data-wc-alerts-level][value="' + slug + '"]' ) : null;
			if ( choice ) {
				choice.checked = true;
			}
			if ( title ) {
				title.value = button.getAttribute( 'data-title' ) || '';
			}
			if ( body ) {
				body.value = button.getAttribute( 'data-body' ) || '';
			}
			sync();
			var rest = form.querySelector( '[data-wc-alerts-rest]' );
			if ( rest && rest.hidden ) {
				// No target yet (#419): the first one is the next step.
				var first = form.querySelector( '[data-wc-alerts-all]:not([disabled]), [data-wc-alerts-parent], [data-wc-alerts-child]' );
				if ( first ) {
					first.focus();
				}
				return;
			}
			if ( title ) {
				title.focus();
			}
		}

		form.addEventListener( 'change', function ( event ) {
			var target = event.target;
			if ( target.matches( '[data-wc-alerts-child]' ) && ! target.checked ) {
				var item = target.closest( '[data-wc-alerts-location]' );
				var parent = item ? item.querySelector( '[data-wc-alerts-parent]' ) : null;
				if ( parent ) {
					parent.checked = false;
				}
			}
			if ( target.matches( '[data-wc-alerts-parent]' ) && ! target.checked ) {
				target.closest( '[data-wc-alerts-location]' ).querySelectorAll( '[data-wc-alerts-child]' ).forEach( function ( child ) {
					child.checked = false;
				} );
			}
			sync();
		} );
		form.addEventListener( 'input', draw );
		form.addEventListener( 'submit', function ( event ) {
			if ( 'emergency' !== kind() || confirmed ) {
				return;
			}
			event.preventDefault();
			ask( true );
		} );
		if ( confirmBox ) {
			confirmBox.addEventListener( 'click', function ( event ) {
				if ( event.target.closest( '[data-wc-alerts-no]' ) ) {
					ask( false );
				}
				if ( event.target.closest( '[data-wc-alerts-yes]' ) ) {
					confirmed = true;
					if ( typeof form.requestSubmit === 'function' ) {
						form.requestSubmit();
					} else {
						form.submit();
					}
					confirmed = false;
				}
			} );
		}

		var recent = doc.querySelector( '[data-wc-alerts-recent]' );
		if ( recent ) {
			recent.hidden = false;
			recent.addEventListener( 'click', function ( event ) {
				var button = event.target.closest( '[data-wc-alerts-reuse]' );
				if ( button ) {
					reuse( button );
				}
			} );
		}

		sync();
		return { kind: kind, sync: sync, reuse: reuse };
	}

	if ( typeof module === 'object' && module.exports ) {
		module.exports = { init: init, isFor: isFor };
	} else if ( root.document ) {
		if ( root.document.readyState === 'loading' ) {
			root.document.addEventListener( 'DOMContentLoaded', function () {
				init( root );
			} );
		} else {
			init( root );
		}
	}
}( typeof window !== 'undefined' ? window : this ) );
