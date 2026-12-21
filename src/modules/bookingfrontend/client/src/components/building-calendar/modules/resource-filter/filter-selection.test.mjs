// Unit tests for what a click in the calendar's resource filter does to the ticked resources.
// Run: yarn test:unit
import {test, describe} from 'node:test';
import assert from 'node:assert/strict';
import {toggleAllResources, toggleLane, toggleResource} from './filter-selection.ts';

const SLOTTED = ['9'];
const NORMAL = ['1', '2'];
/** Nothing, one resource, two resources, and one with timeslots. */
const STATES = [[], ['1'], ['1', '2'], ['9']];
const after = transition => STATES.map(ticked => {
	const before = new Set(ticked);
	const result = [...transition(before)];
	assert.deepEqual([...before], ticked, 'the previous selection is left as it was');
	return result;
});

describe('the ticked resources after a click', () => {
	test('a resource without timeslots is added or removed, and replaces one with timeslots', () => {
		assert.deepEqual(after(prev => toggleResource(prev, '1', false, SLOTTED)), [['1'], [], ['2'], ['1']]);
	});
	test('a resource with timeslots replaces everything', () => {
		assert.deepEqual(after(prev => toggleResource(prev, '9', true, SLOTTED)), [['9'], ['9'], ['9'], ['9']]);
	});
	test('«Velg alle» ticks every resource without timeslots, or clears them when all are ticked', () => {
		assert.deepEqual(after(prev => toggleAllResources(prev, NORMAL)), [['1', '2'], ['1', '2'], [], ['1', '2']]);
	});
	test('the lane\'s checkbox is a boolean of its own', () => {
		assert.deepEqual([toggleLane(false), toggleLane(true)], [true, false]);
	});
});
