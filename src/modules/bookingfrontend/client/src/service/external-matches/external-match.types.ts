/**
 * Matches from an external match diary (Banedagboka, handball.no), shown read-only in the citizen
 * calendar (part of GH issue 1583).
 *
 * These types are deliberately NOT part of the IEvent union: the application form's overlap check and
 * the schedule caches work on IEvent, and a match must never block an application or a booking.
 */

/**
 * - ok: every venue × week was answered by the upstream within the last 5 minutes (possibly with no matches,
 *   or no linked resource at all)
 * - stale: every venue × week has matches to show, but at least one is its last good answer, served because
 *   the upstream failed or the venue is cooling down after a failure; `stale_age_s` says how old
 * - partial: some venue × week has neither a fresh nor a last good answer; its matches are missing
 * - unavailable: no venue × week has an answer, or the building or its resources could not be read
 * - disabled: the installation's kill switch (EXTERNAL_MATCHES_DISABLED=1) is on, or BANEDAGBOKA_SOURCE selects no
 *   source (external-matches-source.ts); nothing was fetched
 *
 * The calendar renders ok, stale and partial matches alike; the status is for the client's refetch timing
 * and for us, never shown to citizens.
 */
export type ExternalMatchesStatus = 'ok' | 'stale' | 'partial' | 'unavailable' | 'disabled';

/** One match as the Next route returns it: an allow-list, never the upstream row. */
export interface IExternalMatchDTO {
	/** `bdb-<matchId>`: unique across venues and weeks. */
	id: string;
	/**
	 * The building's resources that show the match: linked to its venue themselves, or to its court by the building.
	 * Never empty in `weeks`; always empty in `lane.weeks`.
	 */
	resource_ids: number[];
	/** ISO 8601 with the Europe/Oslo offset, e.g. 2026-12-03T20:30:00+01:00. */
	from_: string;
	to_: string;
	home_team: string;
	away_team: string;
	/** The team name as the upstream gives it, sent only when `home_team` differs from it (NIF's class suffix). */
	home_team_full?: string;
	away_team_full?: string;
	tournament: string;
	place_name: string;
}

export interface IExternalMatchesResponse {
	status: ExternalMatchesStatus;
	/** Set when any last good answer was served: the age in seconds of the oldest one. */
	stale_age_s?: number;
	/** Keyed by the Monday (YYYY-MM-DD) of each requested week. */
	weeks: Record<string, IExternalMatchDTO[]>;
	/**
	 * The matches at the building's own venue on a court no resource is linked to, under the same keys as `weeks`; set
	 * only when there are any. Apart from `weeks`, so a reader of `weeks` never meets a match without a resource.
	 * A court linked only to hidden or inactive resources is in neither.
	 */
	lane?: { weeks: Record<string, IExternalMatchDTO[]> };
}

/** The matches of the weeks the calendar has asked for: those on a resource, and those in the lane. */
export interface IBuildingExternalMatches {
	resourceRows: IExternalMatchDTO[];
	laneRows: IExternalMatchDTO[];
	/** Every week answered so far is `disabled`. False while none is, and when an answer is only missing matches. */
	disabled: boolean;
}

/** A match as the calendar renders it. */
export interface IExternalMatch {
	type: 'external_match';
	id: string;
	from_: string;
	to_: string;
	home_team: string;
	away_team: string;
	/** The full team name for the tooltip, when the tile's name differs from it. */
	home_team_full?: string;
	away_team_full?: string;
	tournament: string;
	/** The resources that show it; for a match in the lane only the lane itself (BANEDAGBOKA_LANE_RESOURCE_ID). */
	resources: { id: number; name: string }[];
	/** Set on a match in the lane «Bane (Banedagboka)»: its court is not linked to any resource. */
	lane?: true;
	/** The court as the source names it, possibly empty. Set on a match in the lane only. */
	place_name?: string;
}

/**
 * GET api/external-matches/courts, for the admin's forms.
 * `?resource_id=<id>`: the court names the server holds in memory for the venue the resource is linked to. Read from
 * memory only, never fetched for it.
 * `?building_id=<id>`: the courts with a match to come at the venue saved on the building, fetched when the calendar's
 * cache has no fresh answer.
 * - ok: `courts` lists what is held (resource, possibly nothing yet) or what the venue has (building, possibly from the
 *   last good answer)
 * - unlinked: the resource or the building is not linked to a venue
 * - unavailable: the resource or the building could not be read, or the building's venue has no answer to show
 * - disabled: the installation's kill switch is on, or no source is selected
 */
export interface IExternalMatchCourtsResponse {
	status: 'ok' | 'unlinked' | 'unavailable' | 'disabled';
	courts: string[];
}
