// Unit tests for the external-matches route logic (part of GH issue 1583).
// Run: yarn test:unit  (node --test; Node >= 22.18 strips the TypeScript types itself)
import {test, describe} from 'node:test';
import assert from 'node:assert/strict';
import {answerExternalMatchCourts, answerExternalMatches, courtKey, distinctCourts, resourcesForMatch, COURT_FILTER_STATES_MAX} from './external-matches-handler.ts';
import {createBanedagbokaClient} from './banedagboka.ts';

const ORIGIN = 'http://stub.invalid';
const MONDAY = '2026-11-30';

const match = (matchId, day = '2026-12-03') => ({
	matchId,
	from_: `${day}T20:30:00+01:00`,
	to_: `${day}T21:40:00+01:00`,
	startMillis: Date.parse(`${day}T20:30:00+01:00`),
	home_team: `Heim ${matchId}`,
	away_team: `Borte ${matchId}`,
	tournament: '5. Divisjon Kvinner - 01',
	place_name: 'Eidsvåghallen',
});

/** A venue's resources: a plain id has no court filter, `[id, court]` has one. */
const linked = entries => entries.map(entry => Array.isArray(entry) ? {id: entry[0], court: entry[1]} : {id: entry, court: null});

/** Dependencies that count every call; `results` maps `venue:week` to what getWeek answers. */
function deps({venues = new Map([[33848, [638]]]), weeks = [MONDAY], results = {}, client, ...overrides} = {}) {
	const calls = {parseQuery: 0, linkedVenues: 0, upstreamOrigin: 0, getWeek: 0, warn: []};
	const links = new Map([...venues].map(([venueId, entries]) => [venueId, linked(entries)]));
	return {
		calls,
		deps: {
			disabled: false,
			parseQuery: () => (calls.parseQuery++, {buildingId: 10, weeks}),
			linkedVenues: async () => (calls.linkedVenues++, {venues: links, laneVenue: null, effectiveCourtKeys: new Set()}),
			upstreamOrigin: () => (calls.upstreamOrigin++, ORIGIN),
			client: client ?? {
				getWeek: async (origin, venueId, week) => {
					calls.getWeek++;
					const result = results[`${venueId}:${week}`];
					if (result instanceof Error) {
						throw result;
					}
					return result ?? {state: 'ok', matches: []};
				},
			},
			warn: line => calls.warn.push(line),
			courtFilterStates: new Map(),
			...overrides,
		},
	};
}

describe('answerExternalMatches: the kill switch', () => {
	test('nothing is asked: no query parsing, no PHP, no upstream', async () => {
		const {calls, deps: d} = deps({disabled: true});
		assert.deepEqual(await answerExternalMatches(d), {httpStatus: 200, body: {status: 'disabled', weeks: {}}});
		assert.deepEqual(calls, {parseQuery: 0, linkedVenues: 0, upstreamOrigin: 0, getWeek: 0, warn: []});
	});

	test('with the real client: 0 upstream fetches', async () => {
		let fetches = 0;
		const client = createBanedagbokaClient({fetchImpl: async () => (fetches++, new Response('{"matches":[]}')), log: () => {}});
		const {deps: d} = deps({disabled: true, client});
		await answerExternalMatches(d);
		assert.equal(fetches, 0);
	});
});

