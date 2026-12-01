/**
 * Hopcount Click Tracking: traffic source (1.4.0).
 *
 * Loaded only when a traffic-source mode is on. Works out which kind of
 * visit this page view belongs to and hands the click listener the fields
 * to add to its beacon (window.octkSourceFields). Sends nothing itself.
 */
( function () {
	'use strict';

	var w = window;
	var d = document;
	var cfg = w.octkConfig;
	if ( ! cfg ) {
		return;
	}

	// One value per page view: worked out once, when the page loads (or when
	// consent arrives), and used for every click on that page. cfg.sources is
	// 'landing' or 'visit'; anything else means off.
	var mode = cfg.sources === 'landing' || cfg.sources === 'visit' ? cfg.sources : '';
	if ( ! mode ) {
		return;
	}
	var campaigns = cfg.campaigns || {};
	var KEY = 'octkSrc';
	var MAX_IDLE = 18e5; // 30 minutes
	// Search result hosts only: mail.google.com or news.google.com are not search.
	var SEARCH_RE = /^((www|m|html|lite)\.)?(google\.[a-z.]{2,6}|bing\.com|duckduckgo\.com|yahoo\.[a-z.]{2,6}|ecosia\.org|yandex\.[a-z.]{2,6}|baidu\.com|startpage\.com|qwant\.com|kagi\.com)$|^([a-z]{2}\.)?search\.yahoo\.[a-z.]{2,6}$|^search\.brave\.com$/;
	var SOCIAL_RE = /(^|\.)(facebook\.com|fb\.com|instagram\.com|twitter\.com|x\.com|t\.co|linkedin\.com|lnkd\.in|pinterest\.[a-z.]+|reddit\.com|youtube\.com|youtu\.be|tiktok\.com|threads\.net|threads\.com|bsky\.app)$/;

	var source = null; // { ch, cmp, entry } or null (unattributed)
	var decided = false;

	function listed( code ) {
		return Object.prototype.hasOwnProperty.call( campaigns, code );
	}

	function bare( host ) {
		return host.replace( /^www\./, '' );
	}

	// true = may use a source, false = may not, null = not decided yet.
	function consent() {
		try {
			if ( typeof w.octkConsent === 'function' ) {
				return !! w.octkConsent();
			}
			if ( typeof w.wp_has_consent === 'function' ) {
				if ( w.waitfor_consent_hook && w.wp_consent_type === undefined ) {
					return null;
				}
				return !! w.wp_has_consent( cfg.consent || 'statistics' );
			}
		} catch ( e ) {
			return false;
		}
		// No consent tool on the page. cfg.wait: one is expected (the server
		// knows) but its script has not loaded yet, so stay pending.
		return cfg.wait ? null : true;
	}

	function store( value ) {
		try {
			if ( value ) {
				w.sessionStorage.setItem( KEY, JSON.stringify( value ) );
			} else {
				w.sessionStorage.removeItem( KEY );
			}
		} catch ( e ) {
			// Storage blocked: this page still gets its landing source.
		}
	}

	// Landing signals on this page. arrival = this page view starts a visit
	// (source parameters or an external referrer). nonPaid: the site's hook
	// said "not a paid visit", so nothing here may answer "paid".
	function detect( nonPaid ) {
		var q = new URLSearchParams( w.location.search );
		var out = { arrival: false, src: null };
		var ref = '';
		try {
			ref = d.referrer ? new URL( d.referrer ).hostname.toLowerCase() : '';
		} catch ( e ) {
			ref = '';
		}
		var external = ref !== '' && bare( ref ) !== bare( w.location.hostname.toLowerCase() ) && ( cfg.hosts || [] ).indexOf( ref ) < 0;
		var code = ( q.get( cfg.param || 'utm_campaign' ) || '' ).toLowerCase();
		var medium = ( q.get( 'utm_medium' ) || '' ).toLowerCase();
		var clickId = q.has( 'gclid' ) || q.has( 'gbraid' ) || q.has( 'wbraid' ) || q.has( 'msclkid' );

		out.arrival = external || code !== '' || medium !== '' || clickId || q.has( 'fbclid' );

		if ( code && listed( code ) && ! ( nonPaid && campaigns[ code ] === 'paid' ) ) {
			out.src = { ch: campaigns[ code ], cmp: code };
		} else if ( ! nonPaid && ( clickId || /^(cpc|ppc|paid)$/.test( medium ) ) ) {
			out.src = { ch: 'paid' };
		} else if ( /^(email|newsletter)$/.test( medium ) ) {
			out.src = { ch: 'email' };
		} else if ( external && SEARCH_RE.test( ref ) ) {
			out.src = { ch: 'organic_search' };
		} else if ( q.has( 'fbclid' ) || ( external && SOCIAL_RE.test( ref ) ) ) {
			out.src = { ch: 'social' };
		} else if ( external ) {
			out.src = { ch: 'referral' };
		}
		if ( out.src ) {
			out.src.entry = cfg.post || 0;
		}
		return out;
	}

	// No site hook: Hopcount owns the answer, and in 'visit' mode the one
	// sessionStorage key.
	function decideOwn() {
		var found = detect( false );
		var src = found.src;
		if ( mode !== 'visit' ) {
			return src;
		}
		if ( found.arrival ) {
			// A new visit replaces whatever was carried. Only paid, email and
			// listed campaigns are carried to later pages.
			if ( src && ( src.cmp || src.ch === 'paid' || src.ch === 'email' ) ) {
				store( { ch: src.ch, cmp: src.cmp || '', entry: src.entry, ts: Date.now() } );
			} else {
				store( null );
			}
			return src;
		}
		try {
			var kept = JSON.parse( w.sessionStorage.getItem( KEY ) || 'null' );
			if ( kept && typeof kept.ch === 'string' && Date.now() - kept.ts < MAX_IDLE && Date.now() >= kept.ts ) {
				kept.ts = Date.now();
				store( kept );
				return { ch: kept.ch, cmp: kept.cmp || '', entry: kept.entry || 0 };
			}
			if ( kept ) {
				store( null );
			}
		} catch ( e ) {
			// Unreadable or blocked storage: unattributed.
		}
		return null;
	}

	// Site hook declared (cfg.hook): the site's window.octkSource owns the
	// answer and all storage. Returns false while the hook is not there yet.
	function decideHook() {
		var hook = w.octkSource;
		if ( hook === undefined ) {
			return false;
		}
		var r;
		try {
			r = typeof hook === 'function' ? hook() : hook;
		} catch ( e ) {
			source = null;
			return true;
		}
		if ( r === undefined ) {
			return false;
		}
		if ( r === false ) {
			// "Not a paid visit": landing signals for the other channels only.
			source = detect( true ).src;
		} else if ( r && typeof r.channel === 'string' && ! r.cleared ) {
			source = { ch: r.channel, cmp: typeof r.campaign === 'string' ? r.campaign.toLowerCase() : '', entry: parseInt( r.entry, 10 ) || 0 };
		} else {
			source = null;
		}
		return true;
	}

	function decide() {
		if ( decided || consent() !== true ) {
			return;
		}
		if ( cfg.hook ) {
			decided = decideHook();
		} else {
			source = decideOwn();
			decided = true;
		}
	}

	function onConsentChange() {
		if ( consent() === false ) {
			source = null;
			decided = false;
			if ( mode === 'visit' && ! cfg.hook ) {
				store( null );
			}
		} else {
			decide();
		}
	}

	// Asked by the listener for every beacon. Only a listed campaign code is
	// ever handed over; the server checks everything again.
	w.octkSourceFields = function () {
		decide(); // hook defined late, or consent given without an event
		if ( ! decided || ! source || consent() !== true ) {
			return null;
		}
		var fields = { ch: source.ch };
		if ( source.cmp && listed( source.cmp ) ) {
			fields.cmp = source.cmp;
		}
		if ( source.entry ) {
			fields.entry = source.entry;
		}
		return fields;
	};

	decide();
	d.addEventListener( 'wp_consent_type_defined', onConsentChange );
	d.addEventListener( 'wp_listen_for_consent_change', onConsentChange );
	d.addEventListener( 'octk:consent-change', onConsentChange );
} )();
