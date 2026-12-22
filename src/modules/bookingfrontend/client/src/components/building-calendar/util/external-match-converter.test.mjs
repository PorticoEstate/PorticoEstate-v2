// What the citizen calendar makes of an api/external-matches answer (part of GH issue 1583): the real answer, through
// the calendar's own hook, the mapping to matches and the converter to tiles. A match on a court no resource is linked
// to is a tile in the lane «Bane (Banedagboka)», which no resource's checkbox shows or hides on its own.
// Run: yarn test:unit
import {test, describe} from 'node:test';
import assert from 'node:assert/strict';
import '../../../test/client-modules.mjs';
import {DateTime} from 'luxon';
import {createElement} from 'react';
import {renderToStaticMarkup} from 'react-dom/server';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';

const {answerExternalMatches, venueLinks} = await import('@/service/external-matches/external-matches-handler');
const {useBuildingExternalMatches} = await import('@/service/hooks/external-matches-hooks');
const {toCalendarMatches} = await import('@/components/building-calendar/util/external-match-lane');
const {FCallExternalMatchConverter} = await import('@/components/building-calendar/util/external-match-converter');

const BUILDING = 190;
const MONDAY = '2026-11-30';
const NEXT_MONDAY = '2026-12-07';
const LANE = {id: -1, name: 'Bane (Banedagboka)'};
const RESOURCES = [{id: 970, name: 'Hall A'}, {id: 971, name: 'Hall B', banedagbok_venue_unit_id: 40000}];
const match = (matchId, place_name) => ({
	matchId, place_name, from_: '2026-12-03T20:30:00+01:00', to_: '2026-12-03T21:40:00+01:00',
	startMillis: Date.parse('2026-12-03T20:30:00+01:00'), home_team: 'Heim', away_team: 'Borte', tournament: 'Serie',
});

/** One match on each of: a resource with its own venue, a linked court, an unlinked court, a court of a hidden resource. */
const {body: answer} = await answerExternalMatches({
	disabled: false,
	parseQuery: () => ({buildingId: BUILDING, weeks: [MONDAY]}),
	linkedVenues: async () => venueLinks({
		banedagbok_venue_unit_id: 33848,
		banedagbok_court_links: [{court: 'Bane 1', resource_ids: [970]}, {court: 'Bane 3', resource_ids: [999]}],
	}, RESOURCES),
	upstreamOrigin: () => 'http://stub.invalid',
	client: {
		getWeek: async (origin, venueId) => ({
			state: 'ok',
			matches: venueId === 40000 ? [match(1, 'Hall')] : [match(2, 'Bane 1'), match(3, 'Bane 2'), match(4, 'Bane 3')],
		}),
	},
	warn: () => {},
	courtFilterStates: new Map(),
});

/** The calendar's matches for `answers`, {monday: answer}. */
function matchesOf(answers) {
	const queryClient = new QueryClient();
	Object.entries(answers).forEach(([monday, body]) => queryClient.setQueryData(['buildingExternalMatches', BUILDING, monday], body));
	let rows;
	const Calendar = () => {
		rows = useBuildingExternalMatches({building_id: BUILDING, weeks: Object.keys(answers).map(day => DateTime.fromISO(day)), enabled: true});
		return null;
	};
	renderToStaticMarkup(createElement(QueryClientProvider, {client: queryClient}, createElement(Calendar)));
	return toCalendarMatches(rows, new Map(RESOURCES.map(resource => [resource.id, resource.name])), LANE.name);
}
const tiles = (answers, ticked = [], laneSelected = false) => matchesOf(answers)
	.map(calendarMatch => FCallExternalMatchConverter(calendarMatch, new Set(ticked), laneSelected))
	.filter(event => event !== null);
const shown = events => events.map(event => [event.id, event.extendedProps.source.resources]);
const {lane, ...withoutLane} = answer;

describe('the calendar and an answer with a match in the lane', () => {
	test('the answer has one, on the court without a link', () => {
		assert.deepEqual(answer.lane.weeks[MONDAY].map(row => [row.id, row.resource_ids]), [['bdb-3', []]]);
	});

	test('nothing ticked: it is a tile in the lane, and the others are on their resources', () => {
		assert.deepEqual(shown(tiles({[MONDAY]: answer})), [
			['bdb-1', [{id: 971, name: 'Hall B'}]], ['bdb-2', [{id: 970, name: 'Hall A'}]], ['bdb-3', [LANE]],
		]);
	});

	test('the tile carries its court; one on a resource carries neither a court nor the lane', () => {
		const [own, linked, unlinked] = tiles({[MONDAY]: answer}).map(event => event.extendedProps.source);
		assert.deepEqual([unlinked.lane, unlinked.place_name], [true, 'Bane 2']);
		for (const source of [own, linked]) {
			assert.equal('lane' in source || 'place_name' in source, false);
		}
	});

	test('a match on a court linked only to a hidden resource is no tile at all', () => {
		assert.equal(tiles({[MONDAY]: answer}, [], true).some(event => event.id === 'bdb-4'), false);
	});

	test('a resource ticked: the lane\'s tile shows only when the lane is ticked too', () => {
		assert.deepEqual(shown(tiles({[MONDAY]: answer}, ['970'])), [['bdb-2', [{id: 970, name: 'Hall A'}]]]);
		assert.deepEqual(shown(tiles({[MONDAY]: answer}, ['970'], true)), [['bdb-2', [{id: 970, name: 'Hall A'}]], ['bdb-3', [LANE]]]);
	});

	test('the tiles on resources are those of the same answer without the lane, whatever is ticked', () => {
		const onResources = events => events.filter(event => !event.extendedProps.source.lane);
		for (const ticked of [[], ['970'], ['971'], ['970', '971']]) {
			for (const laneSelected of [false, true]) {
				const without = tiles({[MONDAY]: withoutLane}, ticked, laneSelected);
				assert.deepEqual(onResources(tiles({[MONDAY]: answer}, ticked, laneSelected)), without, `${ticked} ${laneSelected}`);
				assert.ok(without.length > 0);
			}
		}
	});

	test('a match that is on a resource in one week\'s answer and in the lane in another\'s is one tile, on the resource', () => {
		const [row] = answer.weeks[MONDAY];
		const inLane = {status: 'ok', weeks: {[NEXT_MONDAY]: []}, lane: {weeks: {[NEXT_MONDAY]: [{...row, resource_ids: []}]}}};
		const onResource = {status: 'ok', weeks: {[MONDAY]: [row]}};
		for (const answers of [{[MONDAY]: onResource, [NEXT_MONDAY]: inLane}, {[NEXT_MONDAY]: inLane, [MONDAY]: onResource}]) {
			assert.deepEqual(shown(tiles(answers)), [[row.id, [{id: 971, name: 'Hall B'}]]]);
		}
	});
});
