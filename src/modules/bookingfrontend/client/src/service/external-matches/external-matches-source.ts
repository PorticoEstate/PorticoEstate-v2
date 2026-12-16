/**
 * Which upstream the `api/external-matches` route reads (part of GH issue 1583), from BANEDAGBOKA_SOURCE:
 *
 * - `handball` (also when unset or empty): handball.no's Banedagboka endpoint, banedagboka.ts. The default,
 *   and the behaviour before this switch existed.
 * - `nif`: NIF's official venue matches, nif-venue-matches.ts.
 *
 * Any other value runs neither: nothing is fetched and every linked venue is unavailable, so a mistyped
 * switch never falls back to an upstream the installation meant to leave. Self-contained (type-only
 * imports) so `node --test` can load it directly.
 */
import type {BanedagbokaClient} from './banedagboka';

export type BanedagbokaSource = 'handball' | 'nif';

/** The source BANEDAGBOKA_SOURCE names, case and surrounding space ignored; null when it names none. */
export function selectBanedagbokaSource(raw: string | undefined): BanedagbokaSource | null {
	const value = (raw ?? '').trim().toLowerCase();
	if (value === '' || value === 'handball') {
		return 'handball';
	}
	return value === 'nif' ? 'nif' : null;
}

/** For a source that cannot run: every venue × week is unavailable, no court is known, and nothing is called. */
export const unavailableClient: Pick<BanedagbokaClient, 'getWeek' | 'knownCourts'> = {
	getWeek: () => Promise.resolve({state: 'unavailable'}),
	knownCourts: () => [],
};
