// Browser-side tests for js/listener.js and js/sources.js (dev only).
// Run: npm run test:js   (node --test, jsdom)

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { gzipSync } from 'node:zlib';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';
import { JSDOM, VirtualConsole } from 'jsdom';

const root = join( dirname( fileURLToPath( import.meta.url ) ), '..', '..', 'hopcount-click-tracking', 'js' );
const LISTENER = readFileSync( join( root, 'listener.js' ), 'utf8' );
const SOURCES = readFileSync( join( root, 'sources.js' ), 'utf8' );

const TOKEN = 'a'.repeat( 32 );
const TOKEN_2 = 'b'.repeat( 32 );
const SITE = 'https://site.example';
const START = 1_800_000_000_000;
const MIN = 60_000;

const CONFIG = {
	endpoint: SITE + '/wp-json/octk/v1/click',
	sources: 'visit',
	param: 'utm_campaign',
	campaigns: { 'gads-rp': 'paid', 'news-1': 'email', 'partner-x': 'referral' },
	post: 11,
	hook: false,
};

/**
 * Open a page. opts: path, referrer, config (merged; null = no config),
 * now (ms), storage (object copied into sessionStorage first, as a tab
 * carries it), before( window ) run before the scripts, sources (false =
 * do not load sources.js), blockStorage.
 */
function page( opts = {} ) {
	const dom = new JSDOM(
		`<!doctype html><body><p><a id="l" href="#x" data-octk-token="${ TOKEN }"><span id="inner">Buy</span></a>
		<a id="l2" href="#y" data-octk-token="${ TOKEN_2 }">Other</a>
		<a id="plain" href="#z">No token</a></p></body>`,
		{
			url: SITE + ( opts.path ?? '/article-a/' ),
			referrer: opts.referrer,
			runScripts: 'outside-only',
			virtualConsole: new VirtualConsole(),
		}
	);
	const w = dom.window;
	const p = { window: w, beacons: [], now: opts.now ?? START };
	w.Date.now = () => p.now;
	w.navigator.sendBeacon = ( url, body ) => {
		p.beacons.push( { url, ...Object.fromEntries( new URLSearchParams( body.toString() ) ) } );
		return true;
	};
	if ( opts.blockStorage ) {
		Object.defineProperty( w, 'sessionStorage', {
			get() {
				throw new Error( 'blocked' );
			},
		} );
	} else if ( opts.storage ) {
		for ( const [ k, v ] of Object.entries( opts.storage ) ) {
			w.sessionStorage.setItem( k, v );
		}
	}
	if ( opts.config !== null ) {
		w.octkConfig = { ...CONFIG, ...( opts.config || {} ) };
	}
	if ( opts.before ) {
		opts.before( w );
	}
	p.loadSources = () => w.eval( SOURCES );
	if ( opts.sources !== false ) {
		p.loadSources();
	}
	w.eval( LISTENER );

	p.click = ( id = 'l', init = {} ) => {
		const type = init.type || 'click';
		const event = new w.MouseEvent( type, { bubbles: true, cancelable: true, detail: 1, button: 0, ...init } );
		w.document.getElementById( id ).dispatchEvent( event );
		return p.beacons[ p.beacons.length - 1 ];
	};
	p.storage = () => {
		const out = {};
		for ( let i = 0; i < w.sessionStorage.length; i++ ) {
			out[ w.sessionStorage.key( i ) ] = w.sessionStorage.getItem( w.sessionStorage.key( i ) );
		}
		return out;
	};
	p.fire = ( name ) => w.document.dispatchEvent( new w.Event( name ) );
	return p;
}

/** Just the source fields of a beacon. */
const src = ( b ) => ( { ch: b.ch, cmp: b.cmp, entry: b.entry } );
const NONE = { ch: undefined, cmp: undefined, entry: undefined };

/* ------------------------------------------------------------------ */
/* Base listener                                                       */
/* ------------------------------------------------------------------ */

test( 'click sends the token to the endpoint; nested targets resolve to the link', () => {
	const p = page( { config: { sources: undefined } } );
	const b = p.click( 'inner' );
	assert.equal( b.url, CONFIG.endpoint );
	assert.equal( b.token, TOKEN );
	p.click( 'plain' );
	assert.equal( p.beacons.length, 1, 'links without a token send nothing' );
} );

