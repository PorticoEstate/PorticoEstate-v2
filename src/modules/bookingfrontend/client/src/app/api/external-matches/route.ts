/**
 * GET api/external-matches?building_id=<id>&weeks[]=<YYYY-MM-DD>…
 *
 * The matches played at the Banedagboka venues an admin has linked to the building's resources
 * (bb_resource.banedagbok_venue_unit_id), for the citizen calendar (part of GH issue 1583).
 *
 * - The venue ids are resolved here from the PHP resource data; the client never sends one, so only
 *   venues an admin linked can ever be fetched.
 * - Upstream failures answer 200 with no matches for that week and a status; they are never cached.
 *   400 is only for invalid input.
 * - EXTERNAL_MATCHES_DISABLED=1 is the installation's kill switch: nothing is fetched.
 * - EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN points the fetch at a stub, honoured only outside production.
 */
import {NextRequest, NextResponse} from 'next/server';
import {DateTime} from 'luxon';
import {fetchSSRBuildingResources} from '@/service/api/building-ssr';
import {createBanedagbokaClient, resolveUpstreamOrigin} from '@/service/external-matches/banedagboka';
import type {BanedagbokaClient, BanedagbokaMatch} from '@/service/external-matches/banedagboka';
import {normaliseWeeks, parsePositiveInt4} from '@/service/external-matches/request-bounds';
import type {
	ExternalMatchesStatus,
	IExternalMatchDTO,
	IExternalMatchesResponse,
} from '@/service/external-matches/external-match.types';

export const dynamic = 'force-dynamic';

/**
 * Process memory only: one cache per Next instance, lost on restart, never written to disk.
 * Kept on globalThis because `next dev` re-evaluates route modules after every server compile, which
 * would drop a module-level cache and call the upstream again inside the TTL. In production the
 * module is loaded once, so this is the same single instance.
 */
const cacheHolder = globalThis as typeof globalThis & { __banedagbokaClient?: BanedagbokaClient };
const client = cacheHolder.__banedagbokaClient ??= createBanedagbokaClient();

const respond = (body: IExternalMatchesResponse | { error: string }, status = 200) =>
	NextResponse.json(body, {status, headers: {'Cache-Control': 'no-store'}});

const emptyWeeks = (weeks: string[]): Record<string, IExternalMatchDTO[]> =>
	Object.fromEntries(weeks.map(week => [week, []]));

/** Linked venue id → the ids of the building's resources linked to it. */
async function linkedVenues(buildingId: number): Promise<Map<number, number[]>> {
	const resources = await fetchSSRBuildingResources(buildingId);
	const venues = new Map<number, number[]>();
	for (const resource of resources) {
		const venueId = resource.banedagbok_venue_unit_id;
		if (typeof venueId !== 'number' || !Number.isSafeInteger(venueId) || venueId <= 0) {
			continue;
		}
		venues.set(venueId, [...(venues.get(venueId) ?? []), resource.id]);
	}
	return venues;
}

export async function GET(request: NextRequest) {
	if (process.env.EXTERNAL_MATCHES_DISABLED === '1') {
		return respond({status: 'disabled', weeks: {}});
	}

	const params = request.nextUrl.searchParams;
	const buildingId = parsePositiveInt4(params.get('building_id'));
	if (buildingId === null) {
		return respond({error: 'building_id must be a positive integer'}, 400);
	}
	const bounded = normaliseWeeks(params.getAll('weeks[]'), DateTime.now());
	if ('error' in bounded) {
		return respond({error: bounded.error}, 400);
	}
	const {weeks} = bounded;

	let venues: Map<number, number[]>;
	try {
		venues = await linkedVenues(buildingId);
	} catch (error) {
		console.warn(`[external-matches] building=${buildingId} resources unavailable: ${(error as Error)?.message}`);
		return respond({status: 'unavailable', weeks: emptyWeeks(weeks)});
	}
	if (venues.size === 0 || weeks.length === 0) {
		return respond({status: 'ok', weeks: emptyWeeks(weeks)});
	}

	const origin = resolveUpstreamOrigin(process.env.NODE_ENV, process.env.EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN);
	if (origin === null) {
		console.warn('[external-matches] EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN is not an http(s) URL; nothing fetched');
		return respond({status: 'unavailable', weeks: emptyWeeks(weeks)});
	}

	const tasks = weeks.flatMap(week => [...venues.entries()].map(([venueId, resourceIds]) => ({week, resourceIds, venueId})));
	const results = await Promise.allSettled(tasks.map(task => client.getWeek(origin, task.venueId, task.week)));

	const byWeek = new Map<string, Map<number, { match: BanedagbokaMatch; resourceIds: Set<number> }>>(
		weeks.map(week => [week, new Map()])
	);
	let failed = 0;
	results.forEach((result, index) => {
		if (result.status === 'rejected') {
			failed++;
			return;
		}
		const {week, resourceIds} = tasks[index];
		const matches = byWeek.get(week)!;
		for (const match of result.value) {
			// The same match listed under two linked venues is shown once, on all their resources.
			const existing = matches.get(match.matchId);
			if (existing) {
				resourceIds.forEach(id => existing.resourceIds.add(id));
			} else {
				matches.set(match.matchId, {match, resourceIds: new Set(resourceIds)});
			}
		}
	});

	const status: ExternalMatchesStatus = failed === 0 ? 'ok' : failed === tasks.length ? 'unavailable' : 'partial';
	const body: IExternalMatchesResponse = {status, weeks: {}};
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
	return respond(body);
}
