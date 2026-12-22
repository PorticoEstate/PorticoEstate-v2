#!/usr/bin/env node
/**
 * The court table on the building form in a real browser, without the application (part of GH issue 1583): the form as
 * run_table.php renders it from building_form.xsl, with the tree's own stylesheets, jQuery, select2, portico-multiselect
 * and building_banedagbok.js, and the courts route answered here. No server, no database, nothing is written.
 *
 *   PLAYWRIGHT_CORE=<dir of playwright-core> node tests/building-banedagbok/browser.cjs [--out=<dir>]
 *
 *   PLAYWRIGHT_CORE  the playwright-core package directory (required)
 *   CHROME           a Chromium executable (default: the newest in ~/Library/Caches/ms-playwright)
 *   --out=<dir>      also save screenshots, 1280 and 375 wide, per admin template set (digdir, bootstrap)
 *
 * The browser and its version are printed first. Exit code: 0 all pass, 1 any failure.
 */
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {chromium} = require(process.env.PLAYWRIGHT_CORE);

const repo = path.resolve(__dirname, '../..');
const modules = path.join(repo, 'src/modules');
const out = (process.argv.find(a => a.startsWith('--out=')) || '').slice(6);
const ORIGIN = 'http://building-form.invalid';
const COURTS = '/bookingfrontend/client/api/external-matches/courts';

function chrome() {
	if (process.env.CHROME) {
		return process.env.CHROME;
	}
	const cache = path.join(os.homedir(), 'Library/Caches/ms-playwright');
	const newest = fs.readdirSync(cache).filter(d => /^chromium-\d+$/.test(d)).sort((a, b) => b.split('-')[1] - a.split('-')[1])[0];
	return path.join(cache, newest, 'chrome-mac-arm64/Google Chrome for Testing.app/Contents/MacOS/Google Chrome for Testing');
}

/** The stylesheets a template set links on a booking page that matter here (its head.inc.php), in order. */
const PURE = ['global', 'config', 'version_3/pure-min', 'pure-extension'].map(f => `phpgwapi/templates/pure/css/${f}.css`);
const SETS = {
	digdir: [...PURE, 'phpgwapi/templates/base/css/base.css', 'booking/templates/base/css/base.css', 'phpgwapi/templates/digdir/css/digdir-native.css',
		'phpgwapi/templates/digdir/css/base.css', 'booking/templates/digdir/css/base.css', 'phpgwapi/js/select2/css/select2.min.css'],
	bootstrap: [...PURE, 'phpgwapi/js/bootstrap5/vendor/twbs/bootstrap/dist/css/bootstrap.min.css', 'phpgwapi/templates/base/css/base.css',
		'booking/templates/base/css/base.css', 'phpgwapi/templates/bootstrap/css/base.css', 'booking/templates/bootstrap/css/base.css',
		'phpgwapi/js/select2/css/select2.min.css', 'phpgwapi/js/select2/css/select2-bootstrap-5-theme.min.css'],
};
const SCRIPTS = ['phpgwapi/js/select2/js/select2.min.js', 'phpgwapi/js/select2/portico-multiselect.js', 'booking/js/base/building_banedagbok.js'];

const forms = new Map();
function page(form, set) {
	if (!forms.has(form)) {
		forms.set(form, execFileSync('php', ['-d', 'xdebug.mode=off', path.join(__dirname, 'run_table.php'), `--html=${form}`], {encoding: 'utf8'}));
	}
	return `<!DOCTYPE html><html lang="no" class="template-${set}"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width">`
		+ SETS[set].map(f => `<link rel="stylesheet" href="/${f}">`).join('') + '<script src="/jquery.js"></script>'
		+ SCRIPTS.map(f => `<script src="/${f}"></script>`).join('') + `</head><body><div class="content">${forms.get(form)}</div></body></html>`;
}

let failed = 0;
function check(id, what, ok, got) {
	failed += ok ? 0 : 1;
	console.log(`${ok ? 'ok   ' : 'FAIL '} ${id}  ${what}${ok ? '' : `  got ${JSON.stringify(got)}`}`);
}

