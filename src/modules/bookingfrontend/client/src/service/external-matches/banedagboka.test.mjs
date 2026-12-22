// Unit tests for the Banedagboka adapter (part of GH issue 1583).
// Run: yarn test:unit  (node --test; Node >= 22.18 strips the TypeScript types itself)
import {test, describe, before, after} from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';
import {
	parseMatchRow,
	parseWeekResponse,
	buildUpstreamUrl,
	resolveUpstreamOrigin,
	createBanedagbokaClient,
	breakerCooldownMs,
	UpstreamError,
	BANEDAGBOKA_ORIGIN,
	LAST_GOOD_MAX_AGE_MS,
} from './banedagboka.ts';

const row = (overrides = {}) => ({
	matchId: 8382053,
	matchDate: '2026-12-03T00:00:00',
	time: '20:30',
	detailedTime: '20:30-21:40',
	tournamentName: '5. Divisjon Kvinner - 01',
	homeTeamName: 'Heim',
	awayTeamName: 'Borte',
	placeName: 'Eidsvåghallen',
	referees: [{name: 'A Person', url: '/x'}],
	isReservation: false,
	resPurpose: null,
	...overrides,
});

describe('parseMatchRow: Oslo time', () => {
	test('a winter match gets +01:00', () => {
		const m = parseMatchRow(row());
		assert.equal(m.from_, '2026-12-03T20:30:00+01:00');
		assert.equal(m.to_, '2026-12-03T21:40:00+01:00');
	});

	test('last Sunday of March (DST starts 2027-03-28): +01:00 on the Saturday, +02:00 on the Sunday', () => {
		const saturday = parseMatchRow(row({matchDate: '2027-03-27T00:00:00', detailedTime: '18:00-19:30'}));
		const sunday = parseMatchRow(row({matchDate: '2027-03-28T00:00:00', detailedTime: '18:00-19:30'}));
		assert.equal(saturday.from_, '2027-03-27T18:00:00+01:00');
		assert.equal(sunday.from_, '2027-03-28T18:00:00+02:00');
		assert.equal(sunday.to_, '2027-03-28T19:30:00+02:00');
	});

	test('last Sunday of October (DST ends 2026-10-25): +02:00 on the Saturday, +01:00 on the Sunday', () => {
		const saturday = parseMatchRow(row({matchDate: '2026-10-24T00:00:00', detailedTime: '18:00-19:30'}));
		const sunday = parseMatchRow(row({matchDate: '2026-10-25T00:00:00', detailedTime: '18:00-19:30'}));
		assert.equal(saturday.from_, '2026-10-24T18:00:00+02:00');
		assert.equal(sunday.from_, '2026-10-25T18:00:00+01:00');
		assert.equal(sunday.to_, '2026-10-25T19:30:00+01:00');
	});

	test('a match ending after midnight ends on the next day', () => {
		const m = parseMatchRow(row({matchDate: '2026-12-05T00:00:00', detailedTime: '23:30-00:45'}));
		assert.equal(m.from_, '2026-12-05T23:30:00+01:00');
		assert.equal(m.to_, '2026-12-06T00:45:00+01:00');
	});

	test('after midnight across the spring change: the real duration is 2 h', () => {
		const m = parseMatchRow(row({matchDate: '2027-03-27T00:00:00', detailedTime: '23:30-01:30'}));
		assert.equal(m.to_, '2027-03-28T01:30:00+01:00');
		assert.equal(Date.parse(m.to_) - Date.parse(m.from_), 2 * 3600_000);
	});

	test('after midnight across the autumn change: the end is on the next day', () => {
		const m = parseMatchRow(row({matchDate: '2026-10-24T00:00:00', detailedTime: '23:00-01:00'}));
		assert.equal(m.from_, '2026-10-24T23:00:00+02:00');
		assert.equal(m.to_, '2026-10-25T01:00:00+02:00');
	});

	test('an en dash between the times is accepted', () => {
		assert.equal(parseMatchRow(row({detailedTime: '20:30–21:40'})).to_, '2026-12-03T21:40:00+01:00');
	});
});

