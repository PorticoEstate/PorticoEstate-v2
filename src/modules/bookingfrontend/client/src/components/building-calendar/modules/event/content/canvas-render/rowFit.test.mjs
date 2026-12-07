// Unit tests for a match tile's rows fitted into the tile, so that none is drawn past its bottom (part of GH issue
// 1583). The browser check is the draw calls themselves; these tests hold the arithmetic and the scope.
// Run: yarn test:unit
import {test, describe} from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {
	fittedRowHeights,
	resourceRowNeed,
	RESOURCE_COMPONENTS,
	RESOURCE_LIST_ROW_HEIGHT,
	ROW_FIT_EVENT_TYPES,
	TEXT_ROW_HEIGHT,
} from './rowFit.ts';
import {layoutSlotsForEvent} from './eventTypeComponents.ts';
import {CIRCLE_RADIUS} from './resourceCircleMetrics.ts';

const source = file => readFileSync(new URL(file, import.meta.url), 'utf8');

/** The active LAYOUT_RULES of utils.ts, read from its source, lowest first: [{name, min, max, components, horizontal}]. */
function layoutTiers() {
	const code = source('./utils.ts').split('\n').filter(line => !line.trim().startsWith('//')).join('\n');
	const rules = code.slice(code.indexOf('export const LAYOUT_RULES'), code.indexOf('export function determineLayoutType'));
	const starts = [...rules.matchAll(/name: '([^']+)',\s*maxHeight: ([^,]+),\s*components: \[([^\]]*)\]/g)];
	let min = 0;
	return starts.map((match, i) => {
		const body = rules.slice(match.index, starts[i + 1]?.index ?? rules.length);
		const max = Number(match[2].trim());
		const tier = {
			name: match[1], min, max,
			components: [...match[3].matchAll(/'([^']+)'/g)].map(component => component[1]),
			horizontal: /horizontalRendering: true/.test(body),
		};
		min = max + 1;
		return tier;
	});
}

const TIERS = layoutTiers();
const VERTICAL = TIERS.filter(tier => !tier.horizontal);
const DIAMETER = CIRCLE_RADIUS * 2;
// The tallest height the large tier is tried at.
const TALLEST = 320;

const componentsFor = (tier, eventType) => layoutSlotsForEvent(tier.components, eventType, tier.name).map(slot => slot.component);
const heightsOf = tier => Array.from({length: Math.min(tier.max, TALLEST) - tier.min + 1}, (_, i) => tier.min + i);
const fit = (tier, eventType, height, resourceCount) => fittedRowHeights({
	eventType, components: componentsFor(tier, eventType), horizontal: tier.horizontal, height, resourceCount, circleDiameter: DIAMETER,
});

/**
 * The rows of a vertical layout as the renderers draw them, given each row's maxHeight (undefined: none). A text row
 * is min(available, maxHeight, 24) high with its text centred in it. The circles are centred in min(available, 24,
 * maxHeight) (the circles' props carry maxHeight 24). The resource list draws lines of 24px while more than 20px
 * are left: as many resources as fit, the last line given to «+N» when two or more fit and not all do, and a «+N»
 * line under the one resource that fits when not all do. Returns each row's drawn top and bottom.
 */
function drawnRows(components, height, caps, resourceCount) {
	let y = 0;
	return components.map((component, index) => {
		const available = height - y;
		const cap = caps?.[index] ?? Infinity;
		if (component === 'resourceCircles') {
			if (resourceCount === 0) {
				return {component, top: y, bottom: y, height: 0};
			}
			const rowHeight = Math.min(available, 24, cap);
			const centre = Math.round(y + rowHeight / 2);
			const row = {component, top: centre - CIRCLE_RADIUS, bottom: centre + CIRCLE_RADIUS, height: rowHeight};
			y += rowHeight;
			return row;
		}
		if (component === 'resourceList') {
			if (resourceCount === 0 || available <= 20) {
				return {component, top: y, bottom: y, height: 0};
			}
			const fits = Math.floor(available / 24);
			const perRow = resourceCount > fits && fits >= 2 ? fits - 1 : fits;
			const lines = Math.min(resourceCount, perRow) + (resourceCount - perRow > 0 && perRow > 0 ? 1 : 0);
			const row = {component, top: y, bottom: y + lines * RESOURCE_LIST_ROW_HEIGHT, height: lines * RESOURCE_LIST_ROW_HEIGHT};
			y += row.height;
			return row;
		}
		const rowHeight = Math.min(available, cap, TEXT_ROW_HEIGHT);
		const row = {component, top: y, bottom: y + rowHeight, height: rowHeight};
		y += rowHeight;
		return row;
	});
}
/** The lowest point any row is drawn to. */
const drawnBottom = rows => Math.max(...rows.map(row => row.bottom));

