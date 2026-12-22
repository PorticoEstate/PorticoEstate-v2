// Unit tests for the venue linked to a building (part of GH issue 1583): who shows its matches, what goes to the lane,
// and its courts for the admin. The building and the resources are given as the PHP API returns them: a field that is
// null in the database is left out, only effective court links are listed, and hidden or inactive resources are not in
// the resource list.
// Run: yarn test:unit  (node --test; Node >= 22.18 strips the TypeScript types itself)
import {test, describe} from 'node:test';
import assert from 'node:assert/strict';
import {answerCourtsRequest, answerExternalMatches, venueLinks} from './external-matches-handler.ts';
import {createNifVenueMatchesClient} from './nif-venue-matches.ts';
import {parseCourtsQuery} from './request-bounds.ts';

const ORIGIN = 'http://stub.invalid';
const BUILDING = 36;
/** The building's venue in these tests, and another one. */
const BV = 33848;
const V1 = 40000;
const MONDAY = '2026-11-30';
const NEXT_MONDAY = '2026-12-07';

const HALL = 'Eidsvåghallen';
const MINI1 = 'Eidsvåghallen - Mini 1';
const MINI2 = 'Eidsvåghallen - Mini 2';

const match = (matchId, place_name, day = '2026-12-03') => ({
	matchId,
	from_: `${day}T20:30:00+01:00`,
	to_: `${day}T21:40:00+01:00`,
	startMillis: Date.parse(`${day}T20:30:00+01:00`) + matchId,
	home_team: `Heim ${matchId}`,
	away_team: `Borte ${matchId}`,
	tournament: '5. Divisjon Kvinner - 01',
	place_name,
});

const resource = (id, venue, court) => ({
	id,
	...(venue === undefined ? {} : {banedagbok_venue_unit_id: venue}),
	...(court === undefined ? {} : {banedagbok_court_name: court}),
});
/** A building with a venue and `{court: [resource ids]}` as its effective links. */
const building = (venue, links = {}) => ({
	id: BUILDING,
	...(venue === undefined ? {} : {banedagbok_venue_unit_id: venue}),
	banedagbok_court_links: Object.entries(links).map(([court, resource_ids]) => ({court, resource_ids})),
});

/** The matches route's answer for a building; `at` maps a venue to its matches, or to a WeekResult of its own. */
async function answer({building: b, resources, at = {}, weeks = [MONDAY], courtFilterStates = new Map()}) {
	const asked = [];
	const warnings = [];
	const {httpStatus, body} = await answerExternalMatches({
		disabled: false,
		parseQuery: () => ({buildingId: BUILDING, weeks}),
		linkedVenues: async () => venueLinks(b, resources),
		upstreamOrigin: () => ORIGIN,
		client: {
			getWeek: async (origin, venueId, week) => {
				asked.push(`${venueId}:${week}`);
				const result = at[venueId] ?? [];
				return Array.isArray(result) ? {state: 'ok', matches: week === MONDAY ? result : []} : result;
			},
		},
		warn: line => warnings.push(line),
		courtFilterStates,
	});
	assert.equal(httpStatus, 200);
	const ids = rows => (rows ?? []).map(row => [row.id, row.resource_ids]);
	return {asked, warnings, body, shown: ids(body.weeks[MONDAY]), lane: ids(body.lane?.weeks[MONDAY])};
}

