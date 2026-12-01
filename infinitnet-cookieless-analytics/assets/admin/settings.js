/**
 * Settings page of Infinitnet Cookieless Analytics for WooCommerce.
 *
 * Printed inline by Admin\SettingsPage on its own page only. Plain JavaScript, no dependencies. The page works
 * without it; it only hides rows that do not apply to the current choice.
 */
( function () {
	'use strict';

	var form = document.querySelector( '.cawp-settings' );
	if ( ! form ) {
		return;
	}

	// The proxy secret row only matters while "This site, through WordPress" is chosen.
	var sources = form.querySelectorAll( 'input[data-cawp-source]' );
	var proxyRows = form.querySelectorAll( '.cawp-proxy-row' );
	function syncSource() {
		var chosen = '';
		sources.forEach( function ( input ) {
			if ( input.checked ) {
				chosen = input.value;
			}
		} );
		proxyRows.forEach( function ( row ) {
			row.hidden = 'proxy' !== chosen;
		} );
	}
	if ( sources.length && proxyRows.length ) {
		sources.forEach( function ( input ) {
			input.addEventListener( 'change', syncSource );
		} );
		syncSource();
	}

	// The snippet to copy only matters while the plugin does not print the tag.
	var printTag = form.querySelector( '#cawp-print_tag' );
	var snippet = form.querySelector( '.cawp-snippet' );
	if ( printTag && snippet ) {
		printTag.addEventListener( 'change', function () {
			snippet.hidden = printTag.checked;
		} );
	}

	// A "delete" box disables the input of a new value next to it.
	form.querySelectorAll( 'input[data-cawp-clear]' ).forEach( function ( box ) {
		var input = document.getElementById( box.getAttribute( 'data-cawp-clear' ) );
		if ( ! input ) {
			return;
		}
		box.addEventListener( 'change', function () {
			input.disabled = box.checked;
			if ( box.checked ) {
				input.value = '';
			}
		} );
	} );

	// A pending proxy check: the engine applies a new or rotated secret within about a minute. Repeat the check
	// through admin-ajax.php as long as the server says so (it bounds the window and the pause), show the
	// progress, then reload so every row shows the final state.
	var progress = form.querySelector( '.cawp-progress[data-cawp-recheck]' );
	if ( progress && window.fetch && window.FormData ) {
		var url = progress.getAttribute( 'data-cawp-recheck' );
		var body = new FormData();
		body.append( 'nonce', progress.getAttribute( 'data-cawp-nonce' ) );
		var rounds = 0;
		var fail = function () {
			progress.textContent = progress.getAttribute( 'data-cawp-failed' );
		};
		var poll = function () {
			rounds += 1;
			// Server side bound is about 16 tries; this is a second guard against a loop.
			if ( rounds > 40 ) {
				fail();
				return;
			}
			window.fetch( url, { method: 'POST', body: body, credentials: 'same-origin' } )
				.then( function ( response ) {
					if ( ! response.ok ) {
						throw new Error( String( response.status ) );
					}
					return response.json();
				} )
				.then( function ( data ) {
					if ( data.done ) {
						progress.textContent = data.message;
						window.setTimeout( function () {
							window.location.reload();
						}, 1500 );
						return;
					}
					progress.textContent = data.progress;
					window.setTimeout( poll, Math.max( 1, Math.min( 30, Number( data.wait ) || 5 ) ) * 1000 );
				} )
				.catch( fail );
		};
		window.setTimeout( poll, Math.max( 1, Math.min( 30, Number( progress.getAttribute( 'data-cawp-wait' ) ) || 5 ) ) * 1000 );
	}
}() );
