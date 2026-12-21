/**
 * The logic of the `api/external-matches` routes (part of GH issue 1583), the matches and the courts, apart from
 * Next and the PHP API so `node --test` can drive it: everything with a side effect comes in as a dependency, and
 * the imports are type-only.
 */
import type {BanedagbokaClient, BanedagbokaMatch, WeekResult} from './banedagboka';
import type {
	ExternalMatchesStatus,
	IExternalMatchCourtsResponse,
	IExternalMatchDTO,
	IExternalMatchesResponse,
} from './external-match.types';
import type {CourtsQuery} from './request-bounds';
import type {IBuilding} from '@/service/types/Building';
import type {IResource} from '@/service/types/resource.types';

/** A building resource linked to a venue. */
export interface LinkedResource {
	id: number;
	/**
	 * Only the venue's matches on this court are shown: the resource's own court filter, or the court of the
	 * building it is linked to. null for every court.
	 */
	court: string | null;
}

/** Where a building's matches come from and where they are shown (venueLinks). */
export interface VenueLinks {
	/**
	 * Venue id → the resources that show its matches. A Map, so a venue that is both the building's and a
	 * resource's own is one entry, and is asked once.
	 */
	venues: Map<number, LinkedResource[]>;
	/** The building's own venue, whose matches on courts without a link go to the lane; null when it has none. */
	laneVenue: number | null;
	/** courtKey of the building venue's courts that have a link, also when it is to a resource that is not shown. */
	effectiveCourtKeys: Set<string>;
}

/** What the handler remembers between requests about each set court filter, so a fault is logged once per change. */
export type CourtFilterStates = Map<string, 'none' | 'some'>;

/** Court filters remembered at most; the oldest is forgotten first (a forgotten one only logs its state again). */
export const COURT_FILTER_STATES_MAX = 1_000;

/** A court name for comparison: Unicode NFC, whitespace collapsed and trimmed, lower case. */
export function courtKey(name: string): string {
	return name.normalize('NFC').replace(/\s+/g, ' ').trim().toLowerCase();
}

/**
 * The ids of the linked resources a match on `placeName` is shown on: every resource without a court filter,
 * and those whose court it is (compared with courtKey). [] when no resource takes it.
 */
export function resourcesForMatch(links: LinkedResource[], placeName: string): number[] {
	const place = courtKey(placeName);
	return links.filter(link => link.court === null || courtKey(link.court) === place).map(link => link.id);
}

/** Whether a value from the PHP data is a venue id. PHP leaves the field out when nothing is linked. */
function isVenueId(value: unknown): value is number {
	return typeof value === 'number' && Number.isSafeInteger(value) && value > 0;
}

/**
 * The venues of a building and who shows their matches, from the building and its resources as PHP returns them
 * (the resources are the active ones that are not hidden, so only those are ever shown a match).
 *
 * - A resource with a venue of its own uses that one only, with its court filter.
 * - A resource without one shows the building venue's matches on the courts the building links to it.
 * - PHP has already left out the links that do not apply (BanedagbokCourtLinkRepository::effectiveLinks), and that is
 *   not repeated here. One rule is held here too: a link never overrides a resource's own venue. The building and its
 *   resources are cached apart (building-ssr.ts), so for up to an hour a link can be older than the resource's venue.
 *   A court left without any other link then counts as not linked.
 * - A court whose links are all to resources that are not in the list (hidden or inactive) still counts as linked.
 */
export function venueLinks(
	building: Pick<IBuilding, 'banedagbok_venue_unit_id' | 'banedagbok_court_links'>,
	resources: Pick<IResource, 'id' | 'banedagbok_venue_unit_id' | 'banedagbok_court_name'>[],
): VenueLinks {
	const venues = new Map<number, LinkedResource[]>();
	const link = (venueId: number, resource: LinkedResource): void => {
		venues.set(venueId, [...(venues.get(venueId) ?? []), resource]);
	};
	const withOwnVenue = new Set<number>();
	for (const {id, banedagbok_venue_unit_id: venueId, banedagbok_court_name: court} of resources) {
		if (isVenueId(venueId)) {
			withOwnVenue.add(id);
			link(venueId, {id, court: typeof court === 'string' && court.trim() !== '' ? court : null});
		}
	}

	const laneVenue = building.banedagbok_venue_unit_id;
	const effectiveCourtKeys = new Set<string>();
	if (!isVenueId(laneVenue)) {
		return {venues, laneVenue: null, effectiveCourtKeys};
	}
	// Asked also when no court is linked: every match then goes to the lane.
	venues.set(laneVenue, venues.get(laneVenue) ?? []);
	const shown = new Set(resources.map(resource => resource.id));
	for (const {court, resource_ids} of building.banedagbok_court_links ?? []) {
		const linkedIds = resource_ids.filter(id => !withOwnVenue.has(id));
		if (linkedIds.length > 0) {
			effectiveCourtKeys.add(courtKey(court));
			linkedIds.filter(id => shown.has(id)).forEach(id => link(laneVenue, {id, court}));
		}
	}
	return {venues, laneVenue, effectiveCourtKeys};
}

