// Unit tests for the rows of a calendar tile fitted into the tile, so that none is drawn past its bottom, for every
// event type. The browser check is the draw calls themselves; these tests hold the arithmetic and the scope.
// Run: yarn test:unit
import {test, describe} from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {
	fittedRowHeights,
	resourceRowNeed,
	RESOURCE_COMPONENTS,
	RESOURCE_LIST_ROW_HEIGHT,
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
const tier = name => TIERS.find(candidate => candidate.name === name);
const DIAMETER = CIRCLE_RADIUS * 2;
// The tallest height the large tier is tried at.
const TALLEST = 320;

/**
 * The tiles as the renderers see them: the event type picks the components (a match's label and teams), and whether
 * the organizer row has anything to draw (only an event with an organizer does; a booking or an allocation never).
 */
const TILES = [
	{name: 'a booking', eventType: 'booking', organizer: false},
	{name: 'an allocation', eventType: 'allocation', organizer: false},
	{name: 'an event with an organizer', eventType: 'event', organizer: true},
	{name: 'an event without one', eventType: 'event', organizer: false},
	{name: 'a match', eventType: 'external_match', organizer: false},
];

const componentsFor = (layout, tile) => layoutSlotsForEvent(layout.components, tile.eventType, layout.name).map(slot => slot.component);
const drawnFor = (components, tile) => components.map(component => component !== 'organizer' || tile.organizer);
const heightsOf = layout => Array.from({length: Math.min(layout.max, TALLEST) - layout.min + 1}, (_, i) => layout.min + i);
const fit = (layout, tile, height, resourceCount) => {
	const components = componentsFor(layout, tile);
	return fittedRowHeights({
		components, drawn: drawnFor(components, tile), horizontal: layout.horizontal, height, resourceCount, circleDiameter: DIAMETER,
	});
};

/**
 * The rows of a vertical layout as the renderers draw them, given each row's maxHeight (undefined: none). A text row
 * with something to draw is min(available, maxHeight, 24) high with its text centred in it; one with nothing to draw
 * advances by nothing. The circles are centred in min(available, 24, maxHeight) (the circles' props carry maxHeight
 * 24). The resource list draws lines of 24px while more than 20px are left: as many resources as fit, the last line
 * given to «+N» when two or more fit and not all do, and a «+N» line under the one resource that fits when not all
 * do; a list line counts whole. Returns each row's drawn top and bottom.
 */
function drawnRows(components, drawn, height, caps, resourceCount) {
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
		if (!drawn[index]) {
			return {component, top: y, bottom: y, height: 0, empty: true};
		}
		const rowHeight = Math.min(available, cap, TEXT_ROW_HEIGHT);
		const row = {component, top: y, bottom: y + rowHeight, height: rowHeight};
		y += rowHeight;
		return row;
	});
}
/** The lowest point any row is drawn to. */
const drawnBottom = rows => Math.max(...rows.map(row => row.bottom));
const rowsOf = (layout, tile, height, caps, resourceCount) => {
	const components = componentsFor(layout, tile);
	return drawnRows(components, drawnFor(components, tile), height, caps, resourceCount);
};
const range = (from, to) => Array.from({length: to - from + 1}, (_, i) => from + i);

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
	test('the renderers that can have nothing to draw say so, and the hook asks them', () => {
		assert.match(source('./renderers/organizerRenderer.ts'), /hasContent: \(props\) => hasOrganizer\(props\?\.eventData\),/);
		assert.match(source('./renderers/organizerRenderer.ts'), /if \(!hasOrganizer\(eventData\)\) \{/);
		assert.match(source('./renderers/matchLabelRenderer.ts'), /hasContent: \(props\) => !!props\?\.text,/);
		assert.match(source('./renderers/resourceCirclesRenderer.ts'), /hasContent: \(props\) => !!props\?\.resources\?\.length,/);
		assert.match(source('./renderers/resourceListRenderer.ts'), /hasContent: \(props\) => !!props\?\.resources\?\.length,/);
		assert.match(source('./useCanvasRender.ts'), /drawn: slots\.map\(slot => componentRegistry\.get\(slot\.component\)\?\.hasContent\?\.\(layoutPropsFor\(slot\)\) \?\? true\),/);
	});
	// The hook cannot be loaded here (React, extensionless imports), so its wiring is read from its source.
	test('the hook fits every tile, whatever its event type, and gives each row its fitted height', () => {
		const hook = source('./useCanvasRender.ts');
		assert.match(hook, /const rowHeights = fittedRowHeights\(\{\n\s+components,\n/);
		assert.doesNotMatch(hook.slice(hook.indexOf('const rowHeights'), hook.indexOf('// Process components in order')), /extendedProps\.type/);
		assert.match(hook, /return \{ \.\.\.merged, maxHeight: Math\.min\(merged\.maxHeight \?\? rowHeight, rowHeight\) \};/);
		assert.match(hook, /propsFor\(slots\[i\], i\),\n\s+currentX,/);
	});
	test('the tiers read from utils.ts are the five known ones, and only minimal is horizontal', () => {
		assert.deepEqual(TIERS.map(layout => [layout.name, layout.min, layout.max, layout.horizontal]), [
			['minimal', 0, 30, true],
			['short', 31, 50, false],
			['medium', 51, 80, false],
			['standard', 81, 106, false],
			['large', 107, Infinity, false],
		]);
	});
	test('every layout draws the resources in its last row and only there, for every tile', () => {
		for (const layout of TIERS) {
			for (const tile of TILES) {
				const components = componentsFor(layout, tile);
				assert.ok(RESOURCE_COMPONENTS.includes(components.at(-1)), `${tile.name} ${layout.name}`);
				assert.ok(components.slice(0, -1).every(component => !RESOURCE_COMPONENTS.includes(component)), `${tile.name} ${layout.name}`);
			}
		}
	});
});

describe('the clip, as the layout draws today (the failing arm)', () => {
	// The heights at which the last row is drawn past the bottom without fitting, with two resources.
	const clipped = (layout, tile) => heightsOf(layout).filter(height => drawnBottom(rowsOf(layout, tile, height, undefined, 2)) > height);

	test('a booking or an allocation: short from 31 to 37px and medium from 51 to 61px; standard and large fit', () => {
		for (const tile of TILES.filter(candidate => !candidate.organizer && candidate.eventType !== 'external_match')) {
			assert.deepEqual(clipped(tier('short'), tile), range(31, 37), tile.name);
			assert.deepEqual(clipped(tier('medium'), tile), range(51, 61), tile.name);
			assert.deepEqual(clipped(tier('standard'), tile), [], tile.name);
			assert.deepEqual(clipped(tier('large'), tile), [], tile.name);
		}
	});
	// A resource list line counts whole (24px): its «+N» text ends some 8px above the line's end.
	test('an event with an organizer, and a match with its label: also standard from 81 to 85px and large from 107 to 119px', () => {
		for (const tile of TILES.filter(candidate => candidate.organizer || candidate.eventType === 'external_match')) {
			assert.deepEqual(clipped(tier('short'), tile), range(31, 37), tile.name);
			assert.deepEqual(clipped(tier('medium'), tile), range(51, 61), tile.name);
			assert.deepEqual(clipped(tier('standard'), tile), range(81, 85), tile.name);
			assert.deepEqual(clipped(tier('large'), tile), range(107, 119), tile.name);
		}
	});
	test('a 70-minute allocation (medium, 55px canvas, two resources) draws its circles at y 52 ± 7, 4px past the bottom', () => {
		assert.deepEqual(rowsOf(tier('medium'), TILES[1], 55, undefined, 2).at(-1), {component: 'resourceCircles', top: 45, bottom: 59, height: 7});
	});
});

describe('the rows fitted into the tile, for every event type', () => {
	test('no row is drawn past the bottom, at every height of every vertical tier, with 0 to 6 resources', () => {
		for (const tile of TILES) {
			for (const layout of VERTICAL) {
				for (const height of heightsOf(layout)) {
					for (let resources = 0; resources <= 6; resources++) {
						const rows = rowsOf(layout, tile, height, fit(layout, tile, height, resources), resources);
						assert.ok(drawnBottom(rows) <= height, `${tile.name} ${layout.name} ${height}px, ${resources} resources: drawn to ${drawnBottom(rows)}`);
					}
				}
			}
		}
	});

	test('every row is still drawn, in order: each text row at least 16px, the resources\' row what they need', () => {
		for (const tile of TILES) {
			for (const layout of VERTICAL) {
				for (const height of heightsOf(layout)) {
					for (let resources = 1; resources <= 6; resources++) {
						const components = componentsFor(layout, tile);
						const rows = rowsOf(layout, tile, height, fit(layout, tile, height, resources), resources);
						const label = `${tile.name} ${layout.name} ${height}px, ${resources} resources`;
						rows.slice(0, -1).filter(row => !row.empty).forEach(row => assert.ok(row.height >= 16, `${label}: ${row.component} is ${row.height}px`));
						assert.ok(rows.at(-1).height >= resourceRowNeed(components.at(-1), resources, DIAMETER), label);
						rows.slice(1).forEach((row, i) => assert.ok(row.top >= rows[i].top, `${label}: ${row.component} above ${rows[i].component}`));
					}
				}
			}
		}
	});

	test('a tile whose rows already fit is drawn as before: fitted exactly when the layout would clip', () => {
		for (const tile of TILES) {
			for (const layout of VERTICAL) {
				for (const height of heightsOf(layout)) {
					for (let resources = 0; resources <= 6; resources++) {
						const clips = drawnBottom(rowsOf(layout, tile, height, undefined, resources)) > height;
						assert.equal(fit(layout, tile, height, resources) !== undefined, clips, `${tile.name} ${layout.name} ${height}px, ${resources} resources`);
					}
				}
			}
		}
	});

	test('a row with nothing to draw takes no row: an allocation at 81px fits as it is, an event with an organizer does not', () => {
		assert.equal(fit(tier('standard'), TILES[1], 81, 2), undefined);
		assert.deepEqual(fit(tier('standard'), TILES[2], 81, 2), [22, 22, 22, undefined]);
		assert.equal(fit(tier('large'), TILES[1], 107, 2), undefined);
		assert.deepEqual(fit(tier('large'), TILES[2], 107, 2), [19, 19, 19, undefined]);
		assert.equal(fit(tier('standard'), TILES[3], 81, 2), undefined);
	});

	test('the tiles measured: 70 min (55px) gets 20px text rows; 45 min (31px) a 17px time row; 100 min (84px) and 130 min (113px) events', () => {
		for (const tile of TILES.filter(candidate => !candidate.organizer)) {
			assert.deepEqual(fit(tier('medium'), tile, 55, 2), [20, 20, undefined], tile.name);
			assert.deepEqual(fit(tier('short'), tile, 31, 2), [17, undefined], tile.name);
		}
		assert.deepEqual(fit(tier('standard'), TILES[2], 84, 2), [23, 23, 23, undefined]);
		assert.deepEqual(fit(tier('large'), TILES[2], 113, 2), [21, 21, 21, undefined]);
		assert.deepEqual(rowsOf(tier('medium'), TILES[1], 55, [20, 20, undefined], 2).at(-1),
			{component: 'resourceCircles', top: 41, bottom: 55, height: 15});
	});

	test('the tier edges: the lowest height of each tier, and the first height that fits unchanged', () => {
		const event = TILES[2];
		assert.deepEqual(fit(tier('short'), event, 31, 2), [17, undefined]);
		assert.equal(fit(tier('short'), event, 38, 2), undefined);
		assert.deepEqual(fit(tier('medium'), event, 51, 2), [18, 18, undefined]);
		assert.deepEqual(fit(tier('medium'), event, 61, 2), [23, 23, undefined]);
		assert.equal(fit(tier('medium'), event, 62, 2), undefined);
		assert.equal(fit(tier('standard'), event, 86, 2), undefined);
		assert.equal(fit(tier('large'), event, 120, 2), undefined);
		assert.equal(fit(tier('large'), event, 107, 1), undefined);
	});
});

describe('what is not fitted', () => {
	test('a horizontal layout (minimal) is not fitted, however short', () => {
		for (const tile of TILES) {
			for (let height = 0; height <= 30; height++) {
				assert.equal(fit(tier('minimal'), tile, height, 3), undefined);
			}
		}
	});
	test('a layout whose last row is not the resources, or with resources above the last row, is not fitted', () => {
		const args = {horizontal: false, height: 10, resourceCount: 2, circleDiameter: DIAMETER};
		const drawn = components => components.map(() => true);
		for (const components of [['time', 'title'], ['resourceCircles', 'title', 'resourceList'], ['resourceCircles'], []]) {
			assert.equal(fittedRowHeights({...args, components, drawn: drawn(components)}), undefined, components.join());
		}
	});
	test('a layout with no text row to share the height is not fitted', () => {
		assert.equal(fittedRowHeights({components: ['organizer', 'resourceCircles'], drawn: [false, true], horizontal: false,
			height: 5, resourceCount: 2, circleDiameter: DIAMETER}), undefined);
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
			components: ['time', 'title', 'resourceCircles'], drawn: [true, true, true], horizontal: false,
			height: 10, resourceCount: 2, circleDiameter: DIAMETER,
		});
		assert.deepEqual(rows, [1, 1, undefined]);
	});
});
