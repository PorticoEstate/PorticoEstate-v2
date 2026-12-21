/**
 * GET api/external-matches/courts?resource_id=<id>
 *
 * The court names the server holds in memory for the Banedagboka venue the resource is linked to (part of GH issue
 * 1583), for the court-filter hint on the admin's resource form: the admin picks a court exactly as Banedagboka
 * writes it, instead of typing it.
 *
 * - Read-only and anonymous: court names are public, and the answer carries nothing else (not even the venue id).
 * - Never calls the upstream: the names come from what the citizen calendar has already fetched, through the same
 *   client (fresh, or the last good answer up to 1 h old, or as old as NIF_CACHE_TTL_S when that is longer).
 *   Nothing held answers `ok` with no names.
 * - `disabled`, as in the calendar's route, when the kill switch EXTERNAL_MATCHES_DISABLED=1 is on or
 *   BANEDAGBOKA_SOURCE selects no source (external-matches-source.ts): nothing is read.
 * - The venue is resolved from the PHP resource data by the resource id, as the calendar resolves it; the client
 *   never sends a venue or a court. The logic is in external-matches-handler.ts (answerExternalMatchCourts).
 */
import {NextRequest, NextResponse} from 'next/server';
import {fetchSSRResource} from '@/service/api/building-ssr';
import {answerExternalMatchCourts} from '@/service/external-matches/external-matches-handler';
import {externalMatchesDisabled} from '@/service/external-matches/external-matches-source';
import {parsePositiveInt4} from '@/service/external-matches/request-bounds';
import {externalMatchesUpstream} from '@/service/external-matches/route-upstream';

export const dynamic = 'force-dynamic';

export async function GET(request: NextRequest) {
	const upstream = externalMatchesUpstream();
	const {httpStatus, body} = await answerExternalMatchCourts({
		disabled: externalMatchesDisabled(process.env.EXTERNAL_MATCHES_DISABLED, upstream.source),
		resourceId: parsePositiveInt4(request.nextUrl.searchParams.get('resource_id')),
		linkedVenue: async resourceId => (await fetchSSRResource(resourceId)).banedagbok_venue_unit_id,
		upstreamOrigin: upstream.origin,
		client: upstream.client,
	});
	return NextResponse.json(body, {status: httpStatus, headers: {'Cache-Control': 'no-store'}});
}