describe('the constants and the layouts are the renderers\' and LAYOUT_RULES\'', () => {
	test('a text row is 24px, the text renderers\' default height', () => {
		assert.equal(TEXT_ROW_HEIGHT, 24);
		for (const renderer of ['time', 'title', 'organizer', 'matchLabel']) {
			assert.match(source(`./renderers/${renderer}Renderer.ts`), /const defaultHeight = 24;/, renderer);
		}
	});
	test('a resource list line is 24px, the list renderer\'s row height', () => {
		assert.equal(RESOURCE_LIST_ROW_HEIGHT, 24);
		assert.match(source('./renderers/resourceListRenderer.ts'), /const rowHeight = 24;/);
	});
	test('the circles\' row is at most 24px, as the model assumes', () => {
		assert.match(source('./renderers/resourceCirclesRenderer.ts'), /const defaultHeight = Math\.max\(24, \(circleRadius \* 2\) \+ 10\);/);
		assert.ok(DIAMETER + 10 <= 24);
	});
	test('the tiers read from utils.ts are the five known ones, and only minimal is horizontal', () => {
		assert.deepEqual(TIERS.map(tier => [tier.name, tier.min, tier.max, tier.horizontal]), [
			['minimal', 0, 30, true],
			['short', 31, 50, false],
			['medium', 51, 80, false],
			['standard', 81, 106, false],
			['large', 107, Infinity, false],
		]);
	});
	test('every layout draws the resources in its last row and only there, for a match and for a booking', () => {
		for (const tier of TIERS) {
			for (const eventType of ['external_match', 'booking']) {
				const components = componentsFor(tier, eventType);
				assert.ok(RESOURCE_COMPONENTS.includes(components.at(-1)), `${eventType} ${tier.name}`);
				assert.ok(components.slice(0, -1).every(component => !RESOURCE_COMPONENTS.includes(component)), `${eventType} ${tier.name}`);
			}
		}
	});
});

describe('the clip, as the layout draws today (the failing arm)', () => {
	// The heights at which a match's last row is drawn past the bottom without fitting, with two resources.
	const clipped = tier => heightsOf(tier).filter(height => drawnBottom(drawnRows(componentsFor(tier, 'external_match'), height, undefined, 2)) > height);
	const range = (from, to) => Array.from({length: to - from + 1}, (_, i) => from + i);

	// A resource list line counts whole (24px): its «+N» text ends some 8px above the line's end.
	test('short from 31 to 37px, medium from 51 to 61px, standard from 81 to 85px, large from 107 to 119px', () => {
		assert.deepEqual(clipped(VERTICAL.find(tier => tier.name === 'short')), range(31, 37));
		assert.deepEqual(clipped(VERTICAL.find(tier => tier.name === 'medium')), range(51, 61));
		assert.deepEqual(clipped(VERTICAL.find(tier => tier.name === 'standard')), range(81, 85));
		assert.deepEqual(clipped(VERTICAL.find(tier => tier.name === 'large')), range(107, 119));
	});
	test('the 12 Dec match (medium, 55px canvas, two resources) draws its circles at y 52 ± 7, 4px past the bottom', () => {
		const rows = drawnRows(['time', 'title', 'resourceCircles'], 55, undefined, 2);
		assert.deepEqual(rows.at(-1), {component: 'resourceCircles', top: 45, bottom: 59, height: 7});
	});
});

