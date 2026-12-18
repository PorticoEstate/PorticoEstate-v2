// Unit tests for the Banedagboka source switch (part of GH issue 1583).
// Run: yarn test:unit  (node --test; Node >= 22.18 strips the TypeScript types itself)
import {test, describe} from 'node:test';
import assert from 'node:assert/strict';
import {selectBanedagbokaSource, unavailableClient} from './external-matches-source.ts';
import {answerExternalMatches} from './external-matches-handler.ts';
import {createNifVenueMatchesClient, resolveNifConfig} from './nif-venue-matches.ts';

describe('selectBanedagbokaSource', () => {
	test('the default is handball: unset or empty', () => {
		assert.equal(selectBanedagbokaSource(undefined), 'handball');
		assert.equal(selectBanedagbokaSource(''), 'handball');
		assert.equal(selectBanedagbokaSource('   '), 'handball');
	});
	test('handball and nif, ignoring case and surrounding space', () => {
		assert.equal(selectBanedagbokaSource('handball'), 'handball');
		assert.equal(selectBanedagbokaSource(' Handball '), 'handball');
		assert.equal(selectBanedagbokaSource('nif'), 'nif');
		assert.equal(selectBanedagbokaSource('NIF\n'), 'nif');
	});
	test('anything else selects no source, never handball', () => {
		for (const value of ['ajaxdata', 'handball.no', 'nif,handball', 'n if', '0', 'true']) {
			assert.equal(selectBanedagbokaSource(value), null, value);
		}
	});
});

const deps = (client, overrides = {}) => ({
	disabled: false,
	parseQuery: () => ({buildingId: 10, weeks: ['2030-01-07', '2030-01-14']}),
	linkedVenues: async () => new Map([[33848, [{id: 638, court: null}]]]),
	upstreamOrigin: () => 'unconfigured:',
	client,
	warn: () => assert.fail('the handler must not warn per request'),
	courtFilterStates: new Map(),
	...overrides,
});

describe('a source that cannot run, through the route handler', () => {
	test('every linked venue is unavailable, with empty weeks and no per-request warning', async () => {
		assert.deepEqual(await answerExternalMatches(deps(unavailableClient)), {
			httpStatus: 200,
			body: {status: 'unavailable', weeks: {'2030-01-07': [], '2030-01-14': []}},
		});
	});
	test('a building without a linked venue is still ok', async () => {
		const answer = await answerExternalMatches(deps(unavailableClient, {linkedVenues: async () => new Map()}));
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
			linkedVenues: async () => new Map([[33848, [{id: 638, court: 'eidsvåghallen'}, {id: 824, court: null}]]]),
			upstreamOrigin: () => 'https://data.nif.no',
		}));
		assert.deepEqual(answer.body.weeks['2030-01-07'].map(m => [m.id, m.resource_ids, m.home_team, m.home_team_full, m.away_team, m.away_team_full]), [
			['bdb-7', [638, 824], 'Gøy HK 7 KSr 7', 'Gøy HK 7 - KSr 7', 'Vadmyra KSr 1', 'Vadmyra - KSr 1'],
			['bdb-8', [824], 'A - B IL', undefined, 'Åsane G09 1', 'Åsane - G09 1'],
		]);
	});
});
