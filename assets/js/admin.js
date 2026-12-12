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

	// Quality: show the value while the slider moves, and fill the track up to the thumb.
	var quality = $( 'bo-quality' );
	if ( quality ) {
		quality.addEventListener( 'input', function () {
			$( 'bo-quality-out' ).textContent = quality.value;
			quality.style.setProperty( '--v', Math.round( ( quality.value - 40 ) * 100 / 60 ) + '%' );
		} );
	}

	// Setting cards light up while their switch is on.
	Array.prototype.forEach.call( document.querySelectorAll( '.bo-setting input[type="checkbox"]' ), function ( box ) {
		box.addEventListener( 'change', function () {
			box.closest( '.bo-setting' ).classList.toggle( 'is-on', box.checked );
		} );
	} );

	// Tabs. The open tab survives the save (it travels in the form and comes back as #hash).
	var tabs = document.querySelectorAll( '.bo-tab' );
	var formTabs = [ 'images', 'loading', 'cleanup', 'server' ];
	function openTab( id ) {
		if ( ! $( 'bo-panel-' + id ) ) {
			id = 'images';
		}
		Array.prototype.forEach.call( tabs, function ( tab ) {
			var on = tab.getAttribute( 'data-tab' ) === id;
			tab.setAttribute( 'aria-selected', on ? 'true' : 'false' );
			tab.tabIndex = on ? 0 : -1;
			$( 'bo-panel-' + tab.getAttribute( 'data-tab' ) ).hidden = ! on;
		} );
		var field = $( 'bo-tab-field' );
		if ( field ) {
			field.value = id;
		}
		var savebar = $( 'bo-savebar' );
		if ( savebar ) {
			savebar.hidden = formTabs.indexOf( id ) === -1;
		}
	}
	Array.prototype.forEach.call( tabs, function ( tab, index ) {
		tab.addEventListener( 'click', function () {
			openTab( tab.getAttribute( 'data-tab' ) );
			if ( window.history && window.history.replaceState ) {
				window.history.replaceState( null, '', '#' + tab.getAttribute( 'data-tab' ) );
			}
		} );
		tab.addEventListener( 'keydown', function ( e ) {
			var next = 'ArrowRight' === e.key ? index + 1 : ( 'ArrowLeft' === e.key ? index - 1 : null );
			if ( null === next ) {
				return;
			}
			next = ( next + tabs.length ) % tabs.length;
			tabs[ next ].focus();
			tabs[ next ].click();
		} );
	} );
	if ( tabs.length ) {
		openTab( ( window.location.hash || '#images' ).slice( 1 ) );
	}

	// Save: the button turns into a spinner and locks, so it cannot be pressed twice while the
	// server saves and clears the site cache (it can take a few seconds).
	var form = $( 'bo-form' );
	if ( form ) {
		var saveBtn = form.querySelector( 'button[type="submit"]' );
		var saveLabel = saveBtn ? saveBtn.textContent : '';
		form.addEventListener( 'submit', function ( e ) {
			if ( form.classList.contains( 'is-saving' ) ) {
				e.preventDefault();
				return;
			}
			form.classList.add( 'is-saving' );
			if ( saveBtn ) {
				// Disabled on the next tick so the form still submits normally.
				window.setTimeout( function () {
					saveBtn.disabled = true;
					saveBtn.classList.add( 'is-loading' );
					saveBtn.setAttribute( 'aria-busy', 'true' );
					saveBtn.textContent = t( 'saving_settings', 'Saving…' );
				}, 0 );
			}
		} );
		// Coming back with the browser's Back button restores the page from memory: unlock it.
		window.addEventListener( 'pageshow', function () {
			form.classList.remove( 'is-saving' );
			if ( saveBtn ) {
				saveBtn.disabled = false;
				saveBtn.classList.remove( 'is-loading' );
				saveBtn.removeAttribute( 'aria-busy' );
				saveBtn.textContent = saveLabel;
			}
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
	/*
	 * Page check: images larger than the space they take on screen.
	 * The page opens in a visible frame (lazy images only load inside the viewport), scrolls
	 * down step by step and then each <img> is compared with its width on screen. Mobile uses
	 * a 412 px frame and counts 2 pixels per CSS pixel (screens are dense); desktop uses
	 * 1350 px at 1. Only images of this site: a single page load, nothing is changed.
	 */
	var scanBtn = $( 'bo-scan-start' );
	if ( scanBtn ) {
		var scanStatus = $( 'bo-scan-status' );
		var stage = $( 'bo-scan-stage' );
		var holder = $( 'bo-scan-frame' );
		var results = $( 'bo-scan-results' );

		var kb = function ( bytes ) {
			return bytes >= 1048576 ? ( bytes / 1048576 ).toFixed( 1 ) + ' MB' : Math.max( 1, Math.round( bytes / 1024 ) ) + ' KB';
		};
		var done = function ( text ) {
			scanStatus.textContent = text || '';
			scanBtn.disabled = false;
		};

		scanBtn.addEventListener( 'click', function () {
			var home = new URL( cfg.home || window.location.origin );
			var target;
			try {
				target = new URL( $( 'bo-scan-url' ).value.trim(), home );
			} catch ( e ) {
				target = null;
			}
			if ( ! target || target.origin !== home.origin ) {
				done( t( 'scan_bad_url', 'Enter the address of a page on this site.' ) );
				return;
			}

			var mobile = document.querySelector( 'input[name="bo-device"]:checked' ).value === 'mobile';
			var width = mobile ? 412 : 1350;
			var density = mobile ? 2 : 1;

			scanBtn.disabled = true;
			results.textContent = '';
			holder.textContent = '';
			stage.hidden = false;
			scanStatus.textContent = t( 'scan_loading', 'Opening the page…' );

			var room = stage.clientWidth - 2;
			var scale = Math.min( 1, room / width );
			var frame = document.createElement( 'iframe' );
			frame.title = 'Beyond Optimization';
			frame.style.width = width + 'px';
			frame.style.height = Math.round( 640 / scale ) + 'px';
			frame.style.transform = 'scale(' + scale + ')';
			holder.style.width = Math.round( width * scale ) + 'px';
			holder.style.height = '640px';
			holder.classList.toggle( 'is-mobile', mobile );
			holder.appendChild( frame );

			var timer = window.setTimeout( function () {
				done( t( 'scan_blocked', 'The page could not be opened here.' ) );
			}, 30000 );

			frame.addEventListener( 'load', function () {
				window.clearTimeout( timer );
				var win, doc;
				try {
					win = frame.contentWindow;
					doc = frame.contentDocument;
					if ( ! doc || 'about:blank' === win.location.href ) {
						throw new Error( 'blank' );
					}
				} catch ( e ) {
					done( t( 'scan_blocked', 'The page could not be opened here.' ) );
					return;
				}

				scanStatus.textContent = t( 'scan_scrolling', 'Scrolling through the page so every image loads…' );
				var y = 0;
				var steps = 0;
				var scroll = function () {
					var full = Math.max( doc.documentElement.scrollHeight, doc.body ? doc.body.scrollHeight : 0 );
					y += Math.round( win.innerHeight * 0.8 );
					win.scrollTo( 0, y );
					steps++;
					if ( y < full && steps < 60 ) {
						window.setTimeout( scroll, 350 );
					} else {
						window.setTimeout( function () {
							measure( win, doc, density );
							win.scrollTo( 0, 0 );
						}, 1500 );
					}
				};
				window.setTimeout( scroll, 800 );
			} );

			frame.src = target.href;
		} );

		var measure = function ( win, doc, density ) {
			var found = {};
			Array.prototype.forEach.call( doc.images, function ( img ) {
				var src = img.currentSrc || img.src;
				if ( ! src || 0 === src.indexOf( 'data:' ) || /\.svg(\?|#|$)/i.test( src ) ) {
					return;
				}
				var natural = img.naturalWidth;
				var shown = img.getBoundingClientRect().width;
				if ( ! natural || shown < 24 ) {
					return;
				}
				var need = Math.ceil( shown * density );
				if ( natural <= need * 1.25 ) {
					return;
				}
				var entry = win.performance && win.performance.getEntriesByName ? win.performance.getEntriesByName( src )[ 0 ] : null;
				var bytes = entry ? ( entry.encodedBodySize || entry.transferSize || 0 ) : 0;
				var saving = bytes ? Math.round( bytes * ( 1 - Math.pow( need / natural, 2 ) ) ) : 0;
				if ( bytes && saving < 4096 ) {
					return;
				}
				if ( ! found[ src ] || found[ src ].shown < shown ) {
					found[ src ] = { src: src, natural: natural, shown: Math.round( shown ), bytes: bytes, saving: saving };
				}
			} );

			var list = Object.keys( found ).map( function ( k ) { return found[ k ]; } );
			list.sort( function ( a, b ) {
				return ( b.saving - a.saving ) || ( b.natural / b.shown - a.natural / a.shown );
			} );

			if ( ! list.length ) {
				done( t( 'scan_none', 'Every image is close to the size it is shown at.' ) );
				return;
			}
			done( 1 === list.length ? t( 'scan_found_one', '%d image is larger than it is shown.', 1 ) : t( 'scan_found_many', '%d images are larger than they are shown.', list.length ) );

			var ul = document.createElement( 'ul' );
			ul.className = 'bo-list';
			list.slice( 0, 30 ).forEach( function ( item ) {
				var li = document.createElement( 'li' );
				var thumb = document.createElement( 'span' );
				thumb.className = 'bo-thumb';
				var pic = document.createElement( 'img' );
				pic.src = item.src;
				pic.alt = '';
				pic.loading = 'lazy';
				thumb.appendChild( pic );

				var main = document.createElement( 'span' );
				main.className = 'bo-list-main';
				var link = document.createElement( 'a' );
				link.href = item.src;
				link.target = '_blank';
				link.rel = 'noopener';
				link.textContent = decodeURIComponent( item.src.split( '?' )[ 0 ].split( '/' ).pop() );
				var small = document.createElement( 'small' );
				var parts = [ t( 'scan_shown', 'Shown at %1$d px, the file is %2$d px wide', item.shown, item.natural ) ];
				if ( item.bytes ) {
					parts.push( t( 'scan_weighs', 'weighs %s', kb( item.bytes ) ) );
				}
				small.textContent = parts.join( ' · ' );
				main.appendChild( link );
				main.appendChild( small );

				li.appendChild( thumb );
				li.appendChild( main );
				if ( item.saving ) {
					var pill = document.createElement( 'strong' );
					pill.className = 'bo-pill-warn';
					pill.textContent = t( 'scan_save', 'could save about %s', kb( item.saving ) );
					li.appendChild( pill );
				}
				ul.appendChild( li );
			} );
			results.appendChild( ul );

			var tip = document.createElement( 'p' );
			tip.className = 'bo-help';
			tip.textContent = t( 'scan_tip', '' ) + ' ' + t( 'scan_bg_note', '' );
			results.appendChild( tip );
		};
	}
} )();