/** Court names without duplicates by courtKey (the first spelling kept), sorted for display. */
export function distinctCourts(names: string[]): string[] {
	const byKey = new Map<string, string>();
	for (const name of names) {
		const key = courtKey(name);
		if (key !== '' && !byKey.has(key)) {
			byKey.set(key, name);
		}
	}
	return [...byKey.values()].sort((a, b) => a.localeCompare(b, 'nb'));
}

export interface ExternalMatchesQuery {
	buildingId: number;
	/** Mondays (YYYY-MM-DD), already bounded. */
	weeks: string[];
}

export interface ExternalMatchesDeps {
	/** The kill switch is on or no source is selected (externalMatchesDisabled): nothing below is called. */
	disabled: boolean;
	/** The bounded query, or why it is refused (400). */
	parseQuery: () => ExternalMatchesQuery | { error: string };
	/** The building's venues and links (venueLinks); rejects when the building or its resources cannot be read. */
	linkedVenues: (buildingId: number) => Promise<VenueLinks>;
	/** The upstream origin, or null when the test seam is misconfigured. */
	upstreamOrigin: () => string | null;
	client: Pick<BanedagbokaClient, 'getWeek'>;
	warn: (line: string) => void;
	/** Kept by the caller between requests (see reportCourtFilters). */
	courtFilterStates: CourtFilterStates;
}

export interface ExternalMatchesAnswer {
	httpStatus: 200 | 400;
	body: IExternalMatchesResponse | { error: string };
}

const emptyWeeks = (weeks: string[]): Record<string, IExternalMatchDTO[]> =>
	Object.fromEntries(weeks.map(week => [week, []]));

/** A match and the resources that show it. */
interface PlacedMatch {
	match: BanedagbokaMatch;
	resourceIds: Set<number>;
}

/** One week's matches as they are sent: by start time, and the allow-listed fields only. */
const toDTOs = (matches: PlacedMatch[]): IExternalMatchDTO[] => [...matches]
	.sort((a, b) => a.match.startMillis - b.match.startMillis)
	.map(({match, resourceIds}) => ({
		id: `bdb-${match.matchId}`,
		resource_ids: [...resourceIds].sort((a, b) => a - b),
		from_: match.from_,
		to_: match.to_,
		home_team: match.home_team,
		away_team: match.away_team,
		...(match.home_team_full !== undefined ? {home_team_full: match.home_team_full} : {}),
		...(match.away_team_full !== undefined ? {away_team_full: match.away_team_full} : {}),
		tournament: match.tournament,
		place_name: match.place_name,
	}));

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

	let building: VenueLinks;
	try {
		building = await deps.linkedVenues(buildingId);
	} catch (error) {
		deps.warn(`[external-matches] building=${buildingId} resources unavailable: ${(error as Error)?.message}`);
		return {httpStatus: 200, body: {status: 'unavailable', weeks: emptyWeeks(weeks)}};
	}
	const {venues, laneVenue, effectiveCourtKeys} = building;
	if (venues.size === 0 || weeks.length === 0) {
		return {httpStatus: 200, body: {status: 'ok', weeks: emptyWeeks(weeks)}};
	}

	const origin = deps.upstreamOrigin();
	if (origin === null) {
		deps.warn('[external-matches] EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN is not an http(s) URL; nothing fetched');
		return {httpStatus: 200, body: {status: 'unavailable', weeks: emptyWeeks(weeks)}};
	}

	const tasks = weeks.flatMap(week => [...venues.entries()].map(([venueId, links]) => ({week, links, venueId})));
	const settled = await Promise.allSettled(tasks.map(task => deps.client.getWeek(origin, task.venueId, task.week)));

	const byWeek = new Map<string, Map<number, PlacedMatch>>(weeks.map(week => [week, new Map()]));
	/** Week → the matches at the building's own venue. */
	const atLaneVenue = new Map<string, BanedagbokaMatch[]>();
	/** Venue → its matches in the requested weeks (matchId → court), before any court filter. */
	const atVenue = new Map<number, Map<number, string>>();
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
		const {week, links, venueId} = tasks[index];
		const matches = byWeek.get(week)!;
		const seen = atVenue.get(venueId) ?? new Map<number, string>();
		atVenue.set(venueId, seen);
		if (venueId === laneVenue) {
			atLaneVenue.set(week, result.matches);
		}
		for (const match of result.matches) {
			seen.set(match.matchId, match.place_name);
			const resourceIds = resourcesForMatch(links, match.place_name);
			if (resourceIds.length === 0) {
				continue;
			}
			// The same match listed under two linked venues is shown once, on all their resources.
			const existing = matches.get(match.matchId);
			if (existing) {
				resourceIds.forEach(id => existing.resourceIds.add(id));
			} else {
				matches.set(match.matchId, {match, resourceIds: new Set(resourceIds)});
			}
		}
	}

	reportCourtFilters(venues, atVenue, deps);

	const status: ExternalMatchesStatus = missing === tasks.length
		? 'unavailable'
		: missing > 0 ? 'partial' : oldestStaleMs !== null ? 'stale' : 'ok';
	const body: IExternalMatchesResponse = {status, weeks: {}};
	if (oldestStaleMs !== null) {
		body.stale_age_s = Math.floor(oldestStaleMs / 1000);
	}
	// Decided here, not in the loop: a match no resource shows at the building's venue may be shown through another.
	const laneWeeks = emptyWeeks(weeks);
	byWeek.forEach((matches, week) => {
		body.weeks[week] = toDTOs([...matches.values()]);
		laneWeeks[week] = toDTOs((atLaneVenue.get(week) ?? [])
			.filter(match => !matches.has(match.matchId) && !effectiveCourtKeys.has(courtKey(match.place_name)))
			.map(match => ({match, resourceIds: new Set<number>()})));
	});
	if (Object.values(laneWeeks).some(week => week.length > 0)) {
		body.lane = {weeks: laneWeeks};
	}
	return {httpStatus: 200, body};
}

