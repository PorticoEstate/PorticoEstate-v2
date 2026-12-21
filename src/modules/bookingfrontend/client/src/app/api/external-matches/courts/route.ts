/**
 * GET api/external-matches/courts?resource_id=<id>
 * GET api/external-matches/courts?building_id=<id>
 *
 * The court names of the Banedagboka venue a resource or a building is linked to (part of GH issue 1583), for the
 * admin's forms: the admin picks a court exactly as Banedagboka writes it, instead of typing it. Exactly one of the two
 * parameters; both, neither or anything but a positive integer is a 400.
 *
 * - Read-only and anonymous: court names are public, and the answer carries nothing else (not even the venue id).
 * - `resource_id`, for the court-filter hint on the resource form: Never calls the upstream. The names come from what
 *   the citizen calendar has already fetched, through the same client (fresh, or the last good answer up to 1 h old, or
 *   as old as NIF_CACHE_TTL_S when that is longer). Nothing held answers `ok` with no names.
 * - `building_id`, for the court table on the building form: MAY call the upstream, for the courts with a match to come.
 *   It goes through the calendar's own client, so it adds no call the calendar would not make for that venue: after an
 *   answer none for NIF_CACHE_TTL_S, and after a failure none until the venue's cooldown has passed, per venue and Next
 *   process, whichever of the two routes asks. Only a venue an admin has saved on a building can be asked for.
 *   No answer to show is `unavailable`.
 * - `disabled`, as in the calendar's route, when the kill switch EXTERNAL_MATCHES_DISABLED=1 is on or
 *   BANEDAGBOKA_SOURCE selects no source (external-matches-source.ts): nothing is read.
 * - The venue is resolved from the PHP data by the resource or building id, as the calendar resolves it; the client
 *   never sends a venue or a court, and any other parameter is ignored. The logic is in external-matches-handler.ts
 *   (answerCourtsRequest).
 */
import {NextRequest, NextResponse} from 'next/server';
import {fetchSSRBuilding, fetchSSRResource} from '@/service/api/building-ssr';
import {answerCourtsRequest} from '@/service/external-matches/external-matches-handler';
import {externalMatchesDisabled} from '@/service/external-matches/external-matches-source';
import {parseCourtsQuery} from '@/service/external-matches/request-bounds';
import {externalMatchesUpstream} from '@/service/external-matches/route-upstream';

export const dynamic = 'force-dynamic';

export async function GET(request: NextRequest) {
	const upstream = externalMatchesUpstream();
	const {httpStatus, body} = await answerCourtsRequest({
		disabled: externalMatchesDisabled(process.env.EXTERNAL_MATCHES_DISABLED, upstream.source),
		query: parseCourtsQuery(request.nextUrl.searchParams),
		resourceVenue: async resourceId => (await fetchSSRResource(resourceId)).banedagbok_venue_unit_id,
		buildingVenue: async buildingId => (await fetchSSRBuilding(buildingId)).banedagbok_venue_unit_id,
		upstreamOrigin: upstream.origin,
		client: upstream.client,
	});
	return NextResponse.json(body, {status: httpStatus, headers: {'Cache-Control': 'no-store'}});
}
