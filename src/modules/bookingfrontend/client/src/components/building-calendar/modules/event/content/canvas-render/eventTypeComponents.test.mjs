// Unit tests for the canvas layout's per-event-type slot components, and for the title followed by the resource
// circles on one line: teams first (part of GH issue 1583).
// Run: yarn test:unit
import {test, describe} from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {layoutSlotsForEvent, SLOT_RULES_BY_EVENT_TYPE} from './eventTypeComponents.ts';
import {CIRCLE_RADIUS, CIRCLES_RIGHT_MARGIN, circleSpacing, resourceCirclesWidth} from './resourceCircleMetrics.ts';
import {HORIZONTAL_TEXT_GAP, horizontalTitleAdvance, horizontalTitleMaxWidth} from './horizontalTitle.ts';

// The component lists of LAYOUT_RULES in utils.ts, one per height tier, copied so the tests can state them.
// utils.ts cannot be loaded here (extensionless imports), so the first test reads its source to keep the copy honest.
const TIERS = {
	minimal: ['time', 'resourceCircles'],
	short: ['time', 'resourceCircles'],
	medium: ['time', 'title', 'resourceCircles'],
	standard: ['time', 'title', 'organizer', 'resourceCircles'],
	large: ['time', 'title', 'organizer', 'resourceList'],
};
// Which tiers lay their components out on one line (horizontalRendering: true).
const HORIZONTAL = ['minimal'];

/** The active LAYOUT_RULES of utils.ts, read from its source: {name: {components, horizontal}}. */
function activeLayoutRules() {
	const source = readFileSync(new URL('./utils.ts', import.meta.url), 'utf8')
		.split('\n').filter(line => !line.trim().startsWith('//')).join('\n');
	const rules = source.slice(source.indexOf('export const LAYOUT_RULES'), source.indexOf('export function determineLayoutType'));
	const active = {};
	const ruleStarts = [...rules.matchAll(/name: '([^']+)',\s*maxHeight: [^,]+,\s*components: \[([^\]]*)\]/g)];
	ruleStarts.forEach((match, i) => {
		const body = rules.slice(match.index, ruleStarts[i + 1]?.index ?? rules.length);
		active[match[1]] = {
			components: [...match[2].matchAll(/'([^']+)'/g)].map(component => component[1]),
			horizontal: /horizontalRendering: true/.test(body),
		};
	});
	return active;
}

const componentsOf = slots => slots.map(slot => slot.component);
const slotNamesOf = slots => slots.map(slot => slot.slot);
const matchTier = name => componentsOf(layoutSlotsForEvent(TIERS[name], 'external_match', name));

describe('the tiers the tests state are the active LAYOUT_RULES of utils.ts', () => {
	const active = activeLayoutRules();

	test('the same tiers, with the same components', () => {
		assert.deepEqual(Object.fromEntries(Object.entries(active).map(([name, rule]) => [name, rule.components])), TIERS);
	});
	test('the same horizontal tiers', () => {
		assert.deepEqual(Object.keys(active).filter(name => active[name].horizontal), HORIZONTAL);
	});
	test('every layout a slot rule names exists and has the slot the rule fills', () => {
		for (const [eventType, rules] of SLOT_RULES_BY_EVENT_TYPE) {
			for (const rule of rules) {
				for (const layout of rule.layouts ?? []) {
					assert.ok(active[layout], `${eventType}: no layout named ${layout}`);
					assert.ok(active[layout].components.includes(rule.slot), `${eventType}: ${layout} has no ${rule.slot} slot`);
				}
			}
		}
	});
});

describe('layoutSlotsForEvent', () => {
	for (const type of ['booking', 'allocation', 'event', 'temporary', undefined]) {
		test(`a ${type ?? 'typeless'} event gets every tier's components unchanged`, () => {
			for (const [name, components] of Object.entries(TIERS)) {
				const slots = layoutSlotsForEvent(components, type, name);
				assert.deepEqual(componentsOf(slots), components);
				assert.deepEqual(slotNamesOf(slots), components);
			}
		});
	}

	test('a match shows the teams instead of the time on the shortest tiles (operator ruling 2026-12-02)', () => {
		assert.deepEqual(matchTier('minimal'), ['title', 'resourceCircles']);
		assert.deepEqual(matchTier('short'), ['title', 'resourceCircles']);
	});

	test('a match keeps the time on the taller tiers, and its label fills the organizer slot', () => {
		assert.deepEqual(matchTier('medium'), ['time', 'title', 'resourceCircles']);
		assert.deepEqual(matchTier('standard'), ['time', 'title', 'matchLabel', 'resourceCircles']);
		assert.deepEqual(matchTier('large'), ['time', 'title', 'matchLabel', 'resourceList']);
	});

	test('no tier shows a match component twice', () => {
		for (const name of Object.keys(TIERS)) {
			const components = matchTier(name);
			assert.equal(new Set(components).size, components.length, name);
		}
	});

	test('the substitutes keep their slot names, so they get the layout props given to the slot', () => {
		assert.deepEqual(layoutSlotsForEvent(TIERS.large, 'external_match', 'large')[2], {slot: 'organizer', component: 'matchLabel'});
		assert.deepEqual(layoutSlotsForEvent(TIERS.minimal, 'external_match', 'minimal')[0], {slot: 'time', component: 'title'});
		for (const name of Object.keys(TIERS)) {
			assert.deepEqual(slotNamesOf(layoutSlotsForEvent(TIERS[name], 'external_match', name)), TIERS[name]);
		}
	});

	test('a layout-scoped rule does not apply without a layout name; an unscoped one does', () => {
		assert.deepEqual(componentsOf(layoutSlotsForEvent(TIERS.minimal, 'external_match', undefined)), TIERS.minimal);
		assert.deepEqual(componentsOf(layoutSlotsForEvent(TIERS.standard, 'external_match', undefined)),
			['time', 'title', 'matchLabel', 'resourceCircles']);
	});

	test('the input list is not modified', () => {
		const components = [...TIERS.minimal];
		layoutSlotsForEvent(components, 'external_match', 'minimal');
		assert.deepEqual(components, TIERS.minimal);
	});

	for (const type of ['constructor', '__proto__', 'toString', 'hasOwnProperty']) {
		test(`an event type named ${JSON.stringify(type)} gets no substitutes`, () => {
			assert.deepEqual(componentsOf(layoutSlotsForEvent(TIERS.standard, type, 'standard')), TIERS.standard);
		});
	}
});

