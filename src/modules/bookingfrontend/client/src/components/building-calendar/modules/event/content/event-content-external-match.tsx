import React, {FC} from 'react';
import {DateTime} from "luxon";
import {Tooltip} from "@digdir/designsystemet-react";
import styles from './event-content-external-match.module.scss';
import {FCallExternalMatchEvent, FCEventContentArg} from "@/components/building-calendar/building-calendar.types";
import {useTrans} from "@/app/i18n/ClientTranslationProvider";
import {formatTimeStamp} from "@/service/util";

interface EventContentExternalMatchProps {
	eventInfo: FCEventContentArg<FCallExternalMatchEvent>;
	/** The list views render one row per event. */
	list?: boolean;
}

/**
 * A Banedagboka match (part of GH issue 1583): the time, «{home} – {away}» and the source label.
 * The tooltip names the tournament and the source; there is no link and nothing to click.
 */
const EventContentExternalMatch: FC<EventContentExternalMatchProps> = ({eventInfo, list = false}) => {
	const t = useTrans();
	const match = eventInfo.event.extendedProps.source;
	const time = `${formatTimeStamp(DateTime.fromISO(match.from_))} – ${formatTimeStamp(DateTime.fromISO(match.to_))}`;
	const tooltip = [match.tournament, t('bookingfrontend.external_match_source')].filter(Boolean).join(' · ');

	return (
		<Tooltip content={tooltip}>
			<div className={list ? `${styles.match} ${styles.list}` : styles.match} tabIndex={0}>
				<span className={`${styles.time} text-overline`}>{time}</span>
				<span className={`${styles.teams} text-label`}>{match.home_team} – {match.away_team}</span>
				<span className={`${styles.label} text-small`}>{t('bookingfrontend.external_match_label')}</span>
			</div>
		</Tooltip>
	);
};

export default EventContentExternalMatch;