test( 'no config: nothing happens, nothing throws', () => {
	const p = page( { config: null } );
	p.click();
	assert.equal( p.beacons.length, 0 );
} );

test( 'old cached config (endpoint only) is off: base token only', () => {
	const p = page( { path: '/a/?gclid=x', config: { sources: undefined, campaigns: undefined, param: undefined, post: undefined, hook: undefined } } );
	assert.deepEqual( src( p.click() ), NONE );
	assert.deepEqual( p.storage(), {} );
} );

test( 'listener alone (sources.js not loaded) sends the base token', () => {
	const p = page( { path: '/a/?gclid=x', sources: false } );
	assert.deepEqual( src( p.click() ), NONE );
} );

test( 'a fault in the source script never costs the click', () => {
	const p = page( { path: '/a/?gclid=x' } );
	p.window.octkSourceFields = () => {
		throw new Error( 'boom' );
	};
	const b = p.click();
	assert.equal( b.token, TOKEN );
	assert.deepEqual( src( b ), NONE );
} );

test( 'fetch keepalive fallback carries the same body', () => {
	const p = page( { path: '/a/?gclid=x' } );
	const calls = [];
	p.window.navigator.sendBeacon = () => false;
	p.window.fetch = ( url, init ) => calls.push( { url, init } );
	p.click();
	assert.equal( calls.length, 1 );
	assert.equal( calls[ 0 ].init.method, 'POST' );
	assert.equal( calls[ 0 ].init.keepalive, true );
	assert.equal( calls[ 0 ].init.body.toString(), `token=${ TOKEN }&ch=paid&entry=11` );
} );

/* ---- A5: double clicks ---- */

test( 'the second click of a double-click (detail 2) is not counted', () => {
	const p = page();
	p.click( 'l', { detail: 1 } );
	p.now += 150;
	p.click( 'l', { detail: 2 } );
	assert.equal( p.beacons.length, 1 );
} );

test( 'a first click on a link that arrives as detail 2 (an overlay clicked just before at the same spot) counts', () => {
	const p = page();
	p.click( 'l', { detail: 2 } );
	assert.equal( p.beacons.length, 1 );
	p.now += 150;
	p.click( 'l', { detail: 3 } );
	assert.equal( p.beacons.length, 1, 'the rest of that click sequence on the same link does not' );
} );

test( 'a slow second mouse click on the same link within 1 s is not counted; after 1 s it is', () => {
	const p = page();
	p.click();
	p.now += 900;
	p.click();
	assert.equal( p.beacons.length, 1 );
	p.now += 1000;
	p.click();
	assert.equal( p.beacons.length, 2 );
} );

test( 'two different links within a second both count', () => {
	const p = page();
	p.click( 'l' );
	p.now += 200;
	p.click( 'l2' );
	assert.deepEqual( p.beacons.map( ( b ) => b.token ), [ TOKEN, TOKEN_2 ] );
} );

test( 'keyboard activation (detail 0) is unchanged: every activation counts', () => {
	const p = page();
	p.click( 'l', { detail: 0 } );
	p.now += 100;
	p.click( 'l', { detail: 0 } );
	assert.equal( p.beacons.length, 2 );
} );

test( 'middle-click (auxclick button 1) counts; other aux buttons do not', () => {
	const p = page();
	p.click( 'l', { type: 'auxclick', button: 1 } );
	p.click( 'l', { type: 'auxclick', button: 1 } );
	p.click( 'l', { type: 'auxclick', button: 2 } );
	assert.equal( p.beacons.length, 2 );
} );

/* ------------------------------------------------------------------ */
/* Detection                                                           */
/* ------------------------------------------------------------------ */

test( 'listed campaign code: channel from the list, entry is this page', () => {
	const p = page( { path: '/a/?utm_campaign=gads-rp' } );
	assert.deepEqual( src( p.click() ), { ch: 'paid', cmp: 'gads-rp', entry: '11' } );
} );

test( 'campaign codes compare lowercased', () => {
	const p = page( { path: '/a/?utm_campaign=GADS-RP' } );
	assert.deepEqual( src( p.click() ), { ch: 'paid', cmp: 'gads-rp', entry: '11' } );
} );

