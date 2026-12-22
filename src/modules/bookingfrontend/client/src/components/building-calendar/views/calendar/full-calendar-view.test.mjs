// The hours the citizen calendar draws only for a match in the lane «Bane (Banedagboka)» (part of GH issue 1583): the
// real FullCalendarView with its effects, and what it hands to FullCalendar. Those hours look closed, once, on every day
// shown, and nothing that can be selected changes.
// Run: yarn test:unit
import {test, describe, beforeEach} from 'node:test';
import assert from 'node:assert/strict';
import {stubs} from '../../../../test/client-modules.mjs';
import * as React from 'react';
import {renderToStaticMarkup} from 'react-dom/server';
import {DateTime, Settings} from 'luxon';

const page = globalThis.__gridPage = {React};
// A server render keeps no state and runs no effects: useState keeps it here between two renders, by the order of the
// calls, and the effects are run after each render.
stubs.react = `
	const {React} = globalThis.__gridPage;
	export * from ${JSON.stringify(import.meta.resolve('react'))};
	export default React;
	export const useState = initial => {
		const {states} = globalThis.__gridPage, i = globalThis.__gridPage.calls++;
		if (!(i in states)) states[i] = typeof initial === 'function' ? initial() : initial;
		return [states[i], value => { states[i] = typeof value === 'function' ? value(states[i]) : value; }];
	};
	export const useEffect = effect => { globalThis.__gridPage.effects.push(effect); };`;
stubs['@fullcalendar/react'] = 'export default props => { globalThis.__gridPage.calendar = props; return null; };';
for (const plugin of ['interaction', 'daygrid', 'timegrid', 'list']) {
	stubs[`@fullcalendar/${plugin}`] = 'export default {};';
}
for (const content of ['', '/event-content-temp', '/event-content-list', '/event-content-all-day', '/event-content-external-match']) {
	stubs[`@/components/building-calendar/modules/event/content${content}`] = 'export default () => null;';
}
stubs['@/components/building-calendar/building-calender.module.scss'] = 'export default {closedHours: "closedHours"};';
stubs['@/service/hooks/is-mobile'] = 'export const useIsMobile = () => false;';
stubs['@/service/hooks/api-hooks'] = `
	export const useBookingUser = () => ({data: undefined}), usePartialApplications = useBookingUser, useUpdatePartialApplication = useBookingUser;
	export const useServerSettings = () => ({data: {bookingfrontend_config: {close_calendar_without_season: globalThis.__gridPage.closeWithoutSeason}}});`;
stubs['@/service/api/building'] = 'export const useBuilding = () => ({data: undefined}), useBuildingResources = useBuilding;';
stubs['@/components/toast/toast-context'] = 'export const useToast = () => ({addToast: toast => globalThis.__gridPage.said.push(toast.messageId)});';
stubs['@/app/i18n/ClientTranslationProvider'] = 'export const useTrans = () => key => key;';
stubs['@/components/building-calendar/calendar-context'] = `
	export const useCurrentBuilding = () => 190, useIsOrganization = () => false, useTempEvents = () => ({tempEvents: {}});
	export const useEnabledResources = () => ({enabledResources: new Set(globalThis.__gridPage.ticked)});
	export const useExternalMatchLane = () => ({laneSelected: globalThis.__gridPage.laneTicked});`;
const {default: FullCalendarView} = await import('@/components/building-calendar/views/calendar/full-calendar-view');

const MONDAY = '2027-02-08';
const at = (from, to, day) => ({from_: `${day}T${from}:00`, to_: `${day}T${to}:00`});
const match = (from, to, day = '2027-02-10', rest = {lane: true, resources: [{id: -1, name: 'Bane (Banedagboka)'}]}) =>
	({type: 'external_match', id: `bdb-${day}-${from}`, ...at(from, to, day), home_team: 'Heim', away_team: 'Borte', tournament: '', ...rest});
const event = (from, to, day = '2027-02-10') => ({type: 'event', id: 1, name: 'Eige', ...at(from, to, day), resources: [{id: 970, name: 'Hall A'}]});
const season = (from, to, rest = {}) => ({
	id: 1, active: 1, from_: '2026-08-01T00:00:00', to_: '2027-06-30T23:59:59', resources: [{id: 970}], boundaries: [1, 2, 3, 4, 5, 6, 7].map(wday => ({wday, from_: `${from}:00`, to_: `${to}:00`})), ...rest,
});
const OWN_EVENT = [event('10:00', '11:30')], LANE = [match('18:00', '19:00')];

/** The calendar with `days` days shown from `from`: the hours drawn and selectable, and the hours greyed for the lane. */
function show({matches = LANE, events = [], seasons = [], from = MONDAY, days = 7} = {}) {
	const start = DateTime.fromISO(from), end = start.plus({days});
	const api = {getDate: () => start.toJSDate(), gotoDate() {}, view: {type: 'timeGridWeek'}, getEvents: () => page.calendar.events};
	Object.assign(page, {states: [], said: []});
	const render = () => {
		Object.assign(page, {calls: 0, effects: []});
		renderToStaticMarkup(React.createElement(FullCalendarView, {
			calendarRef: {current: {getApi: () => api}}, viewMode: 'timeGridWeek', setViewMode() {}, selectEvent() {}, setCurrentDate() {}, onDateChange() {},
			currentDate: start, events, externalMatches: matches, seasons,
		}));
		page.effects.forEach(effect => effect());
	};
	render();
	page.calendar.datesSet({start: start.toJSDate(), end: end.toJSDate()});
	for (let i = 0; i < 3; i++) render();
	const {slotMinTime, slotMaxTime, selectConstraint, eventConstraint} = page.calendar;
	assert.equal(eventConstraint, selectConstraint);
	const added = page.calendar.events.filter(item => item.extendedProps.source === 'lane');
	return {
		drawn: `${slotMinTime.slice(0, 5)}-${slotMaxTime.slice(0, 5)}`,
		selectable: `${selectConstraint.startTime.slice(0, 5)}-${selectConstraint.endTime.slice(0, 5)}`,
		grey: added.map(item => `${DateTime.fromJSDate(item.start).toFormat('dd.MM HH:mm')}-${DateTime.fromJSDate(item.end).toFormat('HH:mm')}`),
		added,
	};
}
const everyDay = (days, ...hours) => days.flatMap(day => hours.map(span => `${day} ${span}`));
const WEEK = ['08.02', '09.02', '10.02', '11.02', '12.02', '13.02', '14.02'];