describe('parseMatchRow: rows that are dropped', () => {
	for (const detailedTime of ['20:30', '20:30-', '25:00-26:00', '20:60-21:00', 'abc', '', ' ', null, undefined, 2030]) {
		test(`malformed detailedTime ${JSON.stringify(detailedTime)}`, () => {
			assert.equal(parseMatchRow(row({detailedTime})), null);
		});
	}
	for (const matchDate of ['2026-02-30T00:00:00', '03.12.2026', '', null]) {
		test(`malformed matchDate ${JSON.stringify(matchDate)}`, () => {
			assert.equal(parseMatchRow(row({matchDate})), null);
		});
	}
	test('a zero-length match', () => assert.equal(parseMatchRow(row({detailedTime: '20:00-20:00'})), null));
	test('a reservation', () => assert.equal(parseMatchRow(row({isReservation: true, resPurpose: 'Trening'})), null));
	test('a missing team', () => assert.equal(parseMatchRow(row({awayTeamName: '  '})), null));
	for (const matchId of [0, -1, 1.5, 'x', null]) {
		test(`an unusable matchId ${JSON.stringify(matchId)}`, () => assert.equal(parseMatchRow(row({matchId})), null));
	}
	test('not an object', () => {
		assert.equal(parseMatchRow(null), null);
		assert.equal(parseMatchRow('row'), null);
	});
});

describe('parseMatchRow: the output is an allow-list', () => {
	test('referees and reservation fields never pass through', () => {
		const m = parseMatchRow(row());
		assert.deepEqual(Object.keys(m).sort(), ['away_team', 'from_', 'home_team', 'matchId', 'place_name', 'startMillis', 'to_', 'tournament']);
		assert.ok(!JSON.stringify(m).includes('A Person'));
	});
	test('a numeric string matchId is accepted', () => assert.equal(parseMatchRow(row({matchId: '42'})).matchId, 42));
});

describe('parseMatchRow: the team names', () => {
	test('are passed on as handball.no gives them, a NIF-shaped class suffix included, with no full name', () => {
		const m = parseMatchRow(row({homeTeamName: 'Bergensdalen Idrettslag - J08 1', awayTeamName: 'Bergensdalen 1'}));
		assert.equal(m.home_team, 'Bergensdalen Idrettslag - J08 1');
		assert.equal(m.away_team, 'Bergensdalen 1');
		assert.equal('home_team_full' in m, false);
		assert.equal('away_team_full' in m, false);
	});
});

describe('parseWeekResponse', () => {
	test('keeps only matches that start in the week, deduplicated, sorted', () => {
		const body = {
			matches: [
				row({matchId: 2, matchDate: '2026-12-06T00:00:00', detailedTime: '23:00-00:30'}), // Sunday: in
				row({matchId: 1, matchDate: '2026-11-30T00:00:00', detailedTime: '10:00-11:00'}), // Monday: in
				row({matchId: 1, matchDate: '2026-11-30T00:00:00', detailedTime: '10:00-11:00'}), // duplicate
				row({matchId: 3, matchDate: '2026-12-07T00:00:00', detailedTime: '00:30-01:00'}), // next Monday: out
				row({matchId: 4, isReservation: true}),
				{garbage: true},
			],
		};
		const {matches, dropped, unreadable} = parseWeekResponse(body, '2026-11-30');
		assert.deepEqual(matches.map(m => m.matchId), [1, 2]);
		assert.equal(dropped, 2);
		assert.equal(unreadable, 1, 'the garbage row; the reservation was read');
	});
	for (const body of [null, {}, [], {matches: 'x'}, 'text']) {
		test(`a body of the wrong shape throws: ${JSON.stringify(body)}`, () => {
			assert.throws(() => parseWeekResponse(body, '2026-11-30'), e => e instanceof UpstreamError && e.reason === 'bad_shape');
		});
	}
});