describe('answerExternalMatches: before the upstream', () => {
	test('an invalid query is a 400, and nothing is looked up', async () => {
		const {calls, deps: d} = deps({parseQuery: () => ({error: 'building_id must be a positive integer'})});
		assert.deepEqual(await answerExternalMatches(d), {httpStatus: 400, body: {error: 'building_id must be a positive integer'}});
		assert.equal(calls.linkedVenues + calls.getWeek, 0);
	});

	test('unreadable resources are unavailable, and the upstream is not asked', async () => {
		const {calls, deps: d} = deps({linkedVenues: async () => { throw new Error('php down'); }});
		assert.deepEqual(await answerExternalMatches(d), {httpStatus: 200, body: {status: 'unavailable', weeks: {[MONDAY]: []}}});
		assert.equal(calls.getWeek, 0);
		assert.match(calls.warn[0], /building=10 resources unavailable: php down/);
	});

	test('no linked venue is ok with no matches, and the upstream is not asked', async () => {
		const {calls, deps: d} = deps({venues: new Map()});
		assert.deepEqual((await answerExternalMatches(d)).body, {status: 'ok', weeks: {[MONDAY]: []}});
		assert.equal(calls.getWeek + calls.upstreamOrigin, 0);
	});

	test('a misconfigured test seam is unavailable, and the upstream is not asked', async () => {
		const {calls, deps: d} = deps({upstreamOrigin: () => null});
		assert.equal((await answerExternalMatches(d)).body.status, 'unavailable');
		assert.equal(calls.getWeek, 0);
	});
});

describe('answerExternalMatches: the status', () => {
	const twoVenues = new Map([[33848, [638]], [40000, [824]]]);

	test('every answer fresh: ok, and no stale age', async () => {
		const {deps: d} = deps({venues: twoVenues, results: {[`33848:${MONDAY}`]: {state: 'ok', matches: [match(1)]}}});
		const {body} = await answerExternalMatches(d);
		assert.equal(body.status, 'ok');
		assert.equal('stale_age_s' in body, false);
	});

	test('a last good answer among fresh ones: stale, its matches shown like the others, with the oldest age', async () => {
		const {deps: d} = deps({
			venues: twoVenues,
			weeks: [MONDAY, '2026-12-07'],
			results: {
				[`33848:${MONDAY}`]: {state: 'stale', matches: [match(1)], ageMs: 301_999},
				[`40000:${MONDAY}`]: {state: 'ok', matches: [match(2, '2026-12-01')]},
				['33848:2026-12-07']: {state: 'stale', matches: [], ageMs: 7_200_500},
			},
		});
		const {httpStatus, body} = await answerExternalMatches(d);
		assert.equal(httpStatus, 200);
		assert.equal(body.status, 'stale');
		assert.equal(body.stale_age_s, 7_200);
		assert.deepEqual(body.weeks[MONDAY].map(m => [m.id, m.resource_ids]), [['bdb-2', [824]], ['bdb-1', [638]]]);
	});

	test('one venue × week with nothing to show: partial, and the rest is shown', async () => {
		const {deps: d} = deps({
			venues: twoVenues,
			results: {
				[`33848:${MONDAY}`]: {state: 'unavailable'},
				[`40000:${MONDAY}`]: {state: 'stale', matches: [match(2)], ageMs: 60_000},
			},
		});
		const {body} = await answerExternalMatches(d);
		assert.equal(body.status, 'partial');
		assert.equal(body.stale_age_s, 60);
		assert.deepEqual(body.weeks[MONDAY].map(m => m.id), ['bdb-2']);
	});

	test('nothing to show anywhere: unavailable, with empty weeks', async () => {
		const {deps: d} = deps({
			venues: twoVenues,
			results: {[`33848:${MONDAY}`]: {state: 'unavailable'}, [`40000:${MONDAY}`]: {state: 'unavailable'}},
		});
		assert.deepEqual((await answerExternalMatches(d)).body, {status: 'unavailable', weeks: {[MONDAY]: []}});
	});

	test('a rejection (a bug: getWeek never rejects) is answered like a failure and logged', async () => {
		const {calls, deps: d} = deps({results: {[`33848:${MONDAY}`]: new Error('boom')}});
		assert.equal((await answerExternalMatches(d)).body.status, 'unavailable');
		assert.match(calls.warn[0], /unexpected: boom/);
	});
});

