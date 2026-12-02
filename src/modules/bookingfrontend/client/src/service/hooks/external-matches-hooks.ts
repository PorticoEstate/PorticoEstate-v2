import {useQueries, UseQueryResult} from "@tanstack/react-query";
import {DateTime} from "luxon";
import {fetchBuildingExternalMatches} from "@/service/api/external-matches";
import type {IExternalMatchDTO, IExternalMatchesResponse} from "@/service/external-matches/external-match.types";

const FIVE_MINUTES = 5 * 60 * 1000;

const combineWeeks = (results: UseQueryResult<IExternalMatchesResponse>[]): IExternalMatchDTO[] =>
	results.flatMap(result => (result.data ? Object.values(result.data.weeks).flat() : []));

/**
 * Banedagboka matches for the building's weeks (part of GH issue 1583), one query per Monday under its
 * own root key. NEVER merge these into ['buildingSchedule', …] or the schedule data: the application
 * form's overlap check reads that data unfiltered, and a match must not block an application.
 *
 * Disabled unless a resource on the page is linked to a venue, so an unlinked building sends nothing.
 * A failure yields no matches and no retry; the route already answers upstream failures with 200.
 */
export const useBuildingExternalMatches = ({building_id, weeks, enabled}: {
	building_id?: number;
	weeks: DateTime[];
	enabled: boolean;
}): IExternalMatchDTO[] => {
	const mondays = Array.from(new Set(weeks.map(week => week.set({weekday: 1}).toFormat("y-MM-dd"))));
	return useQueries({
		queries: mondays.map(monday => ({
			queryKey: ['buildingExternalMatches', building_id, monday],
			queryFn: () => fetchBuildingExternalMatches(building_id!, monday),
			enabled: enabled && building_id !== undefined,
			retry: false,
			staleTime: FIVE_MINUTES,
			refetchOnWindowFocus: false,
		})),
		combine: combineWeeks,
	});
};