test( 'a listed campaign wins over generic signals', () => {
	const p = page( { path: '/a/?utm_campaign=news-1&gclid=x&utm_medium=cpc', referrer: 'https://www.google.com/' } );
	assert.deepEqual( src( p.click() ), { ch: 'email', cmp: 'news-1', entry: '11' } );
} );

test( 'custom campaign parameter', () => {
	const p = page( { path: '/a/?flhsrc=gads-rp&utm_campaign=news-1', config: { param: 'flhsrc' } } );
	assert.equal( p.click().cmp, 'gads-rp' );
} );

test( 'an unlisted code is never put in the beacon', () => {
	const p = page( { path: '/a/?utm_campaign=secret-internal-name' } );
	assert.deepEqual( src( p.click() ), NONE );
	const q = page( { path: '/a/?utm_campaign=secret-internal-name&utm_medium=cpc' } );
	assert.deepEqual( src( q.click() ), { ch: 'paid', cmp: undefined, entry: '11' } );
} );

test( 'a code that only looks listed through the prototype chain is not listed', () => {
	const p = page( { path: '/a/?utm_campaign=constructor' } );
	assert.deepEqual( src( p.click() ), NONE );
} );

for ( const [ query, channel ] of [
	[ 'gclid=abc', 'paid' ],
	[ 'gbraid=abc', 'paid' ],
	[ 'wbraid=abc', 'paid' ],
	[ 'msclkid=abc', 'paid' ],
	[ 'utm_medium=cpc', 'paid' ],
	[ 'utm_medium=PPC', 'paid' ],
	[ 'utm_medium=paid', 'paid' ],
	[ 'utm_medium=email', 'email' ],
	[ 'utm_medium=newsletter', 'email' ],
	[ 'fbclid=abc', 'social' ],
] ) {
	test( `generic signal ?${ query } -> ${ channel }`, () => {
		const p = page( { path: '/a/?' + query } );
		assert.deepEqual( src( p.click() ), { ch: channel, cmp: undefined, entry: '11' } );
	} );
}

for ( const [ referrer, channel ] of [
	[ 'https://www.google.com/', 'organic_search' ],
	[ 'https://www.google.co.uk/search?q=x', 'organic_search' ],
	[ 'https://duckduckgo.com/', 'organic_search' ],
	[ 'https://www.bing.com/search?q=x', 'organic_search' ],
	[ 'https://search.brave.com/search?q=x', 'organic_search' ],
	[ 'https://l.facebook.com/l.php', 'social' ],
	[ 'https://t.co/abc', 'social' ],
	[ 'https://www.reddit.com/r/x/', 'social' ],
	[ 'https://out.reddit.com/', 'social' ],
	[ 'https://html.duckduckgo.com/html/', 'organic_search' ],
	[ 'https://uk.search.yahoo.com/search?p=x', 'organic_search' ],
	[ 'https://mail.google.com/mail/u/0/', 'referral' ],
	[ 'https://news.google.com/', 'referral' ],
	[ 'https://news.example.org/story', 'referral' ],
	[ 'https://notgoogle.com.evil.example/', 'referral' ],
	[ 'https://fakex.com/', 'referral' ],
] ) {
	test( `referrer ${ referrer } -> ${ channel }`, () => {
		const p = page( { referrer } );
		assert.deepEqual( src( p.click() ), { ch: channel, cmp: undefined, entry: '11' } );
	} );
}

test( 'internal referrer (incl. www alias) and direct visits are unattributed', () => {
	assert.deepEqual( src( page( { referrer: SITE + '/other/' } ).click() ), NONE );
	assert.deepEqual( src( page( { referrer: 'https://www.site.example/other/' } ).click() ), NONE );
	assert.deepEqual( src( page().click() ), NONE );
} );

test( 'a referrer from one of the site\'s other hosts (Settings > Internal hosts) is not a new arrival', () => {
	const config = { hosts: [ 'shop.site.example' ] };
	assert.deepEqual( src( page( { referrer: 'https://shop.site.example/cart', config } ).click() ), NONE );

	const a = page( { path: '/a/?gclid=x', config } );
	const b = page( { path: '/b/', referrer: 'https://shop.site.example/cart', storage: a.storage(), config } );
	assert.equal( b.click().ch, 'paid', 'the carried paid visit is kept, not cleared' );

	const other = page( { referrer: 'https://blog.site.example/post' } );
	assert.equal( other.click().ch, 'referral', 'an unlisted subdomain is still an external site' );
} );