export interface ExternalMatchCourtsDeps {
	/** The kill switch is on or no source is selected (externalMatchesDisabled): nothing below is called. */
	disabled: boolean;
	/** The `resource_id` asked for, or null when it is not a positive integer (400). */
	resourceId: number | null;
	/** The venue the resource is linked to, as the PHP resource data gives it; rejects when it cannot be read. */
	linkedVenue: (resourceId: number) => Promise<unknown>;
	/** The upstream origin, or null when the test seam is misconfigured. */
	upstreamOrigin: () => string | null;
	client: Pick<BanedagbokaClient, 'knownCourts'>;
}

export interface ExternalMatchCourtsAnswer {
	httpStatus: 200 | 400;
	body: IExternalMatchCourtsResponse | { error: string };
}

/**
 * The court names held in memory for the venue a resource is linked to, for the admin's court hint. Never calls
 * the upstream. An unreadable resource is not logged: the route is anonymous, and an unknown id is not a fault of
 * ours.
 */
export async function answerExternalMatchCourts(deps: ExternalMatchCourtsDeps): Promise<ExternalMatchCourtsAnswer> {
	if (deps.disabled) {
		return {httpStatus: 200, body: {status: 'disabled', courts: []}};
	}
	if (deps.resourceId === null) {
		return {httpStatus: 400, body: {error: 'resource_id must be a positive integer'}};
	}
	let venueId: unknown;
	try {
		venueId = await deps.linkedVenue(deps.resourceId);
	} catch {
		return {httpStatus: 200, body: {status: 'unavailable', courts: []}};
	}
	if (!isVenueId(venueId)) {
		return {httpStatus: 200, body: {status: 'unlinked', courts: []}};
	}
	const origin = deps.upstreamOrigin();
	return {httpStatus: 200, body: {status: 'ok', courts: origin === null ? [] : distinctCourts(deps.client.knownCourts(origin, venueId))}};
}

export interface BuildingCourtsDeps {
	buildingId: number;
	/** The venue saved on the building, as the PHP building data gives it; rejects when it cannot be read. */
	savedVenue: (buildingId: number) => Promise<unknown>;
	/** The upstream origin, or null when the test seam is misconfigured. */
	upstreamOrigin: () => string | null;
	client: Pick<BanedagbokaClient, 'courts'>;
}

/**
 * The courts with a match to come at the venue saved on a building, for the admin's court table. Unlike a resource's,
 * this may call the upstream, through the calendar's own cache (BanedagbokaClient.courts). Without an answer to show it
 * is `unavailable`, so the admin is not told that the venue has no courts.
 */
