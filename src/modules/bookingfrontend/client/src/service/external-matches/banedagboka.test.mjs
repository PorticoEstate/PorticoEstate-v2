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
	UpstreamError,
	BANEDAGBOKA_ORIGIN,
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
		const {matches, dropped} = parseWeekResponse(body, '2026-11-30');
		assert.deepEqual(matches.map(m => m.matchId), [1, 2]);
		assert.equal(dropped, 2);
	});
	for (const body of [null, {}, [], {matches: 'x'}, 'text']) {
		test(`a body of the wrong shape throws: ${JSON.stringify(body)}`, () => {
			assert.throws(() => parseWeekResponse(body, '2026-11-30'), e => e instanceof UpstreamError && e.reason === 'bad_shape');
		});
	}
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
	test('outside production the test seam is honoured', () => {
		assert.equal(resolveUpstreamOrigin('development', 'http://127.0.0.1:1234/x'), 'http://127.0.0.1:1234');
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

	test('a success is served from memory within the TTL and refetched after it', async () => {
		reset('ok');
		let clock = 1_000_000;
		const client = createBanedagbokaClient({now: () => clock, log: quiet});
		const first = await client.getWeek(origin, 33848, '2026-11-30');
		assert.equal(first.length, 1);
		assert.equal(hits.length, 1);

		clock += 299_999;
		await client.getWeek(origin, 33848, '2026-11-30');
		assert.equal(hits.length, 1, 'no upstream call inside 300 s');

		clock += 2;
		await client.getWeek(origin, 33848, '2026-11-30');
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

	for (const [mode, reason] of [['405', 'http_405'], ['500', 'http_500'], ['garbage', 'invalid_json'], ['shape', 'bad_shape']]) {
		test(`${mode}: rejects with ${reason} and is not cached`, async () => {
			reset(mode);
			const lines = [];
			const client = createBanedagbokaClient({log: line => lines.push(line)});
			for (let i = 1; i <= 2; i++) {
				await assert.rejects(client.getWeek(origin, 33848, '2026-11-30'), e => e instanceof UpstreamError && e.reason === reason);
				assert.equal(hits.length, i, 'every call reaches the upstream again');
			}
			assert.equal(client.cacheSize(), 0);
			assert.match(lines[0], new RegExp(`result=error reason=${reason}`));
		});
	}

	test('a slow upstream times out and is not cached', async () => {
		reset('slow');
		const client = createBanedagbokaClient({timeoutMs: 100, log: quiet});
		const started = Date.now();
		await assert.rejects(client.getWeek(origin, 33848, '2026-11-30'), e => e instanceof UpstreamError && e.reason === 'timeout');
		assert.ok(Date.now() - started < 550, 'gave up before the upstream answered');
		assert.equal(client.cacheSize(), 0);
	});

	test('an unreachable upstream is a network failure', async () => {
		const client = createBanedagbokaClient({log: quiet});
		await assert.rejects(client.getWeek('http://127.0.0.1:1', 1, '2026-11-30'), e => e instanceof UpstreamError && e.reason === 'network');
	});

	test('at most 4 upstream calls run at once', async () => {
		reset('ok');
		const client = createBanedagbokaClient({log: quiet});
		const weeks = Array.from({length: 10}, (_, i) => new Date(Date.UTC(2027, 0, 4 + 7 * i)).toISOString().slice(0, 10));
		await Promise.all(weeks.map(week => client.getWeek(origin, 33848, week)));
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

	test('the cache is bounded', async () => {
		reset('ok');
		const client = createBanedagbokaClient({maxEntries: 2, log: quiet});
		for (const week of ['2026-11-30', '2026-12-07', '2026-12-14']) {
			await client.getWeek(origin, 33848, week);
		}
		assert.equal(client.cacheSize(), 2);
	});
});
