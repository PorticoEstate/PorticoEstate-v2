// The checkbox of the lane «Bane (Banedagboka)» in the calendar's resource filter (part of GH issue 1583): the real
// CalendarWrapper, its context and the filter, rendered again after each click, with the server's data and the design
// system's inputs replaced. Ticking the lane must change nothing an application, the timeslot view, the free time or the
// schedule's events are made from: the ticked resources, the view and the events stay as they are.
// Run: yarn test:unit
import {test, describe, beforeEach} from 'node:test';
import assert from 'node:assert/strict';
import {stubs} from '../../test/client-modules.mjs';
import * as React from 'react';
import {renderToStaticMarkup} from 'react-dom/server';
import {QueryClient, QueryClientProvider} from '@tanstack/react-query';

const MONDAY = '2026-11-30';
const NEXT_MONDAY = '2026-12-07';
const resource = (id, rest = {}) => ({id, name: `R${id}`, building_id: 190, sort: id, simple_booking: 0, simple_booking_start_date: null, ...rest});
const RESOURCES = [resource(1), resource(2), resource(9, {simple_booking: 1, simple_booking_start_date: 1})];
const BUILDING = {id: 190, name: 'Hallen', banedagbok_venue_unit_id: 33848};
const SCHEDULE = [1, 2].map(id => ({id, type: 'allocation', from_: '2026-12-03T10:00:00', to_: '2026-12-03T11:00:00', resources: [{id, name: `R${id}`}]}));
const row = (id, resource_ids, day = '2026-12-03') => ({
	id, resource_ids, from_: `${day}T12:00:00+01:00`, to_: `${day}T13:00:00+01:00`, home_team: 'Heim', away_team: 'Borte', tournament: '', place_name: 'Bane 2',
});
const ANSWER = {status: 'ok', weeks: {[MONDAY]: [row('bdb-1', [1])]}, lane: {weeks: {[MONDAY]: [row('bdb-2', [])]}}};

/** What the page is made from, and what it showed last. */
const page = globalThis.__lanePage = {React, resources: RESOURCES, building: BUILDING, schedule: SCHEDULE, mobile: false};
globalThis.window = {innerWidth: 1280};

// A server render keeps no state, so useState keeps it here between two renders, by the order of the calls.
stubs.react = `
	const {React} = globalThis.__lanePage;
	export * from ${JSON.stringify(import.meta.resolve('react'))};
	export default React;
	export const useState = initial => {
		const {states} = globalThis.__lanePage, i = globalThis.__lanePage.calls++;
		if (!(i in states)) states[i] = typeof initial === 'function' ? initial() : initial;
		return [states[i], value => { states[i] = typeof value === 'function' ? value(states[i]) : value; }];
	};`;
const nothing = names => names.map(name => `export const ${name} = () => null;`).join('\n');
stubs['@digdir/designsystemet-react'] = `
	const {React} = globalThis.__lanePage;
	const input = props => { globalThis.__lanePage.inputs.push(props); return React.createElement('label', {id: props.id}, props.label, props.description); };
	export const Checkbox = input, Radio = input;
	export const Fieldset = ({children}) => React.createElement('fieldset', null, children);
	Fieldset.Legend = Fieldset.Description = ({children}) => React.createElement('p', null, children);
	export const Paragraph = ({children}) => React.createElement('p', null, children);
	export const Button = React.forwardRef((props, ref) => { globalThis.__lanePage.buttons.push(props); return React.createElement('button', {'aria-label': props['aria-label']}, props.children); });`;
stubs['@/components/building-calendar/building-calendar-client'] = `
	import {useCalenderViewMode, useEnabledResources} from '@/components/building-calendar/calendar-context';
	export default ({events, externalMatches, onDateChange, initialEnabledResources}) => {
		globalThis.__lanePage.shown = {ticked: [...useEnabledResources().enabledResources], initial: [...initialEnabledResources], view: useCalenderViewMode(), events};
		Object.assign(globalThis.__lanePage, {externalMatches, onDateChange});
		return null;
	};`;
stubs['@/service/hooks/api-hooks'] = `
	export const useBuildingSchedule = () => ({data: globalThis.__lanePage.schedule});
	export const useOrganizationSchedule = useBuildingSchedule;
	export const usePartialApplications = () => ({data: undefined});`;
stubs['@/service/api/building'] = `
	export const useBuilding = () => ({data: globalThis.__lanePage.building});
	export const useBuildingResources = () => ({data: globalThis.__lanePage.resources});`;
stubs['@/service/hooks/is-mobile'] = 'export const useIsMobile = () => globalThis.__lanePage.mobile;';
stubs['@/app/i18n/ClientTranslationProvider'] = 'const t = key => key; export const useTrans = () => t;';
stubs['@/components/layout/header/shopping-cart/shopping-cart-content'] = nothing(['applicationTimeToLux']);
stubs['@/components/hospitality-notice/hospitality-notice'] = nothing(['HospitalityLine']);
stubs['@/components/building-calendar/modules/resource-filter/resource-info-popper/resource-info-popper'] = 'export default () => null;';
stubs['@/components/dialog/mobile-dialog'] = `
	const {React} = globalThis.__lanePage;
	export default ({open, dialogId, title, footer, onClose, children}) => open
		? React.createElement('dialog', {id: dialogId}, title, children, typeof footer === 'function' ? footer(onClose) : footer)
		: null;`;
