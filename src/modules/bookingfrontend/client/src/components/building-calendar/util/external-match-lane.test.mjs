// Unit tests for the lane «Bane (Banedagboka)» (part of GH issue 1583): when its matches show, when it has a checkbox,
// how far its matches widen the drawn grid, and its colour.
// Run: yarn test:unit
import {test, describe} from 'node:test';
import assert from 'node:assert/strict';
import '../../../test/client-modules.mjs';

const {BANEDAGBOKA_LANE_RESOURCE_ID, isExternalMatchVisible, laneMatchesBetween, widenForLane} =
	await import('@/components/building-calendar/util/external-match-lane');
const {LANE_COLOUR, resourceColour} = await import('@/components/building-calendar/modules/colour-circle/resource-colour');
const {resourceCirclesRenderer} = await import('@/components/building-calendar/modules/event/content/canvas-render/renderers/resourceCirclesRenderer');
const {resourceListRenderer} = await import('@/components/building-calendar/modules/event/content/canvas-render/renderers/resourceListRenderer');

const match = (from_, to_, rest = {}) => ({type: 'external_match', id: 'bdb-1', from_, to_, resources: [], ...rest});
const laneMatch = (from_ = '2026-12-03T12:00:00', to_ = '2026-12-03T13:00:00') =>
	match(from_, to_, {lane: true, place_name: 'Bane 2', resources: [{id: BANEDAGBOKA_LANE_RESOURCE_ID, name: 'Bane (Banedagboka)'}]});
const resourceMatch = (...ids) => match('2026-12-03T12:00:00', '2026-12-03T13:00:00', {resources: ids.map(id => ({id, name: `R${id}`}))});

describe('which matches show', () => {
	test('a match in the lane: with nothing ticked, or with the lane ticked', () => {
		const rows = [[[], false], [[], true], [['970'], false], [['970'], true]];
		assert.deepEqual(rows.map(([ticked, lane]) => isExternalMatchVisible(laneMatch(), new Set(ticked), lane)), [true, true, false, true]);
	});

	test('the lane\'s id among the ticked resources does not show it: only its own checkbox does', () => {
		assert.equal(isExternalMatchVisible(laneMatch(), new Set(['-1']), false), false);
	});

	test('a match on resources: with nothing ticked or one of them ticked, whether the lane is ticked or not', () => {
		for (const lane of [false, true]) {
			const rows = [[], ['970'], ['971'], ['972'], ['972', '971']];
			assert.deepEqual(rows.map(ticked => isExternalMatchVisible(resourceMatch(970, 971), new Set(ticked), lane)), [true, true, true, false, true]);
		}
	});
});

describe('whether the lane has a checkbox', () => {
	const between = (matches, from, to) => laneMatchesBetween(matches, Date.parse(from), Date.parse(to)).length > 0;
	test('only for a match in the lane inside the weeks shown', () => {
		assert.equal(between([laneMatch()], '2026-11-30T00:00:00', '2026-12-07T00:00:00'), true);
		assert.equal(between([laneMatch()], '2026-12-07T00:00:00', '2026-12-14T00:00:00'), false);
		assert.equal(between([laneMatch()], '2026-11-23T00:00:00', '2026-11-30T00:00:00'), false);
		assert.equal(between([resourceMatch(970)], '2026-11-30T00:00:00', '2026-12-07T00:00:00'), false);
		assert.equal(between([], '2026-11-30T00:00:00', '2026-12-07T00:00:00'), false);
	});
});