describe('the building\'s venue: who shows a match', () => {
	test('(a) a linked court is shown on the resources it is linked to, and on no others', async () => {
		const {shown, lane, body} = await answer({
			building: building(BV, {[HALL]: [638], [MINI1]: [638, 824]}),
			resources: [resource(638), resource(824), resource(900)],
			at: {[BV]: [match(1, HALL), match(2, MINI1)]},
		});
		assert.deepEqual(shown, [['bdb-1', [638]], ['bdb-2', [638, 824]]]);
		assert.deepEqual(lane, []);
		assert.equal('lane' in body, false, 'no lane field without a lane match');
	});

	test('(a) the court is compared as a court filter is: case, space and Unicode form do not matter', async () => {
		const {shown, lane} = await answer({
			building: building(BV, {'eidsva\u030Aghallen  -  MINI 1 ': [638]}),
			resources: [resource(638)],
			at: {[BV]: [match(1, MINI1)]},
		});
		assert.deepEqual({shown, lane}, {shown: [['bdb-1', [638]]], lane: []});
	});

	test('(b) a court without a link goes to the lane, apart from `weeks` and with no resource', async () => {
		const {body} = await answer({
			building: building(BV, {[HALL]: [638]}),
			resources: [resource(638)],
			at: {[BV]: [match(1, HALL), match(2, MINI1)]},
			weeks: [MONDAY, NEXT_MONDAY],
		});
		assert.deepEqual(body.weeks[MONDAY].map(row => row.id), ['bdb-1']);
		assert.deepEqual(body.lane, {weeks: {
			[MONDAY]: [{
				id: 'bdb-2', resource_ids: [], from_: '2026-12-03T20:30:00+01:00', to_: '2026-12-03T21:40:00+01:00',
				home_team: 'Heim 2', away_team: 'Borte 2', tournament: '5. Divisjon Kvinner - 01', place_name: MINI1,
			}],
			[NEXT_MONDAY]: [],
		}});
	});

	test('(b) no link at all, or no list of links: every match goes to the lane, also one without a court name', async () => {
		const matches = [match(1, HALL), match(2, '')];
		for (const links of [[], null, undefined]) {
			const {asked, shown, lane} = await answer({
				building: {...building(BV), banedagbok_court_links: links},
				resources: [resource(638)],
				at: {[BV]: matches},
			});
			assert.deepEqual({asked, shown, lane}, {asked: [`${BV}:${MONDAY}`], shown: [], lane: [['bdb-1', []], ['bdb-2', []]]});
		}
	});

	test('(c) a court linked only to resources that are hidden or inactive is shown nowhere, not in the lane', async () => {
		const {body, shown, lane} = await answer({
			building: building(BV, {[HALL]: [638], [MINI1]: [999]}),
			resources: [resource(638)],
			at: {[BV]: [match(1, HALL), match(2, MINI1), match(3, MINI2)]},
		});
		assert.deepEqual({shown, lane}, {shown: [['bdb-1', [638]]], lane: [['bdb-3', []]]});
		assert.equal(JSON.stringify(body).includes('bdb-2'), false);
	});

	test('(c) a court linked to a shown and a hidden resource is shown on the shown one only', async () => {
		const {shown, lane} = await answer({
			building: building(BV, {[MINI1]: [638, 999]}),
			resources: [resource(638)],
			at: {[BV]: [match(2, MINI1)]},
		});
		assert.deepEqual({shown, lane}, {shown: [['bdb-2', [638]]], lane: []});
	});

	test('(d) a resource\'s own venue wins over a link that names it, and its own matches are as without the link', async () => {
		const resources = [resource(638, V1, HALL), resource(824)];
		const at = {[V1]: [match(1, HALL), match(2, MINI1)], [BV]: [match(3, HALL)]};
		const {shown} = await answer({building: building(BV, {[HALL]: [638, 824]}), resources, at});
		assert.deepEqual(shown, [['bdb-1', [638]], ['bdb-3', [824]]]);
		assert.deepEqual((await answer({building: building(), resources, at})).shown, [['bdb-1', [638]]]);
	});

	test('(d2) a court whose only link names a resource with a venue of its own counts as not linked: the lane', async () => {
		const {shown, lane} = await answer({
			building: building(BV, {[MINI1]: [638]}),
			resources: [resource(638, V1)],
			at: {[BV]: [match(1, MINI1)]},
		});
		assert.deepEqual({shown, lane}, {shown: [], lane: [['bdb-1', []]]});
	});

	test('the building\'s venue is also a resource\'s own, with a court filter: the other courts go to the lane', async () => {
		const {shown, lane} = await answer({
			building: building(BV),
			resources: [resource(638, BV, HALL)],
			at: {[BV]: [match(1, HALL), match(2, MINI1)]},
		});
		assert.deepEqual({shown, lane}, {shown: [['bdb-1', [638]]], lane: [['bdb-2', []]]});
	});

	test('a match no resource shows at a resource\'s own venue is dropped as before: only the building\'s venue has a lane', async () => {
		const {body, shown} = await answer({
			building: building(BV),
			resources: [resource(638, V1, HALL)],
			at: {[V1]: [match(1, MINI1)]},
		});
		assert.deepEqual(shown, []);
		assert.equal('lane' in body, false);
	});

	test('(g) a match a resource shows through its own venue is not in the lane as well, whichever venue is read first', async () => {
		const shared = match(1, MINI1);
		for (const resources of [[resource(638, V1), resource(824, BV, HALL)], [resource(824, BV, HALL), resource(638, V1)]]) {
			const {shown, lane} = await answer({building: building(BV), resources, at: {[V1]: [shared], [BV]: [shared]}});
			assert.deepEqual({shown, lane}, {shown: [['bdb-1', [638]]], lane: []});
		}
	});

	test('(h) a linked court that matches none of the venue\'s matches is logged once', async () => {
		const courtFilterStates = new Map();
		const typo = {
			building: building(BV, {'Eidsvåghallen - Mini 9': [638]}),
			resources: [resource(638)],
			at: {[BV]: [match(1, HALL), match(2, MINI1)]},
			courtFilterStates,
		};
		assert.deepEqual((await answer(typo)).warnings, [
			`[external-matches] court filter «Eidsvåghallen - Mini 9» matched none of 2 at venue ${BV}; courts there: ${HALL} | ${MINI1}`,
		]);
		assert.deepEqual((await answer(typo)).warnings, []);
	});

	test('the building\'s venue has no answer: partial, with the other venues\' matches', async () => {
		const {body, shown} = await answer({
			building: building(BV, {[HALL]: [824]}),
			resources: [resource(638, V1), resource(824)],
			at: {[V1]: [match(1, HALL)], [BV]: {state: 'unavailable'}},
		});
		assert.equal(body.status, 'partial');
		assert.deepEqual(shown, [['bdb-1', [638]]]);
		assert.equal('lane' in body, false);
	});
});

