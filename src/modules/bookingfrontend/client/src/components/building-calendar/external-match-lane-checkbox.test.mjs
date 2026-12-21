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
	export const Button = () => null;`;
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
stubs['@/components/dialog/mobile-dialog'] = 'export default ({open, children}) => open ? children : null;';
stubs['@navikt/aksel-icons'] = nothing(['InformationSquareIcon']);
const {default: CalendarWrapper} = await import('@/components/building-calendar/CalendarWrapper');

function render(props = {}) {
	const queryClient = new QueryClient();
	queryClient.setQueryData(['buildingExternalMatches', 190, MONDAY], ANSWER);
	page.queries = queryClient.getQueryCache();
	Object.assign(page, {inputs: [], calls: 0});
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

beforeEach(() => {
	Object.assign(page, {states: [], resources: RESOURCES, building: BUILDING, mobile: false});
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

	test('is in the mobile dialog too', () => {
		page.mobile = true;
		render();
		assert.ok(input(LANE));
	});
});

describe('where the lane has no checkbox', () => {
	test('in a week without a match in it', () => {
		render();
		const week = (start, end) => { page.onDateChange({start: new Date(start), end: new Date(end)}); render(); return !!input(LANE); };
		// The next week's answer is fetched ahead, and this week's is still held
		assert.equal(week('2026-11-23T00:00:00', '2026-11-30T00:00:00'), false);
		assert.equal(page.externalMatches.length, 2, 'the answer of the week after is there');
		assert.equal(week('2026-11-30T00:00:00', '2026-12-07T00:00:00'), true);
		assert.equal(week('2026-12-01T00:00:00', '2026-12-02T00:00:00'), true, 'a day view shows its week\'s');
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
