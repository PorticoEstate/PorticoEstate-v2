import {DateTime} from "luxon";
import styles from "@/components/building-calendar/building-calender.module.scss";
import {FCallBaseEvent, FCallExternalMatchEvent} from "@/components/building-calendar/building-calendar.types";
import type {IExternalMatch} from "@/service/external-matches/external-match.types";

export const isExternalMatchEvent = (event: FCallBaseEvent): event is FCallExternalMatchEvent =>
	event.extendedProps.type === 'external_match';

/**
 * True when the match is on a resource the calendar shows. Like FCallEventConverter, an empty
 * selection shows everything.
 */
export function isExternalMatchVisible(match: IExternalMatch, enabledResources: Set<string>): boolean {
	return enabledResources.size === 0 || match.resources.some(resource => enabledResources.has(resource.id.toString()));
}

/** A Banedagboka match → a read-only FullCalendar event, or null when it is hidden or unreadable. */
export function FCallExternalMatchConverter(match: IExternalMatch, enabledResources: Set<string>): FCallExternalMatchEvent | null {
	if (!isExternalMatchVisible(match, enabledResources)) {
		return null;
	}
	const start = DateTime.fromISO(match.from_);
	const end = DateTime.fromISO(match.to_);
	if (!start.isValid || !end.isValid || end <= start) {
		return null;
	}
	return {
		id: match.id,
		title: `${match.home_team} – ${match.away_team}`,
		start: start.toJSDate(),
		end: end.toJSDate(),
		allDay: false,
		editable: false,
		className: [styles.event, styles['event-external_match']],
		extendedProps: {
			type: 'external_match',
			source: match,
		},
	};
}