// resourceCirclesRenderer's own rule: with u = width - right margin and s = circleSpacing(u), all `count`
// circles are drawn (no «+N») when count <= floor((u + s) / (diameter + s)), and none when u <= diameter.
const allCirclesDrawn = (width, count) => {
	const usable = width - CIRCLES_RIGHT_MARGIN;
	const spacing = circleSpacing(usable);
	return usable > CIRCLE_RADIUS * 2 && count <= Math.floor((usable + spacing) / (CIRCLE_RADIUS * 2 + spacing));
};

describe('the resource circles', () => {
	test('are 2px apart under 100px of usable width, 3px under 150px, 4px from there', () => {
		assert.deepEqual([0, 99, 100, 149, 150, 800].map(circleSpacing), [2, 2, 3, 3, 4, 4]);
	});

	test('need 0, 20, 35, 51px for 0, 1, 2, 3 resources', () => {
		assert.deepEqual([0, 1, 2, 3].map(resourceCirclesWidth), [0, 20, 35, 51]);
	});

	test('fit in resourceCirclesWidth by the renderer\'s own rule, and not in one pixel less', () => {
		for (let count = 1; count <= 12; count++) {
			const width = resourceCirclesWidth(count);
			assert.ok(allCirclesDrawn(width, count), `${count} circles in ${width}px`);
			assert.ok(!allCirclesDrawn(width - 1, count), `${count} circles in ${width - 1}px`);
		}
	});
});

describe('the title before the resource circles on one line (teams first, pe-ceo 2026-12-02)', () => {
	const circles2 = resourceCirclesWidth(2);

	test('the teams are never truncated to make room for the circles: they may use the whole line', () => {
		for (const line of [0, 37, 94, 250, 789]) {
			assert.equal(horizontalTitleMaxWidth(line), line);
		}
		assert.equal(horizontalTitleMaxWidth(-3), 0);
	});

	test('the circles get the rest of the line when all of them fit there', () => {
		// 789px day tile, «Eidsvåg – Bergensdalen» about 140px: the circles follow the text and its gap.
		const advance = horizontalTitleAdvance(789, 140, circles2);
		assert.equal(advance, 140 + HORIZONTAL_TEXT_GAP);
		assert.ok(allCirclesDrawn(789 - advance, 2));
	});

	test('the circles are left out when they do not fit: the title takes the whole line', () => {
		// 94px week tile: «Voss – Viking TIF» truncated to the line, or a short name leaving less than the circles need.
		assert.equal(horizontalTitleAdvance(94, 94, circles2), 94);
		assert.equal(horizontalTitleAdvance(94, 94 - HORIZONTAL_TEXT_GAP - circles2 + 1, circles2), 94);
	});

	test('the circles are drawn only when the remaining width fits all of them', () => {
		for (const line of [30, 60, 94, 120, 250]) {
			for (let drawn = 0; drawn <= line; drawn++) {
				for (const count of [1, 2, 3, 5]) {
					const remaining = line - horizontalTitleAdvance(line, drawn, resourceCirclesWidth(count));
					assert.ok(remaining === 0 || allCirclesDrawn(remaining, count), `line ${line}, text ${drawn}, ${count} circles: ${remaining}px left`);
				}
			}
		}
	});

	test('the exact fit still shows the circles', () => {
		const drawn = 94 - HORIZONTAL_TEXT_GAP - circles2;
		assert.equal(horizontalTitleAdvance(94, drawn, circles2), drawn + HORIZONTAL_TEXT_GAP);
	});

	test('without resources the title advances past its text', () => {
		assert.equal(horizontalTitleAdvance(94, 40, 0), 40 + HORIZONTAL_TEXT_GAP);
	});
});
