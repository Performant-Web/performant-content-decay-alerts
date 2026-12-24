/* The screen's actions: Connection tab (SPEC §8 F2), Check now, progress, Cancel and Ignore (F4, F7). Plain JavaScript; wp-api-fetch sends the REST nonce. */
( function () {
	'use strict';
	var root = document.getElementById( 'perfdecay-connection' );
	if ( ! window.wp || ! window.wp.apiFetch ) {
		return;
	}
	var base = '/performant-decay/v1';
	var $ = function ( id ) {
		return document.getElementById( id );
	};

	function notice( id, text ) {
		var box = $( id );
		if ( ! box ) {
			return;
		}
		box.innerHTML = '';
		if ( text ) {
			var p = document.createElement( 'p' );
			p.textContent = text;
			box.className = 'notice notice-error inline';
			box.appendChild( p );
		} else {
			box.className = '';
		}
	}

	function reload() {
		window.location.reload();
	}

	function failure( error ) {
		return ( error && error.message ) || window.wp.i18n.__( 'Something went wrong.', 'performant-content-decay-alerts' );
	}

	function request( options, noticeId, done ) {
		notice( noticeId, '' );
		window.wp.apiFetch( options ).then( done ).catch( function ( error ) {
			notice( noticeId, failure( error ) );
		} );
	}

	function jobBox() {
		var line = $( 'perfdecay-progress' );
		var check = $( 'perfdecay-check' );
		var cancel = $( 'perfdecay-cancel' );
		var id = 'perfdecay-job-notice';
		var timer = null;

		function words( job ) {
			var i18n = window.wp.i18n;
			var progress = job.progress || {};
			var n = function ( value ) {
				return new Intl.NumberFormat().format( value || 0 );
			};
			if ( job.cancelling ) {
				return i18n.__( 'Cancelling\u2026', 'performant-content-decay-alerts' );
			}
			if ( 'import' === job.name ) {
				return i18n.sprintf( i18n.__( 'Reading the uploaded file: %s lines\u2026', 'performant-content-decay-alerts' ), n( progress.lines ) );
			}
			if ( 'read' === progress.step ) {
				var names = {
					current: i18n.__( 'current', 'performant-content-decay-alerts' ),
					previous: i18n.__( 'previous', 'performant-content-decay-alerts' ),
					year: i18n.__( 'year-ago', 'performant-content-decay-alerts' ),
				};
				return i18n.sprintf( i18n.__( 'Reading the %1$s period: %2$s pages so far\u2026', 'performant-content-decay-alerts' ), names[ progress.period ] || names.current, n( progress.rows_read ) );
			}
			if ( 'judge' === progress.step ) {
				return i18n.sprintf( i18n.__( 'Judging %s pages\u2026', 'performant-content-decay-alerts' ), n( progress.rows_judged ) );
			}
			if ( 'swap' === progress.step ) {
				return i18n.__( 'Saving the report\u2026', 'performant-content-decay-alerts' );
			}
			return i18n.__( 'Asking Google for the latest day with final data\u2026', 'performant-content-decay-alerts' );
		}

		function poll() {
			window.wp.apiFetch( { path: base + '/status' } ).then( function ( answer ) {
				if ( ! answer.job ) {
					reload();
					return;
				}
				if ( line ) {
					line.textContent = words( answer.job );
				}
			} ).catch( function () {} );
		}

		function watch() {
			if ( ! timer ) {
				timer = window.setInterval( poll, 3000 );
			}
		}

		if ( line ) {
			watch();
		}
		if ( check ) {
			check.addEventListener( 'click', function () {
				request( { path: base + '/check', method: 'POST' }, id, function () {
					var p = check.parentNode;
					p.innerHTML = '';
					line = document.createElement( 'span' );
					line.id = 'perfdecay-progress';
					line.setAttribute( 'aria-live', 'polite' );
					line.textContent = window.wp.i18n.__( 'Asking Google for the latest day with final data\u2026', 'performant-content-decay-alerts' );
					cancel = document.createElement( 'button' );
					cancel.type = 'button';
					cancel.className = 'button';
					cancel.id = 'perfdecay-cancel';
					cancel.textContent = window.wp.i18n.__( 'Cancel', 'performant-content-decay-alerts' );
					p.appendChild( line );
					p.appendChild( document.createTextNode( ' ' ) );
					p.appendChild( cancel );
					watch();
				} );
			} );
		}
		document.addEventListener( 'click', function ( event ) {
			if ( event.target && 'perfdecay-cancel' === event.target.id ) {
				request( { path: base + '/check/cancel', method: 'POST' }, id, function () {
					event.target.disabled = true;
					line.textContent = window.wp.i18n.__( 'Cancelling\u2026', 'performant-content-decay-alerts' );
				} );
			}
		} );
	}

	function ignoring() {
		var id = 'perfdecay-job-notice';
		function send( ids, ignored ) {
			request( { path: base + '/pages/ignore', method: 'POST', data: { ids: ids, ignored: ignored } }, id, reload );
		}
		document.addEventListener( 'click', function ( event ) {
			var button = event.target.closest ? event.target.closest( '.perfdecay-ignore' ) : null;
			if ( button && ! button.disabled ) {
				send( [ parseInt( button.dataset.id, 10 ) ], '1' === button.dataset.ignored );
			}
		} );
		var form = document.querySelector( 'form input[name="tab"]' );
		form = form ? form.form : null;
		if ( ! form ) {
			return;
		}
		form.addEventListener( 'submit', function ( event ) {
			var data = new window.FormData( form );
			var action = data.get( 'action' ) !== '-1' ? data.get( 'action' ) : data.get( 'action2' );
			if ( 'ignore' !== action && 'unignore' !== action ) {
				return;
			}
			event.preventDefault();
			var ids = data.getAll( 'ids[]' ).map( function ( value ) {
				return parseInt( value, 10 );
			} );
			if ( ids.length ) {
				send( ids, 'ignore' === action );
			}
		} );
	}

	function switches() {
		document.addEventListener( 'change', function ( event ) {
			var box = event.target;
			var field = box && box.dataset ? box.dataset.field : '';
			if ( ! field ) {
				return;
			}
			var data = {};
			data[ field ] = box.checked;
			var id = box.closest( '#perfdecay-footer' ) ? 'perfdecay-footer-notice' : 'perfdecay-switches-notice';
			notice( id, '' );
			window.wp.apiFetch( { path: base + '/settings', method: 'POST', data: data } ).then( reload ).catch( function ( error ) {
				box.checked = ! box.checked;
				notice( id, failure( error ) );
			} );
		} );
	}

	jobBox();
	ignoring();
	switches();

	var i18n = window.wp.i18n;
	var copy = $( 'perfdecay-copy-diagnostics' );
	if ( copy ) {
		copy.hidden = false;
		copy.addEventListener( 'click', function () {
			var area = $( 'perfdecay-diagnostics' );
			var note = $( 'perfdecay-copy-status' );
			var done = function ( ok ) {
				note.textContent = ok ? i18n.__( 'Copied.', 'performant-content-decay-alerts' ) : i18n.__( 'Select the text and copy it.', 'performant-content-decay-alerts' );
				window.setTimeout( function () {
					note.textContent = '';
				}, 3000 );
			};
			area.focus();
			area.select();
			var fallback = function () {
				var ok = false;
				try {
					ok = document.execCommand( 'copy' );
				} catch ( e ) {
					ok = false;
				}
				done( ok );
			};
			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( area.value ).then( function () {
					done( true );
				}, fallback );
			} else {
				fallback();
			}
		} );
	}

	if ( ! root ) {
		return;
	}

	function show( text ) {
		notice( 'perfdecay-notice', text );
	}

	function call( options, done ) {
		request( options, 'perfdecay-notice', done );
	}

	function picker( answer ) {
		var message = $( 'perfdecay-message' );
		if ( message && answer.message ) {
			message.textContent = answer.message;
		}
		var mount = $( 'perfdecay-picker' );
		if ( ! mount || ! answer.candidates || answer.candidates.length < 2 ) {
			return;
		}
		mount.innerHTML = '';
		answer.candidates.forEach( function ( candidate, i ) {
			var label = document.createElement( 'label' );
			var radio = document.createElement( 'input' );
			radio.type = 'radio';
			radio.name = 'perfdecay-property';
			radio.value = candidate;
			radio.checked = 0 === i;
			label.appendChild( radio );
			label.appendChild( document.createTextNode( ' ' + candidate ) );
			mount.appendChild( label );
			mount.appendChild( document.createElement( 'br' ) );
		} );
		var use = document.createElement( 'button' );
		use.type = 'button';
		use.className = 'button';
		use.textContent = window.wp.i18n.__( 'Use this property', 'performant-content-decay-alerts' );
		use.addEventListener( 'click', function () {
			var chosen = mount.querySelector( 'input:checked' );
			call( { path: base + '/google/property', method: 'POST', data: { siteUrl: chosen.value } }, reload );
		} );
		mount.appendChild( use );
	}

	var carried = window.sessionStorage.getItem( 'perfdecayAnswer' );
	if ( carried ) {
		window.sessionStorage.removeItem( 'perfdecayAnswer' );
		if ( $( 'perfdecay-message' ) ) {
			picker( JSON.parse( carried ) );
		}
	}

	var file = $( 'perfdecay-file' );
	if ( file ) {
		file.addEventListener( 'change', function () {
			var chosen = file.files[ 0 ];
			if ( ! chosen ) {
				return;
			}
			if ( chosen.size > parseInt( root.dataset.maxBytes, 10 ) ) {
				show( root.dataset.tooLarge );
				file.value = '';
				return;
			}
			show( '' );
			chosen.text().then( function ( text ) {
				$( 'perfdecay-key' ).value = text;
			} );
		} );
	}

	var save = $( 'perfdecay-save' );
	if ( save ) {
		save.addEventListener( 'click', function () {
			var box = $( 'perfdecay-key' );
			if ( box.value.length > parseInt( root.dataset.maxBytes, 10 ) ) {
				show( root.dataset.tooLarge );
				return;
			}
			call( { path: base + '/google/key', method: 'POST', data: { key: box.value } }, function ( answer ) {
				box.value = '';
				if ( 'connected' !== answer.state ) {
					// Google's answer (step 4's message) isn't stored; carry it over the reload.
					window.sessionStorage.setItem( 'perfdecayAnswer', JSON.stringify( { message: answer.message, candidates: answer.candidates } ) );
				}
				reload();
			} );
		} );
	}

	var upload = $( 'perfdecay-import-button' );
	if ( upload ) {
		upload.addEventListener( 'click', function () {
			var chosen = $( 'perfdecay-import-file' ).files[ 0 ];
			var radio = document.querySelector( 'input[name="perfdecay-compared"]:checked' );
			if ( ! chosen || ! radio ) {
				show( window.wp.i18n.__( 'Choose the file and what the newer range was compared with.', 'performant-content-decay-alerts' ) );
				return;
			}
			if ( chosen.size > 2097152 ) {
				show( root.dataset.importTooLarge );
				return;
			}
			var data = new window.FormData();
			data.append( 'file', chosen );
			data.append( 'compared_with', radio.value );
			upload.disabled = true;
			show( '' );
			window.wp.apiFetch( { path: base + '/import', method: 'POST', body: data } ).then( function () {
				// The list tab shows the progress and Cancel, then the report.
				var url = new window.URL( window.location.href );
				url.searchParams.delete( 'tab' );
				url.hash = '';
				window.location.assign( url.toString() );
			} ).catch( function ( error ) {
				upload.disabled = false;
				show( failure( error ) );
			} );
		} );
	}

	var retry = $( 'perfdecay-retry' );
	if ( retry ) {
		retry.addEventListener( 'click', function () {
			call( { path: base + '/google/properties' }, function ( answer ) {
				if ( 'connected' === answer.state ) {
					reload();
					return;
				}
				picker( answer );
			} );
		} );
	}

	var disconnect = $( 'perfdecay-disconnect' );
	if ( disconnect ) {
		disconnect.addEventListener( 'click', function () {
			if ( window.confirm( root.dataset.confirm ) ) {
				call( { path: base + '/google/key', method: 'DELETE' }, reload );
			}
		} );
	}
}() );