export async function answerBuildingCourts(deps: BuildingCourtsDeps): Promise<ExternalMatchCourtsAnswer> {
	let venueId: unknown;
	try {
		venueId = await deps.savedVenue(deps.buildingId);
	} catch {
		return {httpStatus: 200, body: {status: 'unavailable', courts: []}};
	}
	if (!isVenueId(venueId)) {
		return {httpStatus: 200, body: {status: 'unlinked', courts: []}};
	}
	const origin = deps.upstreamOrigin();
	const result = origin === null ? null : await deps.client.courts(origin, venueId);
	return result === null || result.state === 'unavailable'
		? {httpStatus: 200, body: {status: 'unavailable', courts: []}}
		: {httpStatus: 200, body: {status: 'ok', courts: distinctCourts(result.courts)}};
}

export interface CourtsRequestDeps {
	/** The kill switch is on or no source is selected (externalMatchesDisabled): nothing below is called. */
	disabled: boolean;
	/** What is asked for (parseCourtsQuery), or why it is refused (400). */
	query: CourtsQuery;
	/** The venue the resource is linked to (ExternalMatchCourtsDeps.linkedVenue). */
	resourceVenue: ExternalMatchCourtsDeps['linkedVenue'];
	/** The venue saved on the building (BuildingCourtsDeps.savedVenue). */
	buildingVenue: BuildingCourtsDeps['savedVenue'];
	upstreamOrigin: () => string | null;
	client: Pick<BanedagbokaClient, 'knownCourts' | 'courts'>;
}

/** The courts route: a resource's court hint from memory, or a building's courts. */
export async function answerCourtsRequest(deps: CourtsRequestDeps): Promise<ExternalMatchCourtsAnswer> {
	const {disabled, query, upstreamOrigin, client} = deps;
	if (disabled) {
		return {httpStatus: 200, body: {status: 'disabled', courts: []}};
	}
	if ('error' in query) {
		return {httpStatus: 400, body: {error: query.error}};
	}
	return 'buildingId' in query
		? answerBuildingCourts({buildingId: query.buildingId, savedVenue: deps.buildingVenue, upstreamOrigin, client})
		: answerExternalMatchCourts({disabled, resourceId: query.resourceId, linkedVenue: deps.resourceVenue, upstreamOrigin, client});
}

/**
 * A court filter that matches nothing looks to citizens exactly like a week without matches, so when a set filter
 * matches none of the N ≥ 1 matches its venue has in the requested weeks, one line says so (the courts the venue
 * does have are listed, to show a rename or a typo), and one more when it matches again. Logged per change of that
 * state, never per request. A venue with no match in the requested weeks, or no answer, changes nothing. N counts
 * the requested weeks only, so a week with matches on the venue's other courts alone also logs the line.
 */
function reportCourtFilters(
	venues: Map<number, LinkedResource[]>,
	atVenue: Map<number, Map<number, string>>,
	deps: Pick<ExternalMatchesDeps, 'warn' | 'courtFilterStates'>,
): void {
	for (const [venueId, links] of venues) {
		const seen = atVenue.get(venueId);
		if (!seen || seen.size === 0) {
			continue;
		}
		const places = [...seen.values()];
		const filters = new Map<string, string>();
		for (const link of links) {
			if (link.court !== null && !filters.has(courtKey(link.court))) {
				filters.set(courtKey(link.court), link.court.replace(/\s+/g, ' ').trim().slice(0, 200));
			}
		}
		filters.forEach((court, key) => {
			const state = places.some(place => courtKey(place) === key) ? 'some' : 'none';
			const stateKey = `${venueId}|${key}`;
			const previous = deps.courtFilterStates.get(stateKey);
			if (state === 'none' && previous !== 'none') {
				const courts = [...new Set(places.filter(place => place !== ''))].sort().join(' | ') || '-';
				deps.warn(`[external-matches] court filter «${court}» matched none of ${seen.size} at venue ${venueId}; courts there: ${courts}`);
			} else if (state === 'some' && previous === 'none') {
				deps.warn(`[external-matches] court filter «${court}» matches again at venue ${venueId}`);
			}
			deps.courtFilterStates.delete(stateKey);
			while (deps.courtFilterStates.size >= COURT_FILTER_STATES_MAX) {
				const oldest = deps.courtFilterStates.keys().next().value;
				if (oldest === undefined) {
					break;
				}
				deps.courtFilterStates.delete(oldest);
			}
			deps.courtFilterStates.set(stateKey, state);
		});
	}
}
