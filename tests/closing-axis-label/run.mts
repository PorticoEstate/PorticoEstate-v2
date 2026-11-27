/**
 * Hermetic check of closingAxisLabel (#1537, GO pe-pm 48080): the label for the closing time at the bottom of the
 * building calendar's time axis, in client/src/components/building-calendar/util/closing-axis-label.ts.
 *
 *   node tests/closing-axis-label/run.mts
 *
 * FullCalendar draws a slot label only while slatTime < slotMaxTime (@fullcalendar/timegrid internal.js:1082), so
 * the closing time itself never gets one. The helper derives that one label. This harness holds it to:
 *   1. the table: the slotMaxTime the view passes -> the label, every expected string written by hand. 22:00, 21:30
 *      and 09:30 keep their clock time; 23:45 and 24:00:00 both give «00:00» (from 23:45 the view already draws to
 *      midnight, see setSlotMaxTime, and the label reads the clock at midnight: «00:00», never «24:00»; GH issue 1537,
 *      operator request 2026-11-27). 1a. The same with an engine whose hour12-false midnight reads «24:00» (hourCycle
 *      h24), faked here: the helper must still print «00:00». A control shows the fake prints «24:00» itself;
 *   2. the same format as the other axis labels: for a clock time the label equals what the view's slotLabelFormat
 *      prints for it, with that format written out here by hand, in each locale the calendar uses. A control shows
 *      the formatter really prints the 2-digit clock, so the comparison can fail;
 *   3. junk in, null out: a missing or malformed slotMaxTime draws no label instead of a wrong one;
 *   3a. off the grid's lines, null out: the grid ends on a slot line (slotDuration 30 minutes), so a slotMaxTime whose
 *      minute is not 00 or 30 (22:15, 21:45) ends on the next line and any label there would be false. 21:30 and 14:30
 *      keep theirs; the end of the day (23:45 on) is the one exception and reads «00:00»;
 *   4. the wiring, by source pattern: the view imports the helper and its one SLOT_LABEL_FORMAT, passes that format to
 *      slotLabelFormat, and still holds slotMaxTime and eventConstraint as they were on base. The byte-for-byte proof is
 *      the diff; these patterns only stop the wiring from drifting while the helper changes. Also here: SLOT_MINUTES is
 *      the view's slotDuration, the label is drawn only in the time-grid views (the TSX cannot be imported, so the gate
 *      is held by pattern), the label sits in flow after the calendar inside the wrapper, and the wrapper takes the grid
 *      area the calendar had (without it every building calendar is 14px narrower at desktop width);
 *   4b. scope: «00:00» is the closing AXIS label only. The helper imports nothing (no shared formatter whose output
 *      could change elsewhere), the view is its one importer, and the other end-of-day carrier in the client,
 *      service/utils/business-hours.ts, still maps a close from 23:45 to '24:00:00' (a boundary value, not a label);
 *   4c. the band's look, by pattern on the module stylesheet: a grey Digdir token background, the grid's own
 *      --fc-border-color on the left, right and bottom borders (none on top: the card's bottom border is its top edge),
 *      63px wide, the card's 20px radius at its bottom left with the card squared there, no colour literal, and every
 *      var(--…) it uses defined in node_modules (a misspelt token is the control: --ds-color-neutral-background-subtle,
 *      the example the brief named, is not defined in the served CSS, RECORD 50814). Pixel geometry is measured live.
 *
 * CLIENT_SRC points the harness at another client src/ tree. tests/closing-axis-label/mutate_closing_axis_label.py
 * uses it to run this same file on mutated copies.
 *
 * Exit code: 0 all pass, 1 any failure (the helper being absent is a failure: that is the base RED), 2 the harness
 * itself crashed.
 */