describe('answerExternalMatches with the real client', () => {
	const upstreamRow = {
		matchId: 8382053, matchDate: '2026-12-03T00:00:00', detailedTime: '20:30-21:40',
		tournamentName: '5. Divisjon Kvinner - 01', homeTeamName: 'Heim', awayTeamName: 'Borte', placeName: 'Eidsvåghallen',
		referees: [{name: 'A Person'}], isReservation: false,
	};

	test('a success, then a failure: the same rows, stale, with the age', async () => {
		let clock = 1_000_000;
		let failing = false;
		let fetches = 0;
		const client = createBanedagbokaClient({
			now: () => clock,
			log: () => {},
			fetchImpl: async () => (fetches++, failing
				? new Response('oops', {status: 503})
				: new Response(JSON.stringify({matches: [upstreamRow]}))),
		});
		const {deps: d} = deps({client});

		const fresh = (await answerExternalMatches(d)).body;
		assert.equal(fresh.status, 'ok');
		assert.equal(fresh.weeks[MONDAY].length, 1);

		failing = true;
		clock += 301_000;
		const stale = (await answerExternalMatches(d)).body;
		assert.equal(fetches, 2);
		assert.deepEqual(stale, {status: 'stale', stale_age_s: 301, weeks: fresh.weeks});

		clock += 10_000; // inside the breaker's cooldown
		assert.deepEqual((await answerExternalMatches(d)).body, {status: 'stale', stale_age_s: 311, weeks: fresh.weeks});
		assert.equal(fetches, 2, 'no upstream call during the cooldown');
	});

	test('a failure with no earlier success: no rows, unavailable', async () => {
		const client = createBanedagbokaClient({log: () => {}, fetchImpl: async () => new Response('oops', {status: 503})});
		const {deps: d} = deps({client});
		assert.deepEqual((await answerExternalMatches(d)).body, {status: 'unavailable', weeks: {[MONDAY]: []}});
	});
});

