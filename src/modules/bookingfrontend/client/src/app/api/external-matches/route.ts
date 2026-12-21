/**
 * GET api/external-matches?building_id=<id>&weeks[]=<YYYY-MM-DD>…
 *
 * The matches played at the Banedagboka venues an admin has linked to the building's resources
 * (bb_resource.banedagbok_venue_unit_id) or to the building itself (bb_building.banedagbok_venue_unit_id), for the
 * citizen calendar (part of GH issue 1583).
 *
 * - The venue ids are resolved here from the PHP building and resource data; the client never sends one, so only
 *   venues an admin linked can ever be fetched. So is each resource's court filter
 *   (bb_resource.banedagbok_court_name): empty shows the venue's matches on every court, set only those played
 *   on that court; a filter that matches none is logged (external-matches-handler.ts).
 * - A resource's own venue wins. The building's venue is for the resources without one: each shows the matches on the
 *   courts the building links to it (banedagbok_court_links). The matches on a court without a link are answered apart,
 *   in `lane`, never in `weeks`; those on a court linked only to hidden or inactive resources are not answered at all.
 * - A venue is asked once, also when it is both the building's and a resource's own.
 * - Upstream failures answer 200 with a status: the last good matches while there are any (`stale`),
 *   otherwise none. A failing venue is not called again until its cooldown has passed.
 *   400 is only for invalid input. The logic is in external-matches-handler.ts.
 * - EXTERNAL_MATCHES_DISABLED=1 is the installation's kill switch: nothing is fetched, and the answer is `disabled`.
 * - BANEDAGBOKA_SOURCE chooses the upstream, and `nif` is the only one: NIF's official venue matches, with
 *   NIF_CLIENT_SECRET and optionally NIF_SCOPE, NIF_DATA_BASE_URL, NIF_VENUE_MATCHES_PATH, NIF_CACHE_TTL_S; the
 *   client id is built in (nif-venue-matches.ts). Unset, empty, `handball` or any other value selects no source: nothing
 *   is fetched and the answer is `disabled`, as with the kill switch. The handball.no source is turned off on
 *   purpose; external-matches-source.ts says why and what turning it back on takes. `nif` that cannot run logs
 *   one line and answers every linked venue as unavailable.
 * - EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN points the fetch at a stub, honoured only when the build's NODE_ENV is
 *   development or test; any other NODE_ENV, unset included, counts as production (route-upstream.ts).
 */
import {NextRequest, NextResponse} from 'next/server';
import {DateTime} from 'luxon';
import {fetchSSRBuilding, fetchSSRBuildingResources} from '@/service/api/building-ssr';
import {answerExternalMatches, venueLinks} from '@/service/external-matches/external-matches-handler';
import type {ExternalMatchesQuery, VenueLinks} from '@/service/external-matches/external-matches-handler';
import {externalMatchesDisabled} from '@/service/external-matches/external-matches-source';
import {normaliseWeeks, parsePositiveInt4} from '@/service/external-matches/request-bounds';
import {courtFilterStates, externalMatchesUpstream} from '@/service/external-matches/route-upstream';

export const dynamic = 'force-dynamic';

function parseQuery(params: URLSearchParams): ExternalMatchesQuery | { error: string } {
	const buildingId = parsePositiveInt4(params.get('building_id'));
	if (buildingId === null) {
		return {error: 'building_id must be a positive integer'};
	}
	const bounded = normaliseWeeks(params.getAll('weeks[]'), DateTime.now());
	return 'error' in bounded ? bounded : {buildingId, weeks: bounded.weeks};
}

async function linkedVenues(buildingId: number): Promise<VenueLinks> {
	const [building, resources] = await Promise.all([fetchSSRBuilding(buildingId), fetchSSRBuildingResources(buildingId)]);
	return venueLinks(building, resources);
}

export async function GET(request: NextRequest) {
	const upstream = externalMatchesUpstream();
	const {httpStatus, body} = await answerExternalMatches({
		disabled: externalMatchesDisabled(process.env.EXTERNAL_MATCHES_DISABLED, upstream.source),
		parseQuery: () => parseQuery(request.nextUrl.searchParams),
		linkedVenues,
		upstreamOrigin: upstream.origin,
		client: upstream.client,
		warn: line => console.warn(line),
		courtFilterStates: courtFilterStates(),
	});
	return NextResponse.json(body, {status: httpStatus, headers: {'Cache-Control': 'no-store'}});
}
