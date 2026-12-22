/**
 * The calendar's lane «Bane (Banedagboka)» (part of GH issue 1583): the matches at the building's own Banedagbok venue
 * on a court no resource is linked to (`lane` of api/external-matches).
 *
 * The lane is a row of its own in the resource filter, but it is not a resource. Its checkbox is a boolean of its own in
 * the calendar context (useExternalMatchLane) and never a member of `enabledResources`: that set is what an application,
 * the timeslot view, the free time and the schedule's events are made from. The lane decides over match tiles only.
 */
import {DateTime} from "luxon";
import type {IBuildingExternalMatches, IExternalMatch, IExternalMatchDTO} from "@/service/external-matches/external-match.types";

/** The lane's id where a tile or a colour needs one. Only in the browser: no resource has it, and it is never sent. */
export const BANEDAGBOKA_LANE_RESOURCE_ID = -1;

/**
 * The rows as the calendar renders them, one per match: a match moved to another week can be in two answers, and then
 * the last one counts. One that has a resource in any answer is not in the lane.
 */
export function toCalendarMatches(
	{resourceRows, laneRows}: IBuildingExternalMatches,
	resourceNames: ReadonlyMap<number, string>,
	laneName: string
): IExternalMatch[] {
	const byId = new Map<string, IExternalMatch>();
	const common = (row: IExternalMatchDTO) => ({
		type: 'external_match' as const,
		id: row.id,
		from_: row.from_,
		to_: row.to_,
		home_team: row.home_team,
		away_team: row.away_team,
		home_team_full: row.home_team_full,
		away_team_full: row.away_team_full,
		tournament: row.tournament,
	});
	resourceRows.forEach(row => byId.set(row.id, {
		...common(row),
		resources: row.resource_ids.map(id => ({id, name: resourceNames.get(id) ?? ''})),
	}));
	const onResource = new Set(byId.keys());
	laneRows.filter(row => !onResource.has(row.id)).forEach(row => byId.set(row.id, {
		...common(row),
		resources: [{id: BANEDAGBOKA_LANE_RESOURCE_ID, name: laneName}],
		lane: true,
		place_name: row.place_name,
	}));
	return Array.from(byId.values());
}

/**
 * True when the calendar shows the match. Like FCallEventConverter, an empty selection shows everything. Otherwise a
 * match shows with one of its resources, and a match in the lane shows with the lane's own checkbox.
 */
export function isExternalMatchVisible(match: IExternalMatch, enabledResources: ReadonlySet<string>, laneSelected: boolean): boolean {
	if (enabledResources.size === 0) {
		return true;
	}
	return match.lane
		? laneSelected
		: match.resources.some(resource => enabledResources.has(resource.id.toString()));
}

/**
 * The lane's matches between `start` and `end` (milliseconds, `end` not included). The calendar also holds the matches
 * of weeks it only fetches ahead, and those must give neither a checkbox nor a longer grid.
 */
export function laneMatchesBetween(matches: IExternalMatch[], start: number, end: number): IExternalMatch[] {
	return matches.filter(match => match.lane && Date.parse(match.from_) < end && Date.parse(match.to_) > start);
}

/** The hours a time grid covers, as FullCalendar's slotMinTime and slotMaxTime. */
export interface SlotRange {
	min: string;
	max: string;
}

/**
 * The hours to draw so that the lane's matches between `start` and `end`, the days shown, are visible: `range`, only
 * ever made wider, by the rules the calendar has for its other events (from the full hour; to midnight from 23:45 on, or
 * when the match ends the next day). `range` itself stays the limit for what can be selected, so the lane never changes
 * which times can be applied for.
 */
export function widenForLane(range: SlotRange, matches: IExternalMatch[], start: number, end: number): SlotRange {
	return laneMatchesBetween(matches, start, end).reduce<SlotRange>(({min, max}, match) => {
		const first = DateTime.fromISO(match.from_);
		const last = DateTime.fromISO(match.to_);
		if (!first.isValid || !last.isValid) {
			return {min, max};
		}
		const from = first.toFormat('HH:00:00');
		const endTime = last.toFormat('HH:mm:ss');
		const to = !first.hasSame(last, 'day') || endTime >= '23:45:00' ? '24:00:00' : endTime;
		return {min: from < min ? from : min, max: to > max ? to : max};
	}, range);
}

export interface TimeSpan {
	start: Date;
	end: Date;
}

/**
 * The hours that are drawn only for the lane's matches, on every one of `days`: what `drawn` has outside `range`. They
 * cannot be selected, so they are to look closed. The parts that `closed` covers do so already, and are left out.
 */
export function hoursDrawnForLane(range: SlotRange, drawn: SlotRange, days: DateTime[], closed: TimeSpan[]): TimeSpan[] {
	const stretches = [[drawn.min, range.min], [range.max, drawn.max]].filter(([from, to]) => from < to);
	const at = (day: DateTime, time: string) => {
		const [hour, minute] = time.split(':').map(Number);
		return day.set({hour, minute}).toJSDate();
	};
	return days.flatMap(day => stretches.flatMap(([from, to]) => closed.reduce<TimeSpan[]>(
		(open, {start, end}) => open.flatMap(span => [
			{start: span.start, end: span.end < start ? span.end : start},
			{start: span.start > end ? span.start : end, end: span.end},
		]).filter(span => span.start < span.end),
		[{start: at(day, from), end: at(day, to)}]
	)));
}
