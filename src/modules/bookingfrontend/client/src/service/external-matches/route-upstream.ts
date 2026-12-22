/**
 * The upstream the `api/external-matches` routes share (part of GH issue 1583): the citizen calendar's matches and
 * the admin's courts read the same client, so a resource's court hint is answered from what the calendar has fetched,
 * and a building's courts and its calendar share one call.
 *
 * Server-side only, and compiled by Next (it is not self-contained, so `node --test` does not load it).
 *
 * Process memory only: one client, one set of breakers and one set of court-filter states per Next instance, lost
 * on restart, never written to disk. Kept on globalThis because `next dev` re-evaluates route modules after every
 * server compile, which would drop a module-level store and call the upstream again inside the TTL; it is also how
 * the two routes, compiled separately, share them. In production the module is loaded once, so this is the same
 * single instance.
 */
import type {BanedagbokaClient} from './banedagboka';
import type {CourtFilterStates} from './external-matches-handler';
import {noSourceLogLine, selectBanedagbokaSource, unavailableClient} from './external-matches-source';
import type {BanedagbokaSource} from './external-matches-source';
import {createNifClientFromConfig, ignoredClientIdLogLine, resolveNifConfig} from './nif-venue-matches';

export interface Upstream {
	/**
	 * The source BANEDAGBOKA_SOURCE selects; null when it selects none, and both routes then answer `disabled`
	 * (externalMatchesDisabled).
	 */
	source: BanedagbokaSource | null;
	client: Pick<BanedagbokaClient, 'getWeek' | 'knownCourts' | 'courts'>;
	/** The origin to call, or null when the test seam is misconfigured. */
	origin: () => string | null;
}

const holder = globalThis as typeof globalThis & {
	__externalMatchesUpstream?: Upstream;
	__externalMatchesCourtFilterStates?: CourtFilterStates;
};

/**
 * The upstream BANEDAGBOKA_SOURCE chooses, made once per Next instance (the env does not change while it runs), so
 * no source, or a source that cannot run, is logged once, not per request.
 *
 * - `nif` with a usable config: the NIF client.
 * - `nif` that cannot run (a variable missing or not usable): one warning; every linked venue answers
 *   `unavailable` and nothing is fetched.
 * - No source (unset, empty, `handball` or anything else; see external-matches-source.ts): one line from
 *   noSourceLogLine; both routes answer `disabled` and call nothing. The handball.no client is not imported here,
 *   on purpose: external-matches-source.ts says why, and what turning it back on takes.
 * - Whatever the source: one info line when NIF_CLIENT_ID is still set, as it is no longer read (the client id is
 *   built in, nif-venue-matches.ts); the line never repeats the value.
 *
 * NIF gets NODE_ENV as the literal `process.env.NODE_ENV`, which Next replaces with the build's value: the test seam
 * is decided by how the route was BUILT, never by what the launcher exported (see resolveNifConfig).
 */
function selectUpstream(): Upstream {
	const ignoredClientId = ignoredClientIdLogLine(process.env);
	if (ignoredClientId !== null) {
		console.info(ignoredClientId);
	}
	const raw = process.env.BANEDAGBOKA_SOURCE;
	const source = selectBanedagbokaSource(raw);
	// unavailableClient never uses the origin; it only has to be non-null to reach the client.
	const nothing = {client: unavailableClient, origin: () => 'unconfigured:'};
	if (source === 'nif') {
		const resolved = resolveNifConfig(process.env, process.env.NODE_ENV);
		if ('config' in resolved) {
			const {config} = resolved;
			return {source, client: createNifClientFromConfig(config), origin: () => config.dataOrigin};
		}
		console.warn(`[external-matches] BANEDAGBOKA_SOURCE=nif cannot run: ${resolved.error}; nothing is fetched`);
		return {source, ...nothing};
	}
	const {level, line} = noSourceLogLine(raw);
	console[level](line);
	return {source: null, ...nothing};
}

export function externalMatchesUpstream(): Upstream {
	return holder.__externalMatchesUpstream ??= selectUpstream();
}

export function courtFilterStates(): CourtFilterStates {
	return holder.__externalMatchesCourtFilterStates ??= new Map();
}
