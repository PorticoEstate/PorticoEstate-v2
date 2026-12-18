/**
 * GET api/external-matches/courts?resource_id=<id>
 *
 * The court names the server holds in memory for the Banedagboka venue the resource is linked to (part of GH issue
 * 1583), for the court-filter hint on the admin's resource form: the admin picks a court exactly as Banedagboka
 * writes it, instead of typing it.
 *
 * - Read-only and anonymous: court names are public, and the answer carries nothing else (not even the venue id).
 * - Never calls the upstream: the names come from what the citizen calendar has already fetched, through the same
 *   client (fresh, or the last good answer up to 24 h old). Nothing held yet answers `ok` with no names.
 * - The venue is resolved from the PHP resource data by the resource id, as the calendar resolves it; the client
 *   never sends a venue or a court.
 */
import {NextRequest, NextResponse} from 'next/server';
import {fetchSSRResource} from '@/service/api/building-ssr';
import type {IExternalMatchCourtsResponse} from '@/service/external-matches/external-match.types';
import {distinctCourts} from '@/service/external-matches/external-matches-handler';
import {parsePositiveInt4} from '@/service/external-matches/request-bounds';
import {externalMatchesUpstream} from '@/service/external-matches/route-upstream';

export const dynamic = 'force-dynamic';

function answer(body: IExternalMatchCourtsResponse | { error: string }, status: 200 | 400 = 200) {
	return NextResponse.json(body, {status, headers: {'Cache-Control': 'no-store'}});
}

export async function GET(request: NextRequest) {
	if (process.env.EXTERNAL_MATCHES_DISABLED === '1') {
		return answer({status: 'disabled', courts: []});
	}
	const resourceId = parsePositiveInt4(request.nextUrl.searchParams.get('resource_id'));
	if (resourceId === null) {
		return answer({error: 'resource_id must be a positive integer'}, 400);
	}
	let venueId: unknown;
	try {
		venueId = (await fetchSSRResource(resourceId)).banedagbok_venue_unit_id;
	} catch {
		// Not logged: the route is anonymous, and an unknown id is not a fault of ours.
		return answer({status: 'unavailable', courts: []});
	}
	if (typeof venueId !== 'number' || !Number.isSafeInteger(venueId) || venueId <= 0) {
		return answer({status: 'unlinked', courts: []});
	}
	const upstream = externalMatchesUpstream();
	const origin = upstream.origin();
	return answer({status: 'ok', courts: origin === null ? [] : distinctCourts(upstream.client.knownCourts(origin, venueId))});
}