describe('a match\'s rows fitted into the tile', () => {
	test('no row is drawn past the bottom, at every height of every vertical tier, with 0 to 6 resources', () => {
		for (const tier of VERTICAL) {
			for (const height of heightsOf(tier)) {
				for (let resources = 0; resources <= 6; resources++) {
					const components = componentsFor(tier, 'external_match');
					const rows = drawnRows(components, height, fit(tier, 'external_match', height, resources), resources);
					assert.ok(drawnBottom(rows) <= height, `${tier.name} ${height}px, ${resources} resources: drawn to ${drawnBottom(rows)}`);
				}
			}
		}
	});

	test('every row is still drawn, in order: each text row at least 16px, the resources\' row what they need', () => {
		for (const tier of VERTICAL) {
			for (const height of heightsOf(tier)) {
				for (let resources = 1; resources <= 6; resources++) {
					const components = componentsFor(tier, 'external_match');
					const rows = drawnRows(components, height, fit(tier, 'external_match', height, resources), resources);
					const label = `${tier.name} ${height}px, ${resources} resources`;
					rows.slice(0, -1).forEach(row => assert.ok(row.height >= 16, `${label}: ${row.component} is ${row.height}px`));
					assert.ok(rows.at(-1).height >= resourceRowNeed(components.at(-1), resources, DIAMETER), label);
					rows.slice(1).forEach((row, i) => assert.ok(row.top >= rows[i].top, `${label}: ${row.component} above ${rows[i].component}`));
				}
			}
		}
	});

	test('a tile whose rows already fit is drawn as before: fitted exactly when the layout would clip', () => {
		for (const tier of VERTICAL) {
			for (const height of heightsOf(tier)) {
				for (let resources = 0; resources <= 6; resources++) {
					const clips = drawnBottom(drawnRows(componentsFor(tier, 'external_match'), height, undefined, resources)) > height;
					assert.equal(fit(tier, 'external_match', height, resources) !== undefined, clips, `${tier.name} ${height}px, ${resources} resources`);
				}
			}
		}
	});

	test('the operator\'s tiles: the 70-min match gets 20px text rows, the 50-min match a 22px teams row', () => {
		const medium = VERTICAL.find(tier => tier.name === 'medium');
		const short = VERTICAL.find(tier => tier.name === 'short');
		assert.deepEqual(fit(medium, 'external_match', 55, 2), [20, 20, undefined]);
		assert.deepEqual(fit(medium, 'external_match', 56, 2), [21, 21, undefined]);
		assert.deepEqual(fit(short, 'external_match', 35, 2), [21, undefined]);
		assert.deepEqual(fit(short, 'external_match', 36, 2), [22, undefined]);
		assert.deepEqual(drawnRows(['time', 'title', 'resourceCircles'], 55, [20, 20, undefined], 2).at(-1),
			{component: 'resourceCircles', top: 41, bottom: 55, height: 15});
	});

	test('the tier edges: the lowest height of each tier, and the first height that fits unchanged', () => {
		const tier = name => VERTICAL.find(candidate => candidate.name === name);
		assert.deepEqual(fit(tier('short'), 'external_match', 31, 2), [17, undefined]);
		assert.equal(fit(tier('short'), 'external_match', 38, 2), undefined);
		assert.deepEqual(fit(tier('medium'), 'external_match', 51, 2), [18, 18, undefined]);
		assert.deepEqual(fit(tier('medium'), 'external_match', 61, 2), [23, 23, undefined]);
		assert.equal(fit(tier('medium'), 'external_match', 62, 2), undefined);
		assert.deepEqual(fit(tier('standard'), 'external_match', 81, 2), [22, 22, 22, undefined]);
		assert.equal(fit(tier('standard'), 'external_match', 86, 2), undefined);
		assert.deepEqual(fit(tier('large'), 'external_match', 107, 2), [19, 19, 19, undefined]);
		assert.equal(fit(tier('large'), 'external_match', 120, 2), undefined);
		assert.equal(fit(tier('large'), 'external_match', 107, 1), undefined);
	});
});

describe('what is not fitted', () => {
	test('booking, allocation, event and temporary tiles, and a typeless one, keep the layout\'s rows at every height', () => {
		for (const eventType of ['booking', 'allocation', 'event', 'temporary', undefined]) {
			assert.ok(!ROW_FIT_EVENT_TYPES.has(eventType));
			for (const tier of TIERS) {
				for (let height = 0; height <= TALLEST; height++) {
					assert.equal(fit(tier, eventType, height, 2), undefined, `${eventType} ${tier.name} ${height}px`);
				}
			}
		}
	});
	test('only the match is fitted', () => {
		assert.deepEqual([...ROW_FIT_EVENT_TYPES], ['external_match']);
	});
	test('a horizontal layout (minimal) is not fitted, however short', () => {
		const minimal = TIERS.find(tier => tier.horizontal);
		for (let height = 0; height <= 30; height++) {
			assert.equal(fit(minimal, 'external_match', height, 3), undefined);
		}
	});
	test('a layout whose last row is not the resources, or with resources above the last row, is not fitted', () => {
		const args = {eventType: 'external_match', horizontal: false, height: 10, resourceCount: 2, circleDiameter: DIAMETER};
		assert.equal(fittedRowHeights({...args, components: ['time', 'title']}), undefined);
		assert.equal(fittedRowHeights({...args, components: ['resourceCircles', 'title', 'resourceList']}), undefined);
		assert.equal(fittedRowHeights({...args, components: ['resourceCircles']}), undefined);
		assert.equal(fittedRowHeights({...args, components: []}), undefined);
	});
});

describe('resourceRowNeed', () => {
	test('a circle\'s diameter for the circles, one list line per resource up to two, nothing without resources', () => {
		assert.deepEqual([0, 1, 2, 3, 9].map(count => resourceRowNeed('resourceCircles', count, DIAMETER)), [0, 14, 14, 14, 14]);
		assert.deepEqual([0, 1, 2, 3, 9].map(count => resourceRowNeed('resourceList', count, DIAMETER)), [0, 24, 48, 48, 48]);
		assert.equal(resourceRowNeed('title', 3, DIAMETER), 0);
	});
	test('a text row is never capped at 0px, which a renderer would read as no cap', () => {
		const rows = fittedRowHeights({
			eventType: 'external_match', components: ['time', 'title', 'resourceCircles'], horizontal: false,
			height: 10, resourceCount: 2, circleDiameter: DIAMETER,
		});
		assert.deepEqual(rows, [1, 1, undefined]);
	});
});
