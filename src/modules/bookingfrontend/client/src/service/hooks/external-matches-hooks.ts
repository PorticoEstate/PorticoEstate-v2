import {Query, useQueries, UseQueryResult} from "@tanstack/react-query";
import {DateTime} from "luxon";
import {fetchBuildingExternalMatches} from "@/service/api/external-matches";
import type {IBuildingExternalMatches, IExternalMatchesResponse} from "@/service/external-matches/external-match.types";

const FIVE_MINUTES = 5 * 60 * 1000;
const ONE_MINUTE = 60 * 1000;

/**
 * ok, stale and disabled are kept like any answer. When matches are missing (unavailable, partial), the
 * query goes stale after a minute, so the next view of the week asks again and a recovery shows up soon;
 * the route's per-venue breaker keeps those asks from reaching the upstream.
 */
const staleTimeFor = (data: IExternalMatchesResponse | undefined): number =>
	data?.status === 'unavailable' || data?.status === 'partial' ? ONE_MINUTE : FIVE_MINUTES;

const combineWeeks = (results: UseQueryResult<IExternalMatchesResponse>[]): IBuildingExternalMatches => {
	const answers = results.flatMap(result => result.data ?? []);
	return {
		resourceRows: answers.flatMap(answer => Object.values(answer.weeks ?? {}).flat()),
		laneRows: answers.flatMap(answer => Object.values(answer.lane?.weeks ?? {}).flat()),
		disabled: answers.length > 0 && answers.every(answer => answer.status === 'disabled'),
	};
};

/**
 * Banedagboka matches for the building's weeks (part of GH issue 1583), one query per Monday under its
 * own root key. NEVER merge these into ['buildingSchedule', …] or the schedule data: the application
 * form's overlap check reads that data unfiltered, and a match must not block an application.
 *
 * Disabled unless the building or a resource on the page is linked to a venue, so an unlinked building sends nothing.
 * A failure yields no matches and no immediate retry; the route already answers upstream failures with
 * 200, with the last good matches while it has them.
 */
export const useBuildingExternalMatches = ({building_id, weeks, enabled}: {
	building_id?: number;
	weeks: DateTime[];
	enabled: boolean;
}): IBuildingExternalMatches => {
	const mondays = Array.from(new Set(weeks.map(week => week.set({weekday: 1}).toFormat("y-MM-dd"))));
	return useQueries({
		queries: mondays.map(monday => ({
			queryKey: ['buildingExternalMatches', building_id, monday],
			queryFn: () => fetchBuildingExternalMatches(building_id!, monday),
			enabled: enabled && building_id !== undefined,
			retry: false,
			staleTime: (query: Query<IExternalMatchesResponse>) => staleTimeFor(query.state.data),
			refetchOnWindowFocus: false,
		})),
		combine: combineWeeks,
	});
};
