( function () {
	'use strict';
	var cfg = window.tadrikSurvey;
	if ( ! cfg ) { return; }
	var row = document.querySelector( 'tr[data-plugin="' + cfg.plugin + '"]' );
	var link = row && row.querySelector( 'span.deactivate a' );
	if ( ! link ) { return; }

	var overlay, lastFocus, href = link.href;

	function el( tag, attrs, text ) {
		var n = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( k ) { n.setAttribute( k, attrs[ k ] ); } );
		if ( text ) { n.textContent = text; }
		return n;
	}

	function go() { window.location.href = href; }

	// Escape and the close button cancel: the plugin stays active.
	function close() {
		document.removeEventListener( 'keydown', onKey, true );
		if ( overlay ) { overlay.parentNode.removeChild( overlay ); overlay = null; }
		if ( lastFocus ) { lastFocus.focus(); }
	}

	function onKey( e ) {
		if ( e.key === 'Escape' ) { e.preventDefault(); close(); return; }
		if ( e.key !== 'Tab' || ! overlay ) { return; }
		var f = overlay.querySelectorAll( 'input,textarea,button' );
		if ( ! f.length ) { return; }
		var first = f[ 0 ], last = f[ f.length - 1 ];
		if ( e.shiftKey && document.activeElement === first ) { e.preventDefault(); last.focus(); }
		else if ( ! e.shiftKey && document.activeElement === last ) { e.preventDefault(); first.focus(); }
	}

	function send() {
		var chosen = overlay.querySelector( 'input[name="tadrik_reason"]:checked' );
		var text = overlay.querySelector( 'textarea' ).value.slice( 0, 500 );
		if ( ! chosen ) { go(); return; }
		var d = new FormData();
		d.append( 'action', cfg.action );
		d.append( '_wpnonce', cfg.nonce );
		d.append( 'reason', chosen.value );
		d.append( 'text', text );
		var done = false;
		function finish() { if ( ! done ) { done = true; go(); } }
		setTimeout( finish, 2000 );
		fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: d } ).then( finish, finish );
	}

	function open( e ) {
		e.preventDefault();
		if ( overlay ) { return; }
		lastFocus = document.activeElement;
		overlay = el( 'div', { 'class': 'tadrik-survey-overlay' } );
		var box = el( 'div', { 'class': 'tadrik-survey', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'tadrik-survey-title' } );
		box.appendChild( el( 'h2', { id: 'tadrik-survey-title' }, cfg.i18n.title ) );
		var set = el( 'fieldset' );
		Object.keys( cfg.reasons ).forEach( function ( code ) {
			var lab = el( 'label' );
			lab.appendChild( el( 'input', { type: 'radio', name: 'tadrik_reason', value: code } ) );
			lab.appendChild( document.createTextNode( ' ' + cfg.reasons[ code ] ) );
			set.appendChild( lab );
		} );
		box.appendChild( set );
		box.appendChild( el( 'label', { 'for': 'tadrik-survey-text' }, cfg.i18n.textLabel ) );
		box.appendChild( el( 'textarea', { id: 'tadrik-survey-text', maxlength: '500', rows: '3' } ) );
		box.appendChild( el( 'p', { 'class': 'description' }, cfg.i18n.privacy ) );
		var bar = el( 'div', { 'class': 'tadrik-survey-buttons' } );
		var skip = el( 'button', { type: 'button', 'class': 'button' }, cfg.i18n.skip );
		var snd = el( 'button', { type: 'button', 'class': 'button button-primary' }, cfg.i18n.send );
		skip.addEventListener( 'click', go );
		snd.addEventListener( 'click', send );
		bar.appendChild( skip );
		bar.appendChild( snd );
		box.appendChild( bar );
		var x = el( 'button', { type: 'button', 'class': 'tadrik-survey-close', 'aria-label': cfg.i18n.close }, '×' );
		x.addEventListener( 'click', close );
		box.appendChild( x );
		overlay.appendChild( box );
		document.body.appendChild( overlay );
		document.addEventListener( 'keydown', onKey, true );
		box.querySelector( 'input' ).focus();
	}

	link.addEventListener( 'click', open );
}() );