describe('(e) a venue is asked once', () => {
	test('the building\'s venue and its resources\' own are the same: one ask per week', async () => {
		const {asked} = await answer({
			building: building(BV, {[MINI1]: [900]}),
			resources: [resource(638, BV), resource(824, BV), resource(900)],
			weeks: [MONDAY, NEXT_MONDAY],
		});
		assert.deepEqual(asked, [`${BV}:${MONDAY}`, `${BV}:${NEXT_MONDAY}`]);
	});
	test('two different venues are asked once each', async () => {
		const {asked} = await answer({building: building(BV), resources: [resource(638, V1), resource(824)]});
		assert.deepEqual(asked, [`${V1}:${MONDAY}`, `${BV}:${MONDAY}`]);
	});
});

describe('(f) a building without a venue is answered as before', () => {
	test('left out, null or not a venue id: the resources\' own venues only, no lane, and links are not used', async () => {
		const resources = [resource(638, V1, HALL), resource(824, V1), resource(900)];
		for (const venue of [undefined, null, 0, -1, 1.5, '33848']) {
			const {asked, body} = await answer({building: building(venue, {[MINI1]: [900]}), resources, at: {[V1]: [match(1, HALL), match(2, MINI1)]}});
			assert.deepEqual(asked, [`${V1}:${MONDAY}`], String(venue));
			assert.deepEqual(Object.keys(body).sort(), ['status', 'weeks'], String(venue));
			assert.deepEqual(body.weeks[MONDAY].map(row => [row.id, row.resource_ids]), [['bdb-1', [638, 824]], ['bdb-2', [824]]], String(venue));
		}
	});
	test('with a venue that every resource has as its own: the same answer as without', async () => {
		const resources = [resource(638, BV), resource(824, BV)];
		const at = {[BV]: [match(1, HALL), match(2, MINI1)]};
		assert.deepEqual((await answer({building: building(BV), resources, at})).body, (await answer({building: building(), resources, at})).body);
	});
	test('no venue anywhere: ok, and nothing is asked', async () => {
		const {asked, body} = await answer({building: building(), resources: [resource(638)]});
		assert.deepEqual({asked, body}, {asked: [], body: {status: 'ok', weeks: {[MONDAY]: []}}});
	});
});