test( 'a stripped click id with a search referrer lands in organic search (documented)', () => {
	const p = page( { referrer: 'https://www.google.com/' } );
	assert.equal( p.click().ch, 'organic_search' );
} );

test( 'no entry field when the page id is unknown', () => {
	const p = page( { path: '/a/?gclid=x', config: { post: 0 } } );
	assert.deepEqual( src( p.click() ), { ch: 'paid', cmp: undefined, entry: undefined } );
} );

/* ------------------------------------------------------------------ */
/* Modes                                                               */
/* ------------------------------------------------------------------ */

test( 'landing mode: attributes the landing page, stores nothing, does not carry', () => {
	const a = page( { path: '/a/?utm_campaign=gads-rp', config: { sources: 'landing' } } );
	assert.deepEqual( src( a.click() ), { ch: 'paid', cmp: 'gads-rp', entry: '11' } );
	assert.deepEqual( a.storage(), {} );

	const b = page( { path: '/b/', referrer: SITE + '/a/', config: { sources: 'landing', post: 22 }, storage: a.storage() } );
	assert.deepEqual( src( b.click() ), NONE );
} );

test( 'landing mode ignores a value left in storage by an earlier whole-visit page', () => {
	const stale = { octkSrc: JSON.stringify( { ch: 'paid', cmp: 'gads-rp', entry: 11, ts: START } ) };
	const b = page( { path: '/b/', referrer: SITE + '/a/', config: { sources: 'landing' }, storage: stale } );
	assert.deepEqual( src( b.click() ), NONE );
} );

test( 'whole visit: land on A, first click on B carries channel, campaign and entry A', () => {
	const a = page( { path: '/a/?utm_campaign=gads-rp' } );
	assert.equal( a.beacons.length, 0 );
	const kept = JSON.parse( a.storage().octkSrc );
	assert.deepEqual( kept, { ch: 'paid', cmp: 'gads-rp', entry: 11, ts: START } );

	const b = page( { path: '/b/', referrer: SITE + '/a/?utm_campaign=gads-rp', config: { post: 22 }, storage: a.storage(), now: START + 5 * MIN } );
	assert.deepEqual( src( b.click() ), { ch: 'paid', cmp: 'gads-rp', entry: '11' } );
	assert.equal( JSON.parse( b.storage().octkSrc ).ts, START + 5 * MIN, 'the idle clock restarts on each page view' );
} );

test( 'whole visit carries generic paid and email, but never organic, social or referral', () => {
	for ( const [ opts, stored ] of [
		[ { path: '/a/?gclid=x' }, 'paid' ],
		[ { path: '/a/?utm_medium=email' }, 'email' ],
		[ { path: '/a/?utm_campaign=partner-x' }, 'referral' ], // listed: carried whatever its channel
		[ { referrer: 'https://www.google.com/' }, null ],
		[ { path: '/a/?fbclid=x' }, null ],
		[ { referrer: 'https://news.example.org/' }, null ],
	] ) {
		const a = page( opts );
		const kept = a.storage().octkSrc;
		assert.equal( kept ? JSON.parse( kept ).ch : null, stored, JSON.stringify( opts ) );
		assert.ok( a.click().ch, 'the landing page itself is attributed either way' );
	}
} );

test( 'expiry is checked at page load: carried at 29 minutes, dropped at 31', () => {
	const a = page( { path: '/a/?gclid=x' } );
	const at29 = page( { path: '/b/', referrer: SITE + '/a/', storage: a.storage(), now: START + 29 * MIN } );
	assert.equal( at29.click().ch, 'paid' );

	const at31 = page( { path: '/b/', referrer: SITE + '/a/', storage: a.storage(), now: START + 31 * MIN } );
	assert.deepEqual( src( at31.click() ), NONE );
	assert.deepEqual( at31.storage(), {}, 'the expired value is removed' );
} );

test( 'an idle page keeps its value: no timers, no mid-page change', () => {
	const a = page( { path: '/a/?gclid=x' } );
	a.now += 3 * 60 * MIN;
	assert.equal( a.click().ch, 'paid' );
} );