describe('the court filter', () => {
	const at = (matchId, place_name, extra = {}) => ({...match(matchId), place_name, ...extra});
	const venue = [at(1, 'Eidsvåghallen'), at(2, 'Eidsvåghallen - Mini 1'), at(3, 'Eidsvåghallen - Kortbane')];
	const answer = async (entries, matches = venue, states = new Map()) => {
		const {calls, deps: d} = deps({
			venues: new Map([[33848, entries]]),
			results: {[`33848:${MONDAY}`]: {state: 'ok', matches}},
			courtFilterStates: states,
		});
		const {httpStatus, body} = await answerExternalMatches(d);
		return {httpStatus, body, warn: calls.warn, shown: body.weeks[MONDAY].map(m => [m.id, m.resource_ids])};
	};

	test('empty: every court of the venue, as before the filter', async () => {
		assert.deepEqual((await answer([638])).shown, [['bdb-1', [638]], ['bdb-2', [638]], ['bdb-3', [638]]]);
	});

	test('set: only the matches on that court, not on the courts whose names start with it', async () => {
		const {body, shown} = await answer([[638, 'Eidsvåghallen']]);
		assert.equal(body.status, 'ok');
		assert.deepEqual(shown, [['bdb-1', [638]]]);
	});

	test('case, surrounding and doubled space and Unicode normalisation do not matter', async () => {
		for (const court of ['  eidsvåghallen - MINI 1 ', 'Eidsvåghallen  -  Mini 1', 'Eidsva\u030Aghallen - Mini 1']) {
			assert.deepEqual((await answer([[638, court]])).shown, [['bdb-2', [638]]], JSON.stringify(court));
		}
	});

	test('resources on one venue: each gets its own court, and one without a filter gets them all', async () => {
		const {shown} = await answer([[638, 'Eidsvåghallen'], [824, 'Eidsvåghallen - Mini 1'], 900]);
		assert.deepEqual(shown, [['bdb-1', [638, 900]], ['bdb-2', [824, 900]], ['bdb-3', [900]]]);
	});

	test('no match on the court: an empty week, ok, not an error', async () => {
		const {httpStatus, body} = await answer([[638, 'Eidsvåghallen - Mini 9']]);
		assert.equal(httpStatus, 200);
		assert.deepEqual(body, {status: 'ok', weeks: {[MONDAY]: []}});
	});

	test('a filter that matches none of N >= 1 is logged once, with the courts the venue has, until it matches again', async () => {
		const states = new Map();
		const typo = [[638, 'Eidsvåghallen - Mini 9']];
		const first = await answer(typo, venue, states);
		assert.deepEqual(first.warn, ['[external-matches] court filter «Eidsvåghallen - Mini 9» matched none of 3 at venue 33848; courts there: Eidsvåghallen | Eidsvåghallen - Kortbane | Eidsvåghallen - Mini 1']);
		assert.deepEqual((await answer(typo, venue, states)).warn, [], 'the same state is not logged again');
		const mini9 = [at(4, 'Eidsvåghallen - Mini 9')];
		assert.deepEqual((await answer(typo, mini9, states)).warn, ['[external-matches] court filter «Eidsvåghallen - Mini 9» matches again at venue 33848']);
		assert.deepEqual((await answer(typo, mini9, states)).warn, []);
		assert.equal((await answer(typo, venue, states)).warn.length, 1, 'and logged again when it stops matching');
	});

	test('a venue without matches in the weeks, or without a filter, logs nothing', async () => {
		assert.deepEqual((await answer([[638, 'Eidsvåghallen - Mini 9']], [])).warn, []);
		assert.deepEqual((await answer([638], venue)).warn, []);
		assert.deepEqual((await answer([[638, 'Eidsvåghallen']], venue)).warn, []);
	});

	test('the remembered states are bounded', async () => {
		const states = new Map(Array.from({length: COURT_FILTER_STATES_MAX}, (_, i) => [`old|${i}`, 'none']));
		await answer([[638, 'Eidsvåghallen - Mini 9']], venue, states);
		assert.equal(states.size, COURT_FILTER_STATES_MAX);
		assert.equal(states.get('33848|eidsvåghallen - mini 9'), 'none');
		assert.equal(states.has('old|0'), false);
	});

	test('a match listed under two venues still reaches the resources of both that take its court', async () => {
		const shared = at(5, 'Eidsvåghallen');
		const {deps: d} = deps({
			venues: new Map([[33848, [[638, 'Eidsvåghallen']]], [40000, [[824, 'Eidsvåghallen - Mini 1'], 900]]]),
			results: {[`33848:${MONDAY}`]: {state: 'ok', matches: [shared]}, [`40000:${MONDAY}`]: {state: 'ok', matches: [shared]}},
		});
		assert.deepEqual((await answerExternalMatches(d)).body.weeks[MONDAY].map(m => [m.id, m.resource_ids]), [['bdb-5', [638, 900]]]);
	});
});

describe('court helpers', () => {
	test('courtKey: NFC, collapsed, trimmed, lower case', () => {
		assert.equal(courtKey('  Eidsva\u030Aghallen   -  MINI 1 '), 'eidsvåghallen - mini 1');
	});
	test('resourcesForMatch: equality, never a prefix or a substring', () => {
		const links = [{id: 1, court: 'Eidsvåghallen'}, {id: 2, court: 'Mini 1'}, {id: 3, court: null}];
		assert.deepEqual(resourcesForMatch(links, 'Eidsvåghallen - Mini 1'), [3]);
		assert.deepEqual(resourcesForMatch(links, 'EIDSVÅGHALLEN'), [1, 3]);
	});
	test('distinctCourts: one spelling per court, blanks dropped, sorted as Norwegian', () => {
		assert.deepEqual(distinctCourts(['Åsanehallen', 'Mini 3', 'mini 3 ', ' ', '', 'Eidsvåghallen', 'Zeta']), ['Eidsvåghallen', 'Mini 3', 'Zeta', 'Åsanehallen']);
	});
});

