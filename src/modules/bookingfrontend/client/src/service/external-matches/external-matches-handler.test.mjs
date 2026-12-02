// Unit tests for the external-matches route logic (part of GH issue 1583).
// Run: yarn test:unit  (node --test; Node >= 22.18 strips the TypeScript types itself)
import {test, describe} from 'node:test';
import assert from 'node:assert/strict';
import {answerExternalMatches} from './external-matches-handler.ts';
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

/** Dependencies that count every call; `results` maps `venue:week` to what getWeek answers. */
function deps({venues = new Map([[33848, [638]]]), weeks = [MONDAY], results = {}, client, ...overrides} = {}) {
	const calls = {parseQuery: 0, linkedVenues: 0, upstreamOrigin: 0, getWeek: 0, warn: []};
	return {
		calls,
		deps: {
			disabled: false,
			parseQuery: () => (calls.parseQuery++, {buildingId: 10, weeks}),
			linkedVenues: async () => (calls.linkedVenues++, venues),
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
