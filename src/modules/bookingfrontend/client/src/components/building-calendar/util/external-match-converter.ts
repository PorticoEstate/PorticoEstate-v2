import {DateTime} from "luxon";
import styles from "@/components/building-calendar/building-calender.module.scss";
import {FCallBaseEvent, FCallExternalMatchEvent} from "@/components/building-calendar/building-calendar.types";
import {isExternalMatchVisible} from "@/components/building-calendar/util/external-match-lane";
import type {IExternalMatch} from "@/service/external-matches/external-match.types";

export {isExternalMatchVisible};

export const isExternalMatchEvent = (event: FCallBaseEvent): event is FCallExternalMatchEvent =>
	event.extendedProps.type === 'external_match';

/** A Banedagboka match → a read-only FullCalendar event, or null when it is hidden or unreadable. */
export function FCallExternalMatchConverter(match: IExternalMatch, enabledResources: Set<string>, laneSelected: boolean): FCallExternalMatchEvent | null {
	if (!isExternalMatchVisible(match, enabledResources, laneSelected)) {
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