test( 'one value per page view: later URL changes and storage changes do not alter it', () => {
	const a = page( { path: '/a/?utm_campaign=gads-rp' } );
	a.window.history.pushState( {}, '', '/a/?utm_campaign=news-1' );
	a.window.sessionStorage.setItem( 'octkSrc', JSON.stringify( { ch: 'email', cmp: 'news-1', entry: 5, ts: a.now } ) );
	assert.deepEqual( src( a.click() ), { ch: 'paid', cmp: 'gads-rp', entry: '11' } );
} );

test( 'a back/forward-cache restore keeps the value and writes nothing', () => {
	const a = page( { path: '/a/?gclid=x' } );
	a.window.sessionStorage.setItem( 'octkSrc', 'changed-by-a-later-page' );
	a.now += 45 * MIN;
	const show = new a.window.Event( 'pageshow' );
	show.persisted = true;
	a.window.dispatchEvent( show );
	assert.equal( a.click().ch, 'paid' );
	assert.equal( a.storage().octkSrc, 'changed-by-a-later-page' );
} );

test( 'a new arrival replaces or clears the carried source', () => {
	const a = page( { path: '/a/?gclid=x' } );

	const replaced = page( { path: '/b/?utm_medium=email', storage: a.storage(), config: { post: 22 } } );
	assert.deepEqual( src( replaced.click() ), { ch: 'email', cmp: undefined, entry: '22' } );
	assert.equal( JSON.parse( replaced.storage().octkSrc ).ch, 'email' );

	const organic = page( { path: '/b/', referrer: 'https://www.google.com/', storage: a.storage() } );
	assert.equal( organic.click().ch, 'organic_search' );
	assert.deepEqual( organic.storage(), {}, 'an external referrer starts a new visit: old paid source cleared' );

	const unlisted = page( { path: '/b/?utm_campaign=unlisted', storage: a.storage() } );
	assert.deepEqual( src( unlisted.click() ), NONE );
	assert.deepEqual( unlisted.storage(), {} );
} );

test( 'a tab without the stored value (new tab) is unattributed on internal pages', () => {
	const b = page( { path: '/b/', referrer: SITE + '/a/?gclid=x' } );
	assert.deepEqual( src( b.click() ), NONE );
} );

test( 'corrupt or foreign stored values are ignored and removed', () => {
	for ( const bad of [ 'not json', '{"ts":1}', '[]', '{"ch":5,"ts":' + START + '}', JSON.stringify( { ch: 'paid', ts: START + 10 * MIN } ) ] ) {
		const b = page( { path: '/b/', referrer: SITE + '/a/', storage: { octkSrc: bad } } );
		assert.deepEqual( src( b.click() ), NONE, bad );
	}
} );

test( 'storage blocked: the landing page is still attributed, nothing throws', () => {
	const a = page( { path: '/a/?gclid=x', blockStorage: true } );
	assert.deepEqual( src( a.click() ), { ch: 'paid', cmp: undefined, entry: '11' } );
	const b = page( { path: '/b/', referrer: SITE + '/a/', blockStorage: true } );
	assert.deepEqual( src( b.click() ), NONE );
} );

test( 'a campaign removed from the list since it was stored is not sent', () => {
	const stored = { octkSrc: JSON.stringify( { ch: 'paid', cmp: 'old-code', entry: 11, ts: START } ) };
	const b = page( { path: '/b/', referrer: SITE + '/a/', storage: stored } );
	assert.deepEqual( src( b.click() ), { ch: 'paid', cmp: undefined, entry: '11' } );
} );

/* ------------------------------------------------------------------ */
/* Consent                                                             */
/* ------------------------------------------------------------------ */

function wpConsent( w, state ) {
	// state: { type, allowed, wait }
	w.waitfor_consent_hook = state.wait;
	w.wp_consent_type = state.type;
	w.wp_has_consent = ( category ) => {
		state.asked = category;
		return state.allowed;
	};
}

test( 'WP Consent API: granted -> source used; category defaults to statistics', () => {
	const state = { type: 'optin', allowed: true, wait: false };
	const p = page( { path: '/a/?gclid=x', before: ( w ) => wpConsent( w, state ) } );
	assert.equal( p.click().ch, 'paid' );
	assert.equal( state.asked, 'statistics' );
} );

