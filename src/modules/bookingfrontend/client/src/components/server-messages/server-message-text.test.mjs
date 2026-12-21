// Unit tests for how a server message's text is rendered: through the allow-list of utils/safe-html.ts, never as raw
// HTML. These run the parser node uses (htmlparser2); the browser parses with its own DOMParser, which the page check
// covers. The markup asserted is react-dom's, so an element the sanitiser let through would show up in it.
// Run: yarn test:unit
import {test, describe} from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {createElement} from 'react';
import {renderToStaticMarkup} from 'react-dom/server';
import {safeHtmlToReact} from '../../utils/safe-html.ts';

/** The text as the toast renders it: inside its span. */
const rendered = text => renderToStaticMarkup(createElement('span', null, safeHtmlToReact(text)));

describe('markup a message must not turn into elements', () => {
	test('an image with an onerror handler is dropped', () => {
		const html = rendered('Hei<img src=x onerror="window.__probe=1">');
		assert.equal(html, '<span>Hei</span>');
	});
	test('an id on an allowed tag is dropped, so no element carries it', () => {
		assert.equal(rendered('<b id="probe">fet</b>'), '<span><b>fet</b></span>');
	});
	test('a script is dropped with its content', () => {
		assert.equal(rendered('før<script>window.__probe=1</script>etter'), '<span>føretter</span>');
	});
	for (const tag of ['style', 'iframe', 'svg', 'math', 'template', 'noscript', 'object']) {
		test(`a ${tag} is dropped with its content`, () => {
			assert.equal(rendered(`a<${tag} onload="window.__probe=1">kode</${tag}>b`), '<span>ab</span>');
		});
	}
	test('an event handler on an allowed tag is dropped', () => {
		assert.equal(rendered('<strong onclick="window.__probe=1" style="color:red">x</strong>'), '<span><strong>x</strong></span>');
	});
	test('a javascript: link keeps only its text', () => {
		assert.equal(rendered('<a href="javascript:window.__probe=1">klikk</a>'), '<span>klikk</span>');
		assert.equal(rendered('<a href=" JaVa\tScRiPt:window.__probe=1">klikk</a>'), '<span>klikk</span>');
	});
	test('a tag outside the allow-list keeps its text', () => {
		assert.equal(rendered('<span class="x"><u>tekst</u></span>'), '<span>tekst</span>');
	});
});

describe('what the legitimate messages carry still renders', () => {
	test('lines joined with <br/>, as CheckoutController and VippsService join them, stay lines', () => {
		const text = 'Søknaden har blitt sendt inn.<br/>En saksbehandler vil behandle søknaden din.<br/>Sjekk spamfilteret.';
		assert.equal(rendered(text), '<span>Søknaden har blitt sendt inn.<br/>En saksbehandler vil behandle søknaden din.<br/>Sjekk spamfilteret.</span>');
	});
	test('<br /> as booking uiapplication writes it is a line break', () => {
		assert.equal(rendered('a<br />b'), '<span>a<br/>b</span>');
	});
	// htmlparser2 makes </br> a br by itself; the browser's template parser drops it unless safe-html rewrites it first,
	// so only the page check tells the two apart. These hold the rewrite to its shapes.
	test('</br> as bookingfrontend uievent writes it is a line break', () => {
		assert.equal(rendered('a</br>b'), '<span>a<br/>b</span>');
		assert.equal(rendered('a</BR >b</br onclick="window.__probe=1">c'), '<span>a<br/>b<br/>c</span>');
	});
	test('rewriting </br> joins no tag together', () => {
		assert.equal(rendered('<</br>img src=x onerror="window.__probe=1">'), '<span>&lt;<br/>img src=x onerror=&quot;window.__probe=1&quot;&gt;</span>');
		assert.equal(rendered('a</bra>b'), '<span>ab</span>');
	});
	test('the arrow in «Min side --> Søknader» is text', () => {
		assert.equal(rendered('Forespørsel registrert</br>Du kan følge med på status under Min side --> Søknader'),
			'<span>Forespørsel registrert<br/>Du kan følge med på status under Min side --&gt; Søknader</span>');
	});
	test('an entity is decoded once, as innerHTML decoded it', () => {
		assert.equal(rendered('Tom &amp; Jerry &lt;b&gt;'), '<span>Tom &amp; Jerry &lt;b&gt;</span>');
	});
	test('plain text is unchanged', () => {
		assert.equal(rendered('Avbestilt'), '<span>Avbestilt</span>');
	});
	test('an https link opens in a new tab and keeps nothing but its href', () => {
		assert.equal(rendered('<a href="https://example.org/x" onclick="window.__probe=1" class="c">lenke</a>'),
			'<span><a href="https://example.org/x" target="_blank" rel="noopener noreferrer">lenke</a></span>');
	});
	test('an empty text renders nothing', () => {
		assert.equal(rendered(''), '<span></span>');
	});
});

describe('the components that show server messages', () => {
	const source = file => readFileSync(new URL(file, import.meta.url), 'utf8');
	for (const file of ['./server-messages.tsx', '../toast/toast.tsx']) {
		test(`${file} renders text through safeHtmlToReact, never through dangerouslySetInnerHTML`, () => {
			const code = source(file);
			assert.doesNotMatch(code, /dangerouslySetInnerHTML/);
			assert.match(code, /safeHtmlToReact\(/);
		});
	}
});