(async () => {
	const browser = await chromium.launch({executablePath: chrome(), headless: true});
	console.log(`browser: Chromium ${browser.version()} (headless)`);

	/** Opens a form with the courts route answering `answer` (an object, 'abort' or 'hang'), and waits for it to settle. */
	async function open(form, answer, {set = 'digdir', width = 1280} = {}) {
		const context = await browser.newContext({viewport: {width, height: 900}});
		const p = await context.newPage();
		p.asked = [];
		p.errors = [];
		p.on('pageerror', e => p.errors.push(e.message));
		await p.route('**/*', route => {
			const url = new URL(route.request().url());
			if (url.pathname === COURTS) {
				p.asked.push(url.search);
				return answer === 'hang' ? undefined : answer === 'abort' ? route.abort() : route.fulfill({json: answer});
			}
			if (url.pathname === '/form') {
				return route.fulfill({contentType: 'text/html; charset=utf-8', body: page(form, set)});
			}
			const file = url.pathname === '/jquery.js' ? path.join(repo, 'node_modules/jquery/dist/jquery.min.js') : path.join(modules, url.pathname);
			return fs.existsSync(file) ? route.fulfill({path: file}) : route.fulfill({status: 404, body: ''});
		});
		await p.goto(`${ORIGIN}/form`);
		if (answer !== 'hang') {
			await p.waitForFunction(() => !/^Henter/.test(document.querySelector('#banedagbok_courts_status').textContent));
		}
		return p;
	}
	const state = p => p.evaluate(() => {
		const visible = e => !!e && e.getClientRects().length > 0;
		const text = e => e.textContent.replace(/\s+/g, ' ').trim();
		const status = document.querySelector('#banedagbok_courts_status');
		return {
			section: visible(document.querySelector('#banedagbok_courts')),
			table: visible(document.querySelector('#banedagbok_courts_table')),
			status: visible(status) ? text(status) : '',
			rows: [...document.querySelectorAll('#banedagbok_courts_table tbody tr')].map(tr => ({
				court: text(tr.querySelector('.banedagbok-courts__name')),
				gone: visible(tr.querySelector('.banedagbok-courts__no-upcoming')),
				chosen: [...(tr.querySelector('select')?.selectedOptions ?? [])].map(o => o.value),
				options: [...(tr.querySelector('select')?.options ?? [])].map(o => o.value),
			})),
			posted: [...new FormData(document.querySelector('#form')).entries()].filter(([k]) => k.startsWith('banedagbok_court')).map(([k, v]) => `${k}=${v}`),
			stale: [...document.querySelectorAll('#banedagbok_courts_stale li')].map(li => {
				const box = li.querySelector('input[type=checkbox]');
				const label = li.querySelector('label');
				return {
					text: text(li),
					box: visible(box),
					// The box stands before its text, and both start at the left edge of the list.
					aligned: !box || (box.getBoundingClientRect().right <= label.querySelector('span').getBoundingClientRect().left
						&& box.getBoundingClientRect().left - li.getBoundingClientRect().left < 8),
					tooWide: Math.round(li.scrollWidth - li.clientWidth),
				};
			}),
			overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
			tooWide: Math.round(document.querySelector('#banedagbok_courts_table')?.getBoundingClientRect().width - document.querySelector('#banedagbok_courts > .custom-container').clientWidth),
		};
	});

	let p = await open('edit', {status: 'ok', courts: ['Bane 1', 'BANE  2', 'Hall (Mini) & B; «C» "D"']});
	let s = await state(p);
	check('J1', 'the venue\'s courts are added in order; a saved one in another spelling is not repeated',
		JSON.stringify(s.rows.map(r => r.court)) === JSON.stringify(['Bane 1', 'Bane 2', 'Bane 3', 'Bane 10', 'Hall (Mini) & B; «C» "D"']), s.rows.map(r => r.court));
	check('J2', 'saved courts without a match to come say so, and only they', JSON.stringify(s.rows.filter(r => r.gone).map(r => r.court)) === '["Bane 3","Bane 10"]', s.rows);
	check('J3', 'a new court has nothing chosen and offers no own-venue resource', JSON.stringify([s.rows[0].chosen, s.rows[0].options]) === '[[],["1","3"]]', s.rows[0]);
	check('J4', 'the route is asked once, for the building only', p.asked.length === 1 && /^\?building_id=190&_=\d+$/.test(p.asked[0]), p.asked);
	check('J5', 'no status text when there are courts, and no script error', s.status === '' && p.errors.length === 0, [s.status, p.errors]);

	// Choose a resource for the new court with the keyboard and mouse, as an admin does.
	await p.locator('#banedagbok_courts_table tbody tr').first().locator('.select2-selection').click();
	await p.locator('.select2-results__option', {hasText: 'Hall C (Inaktiv)'}).click();
	await p.keyboard.press('Escape');
	s = await state(p);
	const fields = s.posted.map(f => f.replace(/\[\d+\]/, '[n]'));
	check('J6', 'the choice is posted with its court, and every court has a number of its own',
		fields.includes('banedagbok_court_links_posted=1') && fields.includes('banedagbok_court_links_venue=33848')
		&& (n => s.posted.includes(`banedagbok_court_links[${n}][resource_ids][]=3`))(s.posted.find(f => f.endsWith('[court]=Bane 1'))?.match(/\[(\d+)\]/)[1])
		&& new Set(s.posted.filter(f => f.includes('[court]=')).map(f => f.match(/\[(\d+)\]/)[1])).size === 5, s.posted);

	const savedPost = JSON.stringify((await state(await open('edit', 'hang'))).posted);
	for (const [id, answer, what] of [['J7', 'abort', 'a failed call'], ['J8', {status: 'unavailable', courts: []}, 'unavailable'], ['J9', {status: 'disabled', courts: []}, 'disabled'], ['J10', {status: 'unlinked', courts: []}, 'unlinked (an old cache)']]) {
		s = await state(await open('edit', answer));
		check(id, `${what}: says the courts could not be fetched; the saved links stay and are posted unchanged`,
			s.status.startsWith('Banene kunne ikke hentes nå.') && s.rows.length === 3 && s.rows.every(r => !r.gone) && JSON.stringify(s.posted) === savedPost, s);
	}
	s = await state(await open('edit', 'hang'));
	check('J11', 'while the call is out: «Henter baner», and the saved links are already there', s.status.startsWith('Henter baner') && s.rows.length === 3, s);
	s = await state(await open('empty', {status: 'ok', courts: []}));
	check('J12', 'no courts and no links: says why, and shows no empty table', s.status.startsWith('Ingen kommende kamper') && !s.table && s.section, s);

	p = await open('edit', {status: 'ok', courts: ['Bane 2']});
	await p.fill('#field_banedagbok_venue_unit_id', '40000');
	s = await state(p);
	check('J13', 'a venue typed but not saved: «Lagre bygget», and no call for it', s.status.startsWith('Lagre bygget') && p.asked.length === 1, [s.status, p.asked]);
	await p.fill('#field_banedagbok_venue_unit_id', '33848');
	check('J14', 'typed back to the saved one: the text goes', (await state(p)).status === '');

	p = await open('novenue', 'abort');
	s = await state(p);
	check('J15', 'no saved venue: the block is hidden and nothing is asked for', !s.section && p.asked.length === 0, [s, p.asked]);
	await p.fill('#field_banedagbok_venue_unit_id', '33848');
	s = await state(p);
	check('J16', '… until a venue is typed: «Lagre bygget»', s.section && s.status.startsWith('Lagre bygget') && s.posted.length === 0, s);

	p = await open('readonly', {status: 'ok', courts: ['Bane 1', 'Bane 2']});
	s = await state(p);
	check('J17', 'read-only: the courts and the old links are listed as text and nothing is posted', s.rows.length === 4 && s.rows.every(r => r.options.length === 0)
		&& s.stale.length === 3 && s.stale.every(l => !l.box) && s.posted.length === 0 && p.errors.length === 0, [s, p.errors]);

	const deletions = s => s.posted.filter(f => f.startsWith('banedagbok_court_links_delete'));
	p = await open('edit', {status: 'ok', courts: ['Bane 1']});
	s = await state(p);
	check('J18', 'each old link has a box, and none is posted until one is ticked', s.stale.length === 3 && s.stale.every(l => l.box) && deletions(s).length === 0, s);
	await p.getByLabel('Slett Hall (Mini) & B; «C» "D": Hall A (1. etg.)').check();
	check('J19', 'ticked by its label, the link is posted by its key, and only that one',
		JSON.stringify(deletions(await state(p))) === JSON.stringify(['banedagbok_court_links_delete[]=22222|1|Hall (Mini) & B; «C» "D"']), deletions(await state(p)));
	p = await open('stale', 'abort');
	s = await state(p);
	check('J20', 'a building without a venue: the old links and their box are shown, the marker is posted with no venue, and nothing is asked for',
		s.section && s.stale.length === 1 && s.stale[0].box && JSON.stringify(s.posted) === '["banedagbok_court_links_posted=1","banedagbok_court_links_venue="]' && p.asked.length === 0, [s, p.asked]);

	// A rotated phone or a narrowed window: select2 gives its search field a width in pixels when it is made.
	for (const set of Object.keys(SETS)) {
		p = await open('edit', {status: 'ok', courts: ['Bane 1', 'Bane 2']}, {set, width: 1280});
		await p.setViewportSize({width: 375, height: 900});
		await p.waitForTimeout(300);
		s = await state(p);
		check(`R-${set}`, 'made at 1280 and narrowed to 375, the table still fits', s.overflow <= 0 && s.tooWide <= 0, [s.overflow, s.tooWide]);
	}

	// The layouts, four pages at a time; the results are printed in order.
	const layouts = Object.keys(SETS).flatMap(set => [1280, 375].flatMap(width => ['edit', 'refused', 'stale'].map(form => ({set, width, form}))));
	const layout = async ({set, width, form}) => {
		const q = await open(form, {status: 'ok', courts: ['Bane 1', 'Bane 2', 'Hall (Mini) & B; «C» "D"']}, {set, width});
		const r = await state(q);
		if (out) {
			fs.mkdirSync(out, {recursive: true});
			await q.locator('#banedagbok_courts').screenshot({path: path.join(out, `offline-${set}-${form}-${width}.png`)});
		}
		await q.context().close();
		return r;
	};
	for (let n = 0; n < layouts.length; n += 4) {
		const batch = layouts.slice(n, n + 4);
		(await Promise.all(batch.map(layout))).forEach((r, i) => {
			const {set, width, form} = batch[i];
			check(`W-${set}-${width}-${form}`, 'the table and the old links fit their box and the page, each box before its text', r.overflow <= 0
				&& (form === 'stale' || (r.table && r.tooWide <= 0)) && r.stale.length > 0 && r.stale.every(l => l.aligned && l.tooWide <= 0), [r.overflow, r.tooWide, r.stale]);
		});
	}

	await browser.close();
	console.log(failed ? `\n${failed} FAIL` : '\nALL PASS');
	process.exit(failed ? 1 : 0);
})().catch(e => {
	console.error(e);
	process.exit(1);
});