test( 'WP Consent API: category comes from the config', () => {
	const state = { type: 'optin', allowed: true, wait: false };
	page( { path: '/a/?gclid=x', config: { consent: 'marketing' }, before: ( w ) => wpConsent( w, state ) } );
	assert.equal( state.asked, 'marketing' );
} );

test( 'WP Consent API: refused -> base token only, no detection, no storage', () => {
	const state = { type: 'optin', allowed: false, wait: false };
	const p = page( { path: '/a/?utm_campaign=gads-rp', before: ( w ) => wpConsent( w, state ) } );
	assert.deepEqual( src( p.click() ), NONE );
	assert.deepEqual( p.storage(), {} );
} );

test( 'WP Consent API: pending (waitfor_consent_hook, type undefined) -> base only until decided', () => {
	const state = { type: undefined, allowed: true, wait: true };
	const p = page( { path: '/a/?utm_campaign=gads-rp', before: ( w ) => wpConsent( w, state ) } );
	assert.deepEqual( src( p.click() ), NONE, 'pending: base token only' );
	assert.deepEqual( p.storage(), {} );

	p.window.wp_consent_type = 'optin';
	p.fire( 'wp_consent_type_defined' );
	p.now += 2000;
	assert.deepEqual( src( p.click() ), { ch: 'paid', cmp: 'gads-rp', entry: '11' } );
	assert.ok( p.storage().octkSrc );
} );

test( 'WP Consent API: pending then refused stays base only', () => {
	const state = { type: undefined, allowed: false, wait: true };
	const p = page( { path: '/a/?gclid=x', before: ( w ) => wpConsent( w, state ) } );
	p.window.wp_consent_type = 'optin';
	p.fire( 'wp_consent_type_defined' );
	assert.deepEqual( src( p.click() ), NONE );
	assert.deepEqual( p.storage(), {} );
} );

test( 'WP Consent API: granted later via the change event', () => {
	const state = { type: 'optin', allowed: false, wait: false };
	const p = page( { path: '/a/?gclid=x', before: ( w ) => wpConsent( w, state ) } );
	assert.deepEqual( src( p.click() ), NONE );
	state.allowed = true;
	p.fire( 'wp_listen_for_consent_change' );
	p.now += 2000;
	assert.equal( p.click().ch, 'paid' );
} );

test( 'WP Consent API: withdrawal clears memory and storage', () => {
	const state = { type: 'optin', allowed: true, wait: false };
	const p = page( { path: '/a/?gclid=x', before: ( w ) => wpConsent( w, state ) } );
	assert.equal( p.click().ch, 'paid' );
	assert.ok( p.storage().octkSrc );

	state.allowed = false;
	p.fire( 'wp_listen_for_consent_change' );
	p.now += 2000;
	assert.deepEqual( src( p.click() ), NONE );
	assert.deepEqual( p.storage(), {} );
} );

test( 'consent is re-checked for every beacon, even without an event', () => {
	const state = { type: 'optin', allowed: true, wait: false };
	const p = page( { path: '/a/?gclid=x', before: ( w ) => wpConsent( w, state ) } );
	state.allowed = false;
	assert.deepEqual( src( p.click() ), NONE );
} );

test( 'octkConsent(): false blocks, true allows, octk:consent-change is honoured', () => {
	let allowed = false;
	const p = page( { path: '/a/?gclid=x', before: ( w ) => ( w.octkConsent = () => allowed ) } );
	assert.deepEqual( src( p.click() ), NONE );
	assert.deepEqual( p.storage(), {} );

	allowed = true;
	p.fire( 'octk:consent-change' );
	p.now += 2000;
	assert.equal( p.click().ch, 'paid' );
	assert.ok( p.storage().octkSrc );

	allowed = false;
	p.fire( 'octk:consent-change' );
	p.now += 2000;
	assert.deepEqual( src( p.click() ), NONE );
	assert.deepEqual( p.storage(), {} );
} );

