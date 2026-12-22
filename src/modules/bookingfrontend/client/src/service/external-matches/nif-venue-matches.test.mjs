// Unit tests for the NIF venue-matches source (part of GH issue 1583).
// Run: yarn test:unit  (node --test; Node >= 22.18 strips the TypeScript types itself)
//
// The stubs follow NIF's documented contract, as no credential exists yet:
// - data.nif.no/swagger/v1/swagger.json, GET /api/v1/venues/ScheduledMatches (ScheduledMatches.GetMatchesByVenue):
//   VenueId / VenueUnitId query parameters, 200 with an array of MatchesByVenue, or 204 No Content;
// - DDTII 335577089 (v19): client credentials, the id and secret as a Basic auth header, the parameters posted.
import {test, describe, before, after} from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';
import {readFileSync} from 'node:fs';
import {
	parseHhmm,
	nifTeamDisplayName,
	parseNifMatchRow,
	parseVenueResponse,
	buildVenueMatchesUrl,
	resolveNifConfig,
	nifCooldownMs,
	createNifTokenProvider,
	createNifVenueMatchesClient,
	createNifClientFromConfig,
	NifUpstreamError,
	NIF_ENVIRONMENTS,
	NIF_VENUE_MATCHES_PATHS,
	NIF_DEFAULT_SCOPE,
	NIF_CACHE_TTL_MS,
	LAST_GOOD_MAX_AGE_MS,
	NIF_CLIENT_ID,
	NIF_CLIENT_ID_IGNORED_LINE,
	ignoredClientIdLogLine,
} from './nif-venue-matches.ts';

/** For the token provider's own tests: it takes any id. The route's id is the built-in NIF_CLIENT_ID. */
const CLIENT_ID = 'pe-client-id-7f3a';
const CLIENT_SECRET = 's3cr3t:with/odd+chars';
const PATH = '/api/v1/venues/ScheduledMatches';
/** Monday 2026-11-30, 08:00 in Oslo: the current week in the client tests. */
const T0 = Date.parse('2026-11-30T08:00:00+01:00');

/** A MatchesByVenue row with every field the swagger lists, and a person in the free-text comment. */
const row = (overrides = {}) => ({
	venueId: 1234,
	venueNo: 'A-1',
	venueName: 'Eidsvåghallen',
	venueShortName: 'Eidsvåg',
	latitude: 60.43,
	longitude: 5.33,
	venueUnitId: 33848,
	venueUnitNo: 'U-1',
	venueUnitName: 'Eidsvåghallen',
	activityAreaId: 77,
	activityAreaNo: '1',
	activityAreaName: 'Eidsvåghallen - Kortbane',
	activyAreaComment: 'Nøkkel hos Kari Nordmann, tlf 99999999',
	activityId: 210,
	awayteam: 'Borte',
	awayTeamOrgId: 555,
	hometeam: 'Heim',
	homeTeamOrgId: 444,
	matchDate: '2026-12-03T00:00:00',
	matchStartTime: 2030,
	matchEndTime: 2140,
	matchId: 8382053,
	tournamentId: 999,
	tournamentName: '5. Divisjon Kvinner - 01',
	arrOrgId: 1,
	admOrgId: '2',
	...overrides,
});

/** The environment resolveNifConfig reads: no NIF_CLIENT_ID, as that variable is no longer read. */
const env = (overrides = {}) => ({NIF_CLIENT_SECRET: CLIENT_SECRET, ...overrides});
/** What the test server had, the id with a lower-case k, and other values a server may still set. */
const STALE_CLIENT_IDS = [['Aktivkommune', 'Aktivkommune'], ['empty', ''], ['blank', '   '], ['unset', undefined], ['another id', 'someone-else'], ['not a usable credential', 'bad\nid']];
/** The env with NIF_CLIENT_ID as given; `undefined` leaves the variable out altogether. */
const envWithClientId = (value, overrides = {}) => value === undefined ? env(overrides) : env({NIF_CLIENT_ID: value, ...overrides});

describe('parseHhmm', () => {
	for (const [value, expected] of [[1420, {hour: 14, minute: 20}], [930, {hour: 9, minute: 30}], [0, {hour: 0, minute: 0}], [2359, {hour: 23, minute: 59}], ['1420', {hour: 14, minute: 20}], [' 45 ', {hour: 0, minute: 45}]]) {
		test(`${JSON.stringify(value)} → ${expected.hour}:${expected.minute}`, () => assert.deepEqual(parseHhmm(value), expected));
	}
	for (const value of [2400, 1260, 2399, -1, 14.5, '14:20', '12345', '', null, undefined, NaN, {}]) {
		test(`${JSON.stringify(value)} is not a time`, () => assert.equal(parseHhmm(value), null));
	}
});

describe('parseNifMatchRow: Oslo time from matchDate + HHMM', () => {
	test('a winter match gets +01:00', () => {
		const m = parseNifMatchRow(row());
		assert.equal(m.from_, '2026-12-03T20:30:00+01:00');
		assert.equal(m.to_, '2026-12-03T21:40:00+01:00');
	});

	test('the documented example times 1420/1525 on 2024-01-13', () => {
		const m = parseNifMatchRow(row({matchDate: '2024-01-13T00:00:00', matchStartTime: 1420, matchEndTime: 1525}));
		assert.equal(m.from_, '2024-01-13T14:20:00+01:00');
		assert.equal(m.to_, '2024-01-13T15:25:00+01:00');
	});

	test('last Sunday of March (DST starts 2027-03-28): +01:00 on the Saturday, +02:00 on the Sunday', () => {
		const saturday = parseNifMatchRow(row({matchDate: '2027-03-27T00:00:00', matchStartTime: 1800, matchEndTime: 1930}));
		const sunday = parseNifMatchRow(row({matchDate: '2027-03-28T00:00:00', matchStartTime: 1800, matchEndTime: 1930}));
		assert.equal(saturday.from_, '2027-03-27T18:00:00+01:00');
		assert.equal(sunday.from_, '2027-03-28T18:00:00+02:00');
		assert.equal(sunday.to_, '2027-03-28T19:30:00+02:00');
	});

	test('last Sunday of October (DST ends 2026-10-25): +02:00 on the Saturday, +01:00 on the Sunday', () => {
		const saturday = parseNifMatchRow(row({matchDate: '2026-10-24T00:00:00', matchStartTime: 1800, matchEndTime: 1930}));
		const sunday = parseNifMatchRow(row({matchDate: '2026-10-25T00:00:00', matchStartTime: 1800, matchEndTime: 1930}));
		assert.equal(saturday.from_, '2026-10-24T18:00:00+02:00');
		assert.equal(sunday.from_, '2026-10-25T18:00:00+01:00');
		assert.equal(sunday.to_, '2026-10-25T19:30:00+01:00');
	});

	test('an end before the start is after midnight, on the next day', () => {
		const m = parseNifMatchRow(row({matchDate: '2026-12-05T00:00:00', matchStartTime: 2330, matchEndTime: 45}));
		assert.equal(m.from_, '2026-12-05T23:30:00+01:00');
		assert.equal(m.to_, '2026-12-06T00:45:00+01:00');
	});

	test('after midnight across the spring change: the real duration is 2 h', () => {
		const m = parseNifMatchRow(row({matchDate: '2027-03-27T00:00:00', matchStartTime: 2330, matchEndTime: 130}));
		assert.equal(m.to_, '2027-03-28T01:30:00+01:00');
		assert.equal(Date.parse(m.to_) - Date.parse(m.from_), 2 * 3600_000);
	});

	test('after midnight on the last day of a month and a year', () => {
		const m = parseNifMatchRow(row({matchDate: '2026-12-31T00:00:00', matchStartTime: 2300, matchEndTime: 100}));
		assert.equal(m.to_, '2027-01-01T01:00:00+01:00');
	});

	test('a date-time with a time part: only the date is read', () => {
		assert.equal(parseNifMatchRow(row({matchDate: '2026-12-03T13:00:00'})).from_, '2026-12-03T20:30:00+01:00');
	});
});

