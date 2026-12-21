// Unit tests for the Banedagboka source switch (part of GH issue 1583).
// Run: yarn test:unit  (node --test; Node >= 22.18 strips the TypeScript types itself)
import {test, describe} from 'node:test';
import assert from 'node:assert/strict';
import {externalMatchesDisabled, noSourceLogLine, selectBanedagbokaSource, unavailableClient} from './external-matches-source.ts';
import {answerExternalMatchCourts, answerExternalMatches} from './external-matches-handler.ts';
import {createNifVenueMatchesClient, resolveNifConfig} from './nif-venue-matches.ts';

/** BANEDAGBOKA_SOURCE values: only `nif`, in any case and with surrounding space, selects a source. */
const NO_SOURCE = [undefined, '', '  ', 'handball', 'HANDBALL', ' Handball\n', 'garbage', 'ajaxdata', 'handball.no', 'nif,handball', 'n if', 'nifx', '0', 'true'];
const NIF = ['nif', 'NIF', ' Nif ', 'NIF\n'];

describe('selectBanedagbokaSource: nif is the only source', () => {
	test('nif, ignoring case and surrounding space', () => {
		for (const value of NIF) {
			assert.equal(selectBanedagbokaSource(value), 'nif', JSON.stringify(value));
		}
	});
	test('unset, empty, handball and anything else select no source: never handball', () => {
		for (const value of NO_SOURCE) {
			assert.equal(selectBanedagbokaSource(value), null, JSON.stringify(value));
		}
	});
});

describe('noSourceLogLine', () => {
	test('unset or empty: an info line, nothing chosen', () => {
		for (const value of [undefined, '', '  ']) {
			const {level, line} = noSourceLogLine(value);
			assert.equal(level, 'info', JSON.stringify(value));
			assert.match(line, /^\[external-matches\] BANEDAGBOKA_SOURCE is not set: no source, nothing is fetched/);
		}
	});
	test('handball: a warning that it is turned off on purpose, pointing to the note', () => {
		for (const value of ['handball', 'HANDBALL', ' Handball\n']) {
			const {level, line} = noSourceLogLine(value);
			assert.equal(level, 'warn', JSON.stringify(value));
			assert.match(line, /^\[external-matches\] BANEDAGBOKA_SOURCE=handball is turned off on purpose \(handball\.no is not covered by a data agreement\): nothing is fetched/);
			assert.match(line, /external-matches-source\.ts and doc\/banedagboka-oppsett\.md$/);
		}
	});
	test('anything else: a warning that never repeats the value', () => {
		for (const value of ['garbage', 'n if', 'secret-looking-value-123']) {
			const {level, line} = noSourceLogLine(value);
			assert.equal(level, 'warn');
			assert.equal(line, '[external-matches] BANEDAGBOKA_SOURCE is not nif, the only source: nothing is fetched');
			assert.ok(!line.includes(value.trim()), value);
		}
	});
});

describe('externalMatchesDisabled: both routes\' decision', () => {
	test('disabled unless the kill switch is off and nif is selected', () => {
		for (const killSwitch of [undefined, '', '0', 'true', '1']) {
			for (const value of [...NO_SOURCE, ...NIF]) {
				const expected = killSwitch === '1' || !NIF.includes(value);
				assert.equal(externalMatchesDisabled(killSwitch, selectBanedagbokaSource(value)), expected, `${killSwitch} ${JSON.stringify(value)}`);
			}
		}
	});
});

/** What linkedVenues answers for a building without a venue of its own. */
const linksOf = (...venues) => ({venues: new Map(venues), laneVenue: null, effectiveCourtKeys: new Set()});

/** A client that counts every call, as the route would hand it over for nif. */
function countingClient() {
	const calls = {getWeek: 0, knownCourts: 0};
	return {
		calls,
		client: {
			getWeek: async () => (calls.getWeek++, {state: 'ok', matches: []}),
			knownCourts: () => (calls.knownCourts++, ['Bane 1']),
		},
	};
}

describe('both routes for each BANEDAGBOKA_SOURCE, as route.ts and courts/route.ts compose them', () => {
	for (const value of [...NO_SOURCE, ...NIF]) {
		const selected = selectBanedagbokaSource(value) !== null;
		test(`${JSON.stringify(value)}: ${selected ? 'the client is asked' : 'disabled, and nothing is asked'}`, async () => {
			const disabled = externalMatchesDisabled(undefined, selectBanedagbokaSource(value));
			const {calls, client} = countingClient();
			let reads = 0;

			const matches = await answerExternalMatches({
				disabled,
				parseQuery: () => ({buildingId: 10, weeks: ['2030-01-07']}),
				linkedVenues: async () => (reads++, linksOf([33848, [{id: 638, court: null}]])),
				upstreamOrigin: () => 'http://stub.invalid',
				client,
				warn: () => {},
				courtFilterStates: new Map(),
			});
			const courts = await answerExternalMatchCourts({
				disabled,
				resourceId: 638,
				linkedVenue: async () => (reads++, 33848),
				upstreamOrigin: () => 'http://stub.invalid',
				client,
			});

			if (selected) {
				assert.deepEqual(matches, {httpStatus: 200, body: {status: 'ok', weeks: {'2030-01-07': []}}});
				assert.deepEqual(courts, {httpStatus: 200, body: {status: 'ok', courts: ['Bane 1']}});
				assert.deepEqual({...calls, reads}, {getWeek: 1, knownCourts: 1, reads: 2});
			} else {
				assert.deepEqual(matches, {httpStatus: 200, body: {status: 'disabled', weeks: {}}});
				assert.deepEqual(courts, {httpStatus: 200, body: {status: 'disabled', courts: []}});
				assert.deepEqual({...calls, reads}, {getWeek: 0, knownCourts: 0, reads: 0});
			}
		});
	}
});