test( 'octkConsent() wins over the WP Consent API, and a throwing one means no', () => {
	const state = { type: 'optin', allowed: true, wait: false };
	const p = page( {
		path: '/a/?gclid=x',
		before: ( w ) => {
			wpConsent( w, state );
			w.octkConsent = () => false;
		},
	} );
	assert.deepEqual( src( p.click() ), NONE );

	const q = page( {
		path: '/a/?gclid=x',
		before: ( w ) => {
			w.octkConsent = () => {
				throw new Error( 'cmp broke' );
			};
		},
	} );
	assert.deepEqual( src( q.click() ), NONE );
} );

test( 'consent tool expected but not loaded yet (cfg.wait): pending, then decided once it loads', () => {
	// e.g. the consent script is delayed until the first interaction.
	const p = page( { path: '/a/?utm_campaign=gads-rp', config: { wait: true } } );
	assert.deepEqual( src( p.click() ), NONE, 'not treated as "no consent tool"' );
	assert.deepEqual( p.storage(), {} );

	// The tool arrives without firing an event: the next click picks it up.
	wpConsent( p.window, { type: 'optin', allowed: true, wait: false } );
	p.now += 2000;
	assert.deepEqual( src( p.click() ), { ch: 'paid', cmp: 'gads-rp', entry: '11' } );
	assert.ok( p.storage().octkSrc );

	const refused = page( { path: '/a/?gclid=x', config: { wait: true } } );
	refused.window.octkConsent = () => false;
	assert.deepEqual( src( refused.click() ), NONE );
	assert.deepEqual( refused.storage(), {} );
} );

test( 'no consent tool: behaves as configured', () => {
	assert.equal( page( { path: '/a/?gclid=x' } ).click().ch, 'paid' );
} );

/* ------------------------------------------------------------------ */
/* Site hook                                                           */
/* ------------------------------------------------------------------ */

const HOOK = { hook: true };

test( 'hook not declared: window.octkSource is ignored', () => {
	const p = page( { path: '/a/', before: ( w ) => ( w.octkSource = () => ( { channel: 'paid', campaign: 'gads-rp', entry: 99 } ) ) } );
	assert.deepEqual( src( p.click() ), NONE );
} );

test( 'hook returns a result object: used as is; campaign must be listed', () => {
	const p = page( { config: HOOK, before: ( w ) => ( w.octkSource = () => ( { channel: 'paid', campaign: 'GADS-RP', entry: 99 } ) ) } );
	assert.deepEqual( src( p.click() ), { ch: 'paid', cmp: 'gads-rp', entry: '99' } );

	const q = page( { config: HOOK, before: ( w ) => ( w.octkSource = () => ( { channel: 'paid', campaign: 'not-listed', entry: 99 } ) ) } );
	assert.deepEqual( src( q.click() ), { ch: 'paid', cmp: undefined, entry: '99' } );
} );

test( 'hook may be a plain value instead of a function', () => {
	const p = page( { config: HOOK, before: ( w ) => ( w.octkSource = { channel: 'email', campaign: 'news-1', entry: 5 } ) } );
	assert.deepEqual( src( p.click() ), { ch: 'email', cmp: 'news-1', entry: '5' } );
} );

test( 'hook returns false: generic detection for non-paid channels only', () => {
	const no = ( w ) => ( w.octkSource = () => false );
	// A stray cpc medium, a click id or a hand-typed listed paid code cannot
	// create a paid click the site never tagged.
	assert.deepEqual( src( page( { path: '/a/?utm_medium=cpc', config: HOOK, before: no } ).click() ), NONE );
	assert.deepEqual( src( page( { path: '/a/?gclid=x', config: HOOK, before: no } ).click() ), NONE );
	assert.deepEqual( src( page( { path: '/a/?utm_campaign=gads-rp', config: HOOK, before: no } ).click() ), NONE );
	// Non-paid channels still work, including a listed non-paid code.
	assert.equal( page( { path: '/a/?gclid=x', referrer: 'https://www.google.com/', config: HOOK, before: no } ).click().ch, 'organic_search' );
	assert.equal( page( { path: '/a/?utm_medium=email', config: HOOK, before: no } ).click().ch, 'email' );
	assert.deepEqual( src( page( { path: '/a/?utm_campaign=news-1', config: HOOK, before: no } ).click() ), { ch: 'email', cmp: 'news-1', entry: '11' } );
} );