describe('parseNifMatchRow: rows that are dropped', () => {
	for (const [field, value] of [
		['matchStartTime', null], ['matchStartTime', 2400], ['matchStartTime', '20:30'], ['matchStartTime', undefined],
		['matchEndTime', null], ['matchEndTime', 1260], ['matchEndTime', undefined],
		['matchDate', '2026-02-30T00:00:00'], ['matchDate', '03.12.2026'], ['matchDate', ''], ['matchDate', null],
		['hometeam', '  '], ['hometeam', null], ['awayteam', ''],
		['matchId', 0], ['matchId', -1], ['matchId', 1.5], ['matchId', 'x'], ['matchId', null],
	]) {
		test(`${field} = ${JSON.stringify(value)}`, () => assert.equal(parseNifMatchRow(row({[field]: value})), null));
	}
	test('a zero-length match', () => assert.equal(parseNifMatchRow(row({matchStartTime: 2000, matchEndTime: 2000})), null));
	test('not an object', () => {
		assert.equal(parseNifMatchRow(null), null);
		assert.equal(parseNifMatchRow('row'), null);
		assert.equal(parseNifMatchRow(7), null);
	});
	test('the handball.no field names are not read', () => {
		const ajax = {matchId: 1, matchDate: '2026-12-03T00:00:00', detailedTime: '20:30-21:40', homeTeamName: 'Heim', awayTeamName: 'Borte'};
		assert.equal(parseNifMatchRow(ajax), null);
	});
});

describe('parseNifMatchRow: the output is the same allow-list as handball.no', () => {
	test('only the match fields pass; the comment, organisation ids and position never do', () => {
		const m = parseNifMatchRow(row());
		assert.deepEqual(Object.keys(m).sort(), ['away_team', 'from_', 'home_team', 'matchId', 'place_name', 'startMillis', 'to_', 'tournament']);
		const json = JSON.stringify(m);
		for (const leak of ['Kari', '99999999', '60.43', '555', '444', 'Eidsvåg"']) {
			assert.ok(!json.includes(leak), `leaked ${leak}`);
		}
	});
	test('person fields the contract may grow are never passed on', () => {
		const m = parseNifMatchRow(row({referees: [{name: 'A Person'}], contactPerson: 'B Person', email: 'x@example.invalid'}));
		assert.ok(!JSON.stringify(m).includes('Person'));
		assert.ok(!JSON.stringify(m).includes('example.invalid'));
	});
	test('activityAreaName is the place; teams and tournament are kept', () => {
		const m = parseNifMatchRow(row());
		assert.equal(m.place_name, 'Eidsvåghallen - Kortbane');
		assert.equal(m.home_team, 'Heim');
		assert.equal(m.away_team, 'Borte');
		assert.equal(m.tournament, '5. Divisjon Kvinner - 01');
		assert.equal(m.matchId, 8382053);
	});
	test('a missing place or tournament is an empty string, not a dropped match', () => {
		const m = parseNifMatchRow(row({activityAreaName: null, tournamentName: undefined}));
		assert.equal(m.place_name, '');
		assert.equal(m.tournament, '');
	});
});

describe('nifTeamDisplayName: the « - » before NIF\'s class suffix goes, the class code and the team number stay', () => {
	// Each measured class code (venue 33848, 2026-12-16), and team names with a number of their own.
	for (const [name, expected] of [
		['Gøy HK 7 - KSr 7', 'Gøy HK 7 KSr 7'], ['Os 3 - KS- 3', 'Os 3 KS- 3'], ['Eidsvåg Idrettslag - MSr 1', 'Eidsvåg Idrettslag MSr 1'],
		['Tertnes - MS- 1', 'Tertnes MS- 1'], ['Askøy - G07 3', 'Askøy G07 3'], ['Søreide 2 - G08 2', 'Søreide 2 G08 2'],
		['Åsane - G09 1', 'Åsane G09 1'], ['Sædalen - J08 2', 'Sædalen J08 2'], ['Eidsvåg - J11 1', 'Eidsvåg J11 1'],
		['Bønes - J12 1', 'Bønes J12 1'], ['Askøy 2 - J13 5', 'Askøy 2 J13 5'], ['Bjarg IL - J20 2', 'Bjarg IL J20 2'],
		['Viking TIF 4 - MSr 4', 'Viking TIF 4 MSr 4'], ['Lag - G09 12', 'Lag G09 12'],
	]) {
		test(`${name} → ${expected}`, () => assert.equal(nifTeamDisplayName(name), expected));
	}
	test('one club\'s teams 1, 2 and 3 of a class stay apart', () => {
		const shown = ['Bergensdalen Idrettslag - J08 1', 'Bergensdalen Idrettslag - J08 2', 'Bergensdalen Idrettslag - J08 3'].map(nifTeamDisplayName);
		assert.deepEqual(shown, ['Bergensdalen Idrettslag J08 1', 'Bergensdalen Idrettslag J08 2', 'Bergensdalen Idrettslag J08 3']);
	});
	test('one club\'s team 1 in two classes stays apart: G08 1 is not J08 1', () => {
		assert.equal(nifTeamDisplayName('Bergensdalen Idrettslag - G08 1'), 'Bergensdalen Idrettslag G08 1');
		assert.equal(nifTeamDisplayName('Bergensdalen Idrettslag - J08 1'), 'Bergensdalen Idrettslag J08 1');
	});
	test('a club part with a number of its own keeps the team number too: Bjarg 2 (team 3) is not Bjarg (team 2)', () => {
		assert.equal(nifTeamDisplayName('Bjarg 2 - G07 3'), 'Bjarg 2 G07 3');
		assert.equal(nifTeamDisplayName('Bjarg - G07 2'), 'Bjarg G07 2');
	});
	// A name with « - » of its own, or a suffix of another shape or in another place, is left as it is.
	for (const name of [
		'A - B IL', 'Gøy - HK', 'Lag - G09 1 Rød', 'Lag - G09 1 - Rød', 'Lag - G091', 'Lag - g09 1', 'Lag -G09 1', 'Lag - G9 1',
		'Lag - G09 100', 'Lag - X09 1', 'Lag - KS 1', 'Lag - KSx 1', 'Lag - Mini 1', '- G09 1', ' - G09 1', 'Heim',
	]) {
		test(`${name} is kept`, () => assert.equal(nifTeamDisplayName(name), name));
	}
	test('only the last suffix loses its « - »: a name that already ends in one keeps the first as it is', () => {
		assert.equal(nifTeamDisplayName('Lag - G09 1 - G09 2'), 'Lag - G09 1 G09 2');
		assert.equal(nifTeamDisplayName('A - B IL - G09 2'), 'A - B IL G09 2');
	});
});

describe('parseNifMatchRow: the team names', () => {
	test('lose the « - » before the class suffix, and keep the name NIF gives as the full name', () => {
		const m = parseNifMatchRow(row({hometeam: 'Gøy HK 7 - KSr 7', awayteam: 'Vadmyra - KSr 1'}));
		assert.equal(m.home_team, 'Gøy HK 7 KSr 7');
		assert.equal(m.away_team, 'Vadmyra KSr 1');
		assert.equal(m.home_team_full, 'Gøy HK 7 - KSr 7');
		assert.equal(m.away_team_full, 'Vadmyra - KSr 1');
	});
	test('a name without a suffix has no full name, and the other side keeps its own', () => {
		const m = parseNifMatchRow(row({hometeam: 'A - B IL', awayteam: 'Åsane 2 - G09 2'}));
		assert.equal(m.home_team, 'A - B IL');
		assert.equal('home_team_full' in m, false);
		assert.equal(m.away_team, 'Åsane 2 G09 2');
		assert.equal(m.away_team_full, 'Åsane 2 - G09 2');
	});
	test('the suffix is read after the whitespace is collapsed', () => {
		assert.equal(parseNifMatchRow(row({hometeam: ' Gøy HK 7  -  KSr\t7 '})).home_team, 'Gøy HK 7 KSr 7');
	});
	test('the allow-list grows by the two full names only', () => {
		const m = parseNifMatchRow(row({hometeam: 'Gøy HK 7 - KSr 7', awayteam: 'Vadmyra - KSr 1'}));
		assert.deepEqual(Object.keys(m).sort(), ['away_team', 'away_team_full', 'from_', 'home_team', 'home_team_full', 'matchId', 'place_name', 'startMillis', 'to_', 'tournament']);
	});
});