stubs['@navikt/aksel-icons'] = nothing(['InformationSquareIcon']);
const {default: CalendarWrapper} = await import('@/components/building-calendar/CalendarWrapper');

function render(props = {}) {
	const queryClient = new QueryClient();
	Object.entries(page.answers).forEach(([monday, answer]) => queryClient.setQueryData(['buildingExternalMatches', 190, monday], answer));
	page.queries = queryClient.getQueryCache();
	Object.assign(page, {inputs: [], buttons: [], calls: 0});
	page.html = renderToStaticMarkup(React.createElement(QueryClientProvider, {client: queryClient}, React.createElement(CalendarWrapper, {
		initialDate: new Date('2026-12-03T00:00:00'), initialFreeTime: {}, buildingId: 190, building: page.building, resources: page.resources, seasons: [], ...props,
	})));
	return page.shown;
}
const LANE = 'external-match-lane';
const input = value => page.inputs.find(props => props.value === value);
const ticked = () => page.inputs.filter(props => props.checked).map(props => props.value);
function click(value) {
	assert.ok(input(value), `the filter has no «${value}»`);
	input(value).onChange();
	return render();
}
/** The calendar shows the days from `start` to `end` (not included), and fetches the week after them too. */
function show(start, end) {
	page.onDateChange({start: new Date(`${start}T00:00:00`), end: new Date(`${end}T00:00:00`)});
	return render();
}

beforeEach(() => {
	Object.assign(page, {states: [], resources: RESOURCES, building: BUILDING, mobile: false, answers: {[MONDAY]: ANSWER}});
	page.schedule = SCHEDULE;
});

describe('the lane\'s checkbox', () => {
	test('ticks and unticks itself, with its name and what it does', () => {
		render();
		assert.deepEqual(ticked(), []);
		click(LANE);
		assert.deepEqual(ticked(), [LANE]);
		assert.match(page.html, /bookingfrontend\.external_match_lane<.*bookingfrontend\.external_match_lane_help/s);
		click(LANE);
		assert.deepEqual(ticked(), []);
	});

	test('leaves the ticked resources, the view and the events as they are, from every state and through every click', () => {
		const clicks = ['1', '2', 'choose_all', '9', '1', 'choose_all', 'choose_all', '9'];
		const run = withLane => {
			page.states = [];
			const seen = [render()];
			if (withLane) seen[0] = click(LANE);
			for (const value of clicks) {
				seen.push(click(value));
				if (withLane) {
					// Off and on again at each step, so every state is seen with both
					assert.deepEqual(click(LANE), seen.at(-1), `the lane unticked after ${value}`);
					assert.deepEqual(click(LANE), seen.at(-1), `the lane ticked after ${value}`);
				}
			}
			return seen;
		};
		const without = run(false);
		assert.deepEqual(without.map(state => state.ticked), [[], ['1'], ['1', '2'], [], ['9'], ['1'], ['1', '2'], [], ['9']]);
		assert.deepEqual(without.map(state => state.view), ['calendar', 'calendar', 'calendar', 'calendar', 'timeslots', 'calendar', 'calendar', 'calendar', 'timeslots']);
		assert.deepEqual(run(true), without);
	});

	test('is not ticked by a resource or by «Velg alle», and stays ticked through them', () => {
		render();
		['1', 'choose_all', 'choose_all'].forEach(click);
		assert.equal(input(LANE).checked, false);
		[LANE, '1', 'choose_all', 'choose_all', '9'].forEach(click);
		assert.equal(input(LANE).checked, true);
	});

	for (const mobile of [false, true]) {
		test(`is there in every week and view, and keeps its tick${mobile ? ', in the mobile dialog too' : ''}`, () => {
			page.mobile = mobile;
			render();
			click(LANE);
			for (const [start, end, why] of [
				['2026-11-23', '2026-11-30', 'the week before its match'],
				['2026-11-30', '2026-12-07', 'the week of its match'],
				['2026-12-07', '2026-12-14', 'the week after'],
				['2026-12-09', '2026-12-10', 'a day'],
				['2027-02-01', '2027-02-08', 'a week with no answer yet'],
				['2026-11-30', '2026-12-07', 'back again'],
			]) {
				show(start, end);
				assert.equal(input(LANE)?.checked, true, why);
			}
		});
	}

	test('in a week without a match in it, changes nothing and asks for nothing', () => {
		page.answers = {[NEXT_MONDAY]: {status: 'ok', weeks: {[NEXT_MONDAY]: [row('bdb-3', [1], '2026-12-10')]}}};
		render();
		const seen = () => ({shown: page.shown, matches: page.externalMatches, asked: page.queries.getAll().map(query => query.queryKey)});
		for (const clicks of [[], ['1']]) {
			show('2026-12-07', '2026-12-14');
			clicks.forEach(click);
			const unticked = seen();
			assert.deepEqual(unticked.matches.map(match => match.id), ['bdb-3']);
			click(LANE);
			assert.deepEqual(seen(), unticked);
			click(LANE);
		}
	});

	test('is there unless every week answered says that the matches are turned off', () => {
		const withStatuses = (...statuses) => {
			page.answers = Object.fromEntries(statuses.map((status, i) => [[MONDAY, NEXT_MONDAY][i], {status, weeks: {}}]));
			page.states = [];
			render();
			show('2026-11-30', '2026-12-07');
			return !!input(LANE);
		};
		assert.equal(withStatuses(), true, 'nothing is answered yet');
		assert.equal(withStatuses('disabled'), false);
		assert.equal(withStatuses('disabled', 'disabled'), false);
		for (const status of ['ok', 'stale', 'partial', 'unavailable']) {
			assert.equal(withStatuses(status), true, status);
			assert.equal(withStatuses('disabled', status), true, `disabled and ${status}`);
		}
	});
});

