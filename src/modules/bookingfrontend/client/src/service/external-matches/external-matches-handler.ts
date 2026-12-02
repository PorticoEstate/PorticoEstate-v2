/**
 * The logic of the `api/external-matches` route (part of GH issue 1583), apart from Next and the PHP API so
 * `node --test` can drive it: everything with a side effect comes in as a dependency, and the imports are
 * type-only.
 */
import type {BanedagbokaClient, BanedagbokaMatch, WeekResult} from './banedagboka';
import type {
	ExternalMatchesStatus,
	IExternalMatchDTO,
	IExternalMatchesResponse,
} from './external-match.types';

export interface ExternalMatchesQuery {
	buildingId: number;
	/** Mondays (YYYY-MM-DD), already bounded. */
	weeks: string[];
}

export interface ExternalMatchesDeps {
	/** The installation's kill switch: when on, nothing below is called. */
	disabled: boolean;
	/** The bounded query, or why it is refused (400). */
	parseQuery: () => ExternalMatchesQuery | { error: string };
	/** Linked venue id → the ids of the building's resources linked to it. */
	linkedVenues: (buildingId: number) => Promise<Map<number, number[]>>;
	/** The upstream origin, or null when the test seam is misconfigured. */
	upstreamOrigin: () => string | null;
	client: Pick<BanedagbokaClient, 'getWeek'>;
	warn: (line: string) => void;
}

export interface ExternalMatchesAnswer {
	httpStatus: 200 | 400;
	body: IExternalMatchesResponse | { error: string };
}

const emptyWeeks = (weeks: string[]): Record<string, IExternalMatchDTO[]> =>
	Object.fromEntries(weeks.map(week => [week, []]));

/**
 * Upstream failures answer 200 with a status, and with the last good matches while there are any;
 * 400 is only for invalid input.
 */
export async function answerExternalMatches(deps: ExternalMatchesDeps): Promise<ExternalMatchesAnswer> {
	if (deps.disabled) {
		return {httpStatus: 200, body: {status: 'disabled', weeks: {}}};
	}

	const query = deps.parseQuery();
	if ('error' in query) {
		return {httpStatus: 400, body: {error: query.error}};
	}
	const {buildingId, weeks} = query;

	let venues: Map<number, number[]>;
	try {
		venues = await deps.linkedVenues(buildingId);
	} catch (error) {
		deps.warn(`[external-matches] building=${buildingId} resources unavailable: ${(error as Error)?.message}`);
		return {httpStatus: 200, body: {status: 'unavailable', weeks: emptyWeeks(weeks)}};
	}
	if (venues.size === 0 || weeks.length === 0) {
		return {httpStatus: 200, body: {status: 'ok', weeks: emptyWeeks(weeks)}};
	}

	const origin = deps.upstreamOrigin();
	if (origin === null) {
		deps.warn('[external-matches] EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN is not an http(s) URL; nothing fetched');
		return {httpStatus: 200, body: {status: 'unavailable', weeks: emptyWeeks(weeks)}};
	}

	const tasks = weeks.flatMap(week => [...venues.entries()].map(([venueId, resourceIds]) => ({week, resourceIds, venueId})));
	const settled = await Promise.allSettled(tasks.map(task => deps.client.getWeek(origin, task.venueId, task.week)));

	const byWeek = new Map<string, Map<number, { match: BanedagbokaMatch; resourceIds: Set<number> }>>(
		weeks.map(week => [week, new Map()])
	);
	let missing = 0;
	let oldestStaleMs: number | null = null;
	for (const [index, outcome] of settled.entries()) {
		let result: WeekResult;
		if (outcome.status === 'fulfilled') {
			result = outcome.value;
		} else {
			// getWeek never rejects by contract; a rejection is a bug, answered like a failure.
			deps.warn(`[external-matches] unexpected: ${(outcome.reason as Error)?.message}`);
			result = {state: 'unavailable'};
		}
		if (result.state === 'unavailable') {
			missing++;
			continue;
		}
		if (result.state === 'stale') {
			oldestStaleMs = Math.max(oldestStaleMs ?? 0, result.ageMs);
		}
		const {week, resourceIds} = tasks[index];
		const matches = byWeek.get(week)!;
		for (const match of result.matches) {
			// The same match listed under two linked venues is shown once, on all their resources.
			const existing = matches.get(match.matchId);
			if (existing) {
				resourceIds.forEach(id => existing.resourceIds.add(id));
			} else {
				matches.set(match.matchId, {match, resourceIds: new Set(resourceIds)});
			}
		}
	}

	const status: ExternalMatchesStatus = missing === tasks.length
		? 'unavailable'
		: missing > 0 ? 'partial' : oldestStaleMs !== null ? 'stale' : 'ok';
	const body: IExternalMatchesResponse = {status, weeks: {}};
	if (oldestStaleMs !== null) {
		body.stale_age_s = Math.floor(oldestStaleMs / 1000);
	}
	byWeek.forEach((matches, week) => {
		body.weeks[week] = [...matches.values()]
			.sort((a, b) => a.match.startMillis - b.match.startMillis)
			.map(({match, resourceIds}) => ({
				id: `bdb-${match.matchId}`,
				resource_ids: [...resourceIds].sort((a, b) => a - b),
				from_: match.from_,
				to_: match.to_,
				home_team: match.home_team,
				away_team: match.away_team,
				tournament: match.tournament,
				place_name: match.place_name,
			}));
	});
	return {httpStatus: 200, body};
}
