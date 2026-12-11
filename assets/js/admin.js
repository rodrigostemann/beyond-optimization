/**
 * Beyond Optimization: batches run from the browser.
 * One request at a time with a pause between batches, so neither the host nor its firewall is
 * flooded. If a background batch (WP-Cron) is already working, the server answers "busy" and
 * the page waits longer (3 s) before asking again.
 */
( function () {
	'use strict';

	var cfg = window.BeyondOpt || {};
	var str = cfg.strings || {};
	var $ = function ( id ) { return document.getElementById( id ); };

	/**
	 * Translated string with sprintf-style placeholders (%s, %d, %1$s, %2$d).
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

	var startBtn = $( 'bo-start' );
	var pauseBtn = $( 'bo-pause' );
	var restoreBtn = $( 'bo-restore' );
	var progress = $( 'bo-progress' );
	var bar = $( 'bo-bar' );
	var status = $( 'bo-status' );
	var ring = document.querySelector( '.bo-ring' );

	var running = false;
	var paused = false;
	var mode = 'beyondopt_batch';
	var processed = 0;
	var errors = 0;

	// Quality: show the value while the slider moves.
	var quality = $( 'bo-quality' );
	if ( quality ) {
		quality.addEventListener( 'input', function () {
			$( 'bo-quality-out' ).textContent = quality.value;
		} );
	}

	function errorsText() {
		return errors ? t( 'with_errors', ' · %d with errors', errors ) : '';
	}

	function render( data ) {
		var st = data.stats;
		var pct = mode === 'beyondopt_batch'
			? st.percent
			: ( st.total ? Math.floor( st.done * 100 / st.total ) : 0 );

		ring.style.setProperty( '--p', pct );
		$( 'bo-pct' ).textContent = pct + '%';
		$( 'bo-done' ).textContent = data.text.done;
		$( 'bo-total' ).textContent = data.text.total;
		bar.style.width = ( mode === 'beyondopt_batch' ? pct : 100 - pct ) + '%';

		var saving = $( 'bo-saving' );
		if ( st.before > 0 ) {
			var strong = document.createElement( 'strong' );
			strong.textContent = '−' + parseInt( st.saving_pct, 10 ) + '%';
			saving.textContent = t( 'saving', 'They weighed %1$s, now %2$s', data.text.before, data.text.after ) + ' · ';
			saving.appendChild( strong );
		} else {
			saving.textContent = t( 'no_savings', 'No images optimized yet.' );
		}
	}

	function setStatus( text ) {
		status.textContent = text;
	}

	function finish( message ) {
		running = false;
		pauseBtn.hidden = true;
		startBtn.disabled = false;
		if ( restoreBtn ) {
			restoreBtn.disabled = false;
		}
		setStatus( message );
		startBtn.textContent = t( 'done_reload', 'Done · reload' );
		startBtn.onclick = function () { window.location.reload(); };
	}

	function step() {
		if ( paused ) {
			running = false;
			setStatus( t( 'paused', 'Paused · %d processed.', processed ) );
			startBtn.disabled = false;
			startBtn.textContent = t( 'continue', 'Continue' );
			pauseBtn.hidden = true;
			return;
		}

		var body = new FormData();
		body.append( 'action', mode );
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
					throw new Error( ( json && json.data && json.data.message ) || t( 'unexpected', 'Unexpected response' ) );
				}
				var data = json.data;
				render( data );
				if ( data.busy ) {
					setStatus( t( 'background', 'Working in the background… %1$s of %2$s', data.text.done, data.text.total ) );
					window.setTimeout( step, cfg.busy || 3000 );
					return;
				}
				processed += data.processed;
				errors += data.errors.length;

				if ( data.finished ) {
					if ( mode === 'beyondopt_batch' ) {
						finish( t( 'finished', 'Finished · %1$d processed%2$s. Site cache cleared.', processed, errorsText() ) );
					} else {
						finish( 1 === processed
							? t( 'restored_one', 'Restored %d image. Site cache cleared.', processed )
							: t( 'restored_many', 'Restored %d images. Site cache cleared.', processed ) );
					}
					return;
				}

				setStatus( mode === 'beyondopt_batch'
					? t( 'optimizing', 'Optimizing… %1$d processed%2$s', processed, errorsText() )
					: t( 'restoring_count', 'Restoring… %1$d processed%2$s', processed, errorsText() ) );
				window.setTimeout( step, cfg.pause || 1500 );
			} )
			.catch( function ( err ) {
				// No automatic retries: stop and tell the user.
				running = false;
				pauseBtn.hidden = true;
				startBtn.disabled = false;
				startBtn.textContent = t( 'continue', 'Continue' );
				setStatus( t( 'stopped', 'Stopped: %s. Check the site before continuing.', err.message ) );
			} );
	}

	function run( newMode ) {
		if ( running ) {
			return;
		}
		mode = newMode;
		running = true;
		paused = false;
		progress.hidden = false;
		startBtn.disabled = true;
		if ( restoreBtn ) {
			restoreBtn.disabled = true;
		}
		pauseBtn.hidden = false;
		setStatus( mode === 'beyondopt_batch' ? t( 'starting', 'Starting…' ) : t( 'restoring', 'Restoring…' ) );
		step();
	}

	if ( startBtn ) {
		startBtn.addEventListener( 'click', function () {
			if ( startBtn.onclick ) {
				return;
			}
			run( mode === 'beyondopt_restore' && ! running && processed ? 'beyondopt_restore' : 'beyondopt_batch' );
		} );
	}

	if ( pauseBtn ) {
		pauseBtn.addEventListener( 'click', function () {
			paused = true;
			pauseBtn.hidden = true;
			setStatus( t( 'pausing', 'Pausing when the current batch ends…' ) );
			// Also turn off the background job (WP-Cron).
			var body = new FormData();
			body.append( 'action', 'beyondopt_pause' );
			body.append( 'nonce', cfg.nonce );
			fetch( cfg.ajax, { method: 'POST', body: body, credentials: 'same-origin' } ).catch( function () {} );
		} );
	}

	// A background job was left unfinished: show its progress and carry on from here.
	if ( cfg.running && startBtn && ! startBtn.disabled ) {
		run( 'beyondopt_batch' );
	}

	if ( restoreBtn ) {
		restoreBtn.addEventListener( 'click', function () {
			if ( window.confirm( t( 'confirm_restore', 'Put every image back to its original? The WebP files are deleted and the site shows the JPG/PNG files again.' ) ) ) {
				processed = 0;
				errors = 0;
				run( 'beyondopt_restore' );
			}
		} );
	}
} )();