describe('knownCourts (NIF): the admin hint reads memory only', () => {
	test('nothing held: no names and no call; held: the venue answer\'s distinct non-empty courts', async () => {
		let clock = Date.parse('2026-12-01T12:00:00Z');
		let fetches = 0;
		const body = [row(), row({matchId: 2, activityAreaName: 'Eidsvåghallen - Mini 1'}), row({matchId: 3, activityAreaName: null})];
		const client = createNifVenueMatchesClient({
			path: '/api/v1/venues/ScheduledMatches',
			now: () => clock,
			log: () => {},
			tokens: {getToken: async () => 'tok', invalidate: () => {}},
			fetchImpl: async () => (fetches++, new Response(JSON.stringify(body))),
		});
		const ORIGIN = 'https://data.nif.no';
		assert.deepEqual(client.knownCourts(ORIGIN, 33848), []);
		assert.equal(fetches, 0);
		await client.getWeek(ORIGIN, 33848, '2026-11-30');
		assert.equal(fetches, 1);
		assert.deepEqual(client.knownCourts(ORIGIN, 33848), ['Eidsvåghallen - Kortbane', 'Eidsvåghallen - Mini 1']);
		assert.deepEqual(client.knownCourts(ORIGIN, 40000), []);
		assert.equal(fetches, 1, 'knownCourts never calls NIF');
		clock += LAST_GOOD_MAX_AGE_MS;
		assert.deepEqual(client.knownCourts(ORIGIN, 33848), [], 'past the last-good age');
	});
});

describe('courts (NIF): the courts of every match to come', () => {
	test('one call answers the courts and every week; after a failure, the last good courts until their max age', async () => {
		let clock = T0;
		let fetches = 0;
		let failing = false;
		const body = [
			row(),
			row({matchId: 2, activityAreaName: 'Eidsvåghallen - Mini 1', matchDate: '2027-03-06T00:00:00'}),
			row({matchId: 3}),
			row({matchId: 4, activityAreaName: null}),
		];
		const client = createNifVenueMatchesClient({
			path: PATH,
			now: () => clock,
			log: () => {},
			tokens: {getToken: async () => 'tok', invalidate: () => {}},
			fetchImpl: async () => (fetches++, failing ? new Response('oops', {status: 503}) : new Response(JSON.stringify(body))),
		});
		const ORIGIN = 'https://data.nif.no';
		const courts = ['Eidsvåghallen - Kortbane', 'Eidsvåghallen - Mini 1'];
		assert.deepEqual(await client.courts(ORIGIN, 33848), {state: 'ok', courts});
		assert.equal((await client.getWeek(ORIGIN, 33848, '2026-11-30')).matches.length, 3);
		clock = T0 + NIF_CACHE_TTL_MS - 1;
		assert.deepEqual(await client.courts(ORIGIN, 33848), {state: 'ok', courts});
		assert.equal(fetches, 1);

		failing = true;
		clock = T0 + NIF_CACHE_TTL_MS;
		assert.deepEqual(await client.courts(ORIGIN, 33848), {state: 'stale', courts});
		assert.deepEqual(await client.courts(ORIGIN, 33848), {state: 'stale', courts});
		assert.equal(fetches, 2, 'not asked again while the venue cools down');
		clock = T0 + LAST_GOOD_MAX_AGE_MS;
		assert.deepEqual(await client.courts(ORIGIN, 33848), {state: 'unavailable'});
	});
});

describe('parseVenueResponse', () => {
	const isSchema = e => e instanceof NifUpstreamError && e.reason === 'schema';
	test('deduplicated by matchId and sorted by start', () => {
		const body = [
			row({matchId: 2, matchDate: '2026-12-10T00:00:00'}),
			row({matchId: 1, matchDate: '2026-12-03T00:00:00'}),
			row({matchId: 1, matchDate: '2026-12-03T00:00:00'}),
			{garbage: true},
		];
		const {matches, unreadable} = parseVenueResponse(body);
		assert.deepEqual(matches.map(m => m.matchId), [1, 2]);
		assert.equal(unreadable, 1);
	});
	test('an empty array is a success with no match', () => assert.deepEqual(parseVenueResponse([]), {matches: [], unreadable: 0}));
	for (const body of [null, {}, {matches: []}, 'text', 7]) {
		test(`a body that is not an array throws bad_shape: ${JSON.stringify(body)}`, () => {
			assert.throws(() => parseVenueResponse(body), e => e instanceof NifUpstreamError && e.reason === 'bad_shape');
		});
	}
	test('a renamed field on every row throws schema', () => {
		assert.throws(() => parseVenueResponse([row({matchStartTime: undefined, startTime: '20:30'}), row({matchId: 2, matchStartTime: undefined})]), isSchema);
	});
	test('rows that are not objects throw schema', () => assert.throws(() => parseVenueResponse([null, 'x', 7]), isSchema));
	test('partly readable is a success with the readable rows, and the rest counted', () => {
		const {matches, unreadable} = parseVenueResponse([row(), row({matchId: 2, matchEndTime: null}), {garbage: true}]);
		assert.deepEqual(matches.map(m => m.matchId), [8382053]);
		assert.equal(unreadable, 2);
	});
});

describe('buildVenueMatchesUrl', () => {
	test('the path is the configured one and only the venue unit id varies', () => {
		const url = new URL(buildVenueMatchesUrl('https://data.nif.no', PATH, 33848));
		assert.equal(url.origin, 'https://data.nif.no');
		assert.equal(url.pathname, PATH);
		assert.deepEqual([...url.searchParams], [['VenueUnitId', '33848']]);
	});
	test('a path on the origin is ignored', () => {
		assert.equal(new URL(buildVenueMatchesUrl('http://127.0.0.1:9/evil/', PATH, 1)).pathname, PATH);
	});
});

