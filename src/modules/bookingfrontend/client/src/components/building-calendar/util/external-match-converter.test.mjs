// What the citizen calendar makes of an api/external-matches answer that has matches in the lane (part of GH issue
// 1583): the real answer, through the calendar's own hook, its mapping in CalendarWrapper.tsx and the converter. The
// calendar does not show the lane yet, so a lane match must be no tile at all, and never one on a resource that does
// not exist.
// Run: yarn test:unit
import {test, describe} from 'node:test';
import assert from 'node:assert/strict';
import {existsSync, readFileSync} from 'node:fs';
import {registerHooks} from 'node:module';
import {fileURLToPath, pathToFileURL} from 'node:url';
import ts from 'typescript';
import {DateTime} from 'luxon';
import {createElement} from 'react';
import {renderToStaticMarkup} from 'react-dom/server';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';
import {answerExternalMatches, venueLinks} from '../../../service/external-matches/external-matches-handler.ts';

const SRC = new URL('../../../', import.meta.url);
const transpile = code => ts.transpileModule(code, {
	compilerOptions: {module: ts.ModuleKind.ESNext, target: ts.ScriptTarget.ES2022, jsx: ts.JsxEmit.ReactJSX},
}).outputText;

// The client's modules use the «@/» alias, extensionless imports, type imports that are not marked as such, and scss.
registerHooks({
	resolve(specifier, context, nextResolve) {
		if (!specifier.startsWith('@/')) {
			return nextResolve(specifier, context);
		}
		const base = fileURLToPath(new URL(specifier.slice(2), SRC));
		const file = ['', '.ts', '.tsx'].map(extension => base + extension).find(existsSync);
		return {url: pathToFileURL(file).href, shortCircuit: true};
	},
	load(url, context, nextLoad) {
		if (url.endsWith('.scss')) {
			return {format: 'module', source: 'export default {};', shortCircuit: true};
		}
		return url.startsWith(SRC.href) && /\.tsx?$/.test(url)
			? {format: 'module', source: transpile(readFileSync(new URL(url), 'utf8')), shortCircuit: true}
			: nextLoad(url, context);
	},
});
const {useBuildingExternalMatches} = await import('@/service/hooks/external-matches-hooks');
const {FCallExternalMatchConverter} = await import('@/components/building-calendar/util/external-match-converter');

/** CalendarWrapper's rows → matches mapping, taken from its source: the component itself cannot be loaded here. */
const toCalendarMatches = (() => {
	const source = readFileSync(new URL('../CalendarWrapper.tsx', import.meta.url), 'utf8');
	const found = /const externalMatches = useMemo\(\(\): IExternalMatch\[\] => \{([\s\S]*?)\n {4}\}, \[externalMatchRows, resources\]\);/.exec(source);
	assert.ok(found, 'the mapping is not where this test reads it');
	const body = transpile(`function map(externalMatchRows, resources) {${found[1]}}`);
	return new Function('externalMatchRows', 'resources', `${body}; return map(externalMatchRows, resources);`);
})();

const BUILDING = 190;
const MONDAY = '2026-11-30';
const RESOURCES = [{id: 970, name: 'Hall A'}, {id: 971, name: 'Hall B', banedagbok_venue_unit_id: 40000}];
const match = (matchId, place_name) => ({
	matchId, place_name, from_: '2026-12-03T20:30:00+01:00', to_: '2026-12-03T21:40:00+01:00',
	startMillis: Date.parse('2026-12-03T20:30:00+01:00'), home_team: 'Heim', away_team: 'Borte', tournament: 'Serie',
});

/** One match on each of: a resource with its own venue, a linked court, an unlinked court, a court of a hidden resource. */
const answer = await answerExternalMatches({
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

/** The calendar's tiles for the answer, with the given resources ticked. */
function tiles(body, enabledResources = new Set()) {
	const queryClient = new QueryClient();
	queryClient.setQueryData(['buildingExternalMatches', BUILDING, MONDAY], body);
	let rows;
	const Calendar = () => {
		rows = useBuildingExternalMatches({building_id: BUILDING, weeks: [DateTime.fromISO('2026-12-03')], enabled: true});
		return null;
	};
	renderToStaticMarkup(createElement(QueryClientProvider, {client: queryClient}, createElement(Calendar)));
	return toCalendarMatches(rows, RESOURCES)
		.map(calendarMatch => FCallExternalMatchConverter(calendarMatch, enabledResources))
		.filter(event => event !== null);
}
const shown = events => events.map(event => [event.id, event.extendedProps.source.resources]);

describe('the calendar and an answer with a lane match', () => {
	test('the answer has one, on the court without a link', () => {
		assert.deepEqual(answer.body.lane.weeks[MONDAY].map(row => row.id), ['bdb-3']);
	});

	test('only the matches on a resource are tiles, each on a named resource of the building', () => {
		assert.deepEqual(shown(tiles(answer.body)), [['bdb-1', [{id: 971, name: 'Hall B'}]], ['bdb-2', [{id: 970, name: 'Hall A'}]]]);
	});

	test('the tiles are those of the same answer without the lane, with any resource ticked', () => {
		const {lane, ...withoutLane} = answer.body;
		for (const ticked of [[], ['970'], ['971'], ['970', '971'], ['-1']]) {
			assert.deepEqual(tiles(answer.body, new Set(ticked)), tiles(withoutLane, new Set(ticked)), ticked.join());
		}
	});
});
