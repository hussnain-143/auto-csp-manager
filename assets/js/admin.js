/* global jQuery, ACSP */
( function ( $ ) {
	'use strict';

	/* ------------------------------------------------------------------
	 * Confirmations
	 *
	 * The browser's own confirm(), as wp-admin uses for its destructive
	 * actions. Cancelling stops the click before the form submits; agreeing
	 * lets the original click carry on, so a submit button keeps its own
	 * name and value in the request.
	 * ---------------------------------------------------------------- */
	$( document ).on( 'click', '.acsp-confirm', function ( event ) {
		var message = $( this ).data( 'confirm' );
		if ( message && ! window.confirm( message ) ) {
			event.preventDefault();
			event.stopImmediatePropagation();
		}
	} );

	/* ------------------------------------------------------------------
	 * Scanner: run the scan one short request at a time.
	 * ---------------------------------------------------------------- */
	var $log = $( '#acsp-scan-log' );
	var $buttons = $( '.acsp-scan-btn' );
	var $panel = $( '#acsp-scan-progress' );
	var $spinner = $( '#acsp-scan-spinner' );
	var $track = $( '#acsp-scan-bar-track' );
	var $bar = $( '#acsp-scan-bar' );
	var $phase = $( '#acsp-scan-phase' );
	var $percent = $( '#acsp-scan-percent' );
	var running = false;
	var repeats = 0;
	var redirectTo = '';

	// Where each step of the server's scan sequence sits on the bar. The
	// sequence is fixed (see ACSP_Admin::ajax_scan_step), so the percentage
	// is derived from real progress rather than invented.
	var PHASES = {
		start: 0,
		theme: 5,
		options: 15,
		posts: 35,
		meta: 55,
		crawl: 70,
		finish: 92,
		delivery: 96,
		done: 100
	};
	var ORDER = [ 'start', 'theme', 'options', 'posts', 'meta', 'crawl', 'finish', 'delivery', 'done' ];

	/**
	 * Position on the bar for a step.
	 *
	 * A step that resumes (a long options, posts, meta or crawl pass) has no
	 * total to count against, so the bar eases toward the next phase without
	 * ever reaching it. It never goes backwards and never claims to be done.
	 */
	function percentFor( step, repeat ) {
		var base = PHASES[ step ];
		if ( typeof base !== 'number' ) {
			return null;
		}
		var next = PHASES[ ORDER[ $.inArray( step, ORDER ) + 1 ] ];
		if ( typeof next !== 'number' || ! repeat ) {
			return base;
		}
		return Math.round( base + ( next - base ) * ( 1 - 1 / ( 1 + repeat / 3 ) ) );
	}

	function setProgress( value, label, state ) {
		if ( typeof value === 'number' ) {
			$bar.css( 'width', value + '%' );
			$track.attr( 'aria-valuenow', value );
			$percent.text( value + '%' );
		}
		if ( label ) {
			$phase.text( label );
		}
		$track.removeClass( 'is-done is-error' );
		if ( state ) {
			$track.addClass( state );
		}
	}

	function line( text, state, replace ) {
		var $last = $log.children().last();
		$log.children().removeClass( 'is-active' );
		if ( replace && $last.length ) {
			$last.text( text );
		} else {
			$last = $( '<li />' ).text( text ).appendTo( $log );
		}
		if ( state ) {
			$last.addClass( state );
		}
	}

	function finish( url ) {
		setProgress( 100, ACSP.i18n.complete, 'is-done' );
		$spinner.removeClass( 'is-active' );
		window.location.href = url;
	}

	function fail( message ) {
		running = false;
		$buttons.prop( 'disabled', false );
		$spinner.removeClass( 'is-active' );
		setProgress( null, ACSP.i18n.stopped, 'is-error' );
		line( message || ACSP.i18n.failed, 'is-error', false );
	}

	/**
	 * The message in a failed response, when the server managed to send one.
	 * A 403 from an expired session, for instance, still carries a reason.
	 */
	function messageFrom( jqXHR ) {
		var body = jqXHR && jqXHR.responseJSON;
		return body && body.data && body.data.message ? body.data.message : '';
	}

	function step( name, cursor, auto ) {
		$.post( ACSP.ajaxUrl, {
			action: 'acsp_scan_step',
			nonce: ACSP.nonce,
			step: name,
			cursor: cursor,
			auto: auto ? 1 : 0
		} )
			.done( function ( response ) {
				if ( ! response || ! response.success || ! response.data ) {
					fail( response && response.data && response.data.message );
					return;
				}
				var data = response.data;
				line( data.message, data.done ? '' : 'is-active', !! data.replace );

				// The scan's own result page is decided when the scan is
				// stored; the delivery check afterwards only reports back.
				if ( data.redirect && name !== 'delivery' ) {
					redirectTo = data.redirect;
				}

				if ( data.done ) {
					finish( redirectTo || data.redirect );
					return;
				}

				repeats = data.replace ? repeats + 1 : 0;
				setProgress( percentFor( data.step, repeats ), data.message );
				step( data.step, data.cursor, auto );
			} )
			.fail( function ( jqXHR ) {
				// The scan itself is already saved by the time the delivery
				// check runs, so a failure there must not look like a failed
				// scan: show the results anyway.
				if ( name === 'delivery' && redirectTo ) {
					finish( redirectTo );
					return;
				}
				fail( messageFrom( jqXHR ) );
			} );
	}

	function start( auto ) {
		if ( running ) {
			return;
		}
		running = true;
		repeats = 0;
		redirectTo = '';
		$buttons.prop( 'disabled', true );
		$log.empty();
		$panel.prop( 'hidden', false );
		$spinner.addClass( 'is-active' );
		setProgress( 0, ACSP.i18n.starting );
		line( ACSP.i18n.starting, 'is-active', false );
		step( 'start', 0, auto );
	}

	$buttons.on( 'click', function () {
		start( String( $( this ).data( 'auto' ) ) === '1' );
	} );

	// Straight after activation: run the first full scan so the owner has
	// something to review. It deliberately does not apply anything on its own.
	if ( ACSP.autoStart && $buttons.length ) {
		start( false );
	}
} )( jQuery );
