/**
 * Beyond Optimization: dialog shown when deactivating from the Plugins screen.
 * Asks what to do with the images before following the "Deactivate" link.
 */
( function () {
	'use strict';

	var cfg = window.BeyondOptDeactivate;
	if ( ! cfg ) {
		return;
	}
	var str = cfg.strings || {};

	/**
	 * Translated string with sprintf-style placeholders (%s, %d, %1$d, %2$d).
	 */
	function t( key, fallback ) {
		var text = str[ key ] || fallback;
		var args = Array.prototype.slice.call( arguments, 2 );
		var next = 0;
		return text.replace( /%(\d+\$)?[sd]/g, function ( match, pos ) {
			var value = pos ? args[ parseInt( pos, 10 ) - 1 ] : args[ next++ ];
			return undefined === value ? '' : String( value );
		} );
	}

	var row = document.querySelector( 'tr[data-plugin="' + cfg.plugin + '"]' );
	var link = row && row.querySelector( '.deactivate a' );
	if ( ! link ) {
		return;
	}

	var modified = parseInt( cfg.modified, 10 ) || 0;
	var overlay = null;

	function el( tag, cls, text ) {
		var node = document.createElement( tag );
		if ( cls ) {
			node.className = cls;
		}
		if ( text ) {
			node.textContent = text;
		}
		return node;
	}

	function button( label, cls, onClick ) {
		var b = el( 'button', 'button ' + cls, label );
		b.type = 'button';
		b.addEventListener( 'click', onClick );
		return b;
	}

	function close() {
		if ( overlay ) {
			overlay.remove();
			overlay = null;
		}
	}

	function deactivate() {
		window.location.href = link.href;
	}

	function restoreThenDeactivate( box, actions ) {
		actions.hidden = true;
		var status = el( 'p', 'bo-status', t( 'restoring', 'Restoring…' ) );
		var barWrap = el( 'div', 'bo-bar' );
		var bar = el( 'span' );
		barWrap.appendChild( bar );
		box.appendChild( barWrap );
		box.appendChild( status );

		var start = null;
		var done = 0;

		function step() {
			var body = new FormData();
			body.append( 'action', 'beyondopt_restore' );
			body.append( 'nonce', cfg.nonce );
			fetch( cfg.ajax, { method: 'POST', body: body, credentials: 'same-origin' } )
				.then( function ( r ) {
					if ( ! r.ok ) {
						throw new Error( 'HTTP ' + r.status );
					}
					return r.json();
				} )
				.then( function ( json ) {
					if ( ! json || ! json.success ) {
						throw new Error( t( 'unexpected', 'unexpected response' ) );
					}
					var st = json.data.stats;
					if ( json.data.busy ) {
						// A background batch is finishing: wait and ask again.
						status.textContent = t( 'waiting', 'Waiting for a running batch to finish…' );
						window.setTimeout( step, 3000 );
						return;
					}
					if ( null === start ) {
						start = st.done + json.data.processed;
					}
					done += json.data.processed;
					bar.style.width = ( start ? Math.min( 100, Math.round( done * 100 / start ) ) : 100 ) + '%';
					if ( json.data.finished ) {
						status.textContent = t( 'deactivating', 'Done. Deactivating…' );
						deactivate();
						return;
					}
					status.textContent = t( 'progress', 'Restoring… %1$d of %2$d', done, start );
					window.setTimeout( step, cfg.pause || 1500 );
				} )
				.catch( function ( err ) {
					// No automatic retries: stop and let the user choose.
					status.textContent = t( 'stopped', 'Stopped (%s). The plugin was not deactivated.', err.message );
					actions.hidden = false;
				} );
		}
		step();
	}

	function open( event ) {
		event.preventDefault();
		close();

		overlay = el( 'div', 'bo-modal-overlay' );
		var box = el( 'div', 'bo-modal' );
		box.setAttribute( 'role', 'dialog' );
		box.setAttribute( 'aria-modal', 'true' );

		box.appendChild( el( 'h2', '', t( 'title', 'What should happen to the images?' ) ) );

		var actions = el( 'div', 'bo-modal-actions' );

		if ( modified > 0 ) {
			box.appendChild( el( 'p', '', t( 'modified_text', '%s images have a compressed JPG/PNG. Their originals are saved in the backup folder.', modified ) ) );
			actions.appendChild( button( t( 'restore_and_deactivate', 'Restore the originals and deactivate' ), 'button-primary', function () {
				restoreThenDeactivate( box, actions );
			} ) );
			actions.appendChild( button( t( 'keep_and_deactivate', 'Keep them optimized and deactivate' ), '', deactivate ) );
		} else {
			box.appendChild( el( 'p', '', t( 'untouched_text', 'The originals were never touched: after deactivating, the site shows them exactly as before. The WebP files stay on the server unused, unless you delete them.' ) ) );
			actions.appendChild( button( t( 'deactivate_keep_webp', 'Deactivate and keep the WebP files' ), 'button-primary', deactivate ) );
			actions.appendChild( button( t( 'delete_webp', 'Delete the WebP files and deactivate' ), '', function () {
				restoreThenDeactivate( box, actions );
			} ) );
		}
		actions.appendChild( button( t( 'cancel', 'Cancel' ), 'bo-link', close ) );
		box.appendChild( actions );

		overlay.appendChild( box );
		overlay.addEventListener( 'click', function ( e ) {
			if ( e.target === overlay && ! actions.hidden ) {
				close();
			}
		} );
		document.body.appendChild( overlay );
		box.querySelector( 'button' ).focus();
	}

	link.addEventListener( 'click', open );

	document.addEventListener( 'keydown', function ( e ) {
		if ( 'Escape' === e.key && overlay ) {
			close();
		}
	} );
} )();
