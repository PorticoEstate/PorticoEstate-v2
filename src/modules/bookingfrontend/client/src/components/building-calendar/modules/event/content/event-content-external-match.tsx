import React, {FC} from 'react';
import {DateTime} from "luxon";
import {Tooltip} from "@digdir/designsystemet-react";
import styles from './event-content-external-match.module.scss';
import {FCallExternalMatchEvent, FCEventContentArg} from "@/components/building-calendar/building-calendar.types";
import {useTrans} from "@/app/i18n/ClientTranslationProvider";
import {formatTimeStamp} from "@/service/util";
import CanvasEventContent from "./canvas-event-content";

interface EventContentExternalMatchProps {
	eventInfo: FCEventContentArg<FCallExternalMatchEvent>;
	/** The list views render one row per event. */
	list?: boolean;
}

/**
 * A Banedagboka match (part of GH issue 1583): «{home} – {away}», the time and the source label.
 *
 * In the time grid it is drawn by the canvas renderer like every other event, so the layout rules decide by height
 * what fits; the source label takes the organizer's line, and the shortest tiles show the teams instead of the time
 * (see canvas-render/eventTypeComponents.ts). The list views show it as a row, as they show every event.
 * The tooltip names the tournament and the source, and in the time grid the match and its time first: a short tile
 * does not show the time, and a match has no popper. Where the shown team names differ from the source's (NIF's
 * «Gøy HK 7 - KSr 7» is shown as «Gøy HK 7 KSr 7»), the tooltip gives them as the source writes them. There is no
 * link and nothing to click.
 * A match in the lane is on a court no resource stands for, so its tooltip and its name for a screen reader also say
 * the lane and the court.
 */
const EventContentExternalMatch: FC<EventContentExternalMatchProps> = ({eventInfo, list = false}) => {
	const t = useTrans();
	const match = eventInfo.event.extendedProps.source;
	const teams = `${match.home_team} – ${match.away_team}`;
	const fullTeams = `${match.home_team_full ?? match.home_team} – ${match.away_team_full ?? match.away_team}`;
	const time = `${formatTimeStamp(DateTime.fromISO(match.from_))} – ${formatTimeStamp(DateTime.fromISO(match.to_))}`;
	const label = t('bookingfrontend.external_match_label');
	const lane = match.lane ? [t('bookingfrontend.external_match_lane'), match.place_name].filter(Boolean).join(': ') : null;
	const source = [lane, match.tournament, t('bookingfrontend.external_match_source')].filter(Boolean).join(' · ');

	if (list) {
		return (
			<Tooltip content={fullTeams !== teams ? `${fullTeams} · ${source}` : source}>
				<div className={styles.listRow} tabIndex={0}>
					<span className={styles.teams}>{teams}</span>
					<span className={styles.time}>{time}</span>
					<span className={styles.label}>{label}</span>
				</div>
			</Tooltip>
		);
	}

	// A canvas holds no text a screen reader can read, so the tile is an image named after the match.
	return (
		<Tooltip content={`${fullTeams} · ${time} · ${source}`}>
			<div
				className={styles.tile}
				tabIndex={0}
				role="img"
				aria-label={[teams, time, label, lane].filter(Boolean).join(', ')}
			>
				<CanvasEventContent eventInfo={eventInfo}/>
			</div>
		</Tooltip>
	);
};

export default EventContentExternalMatch;