describe('parseWeekResponse: non-reservation rows present but none readable is a failure', () => {
	const isSchema = e => e instanceof UpstreamError && e.reason === 'schema';
	const reservation = (overrides = {}) => row({matchId: 9, isReservation: true, resPurpose: 'Trening', ...overrides});
	test('a renamed field on every row throws schema', () => {
		const body = {matches: [row({detailedTime: undefined, time_range: '20:30-21:40'}), row({matchId: 2, detailedTime: undefined})]};
		assert.throws(() => parseWeekResponse(body, '2026-11-30'), isSchema);
	});
	test('rows that are not objects throw schema', () => {
		assert.throws(() => parseWeekResponse({matches: [null, 'x', 7, {garbage: true}]}, '2026-11-30'), isSchema);
	});
	test('a renamed field on every match row throws schema, even with reservation rows that kept their shape', () => {
		const body = {matches: [
			reservation(),
			row({detailedTime: undefined, time_range: '20:30-21:40'}),
			row({matchId: 2, detailedTime: undefined, time_range: '18:00-19:00'}),
			reservation({matchId: 10, detailedTime: null}),
		]};
		assert.throws(() => parseWeekResponse(body, '2026-11-30'), isSchema);
	});
	test('reservations and one readable match are a success with that match', () => {
		const {matches, dropped, unreadable} = parseWeekResponse({matches: [reservation(), row({matchId: 1})]}, '2026-11-30');
		assert.deepEqual(matches.map(m => m.matchId), [1]);
		assert.equal(dropped, 1);
		assert.equal(unreadable, 0);
	});
	test('reservations, one readable match and unreadable ones are a success with that match', () => {
		const body = {matches: [reservation(), row({matchId: 1}), row({matchId: 2, detailedTime: undefined}), {garbage: true}]};
		const {matches, dropped, unreadable} = parseWeekResponse(body, '2026-11-30');
		assert.deepEqual(matches.map(m => m.matchId), [1]);
		assert.equal(dropped, 3);
		assert.equal(unreadable, 2);
	});
	test('an empty matches array is a success with no match', () => {
		assert.deepEqual(parseWeekResponse({matches: []}, '2026-11-30'), {matches: [], dropped: 0, unreadable: 0});
	});
	test('a week of reservations only is a success with no match', () => {
		const body = {matches: [row({matchId: 1, isReservation: true, resPurpose: 'Trening'}), row({matchId: 2, isReservation: true, detailedTime: null})]};
		assert.deepEqual(parseWeekResponse(body, '2026-11-30'), {matches: [], dropped: 2, unreadable: 0});
	});
	test('readable matches that all start outside the week are a success with no match', () => {
		const body = {matches: [row({matchDate: '2026-12-07T00:00:00'}), row({matchId: 2, matchDate: '2026-11-29T00:00:00'})]};
		assert.deepEqual(parseWeekResponse(body, '2026-11-30'), {matches: [], dropped: 0, unreadable: 0});
	});
	test('partly readable is a success with the readable rows, and the unreadable ones counted', () => {
		const body = {matches: [row({matchId: 1}), row({matchId: 2, detailedTime: undefined}), {garbage: true}]};
		const {matches, dropped, unreadable} = parseWeekResponse(body, '2026-11-30');
		assert.deepEqual(matches.map(m => m.matchId), [1]);
		assert.equal(dropped, 2);
		assert.equal(unreadable, 2);
	});
});

describe('buildUpstreamUrl and resolveUpstreamOrigin', () => {
	test('the path is fixed and only the venue id and two dates vary', () => {
		const url = new URL(buildUpstreamUrl('https://www.handball.no', 33848, '2026-11-30'));
		assert.equal(url.origin, 'https://www.handball.no');
		assert.equal(url.pathname, '/api/AjaxData/SortedMatchesReservationsForVenue');
		assert.deepEqual([...url.searchParams], [['fom', '2026-11-30'], ['tom', '2026-12-07'], ['ids', '33848']]);
	});
	test('a path on the origin is ignored', () => {
		assert.equal(new URL(buildUpstreamUrl('http://127.0.0.1:9/evil/', 1, '2026-11-30')).pathname, '/api/AjaxData/SortedMatchesReservationsForVenue');
	});
	test('production always uses the live origin', () => {
		assert.equal(resolveUpstreamOrigin('production', 'http://127.0.0.1:1234'), BANEDAGBOKA_ORIGIN);
	});
	test('an unset NODE_ENV counts as production: the test seam is ignored', () => {
		assert.equal(resolveUpstreamOrigin(undefined, 'http://127.0.0.1:1234'), BANEDAGBOKA_ORIGIN);
	});
	test('any NODE_ENV other than development or test counts as production', () => {
		for (const nodeEnv of ['', 'staging', 'prod', 'Development', ' development']) {
			assert.equal(resolveUpstreamOrigin(nodeEnv, 'http://127.0.0.1:1234'), BANEDAGBOKA_ORIGIN, JSON.stringify(nodeEnv));
		}
	});
	test('under development or test the test seam is honoured', () => {
		assert.equal(resolveUpstreamOrigin('development', 'http://127.0.0.1:1234/x'), 'http://127.0.0.1:1234');
		assert.equal(resolveUpstreamOrigin('test', 'http://127.0.0.1:1234/x'), 'http://127.0.0.1:1234');
		assert.equal(resolveUpstreamOrigin('development', undefined), BANEDAGBOKA_ORIGIN);
	});
	test('an unusable override never falls through to the live origin', () => {
		assert.equal(resolveUpstreamOrigin('development', 'not a url'), null);
		assert.equal(resolveUpstreamOrigin('development', 'file:///etc/passwd'), null);
	});
});