describe('the full team names', () => {
	test('passed on when the source shortened a name, and absent otherwise', async () => {
		const shortened = {...match(1), home_team: 'Gøy HK 7', home_team_full: 'Gøy HK 7 - KSr 7', away_team: 'Vadmyra', away_team_full: 'Vadmyra - KSr 1'};
		const {deps: d} = deps({results: {[`33848:${MONDAY}`]: {state: 'ok', matches: [shortened, match(2)]}}});
		const [first, second] = (await answerExternalMatches(d)).body.weeks[MONDAY];
		assert.equal(first.home_team, 'Gøy HK 7');
		assert.equal(first.home_team_full, 'Gøy HK 7 - KSr 7');
		assert.equal(first.away_team_full, 'Vadmyra - KSr 1');
		assert.deepEqual(Object.keys(second).sort(), ['away_team', 'from_', 'home_team', 'id', 'place_name', 'resource_ids', 'to_', 'tournament']);
	});
});

describe('answerExternalMatchCourts (the courts route)', () => {
	/** Dependencies that count every call. */
	function courtsDeps(overrides = {}) {
		const calls = {linkedVenue: 0, upstreamOrigin: 0, knownCourts: []};
		return {
			calls,
			deps: {
				disabled: false,
				resourceId: 638,
				linkedVenue: async () => (calls.linkedVenue++, 33848),
				upstreamOrigin: () => (calls.upstreamOrigin++, ORIGIN),
				client: {knownCourts: (origin, venueId) => (calls.knownCourts.push([origin, venueId]), ['Mini 2', 'mini  2', 'Eidsvåghallen', ''])},
				...overrides,
			},
		};
	}

	test('disabled: nothing is read, even for an invalid id', async () => {
		for (const resourceId of [638, null]) {
			const {calls, deps: d} = courtsDeps({disabled: true, resourceId});
			assert.deepEqual(await answerExternalMatchCourts(d), {httpStatus: 200, body: {status: 'disabled', courts: []}});
			assert.deepEqual(calls, {linkedVenue: 0, upstreamOrigin: 0, knownCourts: []});
		}
	});

	test('an invalid id is a 400, and nothing is read', async () => {
		const {calls, deps: d} = courtsDeps({resourceId: null});
		assert.deepEqual(await answerExternalMatchCourts(d), {httpStatus: 400, body: {error: 'resource_id must be a positive integer'}});
		assert.deepEqual(calls, {linkedVenue: 0, upstreamOrigin: 0, knownCourts: []});
	});

	test('an unreadable resource is unavailable; an unlinked one is unlinked; neither asks the client', async () => {
		const {calls, deps: d} = courtsDeps({linkedVenue: async () => { throw new Error('404'); }});
		assert.deepEqual(await answerExternalMatchCourts(d), {httpStatus: 200, body: {status: 'unavailable', courts: []}});
		for (const venue of [null, undefined, 0, -1, 1.5, '33848', 2 ** 53]) {
			const {deps: unlinked} = courtsDeps({linkedVenue: async () => venue});
			assert.deepEqual(await answerExternalMatchCourts(unlinked), {httpStatus: 200, body: {status: 'unlinked', courts: []}}, String(venue));
		}
		assert.deepEqual(calls.knownCourts, []);
	});

	test('linked: the distinct non-empty courts held for that venue, from memory', async () => {
		const {calls, deps: d} = courtsDeps();
		assert.deepEqual(await answerExternalMatchCourts(d), {httpStatus: 200, body: {status: 'ok', courts: ['Eidsvåghallen', 'Mini 2']}});
		assert.deepEqual(calls.knownCourts, [[ORIGIN, 33848]]);
	});

	test('a misconfigured test seam: ok with no names, and the client is not asked', async () => {
		const {calls, deps: d} = courtsDeps({upstreamOrigin: () => null});
		assert.deepEqual(await answerExternalMatchCourts(d), {httpStatus: 200, body: {status: 'ok', courts: []}});
		assert.deepEqual(calls.knownCourts, []);
	});
});
