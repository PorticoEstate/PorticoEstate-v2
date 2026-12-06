/**
 * GET api/external-matches?building_id=<id>&weeks[]=<YYYY-MM-DD>…
 *
 * The matches played at the Banedagboka venues an admin has linked to the building's resources
 * (bb_resource.banedagbok_venue_unit_id), for the citizen calendar (part of GH issue 1583).
 *
 * - The venue ids are resolved here from the PHP resource data; the client never sends one, so only
 *   venues an admin linked can ever be fetched.
 * - Upstream failures answer 200 with a status: the last good matches while there are any (`stale`),
 *   otherwise none. A failing venue is not called again until its cooldown has passed.
 *   400 is only for invalid input. The logic is in external-matches-handler.ts.
 * - EXTERNAL_MATCHES_DISABLED=1 is the installation's kill switch: nothing is fetched.
 * - BANEDAGBOKA_SOURCE chooses the upstream: `handball` (the default: handball.no's Banedagboka endpoint) or
 *   `nif` (NIF's official venue matches, with NIF_CLIENT_ID, NIF_CLIENT_SECRET and optionally NIF_SCOPE,
 *   NIF_DATA_BASE_URL, NIF_VENUE_MATCHES_PATH, NIF_CACHE_TTL_S). A source that cannot run logs one line and
 *   answers every linked venue as unavailable; see external-matches-source.ts and nif-venue-matches.ts.
 * - EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN points the fetch at a stub, honoured only when NODE_ENV is
 *   development or test; any other NODE_ENV, unset included, counts as production.
 */
import {NextRequest, NextResponse} from 'next/server';
import {DateTime} from 'luxon';
import {fetchSSRBuildingResources} from '@/service/api/building-ssr';
import {createBanedagbokaClient, resolveUpstreamOrigin} from '@/service/external-matches/banedagboka';
import type {BanedagbokaClient} from '@/service/external-matches/banedagboka';
import {answerExternalMatches} from '@/service/external-matches/external-matches-handler';
import type {ExternalMatchesQuery} from '@/service/external-matches/external-matches-handler';
import {selectBanedagbokaSource, unavailableClient} from '@/service/external-matches/external-matches-source';
import {createNifClientFromConfig, resolveNifConfig} from '@/service/external-matches/nif-venue-matches';
import {normaliseWeeks, parsePositiveInt4} from '@/service/external-matches/request-bounds';

export const dynamic = 'force-dynamic';

/**
 * Process memory only: one store and one set of breakers per Next instance, lost on restart, never
 * written to disk. Kept on globalThis because `next dev` re-evaluates route modules after every server
 * compile, which would drop a module-level store and call the upstream again inside the TTL. In
 * production the module is loaded once, so this is the same single instance.
 */
const cacheHolder = globalThis as typeof globalThis & {
	__banedagbokaClient?: BanedagbokaClient;
	__externalMatchesUpstream?: Upstream;
};

interface Upstream {
	client: Pick<BanedagbokaClient, 'getWeek'>;
	origin: () => string | null;
}

/**
 * The upstream BANEDAGBOKA_SOURCE chooses, made once per Next instance (the env does not change while it
 * runs), so a source that cannot run is logged once, not per request. `handball` is exactly the route as it
 * was before the switch: the same client, and the origin resolved per request.
 */
function selectUpstream(): Upstream {
	const source = selectBanedagbokaSource(process.env.BANEDAGBOKA_SOURCE);
	if (source === 'handball') {
		return {
			client: cacheHolder.__banedagbokaClient ??= createBanedagbokaClient(),
			origin: () => resolveUpstreamOrigin(process.env.NODE_ENV, process.env.EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN),
		};
	}
	if (source === 'nif') {
		const resolved = resolveNifConfig(process.env);
		if ('config' in resolved) {
			const {config} = resolved;
			return {client: createNifClientFromConfig(config), origin: () => config.dataOrigin};
		}
		console.warn(`[external-matches] BANEDAGBOKA_SOURCE=nif cannot run: ${resolved.error}; nothing is fetched`);
	} else {
		console.warn('[external-matches] BANEDAGBOKA_SOURCE is neither handball nor nif; nothing is fetched');
	}
	// unavailableClient never uses the origin; it only has to be non-null to reach the client.
	return {client: unavailableClient, origin: () => 'unconfigured:'};
}

function parseQuery(params: URLSearchParams): ExternalMatchesQuery | { error: string } {
	const buildingId = parsePositiveInt4(params.get('building_id'));
	if (buildingId === null) {
		return {error: 'building_id must be a positive integer'};
	}
	const bounded = normaliseWeeks(params.getAll('weeks[]'), DateTime.now());
	return 'error' in bounded ? bounded : {buildingId, weeks: bounded.weeks};
}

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
	const upstream = cacheHolder.__externalMatchesUpstream ??= selectUpstream();
	const {httpStatus, body} = await answerExternalMatches({
		disabled: process.env.EXTERNAL_MATCHES_DISABLED === '1',
		parseQuery: () => parseQuery(request.nextUrl.searchParams),
		linkedVenues,
		upstreamOrigin: upstream.origin,
		client: upstream.client,
		warn: line => console.warn(line),
	});
	return NextResponse.json(body, {status: httpStatus, headers: {'Cache-Control': 'no-store'}});
}