describe('resolveNifConfig', () => {
	test('the defaults: production data host, its token endpoint, the method page path and scope, 900 s', () => {
		assert.deepEqual(resolveNifConfig(env(), 'production'), {config: {
			dataOrigin: 'https://data.nif.no',
			tokenUrl: 'https://id.nif.no/connect/token',
			path: '/api/v1/venues/ScheduledMatches',
			clientId: 'AktivKommune',
			clientSecret: CLIENT_SECRET,
			scope: 'data_venuematch_read',
			ttlMs: 900_000,
		}});
		assert.equal(NIF_DEFAULT_SCOPE, 'data_venuematch_read');
		assert.equal(NIF_CACHE_TTL_MS, 900_000);
	});

	test('the staging host gets the staging token endpoint', () => {
		for (const base of ['https://datadst.nif.no', 'https://datadst.nif.no/', ' https://datadst.nif.no ']) {
			const {config} = resolveNifConfig(env({NIF_DATA_BASE_URL: base}), 'production');
			assert.equal(config.dataOrigin, 'https://datadst.nif.no');
			assert.equal(config.tokenUrl, 'https://iddst.nif.no/connect/token');
		}
		assert.equal(resolveNifConfig(env({NIF_DATA_BASE_URL: 'https://data.nif.no/'}), 'production').config.tokenUrl, 'https://id.nif.no/connect/token');
	});

	test('the host allow-list has exactly the two NIF data hosts', () => {
		assert.deepEqual([...NIF_ENVIRONMENTS.keys()], ['https://data.nif.no', 'https://datadst.nif.no']);
	});

	for (const base of [
		'http://data.nif.no', 'https://data.nif.no.evil.example', 'https://evil.example', 'https://user:pw@data.nif.no',
		'https://data.nif.no/api', 'https://data.nif.no?x=1', 'https://DATA.nif.no', 'https://id.nif.no', 'data.nif.no',
		'https://data.nif.no:443', '__proto__', 'constructor',
	]) {
		test(`NIF_DATA_BASE_URL ${base} is refused, and the error does not repeat it`, () => {
			const result = resolveNifConfig(env({NIF_DATA_BASE_URL: base}), 'production');
			assert.match(result.error, /^NIF_DATA_BASE_URL is not one of https:\/\/data\.nif\.no, https:\/\/datadst\.nif\.no$/);
		});
	}

	test('a missing or unusable secret is an error that names the variable, never a value', () => {
		const cases = [
			[{NIF_CLIENT_SECRET: undefined}, /^NIF_CLIENT_SECRET /],
			[{NIF_CLIENT_SECRET: ''}, /^NIF_CLIENT_SECRET /],
			[{NIF_CLIENT_SECRET: 'bad\nsecret'}, /^NIF_CLIENT_SECRET /],
			[{NIF_CLIENT_SECRET: 'sécret'}, /^NIF_CLIENT_SECRET /],
			[{NIF_CLIENT_SECRET: 'x'.repeat(1025)}, /^NIF_CLIENT_SECRET /],
		];
		for (const [overrides, pattern] of cases) {
			const result = resolveNifConfig(env(overrides), 'production');
			assert.match(result.error, pattern);
			assert.ok(!result.error.includes(CLIENT_SECRET) && !result.error.includes('secret'));
		}
	});

	test('the secret is trimmed', () => {
		const {config} = resolveNifConfig(env({NIF_CLIENT_SECRET: `${CLIENT_SECRET} `}), 'production');
		assert.equal(config.clientSecret, CLIENT_SECRET);
	});

	test('the client id is built in: AktivKommune, as NIF issued it (NIF compares it case-sensitively)', () => {
		assert.equal(NIF_CLIENT_ID, 'AktivKommune');
	});

	for (const [label, value] of STALE_CLIENT_IDS) {
		test(`NIF_CLIENT_ID ${label} is not read: the config has the built-in id, and no error`, () => {
			const result = resolveNifConfig(envWithClientId(value), 'production');
			assert.deepEqual(Object.keys(result), ['config']);
			assert.equal(result.config.clientId, 'AktivKommune');
		});
	}

	test('resolveNifConfig never reads NIF_CLIENT_ID', () => {
		const read = new Set();
		const watched = new Proxy(env({NIF_CLIENT_ID: 'Aktivkommune'}), {get(target, name) {
			read.add(name);
			return target[name];
		}});
		assert.equal(resolveNifConfig(watched, 'production').config.clientId, 'AktivKommune');
		assert.ok(read.has('NIF_CLIENT_SECRET'), 'control: the proxy records what is read');
		assert.ok(!read.has('NIF_CLIENT_ID'));
	});

	test('whether the source can run depends on the secret, not on NIF_CLIENT_ID', () => {
		assert.match(resolveNifConfig({NIF_CLIENT_ID: 'AktivKommune'}, 'production').error, /^NIF_CLIENT_SECRET /);
		assert.deepEqual(Object.keys(resolveNifConfig({NIF_CLIENT_SECRET: CLIENT_SECRET}, 'production')), ['config']);
	});

	test('the path may be either documented path, and nothing else', () => {
		assert.deepEqual(NIF_VENUE_MATCHES_PATHS, ['/api/v1/venues/ScheduledMatches', '/api/v1/venues/shceduledmatches/ByVenue']);
		assert.equal(resolveNifConfig(env({NIF_VENUE_MATCHES_PATH: '/api/v1/venues/shceduledmatches/ByVenue'}), 'production').config.path, '/api/v1/venues/shceduledmatches/ByVenue');
		for (const path of ['/api/v1/ta/Match', 'https://evil.example/x', '/api/v1/venues/ScheduledMatches?x=1', '//evil.example/api']) {
			assert.match(resolveNifConfig(env({NIF_VENUE_MATCHES_PATH: path}), 'production').error, /^NIF_VENUE_MATCHES_PATH is not one of /);
		}
	});

	test('the scope is configurable, and must be scope names', () => {
		assert.equal(resolveNifConfig(env({NIF_SCOPE: 'data_venuematches_read'}), 'production').config.scope, 'data_venuematches_read');
		assert.equal(resolveNifConfig(env({NIF_SCOPE: 'a b'}), 'production').config.scope, 'a b');
		for (const scope of ['a"b', 'a\\b', 'a  b', 'a\nb', 'x'.repeat(1025)]) {
			assert.match(resolveNifConfig(env({NIF_SCOPE: scope}), 'production').error, /^NIF_SCOPE /);
		}
	});

	test('the TTL is whole seconds from 300 to 21600', () => {
		assert.equal(resolveNifConfig(env({NIF_CACHE_TTL_S: '300'}), 'production').config.ttlMs, 300_000);
		assert.equal(resolveNifConfig(env({NIF_CACHE_TTL_S: '21600'}), 'production').config.ttlMs, 21_600_000);
		for (const ttl of ['299', '21601', '900.5', '-900', 'abc', '1e3', '0']) {
			assert.match(resolveNifConfig(env({NIF_CACHE_TTL_S: ttl}), 'production').error, /^NIF_CACHE_TTL_S /, ttl);
		}
	});

	const SEAM = 'http://127.0.0.1:1234';

	test('under a development or test build the seam points data and token at a stub', () => {
		for (const nodeEnv of ['development', 'test']) {
			const {config} = resolveNifConfig(env({EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN: `${SEAM}/x`}), nodeEnv);
			assert.equal(config.dataOrigin, SEAM, nodeEnv);
			assert.equal(config.tokenUrl, `${SEAM}/connect/token`, nodeEnv);
		}
	});

	test('a production build never honours the test seam', () => {
		const {config} = resolveNifConfig(env({EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN: SEAM}), 'production');
		assert.equal(config.dataOrigin, 'https://data.nif.no');
		assert.equal(config.tokenUrl, 'https://id.nif.no/connect/token');
	});

	test('an unset NODE_ENV counts as production: data and token stay on NIF\'s hosts', () => {
		const {config} = resolveNifConfig(env({EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN: SEAM}), undefined);
		assert.equal(config.dataOrigin, 'https://data.nif.no');
		assert.equal(config.tokenUrl, 'https://id.nif.no/connect/token');
	});

	test('any NODE_ENV other than development or test counts as production', () => {
		for (const nodeEnv of ['', 'staging', 'prod', 'Development', ' development']) {
			const {config} = resolveNifConfig(env({EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN: SEAM}), nodeEnv);
			assert.equal(config.tokenUrl, 'https://id.nif.no/connect/token', JSON.stringify(nodeEnv));
			assert.equal(config.dataOrigin, 'https://data.nif.no', JSON.stringify(nodeEnv));
		}
	});

	// nif pre-enable item 5: the seam follows the build, never the launcher's environment. `next start` keeps a
	// NODE_ENV=development exported at run time (fact 64519); the build's value comes in as the second argument.
	test('a production build ignores the seam even when the run-time environment says development', () => {
		const runtime = env({NODE_ENV: 'development', EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN: SEAM});
		const {config} = resolveNifConfig(runtime, 'production');
		assert.equal(config.dataOrigin, 'https://data.nif.no');
		assert.equal(config.tokenUrl, 'https://id.nif.no/connect/token');
	});

	test('a development build follows the seam even when the run-time environment says production', () => {
		const runtime = env({NODE_ENV: 'production', EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN: SEAM});
		assert.equal(resolveNifConfig(runtime, 'development').config.dataOrigin, SEAM);
	});

	test('an unusable seam is an error, never a fall-through to NIF', () => {
		for (const seam of ['not a url', 'file:///etc/passwd']) {
			assert.match(resolveNifConfig(env({EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN: seam}), 'development').error, /^EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN /);
		}
	});

	test('the route passes the build\'s NODE_ENV: the literal process.env.NODE_ENV that Next inlines', () => {
		const source = readFileSync(new URL('./route-upstream.ts', import.meta.url), 'utf8');
		const calls = [...source.matchAll(/resolveNifConfig\(([^)]*)\)/g)].map(m => m[1].replace(/\s+/g, ' ').trim());
		assert.deepEqual(calls, ['process.env, process.env.NODE_ENV']);
	});
});

describe('ignoredClientIdLogLine: one info line when NIF_CLIENT_ID is still set', () => {
	test('the line', () => {
		assert.equal(NIF_CLIENT_ID_IGNORED_LINE, '[external-matches] NIF_CLIENT_ID is no longer read; the client id is built in');
	});
	for (const value of ['Aktivkommune', 'AktivKommune', 'someone-else', ' padded-id ', 'bad\nid']) {
		test(`set to ${JSON.stringify(value)}: the line, which never repeats the value`, () => {
			const line = ignoredClientIdLogLine({NIF_CLIENT_ID: value});
			assert.equal(line, NIF_CLIENT_ID_IGNORED_LINE);
			assert.ok(!line.includes(value.trim()), 'the value is not in the line');
		});
	}
	for (const [label, nifEnv] of [['unset', {}], ['undefined', {NIF_CLIENT_ID: undefined}], ['empty', {NIF_CLIENT_ID: ''}], ['blank', {NIF_CLIENT_ID: ' \n'}]]) {
		test(`${label}: no line`, () => assert.equal(ignoredClientIdLogLine(nifEnv), null));
	}
});