describe('createBanedagbokaClient against a stub upstream', () => {
	let server;
	let origin;
	let mode = 'ok';
	let hits = [];
	let active = 0;
	let maxActive = 0;

	before(async () => {
		server = http.createServer((req, res) => {
			hits.push({url: req.url, headers: req.headers});
			// In flight until the connection closes: after the answer, or when the client gives up.
			active++;
			maxActive = Math.max(maxActive, active);
			res.on('close', () => active--);
			const done = (status, body, type = 'application/json') => {
				if (res.destroyed) {
					return;
				}
				res.writeHead(status, {'Content-Type': type});
				res.end(body);
			};
			const week = new URL(req.url, 'http://x').searchParams.get('fom');
			switch (mode) {
				case 'ok':
					return setTimeout(() => done(200, JSON.stringify({matches: [row({matchDate: `${week}T00:00:00`})]})), 20);
				case '405':
					return done(405, '{"title":"Method Not Allowed"}', 'application/problem+json');
				case '500':
					return done(500, 'oops', 'text/plain');
				case 'garbage':
					return done(200, '<html>not json');
				case 'shape':
					return done(200, '{"foo":1}');
				// The upstream renames a field: the rows are there, none can be read.
				case 'drift':
					return done(200, JSON.stringify({matches: [row({matchDate: `${week}T00:00:00`, detailedTime: undefined, time_range: '20:30-21:40'})]}));
				// The same rename, while a reservation row keeps its shape: still none of the match rows can be read.
				case 'drift-reservations':
					return done(200, JSON.stringify({matches: [
						row({matchId: 9, matchDate: `${week}T00:00:00`, isReservation: true, resPurpose: 'Trening'}),
						row({matchDate: `${week}T00:00:00`, detailedTime: undefined, time_range: '20:30-21:40'}),
					]}));
				case 'empty':
					return done(200, '{"matches":[]}');
				case 'partial':
					return done(200, JSON.stringify({matches: [
						row({matchDate: `${week}T00:00:00`}),
						row({matchId: 2, matchDate: `${week}T00:00:00`, detailedTime: undefined}),
					]}));
				case 'reservations':
					return done(200, JSON.stringify({matches: [row({matchDate: `${week}T00:00:00`, isReservation: true, resPurpose: 'Trening'})]}));
				case 'slow':
					return setTimeout(() => done(200, '{"matches":[]}'), 600);
			}
		});
		await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
		origin = `http://127.0.0.1:${server.address().port}`;
	});
	after(() => new Promise(resolve => server.close(resolve)));

	const reset = (m) => {
		mode = m;
		hits = [];
		maxActive = 0;
	};
	const quiet = () => {};
	const weeksFrom = (first, count) =>
		Array.from({length: count}, (_, i) => new Date(Date.parse(`${first}T00:00:00Z`) + i * 7 * 86_400_000).toISOString().slice(0, 10));

	test('a success is served from memory within the TTL and refetched after it', async () => {
		reset('ok');
		let clock = 1_000_000;
		const client = createBanedagbokaClient({now: () => clock, log: quiet});
		const first = await client.getWeek(origin, 33848, '2026-11-30');
		assert.equal(first.state, 'ok');
		assert.equal(first.matches.length, 1);
		assert.equal(hits.length, 1);

		clock += 299_999;
		assert.equal((await client.getWeek(origin, 33848, '2026-11-30')).state, 'ok');
		assert.equal(hits.length, 1, 'no upstream call inside 300 s');

		clock += 2;
		assert.equal((await client.getWeek(origin, 33848, '2026-11-30')).state, 'ok');
		assert.equal(hits.length, 2, 'an upstream call after 300 s');
	});

	test('the request carries the fixed path, X-Requested-With and a generic User-Agent, and no cookie', async () => {
		reset('ok');
		await createBanedagbokaClient({log: quiet}).getWeek(origin, 33848, '2026-11-30');
		const {url, headers} = hits[0];
		assert.equal(url, '/api/AjaxData/SortedMatchesReservationsForVenue?fom=2026-11-30&tom=2026-12-07&ids=33848');
		assert.equal(headers['x-requested-with'], 'XMLHttpRequest');
		assert.equal(headers['user-agent'], 'Mozilla/5.0');
		assert.equal(headers.cookie, undefined);
		assert.equal(headers.authorization, undefined);
	});

	for (const [mode, reason] of [['405', 'http_405'], ['500', 'http_500'], ['garbage', 'invalid_json'], ['shape', 'bad_shape'], ['drift', 'schema'], ['drift-reservations', 'schema']]) {
		test(`${mode}: unavailable, logged once as ${reason}, nothing stored, and no second call inside the cooldown`, async () => {
			reset(mode);
			const lines = [];
			const client = createBanedagbokaClient({now: () => 1_000_000, log: line => lines.push(line)});
			for (let i = 0; i < 2; i++) {
				assert.deepEqual(await client.getWeek(origin, 33848, '2026-11-30'), {state: 'unavailable'});
			}
			assert.equal(hits.length, 1);
			assert.equal(client.cacheSize(), 0);
			assert.equal(lines.length, 1);
			assert.match(lines[0], new RegExp(`venue=33848 week=2026-11-30 result=error reason=${reason} failures=1 cooldown_s=30$`));
		});
	}

	test('a slow upstream times out and is not stored', async () => {
		reset('slow');
		const lines = [];
		const client = createBanedagbokaClient({timeoutMs: 100, log: line => lines.push(line)});
		const started = Date.now();
		assert.deepEqual(await client.getWeek(origin, 33848, '2026-11-30'), {state: 'unavailable'});
		assert.ok(Date.now() - started < 550, 'gave up before the upstream answered');
		assert.equal(client.cacheSize(), 0);
		assert.match(lines[0], /reason=timeout /);
	});

	test('an unreachable upstream is a network failure', async () => {
		const lines = [];
		const client = createBanedagbokaClient({log: line => lines.push(line)});
		assert.deepEqual(await client.getWeek('http://127.0.0.1:1', 1, '2026-11-30'), {state: 'unavailable'});
		assert.match(lines[0], /reason=network /);
	});

	test('at most 4 upstream calls run at once', async () => {
		reset('ok');
		const client = createBanedagbokaClient({log: quiet});
		await Promise.all(weeksFrom('2027-01-04', 10).map(week => client.getWeek(origin, 33848, week)));
		assert.equal(hits.length, 10);
		assert.ok(maxActive <= 4, `max in flight was ${maxActive}`);
		assert.ok(maxActive >= 2, 'the stub saw calls in parallel');
	});

	test('concurrent requests for the same venue and week share one upstream call', async () => {
		reset('ok');
		const client = createBanedagbokaClient({log: quiet});
		await Promise.all([1, 2, 3].map(() => client.getWeek(origin, 33848, '2026-11-30')));
		assert.equal(hits.length, 1);
	});

	describe('the last good answer', () => {
		test('a failure after a success serves the success unchanged, as stale, with its age', async () => {
			reset('ok');
			let clock = 1_000_000;
			const client = createBanedagbokaClient({now: () => clock, log: quiet});
			const first = await client.getWeek(origin, 33848, '2026-11-30');
			assert.equal(first.matches.length, 1);

			mode = '500';
			clock += 300_001;
			const stale = await client.getWeek(origin, 33848, '2026-11-30');
			assert.equal(hits.length, 2, 'the upstream was asked after the TTL');
			assert.deepEqual(stale, {state: 'stale', matches: first.matches, ageMs: 300_001});
		});

		for (const [drift, rows] of [['drift', 'rows that cannot be read'], ['drift-reservations', 'match rows that cannot be read, next to reservations,']]) {
			test(`${rows} keep it, served stale, engage the breaker and are not logged as a recovery`, async () => {
				reset('ok');
				let clock = 1_000_000;
				const lines = [];
				const client = createBanedagbokaClient({now: () => clock, log: line => lines.push(line)});
				const first = await client.getWeek(origin, 33848, '2026-11-30');
				assert.equal(first.matches.length, 1);

				mode = '500';
				clock += 300_001;
				assert.deepEqual(await client.getWeek(origin, 33848, '2026-11-30'), {state: 'stale', matches: first.matches, ageMs: 300_001});

				mode = drift;
				clock += 30_000; // the 30 s cooldown has passed: this is the venue's retry
				assert.deepEqual(await client.getWeek(origin, 33848, '2026-11-30'), {state: 'stale', matches: first.matches, ageMs: 330_001});
				assert.equal(hits.length, 3);
				assert.match(lines.at(-1), /venue=33848 week=2026-11-30 result=error reason=schema failures=2 cooldown_s=60$/);

				clock += 59_999;
				assert.equal((await client.getWeek(origin, 33848, '2026-11-30')).state, 'stale');
				assert.equal(hits.length, 3, 'no call inside the 60 s cooldown');

				mode = '500';
				clock += 1;
				assert.deepEqual(await client.getWeek(origin, 33848, '2026-11-30'), {state: 'stale', matches: first.matches, ageMs: 390_001});
				assert.equal(hits.length, 4);
				assert.ok(!lines.some(line => /recovered/.test(line)), 'never logged as a recovery');
				assert.equal(lines.filter(line => /result=ok/.test(line)).length, 1, 'only the first answer was a success');
			});
		}

		test('a well-formed empty answer is a success: it replaces it and ends the breaker', async () => {
			reset('ok');
			let clock = 1_000_000;
			const lines = [];
			const client = createBanedagbokaClient({now: () => clock, log: line => lines.push(line)});
			await client.getWeek(origin, 33848, '2026-11-30');

			mode = '500';
			clock += 300_001;
			assert.equal((await client.getWeek(origin, 33848, '2026-11-30')).state, 'stale');

			mode = 'empty';
			clock += 30_000;
			assert.deepEqual(await client.getWeek(origin, 33848, '2026-11-30'), {state: 'ok', matches: []});
			assert.match(lines.at(-1), /upstream venue=33848 recovered after failures=1$/);
			assert.match(lines.at(-2), /result=ok matches=0 dropped=0 unreadable=0 ms=\d+$/);

			mode = '500';
			clock += 300_001;
			assert.deepEqual(await client.getWeek(origin, 33848, '2026-11-30'), {state: 'stale', matches: [], ageMs: 300_001});
		});

		test('partly readable rows are a success with the readable ones, and the ok line counts the rest', async () => {
			reset('partial');
			const lines = [];
			const client = createBanedagbokaClient({now: () => 1_000_000, log: line => lines.push(line)});
			const answer = await client.getWeek(origin, 33848, '2026-11-30');
			assert.equal(answer.state, 'ok');
			assert.deepEqual(answer.matches.map(m => m.matchId), [8382053]);
			assert.equal(lines.length, 1);
			assert.match(lines[0], /result=ok matches=1 dropped=1 unreadable=1 ms=\d+$/);
		});

		test('a week of reservations only is a success with no match, not a failure', async () => {
			reset('reservations');
			const lines = [];
			const client = createBanedagbokaClient({now: () => 1_000_000, log: line => lines.push(line)});
			assert.deepEqual(await client.getWeek(origin, 33848, '2026-11-30'), {state: 'ok', matches: []});
			assert.equal(client.cacheSize(), 1);
			assert.equal(lines.length, 1);
			assert.match(lines[0], /result=ok matches=0 dropped=1 unreadable=0 ms=\d+$/);
		});

		test('a failure with no earlier success is unavailable', async () => {
			reset('500');
			const client = createBanedagbokaClient({log: quiet});
			assert.deepEqual(await client.getWeek(origin, 33848, '2026-11-30'), {state: 'unavailable'});
		});

		test('its age counts from the success, never from a stale serve, and it ends at 1 h', async () => {
			reset('ok');
			const t0 = 1_000_000;
			let clock = t0;
			const client = createBanedagbokaClient({now: () => clock, log: quiet});
			const first = await client.getWeek(origin, 33848, '2026-11-30');

			mode = '500';
			for (let minute = 6; minute <= 54; minute += 6) {
				clock = t0 + minute * 60_000;
				const answer = await client.getWeek(origin, 33848, '2026-11-30');
				assert.deepEqual(answer, {state: 'stale', matches: first.matches, ageMs: minute * 60_000}, `minute ${minute}`);
			}
			clock = t0 + LAST_GOOD_MAX_AGE_MS - 1;
			assert.equal((await client.getWeek(origin, 33848, '2026-11-30')).state, 'stale');
			clock = t0 + LAST_GOOD_MAX_AGE_MS;
			assert.deepEqual(await client.getWeek(origin, 33848, '2026-11-30'), {state: 'unavailable'});
			assert.equal(client.cacheSize(), 0, 'the expired answer is dropped');
		});

		test('served 59 minutes after its fetch, not 61', async () => {
			reset('ok');
			const t0 = 1_000_000;
			let clock = t0;
			const client = createBanedagbokaClient({now: () => clock, log: quiet});
			const first = await client.getWeek(origin, 33848, '2026-11-30');
			mode = '500';
			clock = t0 + 59 * 60_000;
			assert.deepEqual(await client.getWeek(origin, 33848, '2026-11-30'), {state: 'stale', matches: first.matches, ageMs: 59 * 60_000});
			clock = t0 + 61 * 60_000;
			assert.deepEqual(await client.getWeek(origin, 33848, '2026-11-30'), {state: 'unavailable'});
		});

		test('it is bounded, and the oldest SUCCESS is evicted first', async () => {
			reset('ok');
			let clock = 1_000_000;
			const client = createBanedagbokaClient({now: () => clock, maxEntries: 3, log: quiet});
			const [w1, w2, w3, w4, w5] = weeksFrom('2026-11-30', 5);
			for (const week of [w1, w2, w3]) {
				await client.getWeek(origin, 33848, week);
			}
			clock += 300_001;
			await client.getWeek(origin, 33848, w2); // a newer success for the middle week
			await client.getWeek(origin, 33848, w4); // evicts w1, the oldest success
			await client.getWeek(origin, 33848, w5); // evicts w3, now older than w2
			assert.equal(client.cacheSize(), 3);

			mode = '500';
			const answers = {};
			for (const week of [w1, w2, w3, w4, w5]) {
				clock += 300_001; // past any cooldown, so each week is asked and fails
				answers[week] = (await client.getWeek(origin, 33848, week)).state;
			}
			assert.deepEqual(Object.values(answers), ['unavailable', 'stale', 'unavailable', 'stale', 'stale']);
		});
	});

	describe('the per-venue breaker', () => {
		test('no upstream call during the cooldown, for any week of the venue; one call after it', async () => {
			reset('500');
			let clock = 1_000_000;
			const lines = [];
			const client = createBanedagbokaClient({now: () => clock, log: line => lines.push(line)});
			await client.getWeek(origin, 33848, '2026-11-30');
			assert.equal(hits.length, 1);

			const weeks = weeksFrom('2026-11-30', 6);
			for (let i = 0; i < 20; i++) {
				clock += 1_000; // 20 s in all, inside the 30 s cooldown
				await Promise.all(weeks.map(week => client.getWeek(origin, 33848, week)));
			}
			assert.equal(hits.length, 1, '120 requests during the cooldown reached the upstream');
			assert.equal(lines.length, 1, 'no log line per request');

			clock = 1_000_000 + 30_000;
			await Promise.all(weeks.map(week => client.getWeek(origin, 33848, week)));
			assert.equal(hits.length, 2, 'one retry for the venue, not one per week');
		});

		test('another venue is not held back', async () => {
			reset('500');
			const client = createBanedagbokaClient({now: () => 1_000_000, log: quiet});
			await client.getWeek(origin, 33848, '2026-11-30');
			await client.getWeek(origin, 40000, '2026-11-30');
			assert.equal(hits.length, 2);
		});

		test('the cooldown grows 30, 60, 120, 240, 300 s and stays at 300 s', async () => {
			reset('500');
			let clock = 1_000_000;
			const lines = [];
			const client = createBanedagbokaClient({now: () => clock, log: line => lines.push(line)});
			await client.getWeek(origin, 33848, '2026-11-30');
			for (const cooldown of [30_000, 60_000, 120_000, 240_000, 300_000, 300_000]) {
				const before = hits.length;
				clock += cooldown - 1;
				await client.getWeek(origin, 33848, '2026-11-30');
				assert.equal(hits.length, before, `no call 1 ms before the ${cooldown / 1000} s cooldown ends`);
				clock += 1;
				await client.getWeek(origin, 33848, '2026-11-30');
				assert.equal(hits.length, before + 1, `one call when the ${cooldown / 1000} s cooldown ends`);
			}
			assert.deepEqual(lines.map(line => line.match(/cooldown_s=(\d+)$/)[1]), ['30', '60', '120', '240', '300', '300', '300']);
		});

		test('a success resets it, and says so once', async () => {
			reset('500');
			let clock = 1_000_000;
			const lines = [];
			const client = createBanedagbokaClient({now: () => clock, log: line => lines.push(line)});
			for (const step of [0, 30_000, 60_000]) {
				clock += step;
				await client.getWeek(origin, 33848, '2026-11-30');
			}
			assert.match(lines.at(-1), /failures=3 cooldown_s=120$/);

			mode = 'ok';
			clock += 120_000;
			assert.equal((await client.getWeek(origin, 33848, '2026-11-30')).state, 'ok');
			assert.match(lines.at(-1), /upstream venue=33848 recovered after failures=3$/);

			mode = '500';
			clock += 300_001; // past the TTL of that success
			await client.getWeek(origin, 33848, '2026-11-30');
			assert.match(lines.at(-1), /failures=1 cooldown_s=30$/, 'the count starts again');
		});

		test('the retry after the cooldown is the only call in flight for the venue', async () => {
			reset('500');
			let clock = 1_000_000;
			const client = createBanedagbokaClient({now: () => clock, log: quiet});
			await client.getWeek(origin, 33848, '2026-11-30');

			mode = 'ok';
			clock += 30_000;
			const weeks = weeksFrom('2026-12-07', 3);
			const answers = await Promise.all(weeks.map(week => client.getWeek(origin, 33848, week)));
			assert.equal(hits.length, 2, 'one retry');
			assert.deepEqual(answers.map(answer => answer.state), ['ok', 'unavailable', 'unavailable']);

			assert.equal((await client.getWeek(origin, 33848, weeks[1])).state, 'ok', 'after the recovery the venue is asked normally');
			assert.equal(hits.length, 3);
		});

		test('calls for the venue queued behind the parallel limit are not made once it has failed', async () => {
			reset('500');
			const client = createBanedagbokaClient({now: () => 1_000_000, maxParallel: 1, log: quiet});
			const answers = await Promise.all(weeksFrom('2026-11-30', 4).map(week => client.getWeek(origin, 33848, week)));
			assert.equal(hits.length, 1);
			assert.ok(answers.every(answer => answer.state === 'unavailable'));
		});

		test('parallel calls that fail together count as one failure', async () => {
			reset('500');
			const lines = [];
			const client = createBanedagbokaClient({now: () => 1_000_000, log: line => lines.push(line)});
			await Promise.all(weeksFrom('2026-11-30', 3).map(week => client.getWeek(origin, 33848, week)));
			assert.equal(hits.length, 3, 'the calls were in flight before the first failure');
			assert.equal(lines.length, 1);
			assert.match(lines[0], /failures=1 cooldown_s=30$/);
		});

		test('the retry is lazy: nothing is called while nobody asks', async () => {
			reset('500');
			const client = createBanedagbokaClient({baseCooldownMs: 20, maxCooldownMs: 20, log: quiet});
			await client.getWeek(origin, 33848, '2026-11-30');
			await new Promise(resolve => setTimeout(resolve, 150));
			assert.equal(hits.length, 1);
		});
	});
});

