// Unit tests for the time a calendar tile shows: the range, or the start time when the range does not fit, so a wide
// `minimal` tile (the day view) shows «15:00» rather than a cut-off «15:…». The browser check is the canvas itself.
// Run: yarn test:unit
import {test, describe} from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {
	HORIZONTAL_TIME_MAX_WIDTH,
	NARROW_HORIZONTAL_TIME_LINE_WIDTH,
	NARROW_TIME_LINE_WIDTH,
	TIME_RANGE_SEPARATOR,
	timeLine,
} from './timeLine.ts';

const source = file => readFileSync(new URL(file, import.meta.url), 'utf8');

const RANGE = '15:00 - 15:30';
const START = '15:00';

// The widths Chrome 159 measures for these texts in the tiles' font (12px Roboto, dpr 1).
const MEASURED = new Map([[RANGE, 71.76], [START, 30.43]]);
const measure = text => {
	assert.ok(MEASURED.has(text), `no measured width for «${text}»`);
	return MEASURED.get(text);
};

/** The time slot's maxWidth in the active `minimal` layout rule of utils.ts, read from its source. */
function minimalTimeMaxWidth() {
	const code = source('./utils.ts').split('\n').filter(line => !line.trim().startsWith('//')).join('\n');
	const rules = code.slice(code.indexOf('export const LAYOUT_RULES'), code.indexOf('export function determineLayoutType'));
	const minimal = rules.slice(rules.indexOf("name: 'minimal'"), rules.indexOf("name: 'short'"));
	assert.match(minimal, /horizontalRendering: true/);
	return Number(minimal.match(/time: \{\s*maxWidth: (\d+)/)[1]);
}

const MINIMAL_MAX_WIDTH = minimalTimeMaxWidth();
const minimal = width => timeLine(RANGE, width, true, MINIMAL_MAX_WIDTH, measure);
const vertical = (width, maxWidth) => timeLine(RANGE, width, false, maxWidth, measure);

/** The rule before the measured width was asked: the start time on a narrow tile, and the range otherwise. */
const narrowRule = (width, horizontal) => width < NARROW_TIME_LINE_WIDTH || (horizontal && width < NARROW_HORIZONTAL_TIME_LINE_WIDTH)
	? START : RANGE;

describe('timeLine: the start time when the range does not fit', () => {
	test('the minimal layout gives the time 35px, which the range never fits and the start time does', () => {
		assert.equal(MINIMAL_MAX_WIDTH, 35);
		assert.ok(measure(RANGE) > MINIMAL_MAX_WIDTH);
		assert.ok(measure(START) <= MINIMAL_MAX_WIDTH);
	});

	test('a wide minimal tile, the day view at 1280 (789px), shows the start time, not a cut-off range', () => {
		assert.deepEqual(minimal(789), {text: START, maxWidth: 35});
	});

	test('a wide minimal tile at 375 (260px) shows the start time', () => {
		assert.deepEqual(minimal(260), {text: START, maxWidth: 35});
	});

	test('a horizontal layout without a maxWidth gives the time 35px, so a wide tile shows the start time', () => {
		assert.equal(HORIZONTAL_TIME_MAX_WIDTH, 35);
		assert.deepEqual(timeLine(RANGE, 789, true, undefined, measure), {text: START, maxWidth: 35});
	});

	test('a tile where the range fits shows the range, with the whole width to draw in', () => {
		assert.deepEqual(vertical(779), {text: RANGE, maxWidth: 779});
		assert.deepEqual(vertical(250), {text: RANGE, maxWidth: 250});
		assert.deepEqual(vertical(NARROW_TIME_LINE_WIDTH), {text: RANGE, maxWidth: NARROW_TIME_LINE_WIDTH});
	});

	test('a range exactly as wide as the width it may draw in is shown; a hair wider, the start time', () => {
		assert.deepEqual(vertical(200, 71.76), {text: RANGE, maxWidth: 71.76});
		assert.deepEqual(vertical(200, 71.75), {text: START, maxWidth: 71.75});
	});

	test('a very narrow tile (the 22px guard tile) shows the start time, which is then cut off as before', () => {
		const line = minimal(22);
		assert.deepEqual(line, {text: START, maxWidth: 22});
		// drawTruncatedText (utils.ts) cuts off a text wider than its maxWidth, as it did: «1…» on the guard tile.
		assert.ok(measure(line.text) > line.maxWidth);
	});

	test('a narrow tile shows the start time even where the range would fit, as before', () => {
		// The week view at 1280: a 92px tile in a vertical layout, and a 102px minimal tile.
		assert.deepEqual(vertical(92), {text: START, maxWidth: 92});
		assert.deepEqual(minimal(102), {text: START, maxWidth: 35});
		// A horizontal line narrower than 120px shows the start time whatever its maxWidth.
		assert.deepEqual(timeLine(RANGE, 110, true, 200, measure), {text: START, maxWidth: 110});
	});

	test('a time text without a range is drawn as it is', () => {
		assert.deepEqual(timeLine(START, 789, true, 35, measure), {text: START, maxWidth: 35});
		assert.equal(RANGE.split(TIME_RANGE_SEPARATOR)[0], START);
	});
});

describe('timeLine: only a range that would be cut off changes', () => {
	const widths = Array.from({length: 900}, (_, i) => i + 1);
	const cases = widths.flatMap(width => [
		{width, horizontal: true, maxWidth: MINIMAL_MAX_WIDTH},
		{width, horizontal: true, maxWidth: undefined},
		{width, horizontal: false, maxWidth: undefined},
		{width, horizontal: false, maxWidth: 60},
		{width, horizontal: false, maxWidth: 200},
	]);

	test('the range is never drawn cut off', () => {
		for (const {width, horizontal, maxWidth} of cases) {
			const line = timeLine(RANGE, width, horizontal, maxWidth, measure);
			if (line.text === RANGE) {
				assert.ok(measure(RANGE) <= line.maxWidth, JSON.stringify({width, horizontal, maxWidth}));
			}
		}
	});

	test('every other tile shows what it showed before, in the same width', () => {
		let changed = 0;
		for (const {width, horizontal, maxWidth} of cases) {
			const line = timeLine(RANGE, width, horizontal, maxWidth, measure);
			const before = narrowRule(width, horizontal);
			const limit = Math.min(width, maxWidth || (horizontal ? 35 : width));
			assert.equal(line.maxWidth, limit, JSON.stringify({width, horizontal, maxWidth}));
			if (before === RANGE && measure(RANGE) > limit) {
				// Before: the range cut off («15:…»); now: the start time.
				assert.equal(line.text, START, JSON.stringify({width, horizontal, maxWidth}));
				changed++;
			} else {
				assert.equal(line.text, before, JSON.stringify({width, horizontal, maxWidth}));
			}
		}
		// Horizontal ≥ 120px (both horizontal sets) and the 60px maxWidth from 100px up.
		assert.equal(changed, 2 * (900 - 119) + (900 - 99));
	});
});

describe('timeRenderer draws the time line', () => {
	const renderer = source('./renderers/timeRenderer.ts');

	test('it takes the text and the width from timeLine, measured with the canvas context', () => {
		assert.match(renderer, /const \{ text: displayTime, maxWidth: timeMaxWidth \} = timeLine\(\s*timeText,\s*availableWidth,\s*isHorizontalMode,\s*maxWidth,\s*text => ctx\.measureText\(text\)\.width\s*\);/);
		assert.match(renderer, /drawTruncatedText\(ctx, displayTime, x, Math\.round\(adjustedYPos\), timeMaxWidth\)/);
	});

	test('it keeps no rule of its own for the start time or the width', () => {
		assert.doesNotMatch(renderer, /split\(' - '\)/);
		assert.doesNotMatch(renderer, /availableWidth < \d+/);
		assert.doesNotMatch(renderer, /timeMaxWidth = Math\.min/);
	});
});