beforeEach(() => {
	Object.assign(page, {ticked: [], laneTicked: false, closeWithoutSeason: false});
	Settings.now = () => Date.parse('2027-01-01T12:00:00');
});

describe('without a season, and an event of the building\'s own', () => {
	test('the hours drawn only for the lane look closed on every day shown, and cannot be selected, as before', () => {
		const {drawn, selectable, grey, added} = show({events: OWN_EVENT});
		assert.deepEqual([drawn, selectable], ['10:00-19:00', '10:00-11:30']);
		assert.deepEqual(grey, everyDay(WEEK, '11:30-19:00'));
		assert.deepEqual([...new Set(added.map(item => `${item.display} ${item.classNames}`))], ['background closedHours']);
	});

	test('both before and after, up to midnight', () => {
		const matches = [match('06:30', '07:30'), match('23:00', '23:50', '2027-02-12')];
		assert.deepEqual(show({events: OWN_EVENT, matches}).grey, everyDay(WEEK, '06:00-10:00', '11:30-00:00'));
	});

	test('a day view', () => {
		assert.deepEqual(show({events: OWN_EVENT, from: '2027-02-10', days: 1}).grey, ['10.02 11:30-19:00']);
		assert.deepEqual(show({events: OWN_EVENT, from: '2027-02-11', days: 1}).grey, []);
	});

	test('the summer-time week has the same hours on every day', () => {
		const shown = show({events: [event('10:00', '11:30', '2027-03-24')], matches: [match('18:00', '19:00', '2027-03-24')], from: '2027-03-22'});
		assert.deepEqual(shown.grey, everyDay(['22.03', '23.03', '24.03', '25.03', '26.03', '27.03', '28.03'], '11:30-19:00'));
	});

	test('a selection gets the same answer in those hours as without the match: they are not marked as closed time', () => {
		const answer = matches => {
			show({events: OWN_EVENT, matches});
			const allowed = page.calendar.selectAllow({start: new Date('2027-02-11T14:00:00'), end: new Date('2027-02-11T15:00:00'), allDay: false}, null);
			return {allowed, said: page.said};
		};
		assert.deepEqual(answer(LANE), answer([]));
	});

	test('nothing is added when nothing is drawn for the lane', () => {
		assert.deepEqual(show({events: OWN_EVENT, matches: []}).grey, []);
		assert.deepEqual(show({events: OWN_EVENT, matches: [match('10:00', '11:00')]}).grey, []);
		assert.deepEqual(show().grey, [], 'the whole day is open');
		assert.deepEqual(show({events: OWN_EVENT, matches: [match('18:00', '19:00', undefined, {resources: [{id: 970, name: 'Hall A'}]})]}).grey, [], 'a match on a resource');
		page.ticked = ['970'];
		assert.deepEqual(show({events: OWN_EVENT}).grey, [], 'the lane is not ticked');
		page.laneTicked = true;
		assert.equal(show({events: OWN_EVENT}).grey.length, 7);
	});
});

describe('hours that look closed already get no second layer', () => {
	const late = [match('22:30', '23:15')];

	test('outside a season\'s hours, which FullCalendar greys', () => {
		const {drawn, selectable, grey} = show({seasons: [season('08:00', '22:00')], matches: late});
		assert.deepEqual([drawn, selectable, grey], ['08:00-23:15', '08:00-22:00', []]);
	});

	test('in a building that is closed without a season', () => {
		page.closeWithoutSeason = true;
		assert.deepEqual(show({events: OWN_EVENT}).grey, []);
	});

	test('the days after a season that ends in the week, while its last days get theirs', () => {
		const seasons = [season('08:00', '22:00', {to_: '2027-02-10T23:59:59'})];
		assert.deepEqual(show({seasons, matches: late}).grey, everyDay(['08.02', '09.02', '10.02'], '22:00-23:15'));
	});

	test('the last days of the second of two seasons, which the calendar greys itself', () => {
		const seasons = [season('08:00', '22:00', {to_: '2027-01-31T23:59:59'}), season('08:00', '22:00', {id: 2, from_: '2027-02-01T00:00:00', to_: '2027-02-10T23:59:59'})];
		assert.deepEqual(show({seasons, matches: late}).grey, []);
	});

	test('the time that has passed', () => {
		Settings.now = () => Date.parse('2027-02-10T14:00:00');
		assert.deepEqual(show({events: OWN_EVENT}).grey, ['10.02 14:00-19:00', ...everyDay(WEEK.slice(3), '11:30-19:00')]);
	});
});