describe('the lane\'s ⓘ', () => {
	const NAME = 'bookingfrontend.more info: bookingfrontend.external_match_lane';
	const info = () => page.buttons.filter(props => props['aria-label'] === NAME);
	const press = button => { button.onClick(); return render(); };
	const dialog = () => /<dialog id="external-match-lane-info">(.*?)<\/dialog>/s.exec(page.html)?.[1];
	const labels = () => [...page.html.matchAll(/<label.*?<\/label>/gs)].map(([label]) => label);

	for (const mobile of [false, true]) {
		describe(mobile ? 'in the mobile dialog' : 'beside the calendar', () => {
			beforeEach(() => { page.mobile = mobile; render(); });

			test('is one button, named after the lane, outside every checkbox\'s label', () => {
				assert.equal(info().length, 1);
				assert.ok(page.html.includes(`aria-label="${NAME}"`));
				assert.ok(labels().some(label => label.includes('external_match_lane')), 'the labels are found');
				assert.deepEqual(labels().filter(label => label.includes(NAME)), []);
			});

			test('opens the explanation and closes it, and leaves every tick, the view and the requests as they are', () => {
				for (const clicks of [[], ['1'], [LANE]]) {
					clicks.forEach(click);
					const seen = () => ({ticked: ticked(), shown: page.shown, asked: page.queries.getAll().map(query => query.queryKey)});
					const before = seen();
					assert.equal(dialog(), undefined);
					press(info()[0]);
					assert.match(dialog(), /bookingfrontend\.external_match_lane<.*bookingfrontend\.external_match_lane_info</s);
					assert.deepEqual(labels().filter(label => label.includes('external_match_lane_info')), [], 'the dialog is in no label');
					assert.deepEqual(seen(), before);
					press(page.buttons.find(props => props.children === 'common.ok'));
					assert.equal(dialog(), undefined);
					assert.deepEqual(seen(), before);
				}
			});
		});
	}

	test('is gone with the checkbox', () => {
		page.building = {...BUILDING, banedagbok_venue_unit_id: null};
		render();
		assert.deepEqual([input(LANE), info()], [undefined, []]);
	});
});

describe('where the lane has no checkbox', () => {
	test('in a building without a venue of its own, also when a resource has one', () => {
		const withVenues = (buildingVenue, resourceVenue) => {
			page.building = {...BUILDING, banedagbok_venue_unit_id: buildingVenue};
			page.resources = [resource(1), resource(2, {banedagbok_venue_unit_id: resourceVenue})];
			render();
			return !!input(LANE);
		};
		assert.deepEqual([withVenues(null, 40000), withVenues(undefined, 40000), withVenues(0, 40000), withVenues(null, null)], [false, false, false, false]);
		assert.deepEqual([withVenues(33848, 40000), withVenues(33848, null)], [true, true]);
		page.building = {id: 190, name: 'Hallen'};
		render();
		assert.equal(input(LANE), undefined, 'the building has no such key');
	});

	test('in an organisation\'s calendar', () => {
		render({buildingId: undefined, building: undefined, resources: undefined, organizationId: 5, readOnly: true, buildings: []});
		assert.equal(input(LANE), undefined);
	});
});

test('matches are asked for when the building or one of its resources has a venue, and otherwise not', () => {
	const asked = (buildingVenue, resourceVenue) => {
		page.building = {...BUILDING, banedagbok_venue_unit_id: buildingVenue};
		page.resources = [resource(1), resource(2, {banedagbok_venue_unit_id: resourceVenue})];
		render();
		return page.queries.find({queryKey: ['buildingExternalMatches', 190, MONDAY]}).options.enabled;
	};
	assert.deepEqual([asked(33848, null), asked(null, 40000), asked(33848, 40000)], [true, true, true]);
	assert.deepEqual([asked(null, null), asked(undefined, undefined), asked(0, 0)], [false, false, false]);
});