describe('breakerCooldownMs', () => {
	for (const [failures, ms] of [[0, 0], [1, 30_000], [2, 60_000], [3, 120_000], [4, 240_000], [5, 300_000], [6, 300_000], [1_000, 300_000]]) {
		test(`${failures} failures → ${ms} ms`, () => assert.equal(breakerCooldownMs(failures), ms));
	}
});

describe('knownCourts: the admin hint reads memory only', () => {
	const ORIGIN = 'http://stub.invalid';
	const rows = [row(), row({matchId: 2, placeName: 'Eidsvåghallen - Mini 1'}), row({matchId: 3, placeName: 'Eidsvåghallen - Mini 1'}), row({matchId: 4, placeName: ' '})];

	test('nothing held: no names and no upstream call; held: the distinct non-empty courts of that venue only', async () => {
		let clock = 1_000_000;
		let fetches = 0;
		const client = createBanedagbokaClient({
			now: () => clock,
			log: () => {},
			fetchImpl: async () => (fetches++, new Response(JSON.stringify({matches: rows}))),
		});
		assert.deepEqual(client.knownCourts(ORIGIN, 33848), []);
		assert.equal(fetches, 0);

		await client.getWeek(ORIGIN, 33848, '2026-11-30');
		assert.equal(fetches, 1);
		assert.deepEqual(client.knownCourts(ORIGIN, 33848), ['Eidsvåghallen', 'Eidsvåghallen - Mini 1']);
		assert.deepEqual(client.knownCourts(ORIGIN, 338480), [], 'not a prefix of another venue id');
		assert.deepEqual(client.knownCourts(ORIGIN, 3384), []);
		assert.deepEqual(client.knownCourts('http://other.invalid', 33848), []);
		assert.equal(fetches, 1, 'knownCourts never calls the upstream');

		clock += LAST_GOOD_MAX_AGE_MS;
		assert.deepEqual(client.knownCourts(ORIGIN, 33848), [], 'past the last-good age');
		assert.equal(fetches, 1);
	});

	test('courts, asked for a building, reads the same memory and never calls the upstream either', async () => {
		let fetches = 0;
		const client = createBanedagbokaClient({
			log: () => {},
			fetchImpl: async () => (fetches++, new Response(JSON.stringify({matches: rows}))),
		});
		assert.deepEqual(await client.courts(ORIGIN, 33848), {state: 'ok', courts: []});
		await client.getWeek(ORIGIN, 33848, '2026-11-30');
		assert.deepEqual(await client.courts(ORIGIN, 33848), {state: 'ok', courts: ['Eidsvåghallen', 'Eidsvåghallen - Mini 1']});
		assert.equal(fetches, 1);
	});
});