import {existsSync, mkdtempSync, readdirSync, readFileSync, rmSync, statSync, writeFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {dirname, join, resolve} from 'node:path';
import {fileURLToPath, pathToFileURL} from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const repo = resolve(here, '../..');
const clientSrc = process.env.CLIENT_SRC ?? join(repo, 'src/modules/bookingfrontend/client/src');
// where FullCalendar's and the design tokens' CSS live; not derived from CLIENT_SRC, which may be a copy of three files
const nodeModules = process.env.CLIENT_NODE_MODULES ?? join(repo, 'src/modules/bookingfrontend/client/node_modules');
const HELPER = 'components/building-calendar/util/closing-axis-label.ts';
const VIEW = 'components/building-calendar/views/calendar/full-calendar-view.tsx';
const STYLES = 'components/building-calendar/building-calender.module.scss';
const BUSINESS_HOURS = 'service/utils/business-hours.ts';

let fail = 0;
const check = (name: string, pass: boolean): void => {
	if (pass) {
		console.log(`ok   ${name}`);
	} else {
		fail++;
		console.log(`FAIL ${name}`);
	}
};

// ---- the expectations, written by hand ----------------------------------------------------------------------------
// the locales the calendar is rendered in (the view passes DateTime.local().locale to FullCalendar)
const LOCALES = ['nb-NO', 'en-GB', 'en-US'];
/** [slotMaxTime as the view passes it, the closing label] */
const ROWS: Array<[string, string]> = [
	['22:00:00', '22:00'],
	['21:30:00', '21:30'],
	['14:30:00', '14:30'],
	['09:30:00', '09:30'],
	['23:30:00', '23:30'],
	['23:45:00', '00:00'],
	['24:00:00', '00:00'],
];
/** slotMaxTime values that are clock times but not on a slot line (minute not 00 or 30): no label, in every locale */
const OFF_SLAT: string[] = ['22:15:00', '21:45:00', '09:10:00', '23:15:00', '23:44:00'];
const JUNK: unknown[] = [undefined, null, '', '22', 'banana', '25:00:00', '24:30:00', '22:75:00'];
/** the view's slotLabelFormat, as the inline literal it was on base (full-calendar-view.tsx:1000) */
const VIEW_SLOT_LABEL_FORMAT = {hour: '2-digit', minute: '2-digit', hour12: false};
/** the base text of the two rules that must not move (whitespace is normalised before the comparison) */
const EVENT_CONSTRAINT = `const eventConstraint = useMemo(() => ({
	businessHours: businessHours,
	startTime: slotMinTime,
	// Use the calculated slotMaxTime which respects boundaries
	// but also extends to midnight when appropriate
	endTime: slotMaxTime
}), [businessHours, slotMinTime, slotMaxTime]);`;
const SET_SLOT_MAX_TIME = `setSlotMaxTime(
	maxTime === "00:00:00" || // No boundaries found
	maxTime >= "23:45:00"     // Season closes very late
		? '24:00:00'          // Allow until midnight
		: maxTime             // Otherwise respect the boundary
);`;

const norm = (s: string): string => s.replace(/\s+/g, ' ').trim();
const show = (v: unknown): string => (v === undefined ? 'undefined' : JSON.stringify(v));

// ---- the helper ----------------------------------------------------------------------------------------------------
type Closing = (slotMaxTime: unknown, locale: string) => string | null;
let closingAxisLabel: Closing | undefined;
let slotLabelFormat: unknown;
let slotMinutes: unknown;

const helperFile = join(clientSrc, HELPER);
if (!existsSync(helperFile)) {
	check(`${HELPER} exists (absent on base: no closing label can be derived)`, false);
} else {
	// The client has no "type" field, so Node reads the .ts helper as CommonJS first and warns when it re-parses it.
	// A temp .mts copy is loaded instead, as tests/format-hours/run.mts does; the copy is removed straight after.
	const copyDir = mkdtempSync(join(tmpdir(), 'closing-axis-label-'));
	try {
		const copy = join(copyDir, 'closing-axis-label.mts');
		writeFileSync(copy, readFileSync(helperFile, 'utf8'));
		const mod = await import(pathToFileURL(copy).href);
		closingAxisLabel = typeof mod.closingAxisLabel === 'function' ? mod.closingAxisLabel : undefined;
		slotLabelFormat = mod.SLOT_LABEL_FORMAT;
		slotMinutes = mod.SLOT_MINUTES;
		check(`${HELPER} exports closingAxisLabel`, closingAxisLabel !== undefined);
	} catch (error) {
		check(`${HELPER} loads (${(error as Error).message})`, false);
	} finally {
		rmSync(copyDir, {recursive: true, force: true});
	}
}

const call = (input: unknown, locale: string): string | null | 'THREW' => {
	if (!closingAxisLabel) return 'THREW';
	try {
		return closingAxisLabel(input, locale);
	} catch {
		return 'THREW';
	}
};

// 1. the table
for (const locale of LOCALES) {
	for (const [input, want] of ROWS) {
		const got = call(input, locale);
		check(`closingAxisLabel('${input}', '${locale}') → «${String(got)}», want «${want}»`, got === want);
	}
	for (const input of OFF_SLAT) {
		const got = call(input, locale);
		check(`closingAxisLabel('${input}', '${locale}') → «${String(got)}», want «null» (not on a slot line)`, got === null);
	}
}

// 1a. an engine whose hour12-false midnight reads «24:00» (hourCycle h24), faked: the helper must still print «00:00»
const RealDateTimeFormat = Intl.DateTimeFormat;
class H24DateTimeFormat extends RealDateTimeFormat {
	formatToParts(date?: Date | number): Intl.DateTimeFormatPart[] {
		const parts = super.formatToParts(date);
		const at = date === undefined ? undefined : new Date(date);
		const midnight = at !== undefined && at.getHours() === 0 && at.getMinutes() === 0;
		return midnight ? parts.map(part => (part.type === 'hour' ? {...part, value: '24'} : part)) : parts;
	}
}
const fakeEngine = (run: () => void): void => {
	(Intl as {DateTimeFormat: unknown}).DateTimeFormat = H24DateTimeFormat;
	try {
		run();
	} finally {
		(Intl as {DateTimeFormat: unknown}).DateTimeFormat = RealDateTimeFormat;
	}
};
fakeEngine(() => {
	const prints = (h: number, m: number): string =>
		new Intl.DateTimeFormat('nb-NO', VIEW_SLOT_LABEL_FORMAT).formatToParts(new Date(2000, 0, 3, h, m)).map(part => part.value).join('');
	check(`control [h24 engine] the faked engine prints midnight as «${prints(0, 0)}» (the 24 the helper must not pass on)`, prints(0, 0) === '24:00');
	check(`control [h24 engine] and a clock time unchanged: 22:00 → «${prints(22, 0)}»`, prints(22, 0) === '22:00');
	for (const locale of LOCALES) {
		for (const input of ['23:45:00', '24:00:00']) {
			const got = call(input, locale);
			check(`h24 engine: closingAxisLabel('${input}', '${locale}') → «${String(got)}», want «00:00»`, got === '00:00');
		}
		const got = call('22:00:00', locale);
		check(`h24 engine: closingAxisLabel('22:00:00', '${locale}') → «${String(got)}», want «22:00»`, got === '22:00');
	}
});

// 2. the same format as the axis labels
check(
	"SLOT_LABEL_FORMAT is the view's slotLabelFormat options",
	JSON.stringify(slotLabelFormat) === JSON.stringify(VIEW_SLOT_LABEL_FORMAT),
);
for (const locale of LOCALES) {
	const axisFormat = new Intl.DateTimeFormat(locale, VIEW_SLOT_LABEL_FORMAT);
	for (const [input, h, m] of [['22:00:00', 22, 0], ['21:30:00', 21, 30], ['09:30:00', 9, 30]] as const) {
		const axis = axisFormat.format(new Date(2000, 0, 3, h, m));
		check(`control [${locale}] the view's format prints ${input} as «${axis}» (2-digit clock)`, /^\d{2}:\d{2}$/.test(axis));
		check(
			`same format [${locale}] ${input} → «${String(call(input, locale))}» equals the axis label «${axis}»`,
			call(input, locale) === axis,
		);
	}
	const midnight = new Intl.DateTimeFormat(locale, VIEW_SLOT_LABEL_FORMAT).format(new Date(2000, 0, 3, 0, 0));
	console.log(`info [${locale}] this engine's own formatter prints midnight as «${midnight}»; the helper must print «00:00» whatever it prints`);
}

// 3. junk in, null out
for (const input of JUNK) {
	const got = call(input, 'nb-NO');
	check(`closingAxisLabel(${show(input)}, 'nb-NO') → null, got «${String(got)}»`, got === null);
}

// 4. the wiring, by source pattern
const view = readFileSync(join(clientSrc, VIEW), 'utf8');
const importClause = /import\s*\{([^}]*)\}\s*from\s*["']@\/components\/building-calendar\/util\/closing-axis-label["']/.exec(view);
const imported = importClause ? importClause[1].split(',').map(name => name.trim()) : [];
check(
	'view imports closingAxisLabel and SLOT_LABEL_FORMAT from building-calendar/util/closing-axis-label',
	imported.includes('closingAxisLabel') && imported.includes('SLOT_LABEL_FORMAT'),
);
check('view passes SLOT_LABEL_FORMAT to the timeGrid slotLabelFormat (one formatter)', /slotLabelFormat:\s*SLOT_LABEL_FORMAT\b/.test(view));
check('view keeps no second inline slotLabelFormat literal', !/slotLabelFormat:\s*\{/.test(view));
check('view renders the label from closingAxisLabel(slotMaxTime, ...)', /closingAxisLabel\(\s*slotMaxTime\s*,/.test(view));
check("slotMaxTime state unchanged: useState('24:00:00')", view.includes("const [slotMaxTime, setSlotMaxTime] = useState('24:00:00');"));
check('slotMaxTime still passed to FullCalendar as slotMaxTime={slotMaxTime}', view.includes('slotMaxTime={slotMaxTime}'));
check('setSlotMaxTime rule unchanged (whitespace-normalised)', norm(view).includes(norm(SET_SLOT_MAX_TIME)));
check('eventConstraint unchanged (whitespace-normalised)', norm(view).includes(norm(EVENT_CONSTRAINT)));
check(
	'the label is drawn only in the time-grid views: viewMode.startsWith(\'timeGrid\') gates closingAxisLabel (dayGrid and list have no time axis)',
	/viewMode\.startsWith\(\s*['"]timeGrid['"]\s*\)\s*\?\s*closingAxisLabel\(/.test(view),
);
check(
	'SLOT_MINUTES is the view\'s slotDuration={"00:30:00"} in minutes (30), so the off-slat rule and the grid agree',
	view.includes('slotDuration={"00:30:00"}') && slotMinutes === 30,
);
check(
	'the label is a div in flow right after the calendar, inside the calendarBody wrapper, which takes withClosingLabel exactly when the label shows (a band under the grid, not an overlay)',
	/<div className=\{closingLabel \? `\$\{styles\.calendarBody\} \$\{styles\.withClosingLabel\}` : styles\.calendarBody\}>\s*\{calendar\}\s*\{closingLabel\s*&&\s*<div className=\{styles\.closingAxisLabel\}>\{closingLabel\}<\/div>\}\s*<\/div>/.test(view),
);

// 4a. the stylesheet: the wrapper takes the calendar's grid area, and the band is in flow
const stylesFile = join(clientSrc, STYLES);
const stylesText = existsSync(stylesFile) ? readFileSync(stylesFile, 'utf8') : '';
const ruleBody = (selector: string): string | null => new RegExp(`\\${selector}\\s*\\{([^}]*)\\}`).exec(stylesText)?.[1] ?? null;
const wrapperRule = ruleBody('.calendarBody');
const bandRule = ruleBody('.closingAxisLabel');
check(
	'.calendarBody takes grid-area: calendar-body, the area the calendar had (else it is auto-placed in one column, 14px narrower)',
	wrapperRule !== null && /(^|[;\s])grid-area\s*:\s*calendar-body\s*;/.test(wrapperRule),
);
check('.calendar still names the calendar-body area in grid-template-areas', /grid-template-areas\s*:[^;]*"[^"]*\bcalendar-body\b[^"]*"/.test(stylesText));
check(
	'.closingAxisLabel is in flow: no position declaration (an absolute label would overlay the grid instead of getting its own band)',
	bandRule !== null && !/(^|[;\s])position\s*:/.test(bandRule),
);

// 4b. scope: «00:00» is the closing axis label only
const helperSource = existsSync(helperFile) ? readFileSync(helperFile, 'utf8') : '';
check('scope: the helper imports nothing, so no shared formatter\'s output can change with «00:00»', helperSource !== '' && !/^\s*import\s/m.test(helperSource));
check('control: the same import pattern does find the imports of the view', /^\s*import\s/m.test(view));
const walk = (dir: string): string[] =>
	readdirSync(dir).flatMap(name => (statSync(join(dir, name)).isDirectory() ? walk(join(dir, name)) : [join(dir, name)]));
const importers = walk(clientSrc)
	.filter(file => /\.(tsx?|mts)$/.test(file) && !file.endsWith('/closing-axis-label.ts'))
	.filter(file => /closing-axis-label['"]/.test(readFileSync(file, 'utf8')))
	.map(file => file.slice(clientSrc.length + 1));
check(`scope: the one importer of closing-axis-label is the view (found: ${importers.join(', ') || 'none'})`, importers.length === 1 && importers[0] === VIEW);
const businessHoursFile = join(clientSrc, BUSINESS_HOURS);
check(
	"scope: business-hours.ts, the other end-of-day carrier, still maps a close from 23:45 to '24:00:00' (unchanged)",
	existsSync(businessHoursFile) && norm(readFileSync(businessHoursFile, 'utf8')).includes(norm("const effectiveTo = boundary.to_ >= '23:45:00' ? '24:00:00' : boundary.to_;")),
);

// 4c. the band's look: patterns on the module stylesheet
const escapeRegExp = (text: string): string => text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
const ruleOf = (selector: string): string | null => new RegExp(`${escapeRegExp(selector)}\\s*\\{([^}]*)\\}`).exec(stylesText)?.[1] ?? null;
const declares = (body: string | null, declaration: RegExp): boolean => body !== null && declaration.test(body);
const cardRule = ruleOf('.withClosingLabel :global(.fc .fc-view-harness .fc-view)');
check(
	".closingAxisLabel background is the grey token var(--ds-color-neutral-background-tinted)",
	declares(bandRule, /(^|[;\s])background-color\s*:\s*var\(--ds-color-neutral-background-tinted\)\s*;/),
);
check(
	".closingAxisLabel borders are the grid's: 1px solid var(--fc-border-color) all round, none on top (the card's bottom border is its top edge)",
	declares(bandRule, /(^|[;\s])border\s*:\s*1px solid var\(--fc-border-color\)\s*;/) && declares(bandRule, /(^|[;\s])border-top\s*:\s*0\s*;/),
);
check(
	'.closingAxisLabel is 63px wide (61px axis column + the 2px frame at its left) with 3.5px right padding (the slot labels\' text edge)',
	declares(bandRule, /(^|[;\s])width\s*:\s*63px\s*;/) && declares(bandRule, /(^|[;\s])padding-right\s*:\s*3\.5px\s*;/),
);
check(
	'.closingAxisLabel declares no colour literal (no hex, rgb() or hsl())',
	bandRule !== null && !/#[0-9a-fA-F]{3,8}\b|\b(rgb|rgba|hsl|hsla)\(/.test(bandRule),
);
check(
	".closingAxisLabel carries the card's 20px radius at its bottom left",
	declares(bandRule, /(^|[;\s])border-bottom-left-radius\s*:\s*\$closing-label-radius\s*;/) && /\$closing-label-radius\s*:\s*20px\s*;/.test(stylesText),
);
check(
	".withClosingLabel squares the card's bottom-left corner (the band carries the corner on)",
	declares(cardRule, /(^|[;\s])border-bottom-left-radius\s*:\s*0\s*;/),
);

// every var(--…) the band uses is defined where the client gets it from: FullCalendar's CSS or the design tokens
const readIfThere = (file: string): string => (existsSync(file) ? readFileSync(file, 'utf8') : '');
const tokensDir = join(nodeModules, '@porticoestate/design-tokens/dist');
const definitions =
	(existsSync(tokensDir) ? readdirSync(tokensDir).filter(name => name.endsWith('.css')).map(name => readFileSync(join(tokensDir, name), 'utf8')).join('\n') : '') +
	'\n' +
	readIfThere(join(nodeModules, '@fullcalendar/core/internal-common.js'));
const isDefined = (name: string): boolean => definitions.includes(`${name}:`);
check(`token source found under ${nodeModules} (design tokens + FullCalendar's CSS)`, definitions.trim().length > 1);
check('control: the token check finds a token that exists, --ds-color-neutral-background-tinted', isDefined('--ds-color-neutral-background-tinted'));
check('control: the token check rejects a misspelt token, --ds-color-neutral-background-tinteed', !isDefined('--ds-color-neutral-background-tinteed'));
check('control: the token check rejects the brief\'s example, --ds-color-neutral-background-subtle (RECORD 50814)', !isDefined('--ds-color-neutral-background-subtle'));
const used = [...new Set([...(bandRule ?? '').matchAll(/var\((--[a-zA-Z0-9-]+)/g)].map(match => match[1]))];
console.log(`info .closingAxisLabel uses: ${used.join(', ')}`);
check(
	`every var(--…) in .closingAxisLabel is defined in node_modules (${used.map(name => `${name}: ${isDefined(name)}`).join('; ')})`,
	used.length > 0 && used.every(isDefined),
);

console.log(fail === 0 ? 'PASS closing-axis-label: every check holds' : `FAIL closing-axis-label: ${fail} check(s) failed`);
process.exitCode = fail === 0 ? 0 : 1;
