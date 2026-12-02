/**
 * Matches from an external match diary (Banedagboka, handball.no), shown read-only in the citizen
 * calendar (part of GH issue 1583).
 *
 * These types are deliberately NOT part of the IEvent union: the application form's overlap check and
 * the schedule caches work on IEvent, and a match must never block an application or a booking.
 */

/**
 * - ok: every venue × week was answered (possibly with no matches, or no linked resource at all)
 * - partial: some venue × week failed; its matches are missing and the failure was not cached
 * - unavailable: every venue × week failed, or the building's resources could not be read
 * - disabled: the installation's kill switch (EXTERNAL_MATCHES_DISABLED=1) is on; nothing was fetched
 */
export type ExternalMatchesStatus = 'ok' | 'partial' | 'unavailable' | 'disabled';

/** One match as the Next route returns it: an allow-list, never the upstream row. */
export interface IExternalMatchDTO {
	/** `bdb-<matchId>`: unique across venues and weeks. */
	id: string;
	/** The building's resources linked to the venue the match is played at. */
	resource_ids: number[];
	/** ISO 8601 with the Europe/Oslo offset, e.g. 2026-12-03T20:30:00+01:00. */
	from_: string;
	to_: string;
	home_team: string;
	away_team: string;
	tournament: string;
	place_name: string;
}

export interface IExternalMatchesResponse {
	status: ExternalMatchesStatus;
	/** Keyed by the Monday (YYYY-MM-DD) of each requested week. */
	weeks: Record<string, IExternalMatchDTO[]>;
}

/** A match as the calendar renders it. */
export interface IExternalMatch {
	type: 'external_match';
	id: string;
	from_: string;
	to_: string;
	home_team: string;
	away_team: string;
	tournament: string;
	resources: { id: number; name: string }[];
}
