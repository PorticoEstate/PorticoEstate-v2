/**
 * Which upstream the `api/external-matches` routes read (part of GH issue 1583), from BANEDAGBOKA_SOURCE:
 *
 * - `nif`: NIF's official venue matches, nif-venue-matches.ts. The only source that runs.
 * - Unset, empty, `handball` or any other value: no source. Nothing is fetched and both routes answer `disabled`,
 *   as with the kill switch EXTERNAL_MATCHES_DISABLED=1; the server logs one line about it per process
 *   (noSourceLogLine).
 *
 * THE handball.no SOURCE IS TURNED OFF ON PURPOSE. Its public endpoint (banedagboka.ts) is not covered by any data
 * agreement: the agreement for the match data is with NIF only. Before, an installation that set nothing fetched
 * from handball.no. The client, its parser and its tests stay in the tree, but no setting reaches it:
 * BANEDAGBOKA_SOURCE=handball selects no source, and the routes do not import banedagboka.ts at run time. There is
 * deliberately no value or flag that turns it back on: that takes a code change, and its review.
 *
 * To turn it back on, ONLY with an agreement or a permission that covers handball.no:
 *   1. Here, in selectBanedagbokaSource(): add `'handball'` to BanedagbokaSource and return it for the value
 *      `handball` (`if (value === 'handball') { return 'handball'; }`), never for an unset or empty value.
 *   2. In route-upstream.ts, selectUpstream(): give that source its client again, before the `nif` branch,
 *        if (source === 'handball') {
 *            return {
 *                source,
 *                client: holder.__banedagbokaClient ??= createBanedagbokaClient(),
 *                origin: () => resolveUpstreamOrigin(process.env.NODE_ENV, process.env.EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN),
 *            };
 *        }
 *      with createBanedagbokaClient and resolveUpstreamOrigin imported from './banedagboka', and
 *      `__banedagbokaClient?: BanedagbokaClient` declared on `holder` again.
 *   3. Remove noSourceLogLine()'s `handball` line, and update external-matches-source.test.mjs and
 *      doc/banedagboka-oppsett.md (§1, §2.5 and §5).
 *
 * Self-contained (type-only imports) so `node --test` can load it directly.
 */
import type {BanedagbokaClient} from './banedagboka';

export type BanedagbokaSource = 'nif';

/** The source BANEDAGBOKA_SOURCE names, case and surrounding space ignored; null when it names none (see above). */
export function selectBanedagbokaSource(raw: string | undefined): BanedagbokaSource | null {
	return (raw ?? '').trim().toLowerCase() === 'nif' ? 'nif' : null;
}

/**
 * The one line logged when BANEDAGBOKA_SOURCE selects no source: info when it is unset or empty (nothing chosen),
 * a warning when it names something that does not run. Never the value itself.
 */
export function noSourceLogLine(raw: string | undefined): { level: 'info' | 'warn'; line: string } {
	const value = (raw ?? '').trim().toLowerCase();
	if (value === '') {
		return {level: 'info', line: '[external-matches] BANEDAGBOKA_SOURCE is not set: no source, nothing is fetched (nif is the only source)'};
	}
	if (value === 'handball') {
		return {
			level: 'warn',
			line: '[external-matches] BANEDAGBOKA_SOURCE=handball is turned off on purpose (handball.no is not covered by a data agreement): '
				+ 'nothing is fetched; see external-matches-source.ts and doc/banedagboka-oppsett.md',
		};
	}
	return {level: 'warn', line: '[external-matches] BANEDAGBOKA_SOURCE is not nif, the only source: nothing is fetched'};
}

/**
 * Whether both `api/external-matches` routes answer `disabled` and call nothing: the kill switch is on (only the
 * value `1` turns it on), or no source is selected.
 */
export function externalMatchesDisabled(killSwitch: string | undefined, source: BanedagbokaSource | null): boolean {
	return killSwitch === '1' || source === null;
}

/** For a source that cannot run: every venue × week is unavailable, no court is known, and nothing is called. */
export const unavailableClient: Pick<BanedagbokaClient, 'getWeek' | 'knownCourts' | 'courts'> = {
	getWeek: () => Promise.resolve({state: 'unavailable'}),
	knownCourts: () => [],
	courts: () => Promise.resolve({state: 'unavailable'}),
};
