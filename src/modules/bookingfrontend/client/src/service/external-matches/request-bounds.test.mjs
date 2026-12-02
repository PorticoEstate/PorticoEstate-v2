// Unit tests for the external-matches route's input bounding (part of GH issue 1583).
// Run: yarn test:unit
import {test, describe} from 'node:test';
import assert from 'node:assert/strict';
import {DateTime} from 'luxon';
import {normaliseWeeks, parsePositiveInt4, MAX_WEEKS_PER_REQUEST} from './request-bounds.ts';

describe('parsePositiveInt4', () => {
	test('accepts a positive int4', () => {
		assert.equal(parsePositiveInt4('1'), 1);
		assert.equal(parsePositiveInt4('184'), 184);
		assert.equal(parsePositiveInt4('2147483647'), 2147483647);
	});
	for (const raw of ['0', '-1', '01', '1.5', '1e3', ' 1', 'abc', '', '2147483648', '99999999999', null, undefined]) {
		test(`refuses ${JSON.stringify(raw)}`, () => assert.equal(parsePositiveInt4(raw), null));
	}
});

describe('normaliseWeeks', () => {
	const today = DateTime.fromISO('2026-12-02T12:00:00', {zone: 'Europe/Oslo'});

	test('a weekday is normalised to its Monday, and duplicates collapse', () => {
		assert.deepEqual(normaliseWeeks(['2026-12-02', '2026-11-30', '2026-12-06'], today), {weeks: ['2026-11-30']});
	});
	test('weeks come back sorted', () => {
		assert.deepEqual(normaliseWeeks(['2026-12-14', '2026-11-30'], today), {weeks: ['2026-11-30', '2026-12-14']});
	});
	test(`${MAX_WEEKS_PER_REQUEST} weeks are allowed, ${MAX_WEEKS_PER_REQUEST + 1} are refused`, () => {
		const mondays = Array.from({length: MAX_WEEKS_PER_REQUEST + 1}, (_, i) => DateTime.fromISO('2026-11-30').plus({weeks: i}).toISODate());
		assert.equal(normaliseWeeks(mondays.slice(0, MAX_WEEKS_PER_REQUEST), today).weeks.length, MAX_WEEKS_PER_REQUEST);
		assert.ok('error' in normaliseWeeks(mondays, today));
	});
	test('weeks outside the window (about 1 year back, 2 years ahead) are dropped', () => {
		assert.deepEqual(normaliseWeeks(['2020-01-06', '2026-11-30', '2031-01-06'], today), {weeks: ['2026-11-30']});
	});
	for (const raw of [[], ['2026-13-01'], ['2026-12-2'], ['x'], ['2026-12-02T10:00']]) {
		test(`refuses ${JSON.stringify(raw)}`, () => assert.ok('error' in normaliseWeeks(raw, today)));
	}
});
