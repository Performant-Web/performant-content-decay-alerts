/* Connection tab actions (SPEC §8 F2). Plain JavaScript; wp-api-fetch sends the REST nonce. */
( function () {
	'use strict';
	var root = document.getElementById( 'perfdecay-connection' );
	if ( ! root || ! window.wp || ! window.wp.apiFetch ) {
		return;
	}
	var base = '/performant-decay/v1';
	var $ = function ( id ) {
		return document.getElementById( id );
	};

	function show( text ) {
		var box = $( 'perfdecay-notice' );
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

	function call( options, done ) {
		show( '' );
		window.wp.apiFetch( options ).then( done ).catch( function ( error ) {
			show( ( error && error.message ) || 'Something went wrong.' );
		} );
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
		use.textContent = 'Use this property';
		use.addEventListener( 'click', function () {
			var chosen = mount.querySelector( 'input:checked' );
			call( { path: base + '/google/property', method: 'POST', data: { siteUrl: chosen.value } }, reload );
		} );
		mount.appendChild( use );
	}

	function reload() {
		window.location.reload();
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
