// Unit tests for the canvas layout's per-event-type slot components (part of GH issue 1583).
// Run: yarn test:unit
import {test, describe} from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {layoutSlotsForEvent} from './eventTypeComponents.ts';

// The component lists of LAYOUT_RULES in utils.ts, one per height tier, copied so the tests can state them.
// utils.ts cannot be loaded here (extensionless imports), so the first test reads its source to keep the copy honest.
const TIERS = {
	minimal: ['time', 'resourceCircles'],
	short: ['time', 'resourceCircles'],
	medium: ['time', 'title', 'resourceCircles'],
	standard: ['time', 'title', 'organizer', 'resourceCircles'],
	large: ['time', 'title', 'organizer', 'resourceList'],
};

const componentsOf = slots => slots.map(slot => slot.component);
const slotNamesOf = slots => slots.map(slot => slot.slot);

test('the copied tiers are the active LAYOUT_RULES of utils.ts', () => {
	const source = readFileSync(new URL('./utils.ts', import.meta.url), 'utf8')
		.split('\n').filter(line => !line.trim().startsWith('//')).join('\n');
	const rules = source.slice(source.indexOf('export const LAYOUT_RULES'), source.indexOf('export function determineLayoutType'));
	const active = {};
	for (const [, name, components] of rules.matchAll(/name: '([^']+)',\s*maxHeight: [^,]+,\s*components: \[([^\]]*)\]/g)) {
		active[name] = [...components.matchAll(/'([^']+)'/g)].map(match => match[1]);
	}
	assert.deepEqual(active, TIERS);
});

describe('layoutSlotsForEvent', () => {
	for (const type of ['booking', 'allocation', 'event', 'temporary', undefined]) {
		test(`a ${type ?? 'typeless'} event gets every tier's components unchanged`, () => {
			for (const components of Object.values(TIERS)) {
				const slots = layoutSlotsForEvent(components, type);
				assert.deepEqual(componentsOf(slots), components);
				assert.deepEqual(slotNamesOf(slots), components);
			}
		});
	}

	test('a match fills the organizer slot with its label, in the same place', () => {
		assert.deepEqual(componentsOf(layoutSlotsForEvent(TIERS.standard, 'external_match')),
			['time', 'title', 'matchLabel', 'resourceCircles']);
		assert.deepEqual(componentsOf(layoutSlotsForEvent(TIERS.large, 'external_match')),
			['time', 'title', 'matchLabel', 'resourceList']);
	});

	test('the label keeps the organizer slot name, so it gets the layout props given to the organizer', () => {
		const slots = layoutSlotsForEvent(TIERS.large, 'external_match');
		assert.deepEqual(slots[2], {slot: 'organizer', component: 'matchLabel'});
		assert.deepEqual(slotNamesOf(slots), TIERS.large);
	});

	test('a match gets the booking tiers without an organizer slot unchanged: what fits is decided by height alone', () => {
		for (const tier of ['minimal', 'short', 'medium']) {
			assert.deepEqual(componentsOf(layoutSlotsForEvent(TIERS[tier], 'external_match')), TIERS[tier]);
		}
	});

	test('the input list is not modified', () => {
		const components = [...TIERS.standard];
		layoutSlotsForEvent(components, 'external_match');
		assert.deepEqual(components, TIERS.standard);
	});

	for (const type of ['constructor', '__proto__', 'toString', 'hasOwnProperty']) {
		test(`an event type named ${JSON.stringify(type)} gets no substitutes`, () => {
			assert.deepEqual(componentsOf(layoutSlotsForEvent(TIERS.standard, type)), TIERS.standard);
		});
	}
});