test( 'hook returns {cleared: true}: unattributed', () => {
	const p = page( { path: '/a/?gclid=x&utm_medium=email', config: HOOK, before: ( w ) => ( w.octkSource = () => ( { cleared: true } ) ) } );
	assert.deepEqual( src( p.click() ), NONE );
} );

test( 'hook throws: base token only, no generic fallback', () => {
	const p = page( {
		path: '/a/?utm_medium=email',
		config: HOOK,
		before: ( w ) =>
			( w.octkSource = () => {
				throw new Error( 'site bug' );
			} ),
	} );
	assert.deepEqual( src( p.click() ), NONE );
} );

test( 'hook defined after the listener is read at the first click', () => {
	const p = page( { config: HOOK } );
	p.window.octkSource = () => ( { channel: 'paid', campaign: 'gads-rp', entry: 11 } );
	assert.deepEqual( src( p.click() ), { ch: 'paid', cmp: 'gads-rp', entry: '11' } );
} );

test( 'hook still undefined at click: base token only, and it can still arrive', () => {
	const p = page( { path: '/a/?utm_medium=email', referrer: 'https://www.google.com/', config: HOOK } );
	assert.deepEqual( src( p.click() ), NONE, 'no generic fallback when a hook was declared' );
	p.window.octkSource = () => ( { channel: 'paid', campaign: '', entry: 0 } );
	p.now += 2000;
	assert.deepEqual( src( p.click() ), { ch: 'paid', cmp: undefined, entry: undefined } );
} );

test( 'the first value obtained from the hook is kept for the page view', () => {
	let calls = 0;
	const p = page( {
		config: HOOK,
		before: ( w ) =>
			( w.octkSource = () => {
				calls++;
				return calls === 1 ? { channel: 'paid', campaign: 'gads-rp', entry: 11 } : { channel: 'email', campaign: 'news-1', entry: 5 };
			} ),
	} );
	p.click();
	p.now += 2000;
	assert.deepEqual( src( p.click() ), { ch: 'paid', cmp: 'gads-rp', entry: '11' } );
	assert.equal( calls, 1 );
} );

test( 'with a hook declared Hopcount never reads or writes storage', () => {
	const touched = [];
	const spy = ( w ) => {
		const real = w.sessionStorage;
		for ( const method of [ 'getItem', 'setItem', 'removeItem' ] ) {
			const original = real[ method ].bind( real );
			w.Storage.prototype[ method ] = function ( ...args ) {
				touched.push( method );
				return original( ...args );
			};
		}
	};
	const stale = { octkSrc: JSON.stringify( { ch: 'email', cmp: 'news-1', entry: 5, ts: START } ) };
	for ( const hook of [ () => ( { channel: 'paid', campaign: 'gads-rp', entry: 11 } ), () => false, () => ( { cleared: true } ), undefined ] ) {
		const p = page( {
			path: '/a/?gclid=x&utm_medium=email',
			config: HOOK,
			storage: stale,
			before: ( w ) => {
				spy( w );
				if ( hook ) {
					w.octkSource = hook;
				}
			},
		} );
		p.click();
		assert.equal( p.window.sessionStorage.length, 1 );
	}
	assert.deepEqual( touched, [] );
} );

test( 'hook is not called while consent is pending or refused', () => {
	let calls = 0;
	const state = { type: 'optin', allowed: false, wait: false };
	const p = page( {
		config: HOOK,
		before: ( w ) => {
			wpConsent( w, state );
			w.octkSource = () => {
				calls++;
				return { channel: 'paid', campaign: 'gads-rp', entry: 11 };
			};
		},
	} );
	assert.deepEqual( src( p.click() ), NONE );
	assert.equal( calls, 0 );
} );

/* ------------------------------------------------------------------ */
/* Size                                                                */
/* ------------------------------------------------------------------ */

test( 'gzipped sizes stay within budget', () => {
	const listener = gzipSync( LISTENER, { level: 9 } ).length;
	const sources = gzipSync( SOURCES, { level: 9 } ).length;
	assert.ok( listener <= 1200, `listener.js is ${ listener } bytes gzipped (budget 1200)` );
	assert.ok( sources <= 2700, `sources.js is ${ sources } bytes gzipped (budget 2700)` );
} );