/** The courts route for a query string, with every call counted. */
async function courts(search, overrides = {}) {
	const calls = {resourceVenue: [], buildingVenue: [], knownCourts: [], courts: []};
	const result = await answerCourtsRequest({
		disabled: false,
		query: parseCourtsQuery(new URLSearchParams(search)),
		resourceVenue: async id => (calls.resourceVenue.push(id), V1),
		buildingVenue: async id => (calls.buildingVenue.push(id), BV),
		upstreamOrigin: () => ORIGIN,
		client: {
			knownCourts: (origin, venueId) => (calls.knownCourts.push(venueId), ['Kjent bane']),
			courts: async (origin, venueId) => (calls.courts.push(venueId), {state: 'ok', courts: [MINI1, HALL, 'eidsvåghallen']}),
		},
		...overrides,
	});
	return {...result, calls};
}

describe('the courts route', () => {
	test('building_id: the distinct courts of the venue saved on the building, asked for once', async () => {
		const {httpStatus, body, calls} = await courts('building_id=36');
		assert.deepEqual({httpStatus, body}, {httpStatus: 200, body: {status: 'ok', courts: [HALL, MINI1]}});
		assert.deepEqual(calls, {resourceVenue: [], buildingVenue: [36], knownCourts: [], courts: [BV]});
	});

	test('building_id: a venue id in the request is not read', async () => {
		for (const name of ['venue_unit_id', 'venueUnitId', 'VenueUnitId', 'banedagbok_venue_unit_id']) {
			assert.deepEqual((await courts(`building_id=36&${name}=999`)).calls.courts, [BV], name);
		}
	});

	test('resource_id: read from memory as before, never fetched', async () => {
		const {httpStatus, body, calls} = await courts('resource_id=638');
		assert.deepEqual({httpStatus, body}, {httpStatus: 200, body: {status: 'ok', courts: ['Kjent bane']}});
		assert.deepEqual(calls, {resourceVenue: [638], buildingVenue: [], knownCourts: [V1], courts: []});
	});

	test('both, neither or an invalid id is a 400, and nothing is read', async () => {
		for (const [search, error] of [
			['building_id=36&resource_id=638', 'give either resource_id or building_id, not both'],
			['building_id=&resource_id=638', 'give either resource_id or building_id, not both'],
			['', 'resource_id must be a positive integer'],
			['resource_id=x', 'resource_id must be a positive integer'],
			...['', '0', '-1', '036', '1.5', 'abc', '2147483648'].map(id => [`building_id=${id}`, 'building_id must be a positive integer']),
		]) {
			const {httpStatus, body, calls} = await courts(search);
			assert.deepEqual({httpStatus, body}, {httpStatus: 400, body: {error}}, search);
			assert.deepEqual(calls, {resourceVenue: [], buildingVenue: [], knownCourts: [], courts: []}, search);
		}
	});

	test('disabled: nothing is read on either path, whatever is asked for', async () => {
		for (const search of ['building_id=36', 'resource_id=638', 'building_id=x', '']) {
			const {httpStatus, body, calls} = await courts(search, {disabled: true});
			assert.deepEqual({httpStatus, body}, {httpStatus: 200, body: {status: 'disabled', courts: []}}, search);
			assert.deepEqual(calls, {resourceVenue: [], buildingVenue: [], knownCourts: [], courts: []}, search);
		}
	});

	test('a building without a saved venue is unlinked, and the client is not asked', async () => {
		for (const venue of [undefined, null, 0, -1, '33848']) {
			const {body, calls} = await courts('building_id=36', {buildingVenue: async () => venue});
			assert.deepEqual(body, {status: 'unlinked', courts: []}, String(venue));
			assert.deepEqual(calls.courts, [], String(venue));
		}
	});

	test('no answer to show is unavailable, never a venue without courts', async () => {
		const unavailable = {status: 'unavailable', courts: []};
		assert.deepEqual((await courts('building_id=36', {buildingVenue: async () => { throw new Error('404'); }})).body, unavailable);
		assert.deepEqual((await courts('building_id=36', {upstreamOrigin: () => null})).body, unavailable);
		assert.deepEqual((await courts('building_id=36', {client: {courts: async () => ({state: 'unavailable'})}})).body, unavailable);
	});

	test('the last good answer is shown; a venue without a match to come is ok with no courts', async () => {
		assert.deepEqual((await courts('building_id=36', {client: {courts: async () => ({state: 'stale', courts: [HALL]})}})).body, {status: 'ok', courts: [HALL]});
		assert.deepEqual((await courts('building_id=36', {client: {courts: async () => ({state: 'ok', courts: []})}})).body, {status: 'ok', courts: []});
	});
});

