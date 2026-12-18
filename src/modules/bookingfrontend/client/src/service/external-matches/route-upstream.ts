/**
 * The upstream the `api/external-matches` routes share (part of GH issue 1583): the citizen calendar's matches and
 * the admin's court hint read the same client, so the hint is answered from what the calendar has fetched.
 *
 * Server-side only, and compiled by Next (it is not self-contained, so `node --test` does not load it).
 *
 * Process memory only: one client, one set of breakers and one set of court-filter states per Next instance, lost
 * on restart, never written to disk. Kept on globalThis because `next dev` re-evaluates route modules after every
 * server compile, which would drop a module-level store and call the upstream again inside the TTL; it is also how
 * the two routes, compiled separately, share them. In production the module is loaded once, so this is the same
 * single instance.
 */
import {createBanedagbokaClient, resolveUpstreamOrigin} from './banedagboka';
import type {BanedagbokaClient} from './banedagboka';
import type {CourtFilterStates} from './external-matches-handler';
import {selectBanedagbokaSource, unavailableClient} from './external-matches-source';
import {createNifClientFromConfig, resolveNifConfig} from './nif-venue-matches';

export interface Upstream {
	client: Pick<BanedagbokaClient, 'getWeek' | 'knownCourts'>;
	/** The origin to call, or null when the test seam is misconfigured. */
	origin: () => string | null;
}

const holder = globalThis as typeof globalThis & {
	__banedagbokaClient?: BanedagbokaClient;
	__externalMatchesUpstream?: Upstream;
	__externalMatchesCourtFilterStates?: CourtFilterStates;
};

/**
 * The upstream BANEDAGBOKA_SOURCE chooses, made once per Next instance (the env does not change while it runs), so
 * a source that cannot run is logged once, not per request. `handball` is the same client, with the origin resolved
 * per request.
 *
 * Both sources get NODE_ENV as the literal `process.env.NODE_ENV`, which Next replaces with the build's value: the
 * test seam is decided by how the route was BUILT, never by what the launcher exported (see resolveNifConfig).
 */
function selectUpstream(): Upstream {
	const source = selectBanedagbokaSource(process.env.BANEDAGBOKA_SOURCE);
	if (source === 'handball') {
		return {
			client: holder.__banedagbokaClient ??= createBanedagbokaClient(),
			origin: () => resolveUpstreamOrigin(process.env.NODE_ENV, process.env.EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN),
		};
	}
	if (source === 'nif') {
		const resolved = resolveNifConfig(process.env, process.env.NODE_ENV);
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

export function externalMatchesUpstream(): Upstream {
	return holder.__externalMatchesUpstream ??= selectUpstream();
}

export function courtFilterStates(): CourtFilterStates {
	return holder.__externalMatchesCourtFilterStates ??= new Map();
}