describe('nifCooldownMs', () => {
	for (const [failures, ms] of [[0, 0], [1, 30_000], [2, 60_000], [3, 120_000], [4, 240_000], [5, 480_000], [6, 900_000], [7, 900_000], [1_000, 900_000]]) {
		test(`${failures} failures → ${ms} ms with a 900 s cap`, () => assert.equal(nifCooldownMs(failures, 30_000, 900_000), ms));
	}
});

/** A stub NIF: the token endpoint and the data host on one port, each with its own mode. */
describe('against a stub NIF', () => {
	let server;
	let origin;
	let tokenMode = 'ok';
	let dataMode = 'ok';
	let tokenHits = [];
	let dataHits = [];
	let active = 0;
	let maxActive = 0;
	let tokenSerial = 0;
	let expiresIn = 3600;

	/** The stub's venue answer: four matches over three weeks from T0 (2 is a Sunday match past midnight). */
	const venueRows = () => [
		row({matchId: 1, matchDate: '2026-11-30T00:00:00', matchStartTime: 1900, matchEndTime: 2000}),
		row({matchId: 2, matchDate: '2026-12-06T00:00:00', matchStartTime: 2300, matchEndTime: 30}),
		row({matchId: 3, matchDate: '2026-12-07T00:00:00', matchStartTime: 30, matchEndTime: 130}),
		row({matchId: 4, matchDate: '2026-12-16T00:00:00'}),
	];

	before(async () => {
		server = http.createServer((req, res) => {
			let body = '';
			req.on('data', chunk => { body += chunk; });
			req.on('end', () => {
				const done = (status, payload, type = 'application/json') => {
					if (res.destroyed) {
						return;
					}
					res.writeHead(status, payload === null ? {} : {'Content-Type': type});
					res.end(payload ?? undefined);
				};
				if (req.url === '/connect/token') {
					tokenHits.push({method: req.method, headers: req.headers, body});
					switch (tokenMode) {
						case 'ok':
							return done(200, JSON.stringify({access_token: `tok-${++tokenSerial}`, expires_in: expiresIn, token_type: 'Bearer', scope: 'data_venuematch_read'}));
						case 'no-expiry':
							return done(200, JSON.stringify({access_token: `tok-${++tokenSerial}`, token_type: 'Bearer'}));
						case 'invalid_client':
							// Some servers echo the request: the body must never reach a log line.
							return done(400, JSON.stringify({error: 'invalid_client', error_description: `client ${CLIENT_ID} secret ${CLIENT_SECRET}`}));
						case 'invalid_scope':
							return done(400, JSON.stringify({error: 'invalid_scope'}));
						case 'odd_code':
							return done(400, JSON.stringify({error: `oops ${CLIENT_ID}`}));
						case '500':
							return done(500, `<html>${CLIENT_SECRET}</html>`, 'text/html');
						case 'no-token':
							return done(200, JSON.stringify({token_type: 'Bearer', expires_in: 3600}));
						case 'mac':
							return done(200, JSON.stringify({access_token: 'abc', token_type: 'mac', expires_in: 3600}));
						case 'header-injection':
							return done(200, JSON.stringify({access_token: 'abc\r\nX-Evil: 1', expires_in: 3600}));
						case 'not-json':
							return done(200, 'not json');
					}
				}
				const url = new URL(req.url, 'http://x');
				dataHits.push({method: req.method, url: req.url, path: url.pathname, venue: url.searchParams.get('VenueUnitId'), headers: req.headers});
				active++;
				maxActive = Math.max(maxActive, active);
				res.on('close', () => active--);
				switch (dataMode) {
					case 'ok':
						return setTimeout(() => done(200, JSON.stringify(venueRows())), 20);
					case '204':
						return done(204, null);
					case '[]':
						return done(200, '[]');
					case '401':
						return done(401, null);
					case '403':
						return done(403, null);
					case '404':
						return done(404, '{"title":"Not Found"}', 'application/problem+json');
					case '500':
						return done(500, 'oops', 'text/plain');
					case 'garbage':
						return done(200, '<html>not json');
					case 'object':
						return done(200, JSON.stringify({matches: venueRows()}));
					case 'drift':
						return done(200, JSON.stringify(venueRows().map(r => ({...r, matchStartTime: undefined, startTime: '19:00'}))));
					case 'too-large':
						return done(200, `[${'"x",'.repeat(500_001)}"x"]`);
					case 'slow':
						return setTimeout(() => done(200, '[]'), 600);
				}
			});
		});
		await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
		origin = `http://127.0.0.1:${server.address().port}`;
	});
	after(() => new Promise(resolve => server.close(resolve)));

	const reset = ({token = 'ok', data = 'ok', expires = 3600} = {}) => {
		tokenMode = token;
		dataMode = data;
		expiresIn = expires;
		tokenHits = [];
		dataHits = [];
		maxActive = 0;
	};
	const quiet = () => {};
	const tokenProvider = (options = {}) => createNifTokenProvider({
		tokenUrl: `${origin}/connect/token`,
		clientId: CLIENT_ID,
		clientSecret: CLIENT_SECRET,
		scope: NIF_DEFAULT_SCOPE,
		log: quiet,
		...options,
	});
	/** A venue client with its own token provider on the same clock and log. */
	const venueClient = ({now, log = quiet, path = PATH, ...options} = {}) => createNifVenueMatchesClient({
		path,
		now,
		log,
		tokens: tokenProvider({now, log}),
		...options,
	});
	const weeksFrom = (first, count) =>
		Array.from({length: count}, (_, i) => new Date(Date.parse(`${first}T00:00:00Z`) + i * 7 * 86_400_000).toISOString().slice(0, 10));
	const ids = result => result.matches.map(m => m.matchId);

	describe('the token', () => {
		test('is requested by POST with the id and secret as Basic auth, and the grant and scope in the form', async () => {
			reset();
			assert.equal(await tokenProvider().getToken(), 'tok-' + tokenSerial);
			assert.equal(tokenHits.length, 1);
			const {method, headers, body} = tokenHits[0];
			assert.equal(method, 'POST');
			assert.equal(headers['content-type'], 'application/x-www-form-urlencoded');
			assert.equal(headers.authorization, `Basic ${Buffer.from(`${encodeURIComponent(CLIENT_ID)}:${encodeURIComponent(CLIENT_SECRET)}`).toString('base64')}`);
			assert.deepEqual(Object.fromEntries(new URLSearchParams(body)), {grant_type: 'client_credentials', scope: 'data_venuematch_read'});
			assert.ok(!body.includes(CLIENT_SECRET) && !body.includes(encodeURIComponent(CLIENT_SECRET)), 'the secret is not in the body');
		});

		test('is kept until 60 s before it expires, then renewed', async () => {
			reset({expires: 3600});
			let clock = T0;
			const tokens = tokenProvider({now: () => clock});
			const first = await tokens.getToken();
			clock = T0 + 3_540_000 - 1;
			assert.equal(await tokens.getToken(), first);
			assert.equal(tokenHits.length, 1);
			clock = T0 + 3_540_000;
			assert.notEqual(await tokens.getToken(), first);
			assert.equal(tokenHits.length, 2);
		});

		test('a short-lived token is renewed at half its lifetime', async () => {
			reset({expires: 60});
			let clock = T0;
			const tokens = tokenProvider({now: () => clock});
			await tokens.getToken();
			clock = T0 + 29_999;
			await tokens.getToken();
			assert.equal(tokenHits.length, 1);
			clock = T0 + 30_000;
			await tokens.getToken();
			assert.equal(tokenHits.length, 2);
		});

		test('an answer without expires_in is kept for 300 s less the margin', async () => {
			reset({token: 'no-expiry'});
			let clock = T0;
			const lines = [];
			const tokens = tokenProvider({now: () => clock, log: line => lines.push(line)});
			await tokens.getToken();
			clock = T0 + 239_999;
			await tokens.getToken();
			assert.equal(tokenHits.length, 1);
			clock = T0 + 240_000;
			await tokens.getToken();
			assert.equal(tokenHits.length, 2);
			assert.match(lines[0], /nif token result=ok expires_in_s=300$/);
		});

		test('one refresh in flight is shared by every caller', async () => {
			reset();
			const tokens = tokenProvider();
			const got = await Promise.all([1, 2, 3, 4, 5].map(() => tokens.getToken()));
			assert.equal(tokenHits.length, 1);
			assert.equal(new Set(got).size, 1);
		});

		for (const [mode, reason] of [
			['invalid_client', 'token_invalid_client'], ['invalid_scope', 'token_invalid_scope'], ['odd_code', 'token_http_400'],
			['500', 'token_http_500'], ['no-token', 'token_bad_shape'], ['mac', 'token_bad_shape'],
			['header-injection', 'token_bad_shape'], ['not-json', 'token_bad_shape'],
		]) {
			test(`${mode}: rejects with ${reason}, logged once, and no call inside the cooldown`, async () => {
				reset({token: mode});
				let clock = T0;
				const lines = [];
				const tokens = tokenProvider({now: () => clock, log: line => lines.push(line)});
				for (let i = 0; i < 3; i++) {
					await assert.rejects(tokens.getToken(), e => e instanceof NifUpstreamError && e.reason === reason);
					clock += 10_000;
				}
				assert.equal(tokenHits.length, 1);
				assert.deepEqual(lines, [`[external-matches] nif token result=error reason=${reason} failures=1 cooldown_s=30`]);
			});
		}

		test('the cooldown grows to the cap, and a success says it recovered', async () => {
			reset({token: 'invalid_client'});
			let clock = T0;
			const lines = [];
			const tokens = tokenProvider({now: () => clock, log: line => lines.push(line), maxCooldownMs: 120_000});
			await assert.rejects(tokens.getToken());
			for (const cooldown of [30_000, 60_000, 120_000, 120_000]) {
				clock += cooldown - 1;
				await assert.rejects(tokens.getToken());
				const before = tokenHits.length;
				clock += 1;
				await assert.rejects(tokens.getToken());
				assert.equal(tokenHits.length, before + 1, `one call when the ${cooldown / 1000} s cooldown ends`);
			}
			assert.deepEqual(lines.map(line => line.match(/cooldown_s=(\d+)$/)[1]), ['30', '60', '120', '120', '120']);

			tokenMode = 'ok';
			clock += 120_000;
			await tokens.getToken();
			assert.match(lines.at(-2), /nif token recovered after failures=5$/);
			assert.match(lines.at(-1), /nif token result=ok expires_in_s=3600$/);
		});

		test('invalidate drops only the token it names', async () => {
			reset();
			const tokens = tokenProvider();
			const first = await tokens.getToken();
			tokens.invalidate('some-other-token');
			assert.equal(await tokens.getToken(), first);
			assert.equal(tokenHits.length, 1);
			tokens.invalidate(first);
			assert.notEqual(await tokens.getToken(), first);
			assert.equal(tokenHits.length, 2);
		});

		test('an unreachable token endpoint is token_network', async () => {
			const tokens = createNifTokenProvider({tokenUrl: 'http://127.0.0.1:1/connect/token', clientId: CLIENT_ID, clientSecret: CLIENT_SECRET, scope: 's', log: quiet});
			await assert.rejects(tokens.getToken(), e => e.reason === 'token_network');
		});
	});

	describe('the venue client', () => {
		test('one upstream call per venue answers every week, each cut to its own matches', async () => {
			reset();
			const client = venueClient({now: () => T0});
			const [w0, w1, w2, w3] = weeksFrom('2026-11-30', 4);
			const answers = await Promise.all([w0, w1, w2, w3].map(week => client.getWeek(origin, 33848, week)));
			assert.equal(dataHits.length, 1);
			assert.equal(tokenHits.length, 1);
			assert.deepEqual(answers.map(answer => answer.state), ['ok', 'ok', 'ok', 'ok']);
			assert.deepEqual(answers.map(ids), [[1, 2], [3], [4], []]);
			assert.equal(answers[0].matches[1].to_, '2026-12-07T00:30:00+01:00', 'a Sunday match past midnight stays in its week');
			assert.equal(client.cacheSize(), 1, 'one entry per venue');
		});

		test('the request carries the path, the venue unit id, the bearer token, and no cookie', async () => {
			reset();
			await venueClient({now: () => T0}).getWeek(origin, 33848, '2026-11-30');
			const {method, url, headers} = dataHits[0];
			assert.equal(method, 'GET');
			assert.equal(url, '/api/v1/venues/ScheduledMatches?VenueUnitId=33848');
			assert.equal(headers.authorization, `Bearer tok-${tokenSerial}`);
			assert.equal(headers.accept, 'application/json');
			assert.equal(headers.cookie, undefined);
			assert.equal(headers['x-requested-with'], undefined);
		});

		test('the configured path is the one called', async () => {
			reset();
			await venueClient({now: () => T0, path: '/api/v1/venues/shceduledmatches/ByVenue'}).getWeek(origin, 33848, '2026-11-30');
			assert.equal(dataHits[0].path, '/api/v1/venues/shceduledmatches/ByVenue');
		});

		test('a week that has ended is empty and asks nothing; the current week is asked', async () => {
			reset();
			const client = venueClient({now: () => T0});
			assert.deepEqual(await client.getWeek(origin, 33848, '2026-11-23'), {state: 'ok', matches: []});
			assert.deepEqual(await client.getWeek(origin, 33848, '2025-06-02'), {state: 'ok', matches: []});
			assert.equal(dataHits.length + tokenHits.length, 0);
			assert.deepEqual(ids(await client.getWeek(origin, 33848, '2026-11-30')), [1, 2]);
			assert.equal(dataHits.length, 1);
		});

		test('a week is past only once it has fully ended', async () => {
			reset();
			const weekEnd = Date.parse('2026-12-07T00:00:00+01:00');
			let clock = weekEnd - 1;
			const client = venueClient({now: () => clock});
			assert.equal((await client.getWeek(origin, 33848, '2026-11-30')).state, 'ok');
			assert.equal(dataHits.length, 1);
			clock = weekEnd;
			const before = dataHits.length;
			assert.deepEqual(await client.getWeek(origin, 33848, '2026-11-30'), {state: 'ok', matches: []});
			assert.equal(dataHits.length, before);
		});

		test('a success is kept for 900 s by default and refetched after it', async () => {
			reset();
			let clock = T0;
			const client = venueClient({now: () => clock});
			await client.getWeek(origin, 33848, '2026-11-30');
			clock = T0 + 899_999;
			await client.getWeek(origin, 33848, '2026-12-07');
			assert.equal(dataHits.length, 1, 'no upstream call inside 900 s, for any week');
			clock = T0 + 900_000;
			await client.getWeek(origin, 33848, '2026-11-30');
			assert.equal(dataHits.length, 2);
			assert.equal(tokenHits.length, 1, 'the token is still valid');
		});

		test('a configured TTL is honoured', async () => {
			reset();
			let clock = T0;
			const client = venueClient({now: () => clock, ttlMs: 300_000});
			await client.getWeek(origin, 33848, '2026-11-30');
			clock = T0 + 300_000;
			await client.getWeek(origin, 33848, '2026-11-30');
			assert.equal(dataHits.length, 2);
		});

		test('204 and an empty array are a success with no match', async () => {
			for (const mode of ['204', '[]']) {
				reset({data: mode});
				const lines = [];
				const client = venueClient({now: () => T0, log: line => lines.push(line)});
				assert.deepEqual(await client.getWeek(origin, 33848, '2026-11-30'), {state: 'ok', matches: []});
				assert.equal(client.cacheSize(), 1);
				assert.match(lines.at(-1), /nif venue=33848 result=ok upcoming=0 unreadable=0 ms=\d+$/);
			}
		});

		for (const [mode, reason] of [['500', 'http_500'], ['404', 'http_404'], ['403', 'http_403'], ['garbage', 'invalid_json'], ['object', 'bad_shape'], ['drift', 'schema'], ['too-large', 'too_large']]) {
			test(`${mode}: unavailable, logged once as ${reason}, nothing stored, no second call inside the cooldown`, async () => {
				reset({data: mode});
				const lines = [];
				const client = venueClient({now: () => T0, log: line => lines.push(line)});
				for (const week of weeksFrom('2026-11-30', 3)) {
					assert.deepEqual(await client.getWeek(origin, 33848, week), {state: 'unavailable'});
				}
				assert.equal(dataHits.length, 1);
				assert.equal(client.cacheSize(), 0);
				const venueLines = lines.filter(line => line.includes('nif venue='));
				assert.deepEqual(venueLines, [`[external-matches] nif venue=33848 result=error reason=${reason} failures=1 cooldown_s=30`]);
			});
		}

		test('a slow upstream times out', async () => {
			reset({data: 'slow'});
			const lines = [];
			const client = venueClient({timeoutMs: 100, log: line => lines.push(line)});
			const started = Date.now();
			assert.deepEqual(await client.getWeek(origin, 33848, '2030-01-07'), {state: 'unavailable'});
			assert.ok(Date.now() - started < 550);
			assert.match(lines.at(-1), /reason=timeout /);
		});

		test('an unreachable data host is a network failure', async () => {
			const lines = [];
			const client = createNifVenueMatchesClient({path: PATH, log: line => lines.push(line), tokens: {getToken: async () => 'tok', invalidate: () => {}}});
			assert.deepEqual(await client.getWeek('http://127.0.0.1:1', 1, '2030-01-07'), {state: 'unavailable'});
			assert.match(lines[0], /reason=network /);
		});

		test('missing or refused credentials: unavailable, the data host is never asked', async () => {
			reset({token: 'invalid_client'});
			let clock = T0;
			const lines = [];
			const client = venueClient({now: () => clock, log: line => lines.push(line)});
			assert.deepEqual(await client.getWeek(origin, 33848, '2026-11-30'), {state: 'unavailable'});
			clock += 1_000;
			assert.deepEqual(await client.getWeek(origin, 40000, '2026-11-30'), {state: 'unavailable'});
			assert.equal(dataHits.length, 0);
			assert.equal(tokenHits.length, 1, 'the second venue met the token cooldown, not the token endpoint');
			assert.deepEqual(lines, [
				'[external-matches] nif token result=error reason=token_invalid_client failures=1 cooldown_s=30',
				'[external-matches] nif venue=33848 result=error reason=token_invalid_client failures=1 cooldown_s=30',
				'[external-matches] nif venue=40000 result=error reason=token_invalid_client failures=1 cooldown_s=30',
			]);
		});

		test('a 401 drops the token, and the retry after the cooldown fetches a new one', async () => {
			reset({data: '401'});
			let clock = T0;
			const client = venueClient({now: () => clock});
			assert.deepEqual(await client.getWeek(origin, 33848, '2026-11-30'), {state: 'unavailable'});
			assert.equal(tokenHits.length, 1);
			dataMode = 'ok';
			clock += 30_000;
			assert.equal((await client.getWeek(origin, 33848, '2026-11-30')).state, 'ok');
			assert.equal(tokenHits.length, 2, 'a new token');
			assert.equal(dataHits.at(-1).headers.authorization, `Bearer tok-${tokenSerial}`);
		});

		test('a 403 keeps the token: it is valid, only not allowed this method', async () => {
			reset({data: '403'});
			let clock = T0;
			const client = venueClient({now: () => clock});
			await client.getWeek(origin, 33848, '2026-11-30');
			clock += 30_000;
			await client.getWeek(origin, 33848, '2026-11-30');
			assert.equal(dataHits.length, 2);
			assert.equal(tokenHits.length, 1);
		});

		test('neither the secret, the client id nor a token ever reaches a log line', async () => {
			const lines = [];
			const log = line => lines.push(line);
			let clock = T0;
			for (const token of ['invalid_client', 'odd_code', '500', 'ok']) {
				reset({token, data: '401'});
				const client = venueClient({now: () => clock, log});
				await client.getWeek(origin, 33848, '2026-11-30');
				clock += 1_000_000;
			}
			assert.ok(lines.length >= 8, `logged ${lines.length} lines`);
			for (const line of lines) {
				assert.ok(!line.includes(CLIENT_SECRET) && !line.includes('s3cr3t'), line);
				assert.ok(!line.includes(CLIENT_ID), line);
				assert.ok(!/tok-\d/.test(line), line);
				assert.ok(!line.includes('Basic') && !line.includes('Bearer'), line);
			}
		});

		test('at most 4 upstream calls run at once, across venues', async () => {
			reset();
			const client = venueClient({now: () => T0});
			await Promise.all(Array.from({length: 10}, (_, i) => client.getWeek(origin, 1000 + i, '2026-11-30')));
			assert.equal(dataHits.length, 10);
			assert.ok(maxActive <= 4, `max in flight was ${maxActive}`);
			assert.ok(maxActive >= 2, 'the stub saw calls in parallel');
		});

		describe('the last good answer', () => {
			test('a failure after the TTL serves the venue\'s last success, cut to the week, as stale with its age', async () => {
				reset();
				let clock = T0;
				const client = venueClient({now: () => clock});
				await client.getWeek(origin, 33848, '2026-11-30');
				dataMode = '500';
				clock = T0 + 900_001;
				assert.deepEqual(ids(await client.getWeek(origin, 33848, '2026-12-07')), [3]);
				const stale = await client.getWeek(origin, 33848, '2026-11-30');
				assert.equal(stale.state, 'stale');
				assert.equal(stale.ageMs, 900_001);
				assert.deepEqual(ids(stale), [1, 2]);
				assert.equal(dataHits.length, 2);
			});

			test('rows that cannot be read keep it, served stale, and are not logged as a recovery', async () => {
				reset();
				let clock = T0;
				const lines = [];
				const client = venueClient({now: () => clock, log: line => lines.push(line)});
				await client.getWeek(origin, 33848, '2026-11-30');
				dataMode = '500';
				clock += 900_001;
				assert.equal((await client.getWeek(origin, 33848, '2026-11-30')).state, 'stale');
				dataMode = 'drift';
				clock += 30_000;
				const answer = await client.getWeek(origin, 33848, '2026-11-30');
				assert.deepEqual({state: answer.state, ids: ids(answer)}, {state: 'stale', ids: [1, 2]});
				assert.match(lines.at(-1), /nif venue=33848 result=error reason=schema failures=2 cooldown_s=60$/);
				assert.ok(!lines.some(line => /recovered/.test(line)));
			});

			test('a well-formed empty answer replaces it and ends the breaker', async () => {
				reset();
				let clock = T0;
				const lines = [];
				const client = venueClient({now: () => clock, log: line => lines.push(line)});
				await client.getWeek(origin, 33848, '2026-11-30');
				dataMode = '500';
				clock += 900_001;
				await client.getWeek(origin, 33848, '2026-11-30');
				dataMode = '204';
				clock += 30_000;
				assert.deepEqual(await client.getWeek(origin, 33848, '2026-11-30'), {state: 'ok', matches: []});
				assert.match(lines.at(-1), /nif venue=33848 recovered after failures=1$/);
			});

			test('its age counts from the success, and it ends at 1 h', async () => {
				reset();
				let clock = T0;
				const client = venueClient({now: () => clock, maxCooldownMs: 900_000});
				await client.getWeek(origin, 33848, '2026-12-14');
				dataMode = '500';
				clock = T0 + LAST_GOOD_MAX_AGE_MS - 1;
				assert.equal((await client.getWeek(origin, 33848, '2026-12-14')).state, 'stale');
				clock = T0 + LAST_GOOD_MAX_AGE_MS + 900_000;
				assert.deepEqual(await client.getWeek(origin, 33848, '2026-12-14'), {state: 'unavailable'});
				assert.equal(client.cacheSize(), 0);
			});

			test('served 59 minutes after its fetch, not 61', async () => {
				reset();
				let clock = T0;
				const client = venueClient({now: () => clock});
				const first = await client.getWeek(origin, 33848, '2026-12-14');
				assert.deepEqual(ids(first), [4]);
				dataMode = '500';
				clock = T0 + 59 * 60_000;
				assert.deepEqual(await client.getWeek(origin, 33848, '2026-12-14'), {state: 'stale', matches: first.matches, ageMs: 59 * 60_000});
				clock = T0 + 61 * 60_000;
				assert.deepEqual(await client.getWeek(origin, 33848, '2026-12-14'), {state: 'unavailable'});
			});

			test('a TTL under 1 h: fresh for the TTL, then the last good answer for the rest of the hour', async () => {
				reset();
				let clock = T0;
				const client = venueClient({now: () => clock, ttlMs: 1_800_000});
				const first = await client.getWeek(origin, 33848, '2026-12-14');
				dataMode = '500';
				clock = T0 + 1_800_000 - 1;
				assert.deepEqual(await client.getWeek(origin, 33848, '2026-12-14'), {state: 'ok', matches: first.matches});
				assert.equal(dataHits.length, 1, 'no call inside the TTL');
				clock = T0 + 1_800_000;
				assert.deepEqual(await client.getWeek(origin, 33848, '2026-12-14'), {state: 'stale', matches: first.matches, ageMs: 1_800_000});
				clock = T0 + 59 * 60_000;
				assert.equal((await client.getWeek(origin, 33848, '2026-12-14')).state, 'stale');
				clock = T0 + 61 * 60_000;
				assert.deepEqual(await client.getWeek(origin, 33848, '2026-12-14'), {state: 'unavailable'});
			});

			test('a TTL over 1 h is never cut to 1 h: fresh, and its courts known, for the whole TTL, with no window after it', async () => {
				reset();
				let clock = T0;
				const client = venueClient({now: () => clock, ttlMs: 21_600_000});
				const first = await client.getWeek(origin, 33848, '2026-12-14');
				clock = T0 + 61 * 60_000;
				assert.deepEqual(client.knownCourts(origin, 33848), ['Eidsvåghallen - Kortbane'], 'still held after 1 h');
				// Another venue's success sweeps what has passed its max age: the first venue's answer must survive it.
				await client.getWeek(origin, 40000, '2026-12-14');
				assert.deepEqual(await client.getWeek(origin, 33848, '2026-12-14'), {state: 'ok', matches: first.matches});
				clock = T0 + 21_600_000 - 1;
				assert.deepEqual(await client.getWeek(origin, 33848, '2026-12-14'), {state: 'ok', matches: first.matches});
				assert.deepEqual(dataHits.map(hit => hit.venue), ['33848', '40000'], 'one call per venue inside the TTL');
				dataMode = '500';
				clock = T0 + 21_600_000;
				assert.deepEqual(await client.getWeek(origin, 33848, '2026-12-14'), {state: 'unavailable'}, 'max(TTL, 1 h) − TTL = 0');
				assert.deepEqual(dataHits.map(hit => hit.venue), ['33848', '40000', '33848']);
			});

			test('it is bounded, and the oldest success is evicted first', async () => {
				reset();
				let clock = T0;
				const client = venueClient({now: () => clock, maxEntries: 2});
				await client.getWeek(origin, 1, '2026-11-30');
				clock += 1;
				await client.getWeek(origin, 2, '2026-11-30');
				clock += 1;
				await client.getWeek(origin, 3, '2026-11-30');
				assert.equal(client.cacheSize(), 2);
				dataMode = '500';
				clock += 900_001;
				const states = [];
				for (const venue of [1, 2, 3]) {
					states.push((await client.getWeek(origin, venue, '2026-11-30')).state);
				}
				assert.deepEqual(states, ['unavailable', 'stale', 'stale']);
			});
		});

		describe('the per-venue breaker', () => {
			test('the cooldown grows 30, 60, 120, 240, 480 s and stays at the 900 s TTL', async () => {
				reset({data: '500'});
				let clock = T0;
				const lines = [];
				const client = venueClient({now: () => clock, log: line => lines.push(line)});
				await client.getWeek(origin, 33848, '2026-12-14');
				for (const cooldown of [30_000, 60_000, 120_000, 240_000, 480_000, 900_000, 900_000]) {
					const before = dataHits.length;
					clock += cooldown - 1;
					await client.getWeek(origin, 33848, '2026-12-14');
					assert.equal(dataHits.length, before, `no call 1 ms before the ${cooldown / 1000} s cooldown ends`);
					clock += 1;
					await client.getWeek(origin, 33848, '2026-12-14');
					assert.equal(dataHits.length, before + 1, `one call when the ${cooldown / 1000} s cooldown ends`);
				}
				assert.deepEqual(lines.filter(l => l.includes('venue=')).map(line => line.match(/cooldown_s=(\d+)$/)[1]), ['30', '60', '120', '240', '480', '900', '900', '900']);
			});

			test('with a 300 s TTL the cooldown stops at 300 s', async () => {
				reset({data: '500'});
				let clock = T0;
				const lines = [];
				const client = venueClient({now: () => clock, log: line => lines.push(line), ttlMs: 300_000});
				await client.getWeek(origin, 33848, '2026-12-14');
				for (const cooldown of [30_000, 60_000, 120_000, 240_000, 300_000]) {
					clock += cooldown;
					await client.getWeek(origin, 33848, '2026-12-14');
				}
				assert.deepEqual(lines.filter(l => l.includes('venue=')).map(line => line.match(/cooldown_s=(\d+)$/)[1]), ['30', '60', '120', '240', '300', '300']);
			});

			test('another venue is not held back', async () => {
				reset({data: '500'});
				const client = venueClient({now: () => T0});
				await client.getWeek(origin, 33848, '2026-11-30');
				await client.getWeek(origin, 40000, '2026-11-30');
				assert.equal(dataHits.length, 2);
			});

			test('the retry after the cooldown is one call for the venue, shared by its weeks', async () => {
				reset({data: '500'});
				let clock = T0;
				const client = venueClient({now: () => clock});
				await client.getWeek(origin, 33848, '2026-11-30');
				dataMode = 'ok';
				clock += 30_000;
				const answers = await Promise.all(weeksFrom('2026-11-30', 6).map(week => client.getWeek(origin, 33848, week)));
				assert.equal(dataHits.length, 2);
				assert.ok(answers.every(answer => answer.state === 'ok'));
			});

			test('the retry is lazy: nothing is called while nobody asks', async () => {
				reset({data: '500'});
				const client = venueClient({baseCooldownMs: 20, maxCooldownMs: 20});
				await client.getWeek(origin, 33848, '2030-01-07');
				await new Promise(resolve => setTimeout(resolve, 150));
				assert.equal(dataHits.length, 1);
			});
		});
	});

	describe('the token request\'s Basic auth user is AktivKommune, whatever NIF_CLIENT_ID holds', () => {
		/** The user part of a Basic auth header, decoded in memory (RFC 6749 §2.3.1: form-encoded before Basic). */
		const basicUser = header => {
			const decoded = Buffer.from(header.replace(/^Basic /, ''), 'base64').toString('utf8');
			return decodeURIComponent(decoded.slice(0, decoded.indexOf(':')));
		};
		for (const [label, value] of STALE_CLIENT_IDS) {
			test(`NIF_CLIENT_ID ${label}`, async () => {
				reset();
				const {config} = resolveNifConfig(envWithClientId(value, {EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN: origin}), 'development');
				const answer = await createNifClientFromConfig(config).getWeek(config.dataOrigin, 33848, '2030-01-07');
				assert.equal(answer.state, 'ok');
				assert.equal(tokenHits.length, 1);
				assert.equal(basicUser(tokenHits[0].headers.authorization), 'AktivKommune');
			});
		}
	});

	test('createNifClientFromConfig wires the token endpoint, path and TTL from the config', async () => {
		reset();
		const {config} = resolveNifConfig(env({EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN: origin, NIF_CACHE_TTL_S: '600'}), 'development');
		const client = createNifClientFromConfig(config);
		const answer = await client.getWeek(config.dataOrigin, 33848, '2030-01-07');
		assert.deepEqual(answer, {state: 'ok', matches: []});
		assert.equal(tokenHits.length, 1);
		assert.equal(dataHits[0].url, '/api/v1/venues/ScheduledMatches?VenueUnitId=33848');
		assert.equal(config.ttlMs, 600_000);
	});
});
