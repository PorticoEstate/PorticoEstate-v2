/**
 * Input bounding for the public `api/external-matches` routes (part of GH issue 1583).
 *
 * The routes are anonymous, so every value that reaches the upstream or the cache key is bounded here:
 * a positive building id (never a venue id), and at most MAX_WEEKS_PER_REQUEST weeks, each normalised to
 * its Monday and kept inside a fixed window around today. Self-contained so `node --test` can load it.
 */
import {DateTime} from 'luxon';

const OSLO_ZONE = 'Europe/Oslo';

/** The widest calendar view (a month) spans six weeks. */
export const MAX_WEEKS_PER_REQUEST = 6;
/** About one year back and two years ahead of the current week. */
export const WEEKS_BACK = 53;
export const WEEKS_AHEAD = 105;
const INT4_MAX = 2_147_483_647;

/** A positive integer that fits a PostgreSQL int4, written without sign or leading zero; null otherwise. */
export function parsePositiveInt4(raw: string | null | undefined): number | null {
	if (typeof raw !== 'string' || !/^[1-9]\d{0,9}$/.test(raw)) {
		return null;
	}
	const value = Number(raw);
	return value <= INT4_MAX ? value : null;
}

/** What the courts route is asked for: the resource's venue or the building's. */
export type CourtsQuery = { resourceId: number } | { buildingId: number } | { error: string };

/**
 * The courts route's `resource_id` or `building_id`, exactly one of them. No other parameter is read: a venue id is
 * never taken from the request.
 */
export function parseCourtsQuery(params: URLSearchParams): CourtsQuery {
	if (params.has('building_id')) {
		if (params.has('resource_id')) {
			return {error: 'give either resource_id or building_id, not both'};
		}
		const buildingId = parsePositiveInt4(params.get('building_id'));
		return buildingId === null ? {error: 'building_id must be a positive integer'} : {buildingId};
	}
	const resourceId = parsePositiveInt4(params.get('resource_id'));
	return resourceId === null ? {error: 'resource_id must be a positive integer'} : {resourceId};
}

export type WeeksResult = { weeks: string[] } | { error: string };

/**
 * `weeks[]` values (YYYY-MM-DD) → the distinct Mondays they fall in, sorted. Weeks outside the window are
 * dropped silently; malformed input, no weeks, or more than MAX_WEEKS_PER_REQUEST distinct weeks is an error.
 */
export function normaliseWeeks(raw: string[], today: DateTime): WeeksResult {
	if (raw.length === 0) {
		return {error: 'weeks[] is required'};
	}
	if (raw.length > MAX_WEEKS_PER_REQUEST * 7) {
		return {error: `at most ${MAX_WEEKS_PER_REQUEST} weeks per request`};
	}
	const mondays = new Set<string>();
	for (const value of raw) {
		const date = /^\d{4}-\d{2}-\d{2}$/.test(value) ? DateTime.fromISO(value, {zone: OSLO_ZONE}) : null;
		if (!date || !date.isValid) {
			return {error: 'weeks[] must be dates in the form YYYY-MM-DD'};
		}
		mondays.add(date.startOf('week').toISODate()!);
	}
	if (mondays.size > MAX_WEEKS_PER_REQUEST) {
		return {error: `at most ${MAX_WEEKS_PER_REQUEST} weeks per request`};
	}

	const currentWeek = today.setZone(OSLO_ZONE).startOf('week');
	const first = currentWeek.minus({weeks: WEEKS_BACK}).toISODate()!;
	const last = currentWeek.plus({weeks: WEEKS_AHEAD}).toISODate()!;
	// ISO dates compare correctly as strings.
	return {weeks: [...mondays].filter(monday => monday >= first && monday <= last).sort()};
}
