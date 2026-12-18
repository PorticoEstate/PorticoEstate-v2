import type {IExternalMatchesResponse} from '@/service/external-matches/external-match.types';

/**
 * The matches at the building's linked Banedagboka venues for one week, from the Next route
 * (part of GH issue 1583). Rejects on a non-2xx answer; an upstream failure is a 200 with a status.
 */
export async function fetchBuildingExternalMatches(buildingId: number, monday: string): Promise<IExternalMatchesResponse> {
	const params = new URLSearchParams({building_id: String(buildingId)});
	params.append('weeks[]', monday);
	const response = await fetch(`${process.env.NEXT_PUBLIC_BASE_PATH || ''}/api/external-matches?${params}`);
	if (!response.ok) {
		throw new Error(`external-matches answered ${response.status}`);
	}
	return response.json();
}