describe('the hours drawn for the lane', () => {
	const RANGE = {min: '08:00:00', max: '22:00:00'};
	const WEEK = [Date.parse('2026-11-30T00:00:00'), Date.parse('2026-12-07T00:00:00')];
	const widened = (from, to, day = '2026-12-03') => widenForLane(RANGE, [laneMatch(`2026-12-03T${from}`, `${day}T${to}`)], ...WEEK);

	test('a match within them, or none, changes nothing', () => {
		assert.deepEqual(widenForLane(RANGE, [], ...WEEK), RANGE);
		assert.deepEqual(widened('08:00:00', '22:00:00'), RANGE);
		assert.deepEqual(widenForLane({min: '00:00:00', max: '24:00:00'}, [laneMatch()], ...WEEK), {min: '00:00:00', max: '24:00:00'});
	});

	test('one outside them widens them: from the full hour, and to midnight from 23:45 on or past the day', () => {
		assert.deepEqual(widened('07:20:00', '09:00:00'), {min: '07:00:00', max: '22:00:00'});
		assert.deepEqual(widened('21:00:00', '22:40:00'), {min: '08:00:00', max: '22:40:00'});
		assert.deepEqual(widened('21:00:00', '23:45:00'), {min: '08:00:00', max: '24:00:00'});
		assert.deepEqual(widened('23:00:00', '00:30:00', '2026-12-04'), {min: '08:00:00', max: '24:00:00'});
	});

	test('a match on a day that is not shown, as in a week fetched ahead, changes nothing', () => {
		const late = laneMatch('2026-12-03T22:30:00', '2026-12-03T23:15:00');
		const shown = (from, to) => widenForLane(RANGE, [late], Date.parse(`${from}T00:00:00`), Date.parse(`${to}T00:00:00`));
		assert.deepEqual(shown('2026-11-23', '2026-11-30'), RANGE);
		assert.deepEqual(shown('2026-12-07', '2026-12-14'), RANGE);
		assert.deepEqual(shown('2026-12-02', '2026-12-03'), RANGE, 'a day view of the day before');
		assert.deepEqual(shown('2026-12-03', '2026-12-04'), {min: '08:00:00', max: '23:15:00'});
	});

	test('a match on a resource is not the lane\'s to widen for', () => {
		assert.deepEqual(widenForLane(RANGE, [match('2026-12-03T22:30:00', '2026-12-03T23:15:00')], ...WEEK), RANGE);
	});

	test('an unreadable time changes nothing', () => {
		assert.deepEqual(widened('kl. 7', '23:00:00'), RANGE);
		// Date.parse reads a time with a space instead of the T, so the match is in the week, but luxon does not
		const spaced = laneMatch('2026-12-03 22:30:00', '2026-12-03 23:15:00');
		assert.equal(laneMatchesBetween([spaced], ...WEEK).length, 1);
		assert.deepEqual(widenForLane(RANGE, [spaced], ...WEEK), RANGE);
	});
});

describe('the colour of a circle', () => {
	const COLOURS = ['red', 'green', 'blue'];

	test('the lane has a neutral one of its own, with or without a palette', () => {
		assert.match(LANE_COLOUR, /^#[0-9a-f]{6}$/, 'a canvas cannot read a CSS variable');
		assert.equal(resourceColour(BANEDAGBOKA_LANE_RESOURCE_ID, COLOURS), LANE_COLOUR);
		assert.equal(resourceColour(BANEDAGBOKA_LANE_RESOURCE_ID, undefined), LANE_COLOUR);
	});

	test('a resource has the palette\'s by its id, and gray without a palette', () => {
		assert.deepEqual([1, 2, 3, 4, 5, 6, 7, 8, 9].map(id => resourceColour(id, COLOURS)),
			['green', 'blue', 'red', 'green', 'blue', 'red', 'green', 'blue', 'red']);
		assert.equal(resourceColour(1, undefined), 'gray');
	});

	/** The colours a renderer fills its circles with, for the lane and resource 4. */
	const filled = (renderer, dimensions) => {
		const fills = [];
		const ctx = {
			beginPath() {}, arc() { this.circle = true; }, fillText() {}, save() {}, restore() {}, measureText: text => ({width: String(text).length * 6}),
			fill() { if (this.circle) fills.push(this.fillStyle); this.circle = false; },
		};
		const resources = [{id: BANEDAGBOKA_LANE_RESOURCE_ID, name: 'Bane (Banedagboka)'}, {id: 4, name: 'Hall A'}];
		renderer.render({ctx, dimensions, colours: COLOURS, layoutType: 'large', layoutComponents: [], layoutConfig: {}},
			{resources, timeText: '12:00', title: 'Heim – Borte'}, 0, 0, dimensions.width, dimensions.height);
		return fills;
	};
	test('the canvas fills both kinds of circles with it', () => {
		assert.deepEqual(filled(resourceCirclesRenderer, {width: 200, height: 60}), [LANE_COLOUR, 'green']);
		assert.deepEqual(filled(resourceListRenderer, {width: 200, height: 200}), [LANE_COLOUR, 'green']);
	});
});
