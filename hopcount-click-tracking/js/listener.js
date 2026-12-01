( function () {
	'use strict';

	var w = window;
	var d = document;
	var cfg = w.octkConfig;
	if ( ! cfg || ! cfg.endpoint ) {
		return;
	}

	var TOKEN_RE = /^[0-9a-f]{32}$/;

	// Pinned body contract (scope §5, decision 25): form-encoded field "token",
	// identical for sendBeacon and the fetch keepalive fallback. When a
	// traffic-source mode is on, js/sources.js supplies optional extra fields
	// (ch, cmp, entry); the server ignores whatever it does not accept, and a
	// fault there never costs the click.
	function send( token ) {
		var fields = { token: token };
		try {
			var extra = typeof w.octkSourceFields === 'function' ? w.octkSourceFields() : null;
			if ( extra ) {
				if ( extra.ch ) {
					fields.ch = extra.ch;
				}
				if ( extra.cmp ) {
					fields.cmp = extra.cmp;
				}
				if ( extra.entry ) {
					fields.entry = extra.entry;
				}
			}
		} catch ( e ) {
			// Base click only.
		}
		var body = new URLSearchParams( fields );
		if ( navigator.sendBeacon ) {
			try {
				if ( navigator.sendBeacon( cfg.endpoint, body ) ) {
					return;
				}
			} catch ( e ) {
				// Fall through to fetch.
			}
		}
		try {
			fetch( cfg.endpoint, { method: 'POST', body: body, keepalive: true } );
		} catch ( e ) {
			// Never interfere with navigation.
		}
	}

	var lastToken = '';
	var lastTime = 0;

	// click covers primary-button and keyboard activation; auxclick covers
	// middle-button (button 1) only. No overlap, so no dedupe needed between
	// them. A double-click is one visit to the link: its second click
	// (detail > 1), or a second mouse click on the same link within a second,
	// is not counted again. Both need the previous mouse click to have been on
	// this link: a quick click on something else first (a consent banner that
	// then disappears) can make a link's first click arrive as detail 2.
	// Keyboard (detail 0) and middle-click are as before.
	function handle( event ) {
		if ( event.type === 'auxclick' && event.button !== 1 ) {
			return;
		}
		var target = event.target;
		if ( ! target || typeof target.closest !== 'function' ) {
			return;
		}
		var anchor = target.closest( 'a[data-octk-token]' );
		if ( ! anchor ) {
			return;
		}
		var token = anchor.getAttribute( 'data-octk-token' );
		if ( ! token || ! TOKEN_RE.test( token ) ) {
			return;
		}
		if ( event.type === 'click' && event.detail > 0 ) {
			var now = Date.now();
			if ( token === lastToken && ( event.detail > 1 || now - lastTime < 1000 ) ) {
				return;
			}
			lastToken = token;
			lastTime = now;
		}
		send( token );
	}

	d.addEventListener( 'click', handle, true );
	d.addEventListener( 'auxclick', handle, true );
} )();