describe('both routes with the NIF client: the calls the upstream gets', () => {
	const TTL_MS = 900_000;
	const row = (matchId, activityAreaName) => ({
		matchId, activityAreaName, hometeam: 'Heim', awayteam: 'Borte', tournamentName: 'Serie',
		matchDate: '2026-12-03T00:00:00', matchStartTime: 1800, matchEndTime: 1930,
	});

	/** The two routes over one client, as route-upstream.ts shares it, for a building whose venue two resources also have. */
	function routes() {
		const state = {clock: Date.parse('2026-11-30T08:00:00+01:00'), failing: false};
		const venuesAsked = [];
		const client = createNifVenueMatchesClient({
			path: '/api/v1/venues/ScheduledMatches',
			ttlMs: TTL_MS,
			now: () => state.clock,
			log: () => {},
			tokens: {getToken: async () => 'tok', invalidate: () => {}},
			fetchImpl: async url => {
				venuesAsked.push(new URL(String(url)).search);
				return state.failing ? new Response('oops', {status: 503}) : new Response(JSON.stringify([row(1, HALL), row(2, MINI1)]));
			},
		});
		const saved = building(BV, {[MINI1]: [900]});
		return {
			state,
			venuesAsked,
			matches: () => answerExternalMatches({
				disabled: false,
				parseQuery: () => ({buildingId: BUILDING, weeks: [MONDAY, NEXT_MONDAY]}),
				linkedVenues: async () => venueLinks(saved, [resource(638, BV), resource(824, BV), resource(900)]),
				upstreamOrigin: () => ORIGIN,
				client,
				warn: () => {},
				courtFilterStates: new Map(),
			}),
			courts: () => answerCourtsRequest({
				disabled: false,
				query: parseCourtsQuery(new URLSearchParams({building_id: String(BUILDING)})),
				resourceVenue: () => assert.fail('not a resource'),
				buildingVenue: async () => saved.banedagbok_venue_unit_id,
				upstreamOrigin: () => ORIGIN,
				client,
			}),
		};
	}
	const ONE_CALL = [`?VenueUnitId=${BV}`];

	test('the calendar, then the courts, inside the TTL: one call, for the saved venue and never for the building id', async () => {
		const r = routes();
		assert.deepEqual((await r.matches()).body.weeks[MONDAY].map(m => [m.id, m.resource_ids]), [['bdb-1', [638, 824]], ['bdb-2', [638, 824, 900]]]);
		assert.deepEqual((await r.courts()).body, {status: 'ok', courts: [HALL, MINI1]});
		r.state.clock += TTL_MS - 1;
		await Promise.all([r.matches(), r.courts()]);
		assert.deepEqual(r.venuesAsked, ONE_CALL);
		r.state.clock += 1;
		await r.courts();
		assert.equal(r.venuesAsked.length, 2, 'one more when the TTL has run out');
	});

	test('the courts first, or both at once: one call', async () => {
		const first = routes();
		await first.courts();
		await first.matches();
		assert.deepEqual(first.venuesAsked, ONE_CALL);
		const together = routes();
		await Promise.all([together.courts(), together.matches(), together.courts()]);
		assert.deepEqual(together.venuesAsked, ONE_CALL);
	});

	test('a failing venue is not asked again by the courts while it cools down, and its last good courts are shown', async () => {
		const cold = routes();
		cold.state.failing = true;
		await cold.matches();
		assert.deepEqual((await cold.courts()).body, {status: 'unavailable', courts: []});
		assert.deepEqual(cold.venuesAsked, ONE_CALL);

		const warm = routes();
		await warm.courts();
		warm.state.failing = true;
		warm.state.clock += TTL_MS;
		assert.deepEqual((await warm.courts()).body, {status: 'ok', courts: [HALL, MINI1]});
		assert.deepEqual((await warm.courts()).body, {status: 'ok', courts: [HALL, MINI1]});
		assert.equal(warm.venuesAsked.length, 2);
	});
});