const deps = (client, overrides = {}) => ({
	disabled: false,
	parseQuery: () => ({buildingId: 10, weeks: ['2030-01-07', '2030-01-14']}),
	linkedVenues: async () => linksOf([33848, [{id: 638, court: null}]]),
	upstreamOrigin: () => 'unconfigured:',
	client,
	warn: () => assert.fail('the handler must not warn per request'),
	courtFilterStates: new Map(),
	...overrides,
});

describe('nif that cannot run, through the route handler: unavailable, not disabled', () => {
	test('every linked venue is unavailable, with empty weeks and no per-request warning', async () => {
		assert.deepEqual(await answerExternalMatches(deps(unavailableClient)), {
			httpStatus: 200,
			body: {status: 'unavailable', weeks: {'2030-01-07': [], '2030-01-14': []}},
		});
	});
	test('a building\'s courts are unavailable, not an empty list', async () => {
		assert.deepEqual(await unavailableClient.courts('unconfigured:', 33848), {state: 'unavailable'});
	});
	test('a building without a linked venue is still ok', async () => {
		const answer = await answerExternalMatches(deps(unavailableClient, {linkedVenues: async () => linksOf()}));
		assert.equal(answer.body.status, 'ok');
	});
	test('nif without credentials resolves to an error, not a config', () => {
		const result = resolveNifConfig({}, 'production');
		assert.deepEqual(Object.keys(result), ['error']);
	});
});

describe('the NIF client through the route handler', () => {
	test('one data call per venue fills every requested week, with the allow-listed fields only', async () => {
		const calls = [];
		const fetchImpl = async (url, init) => {
			calls.push({url: String(url), auth: init.headers.Authorization});
			return new Response(JSON.stringify([
				{matchId: 7, hometeam: 'Heim', awayteam: 'Borte', matchDate: '2030-01-08T00:00:00', matchStartTime: 1800, matchEndTime: 1930, tournamentName: 'Serie', activityAreaName: 'Bane 1', activyAreaComment: 'Kari 99999999'},
				{matchId: 8, hometeam: 'A', awayteam: 'B', matchDate: '2030-01-15T00:00:00', matchStartTime: 2330, matchEndTime: 30, tournamentName: 'Cup', activityAreaName: 'Bane 2'},
			]), {status: 200});
		};
		const client = createNifVenueMatchesClient({
			path: '/api/v1/venues/ScheduledMatches',
			fetchImpl,
			log: () => {},
			tokens: {getToken: async () => 'tok', invalidate: () => {}},
		});
		const answer = await answerExternalMatches(deps(client, {upstreamOrigin: () => 'https://data.nif.no'}));
		assert.equal(calls.length, 1);
		assert.equal(calls[0].url, 'https://data.nif.no/api/v1/venues/ScheduledMatches?VenueUnitId=33848');
		assert.equal(calls[0].auth, 'Bearer tok');
		assert.deepEqual(answer, {httpStatus: 200, body: {status: 'ok', weeks: {
			'2030-01-07': [{id: 'bdb-7', resource_ids: [638], from_: '2030-01-08T18:00:00+01:00', to_: '2030-01-08T19:30:00+01:00', home_team: 'Heim', away_team: 'Borte', tournament: 'Serie', place_name: 'Bane 1'}],
			'2030-01-14': [{id: 'bdb-8', resource_ids: [638], from_: '2030-01-15T23:30:00+01:00', to_: '2030-01-16T00:30:00+01:00', home_team: 'A', away_team: 'B', tournament: 'Cup', place_name: 'Bane 2'}],
		}}});
		assert.ok(!JSON.stringify(answer).includes('Kari'));
		assert.ok(!JSON.stringify(answer).includes('tok"'));
	});

	test('the short team names with the full ones beside them, and each resource\'s court', async () => {
		const fetchImpl = async () => new Response(JSON.stringify([
			{matchId: 7, hometeam: 'Gøy HK 7 - KSr 7', awayteam: 'Vadmyra - KSr 1', matchDate: '2030-01-08T00:00:00', matchStartTime: 1800, matchEndTime: 1930, tournamentName: 'Serie', activityAreaName: 'Eidsvåghallen'},
			{matchId: 8, hometeam: 'A - B IL', awayteam: 'Åsane - G09 1', matchDate: '2030-01-09T00:00:00', matchStartTime: 900, matchEndTime: 940, tournamentName: 'Cup', activityAreaName: 'Eidsvåghallen - Mini 1'},
		]), {status: 200});
		const client = createNifVenueMatchesClient({
			path: '/api/v1/venues/ScheduledMatches',
			fetchImpl,
			log: () => {},
			tokens: {getToken: async () => 'tok', invalidate: () => {}},
		});
		const answer = await answerExternalMatches(deps(client, {
			parseQuery: () => ({buildingId: 10, weeks: ['2030-01-07']}),
			linkedVenues: async () => linksOf([33848, [{id: 638, court: 'eidsvåghallen'}, {id: 824, court: null}]]),
			upstreamOrigin: () => 'https://data.nif.no',
		}));
		assert.deepEqual(answer.body.weeks['2030-01-07'].map(m => [m.id, m.resource_ids, m.home_team, m.home_team_full, m.away_team, m.away_team_full]), [
			['bdb-7', [638, 824], 'Gøy HK 7 KSr 7', 'Gøy HK 7 - KSr 7', 'Vadmyra KSr 1', 'Vadmyra - KSr 1'],
			['bdb-8', [824], 'A - B IL', undefined, 'Åsane G09 1', 'Åsane - G09 1'],
		]);
	});
});
