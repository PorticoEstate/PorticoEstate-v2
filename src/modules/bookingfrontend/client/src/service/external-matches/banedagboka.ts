/**
 * Server-side adapter for Banedagboka, the match diary on handball.no (part of GH issue 1583).
 *
 * Used only by the Next route `api/external-matches`; never import it from client code.
 * It is self-contained (luxon and type-only imports) so `node --test` can load it directly.
 *
 * - The upstream host and path are fixed here; only the venue id and two dates vary.
 * - Rows are parsed defensively in Europe/Oslo and reduced to an allow-list of fields: referees and
 *   reservations are never passed on.
 * - Results are cached in process memory only, for a hard TTL; a failure is never cached.
 */
import {DateTime} from 'luxon';

const OSLO_ZONE = 'Europe/Oslo';

/** The live upstream. The route may replace it with a stub origin outside production (a test seam). */
export const BANEDAGBOKA_ORIGIN = 'https://www.handball.no';
const BANEDAGBOKA_PATH = '/api/AjaxData/SortedMatchesReservationsForVenue';
/** A generic User-Agent: no product, installation or municipality name. */
const USER_AGENT = 'Mozilla/5.0';

export const UPSTREAM_TIMEOUT_MS = 4_000;
export const CACHE_TTL_MS = 300_000;
export const CACHE_MAX_ENTRIES = 1_000;
export const MAX_PARALLEL_UPSTREAM = 4;
const MAX_BODY_CHARS = 2_000_000;
const MAX_TEXT_CHARS = 200;

/** `20:30-21:40`, the only place the upstream gives the end time. */
const TIME_RANGE = /^\s*([01]?\d|2[0-3]):([0-5]\d)\s*[-–]\s*([01]?\d|2[0-3]):([0-5]\d)\s*$/;
/** `2026-12-03T00:00:00`: a naive local date; only the date part is used. */
const MATCH_DATE = /^(\d{4})-(\d{2})-(\d{2})(?:T|$)/;

export interface BanedagbokaMatch {
	matchId: number;
	/** ISO 8601 with the Europe/Oslo offset. */
	from_: string;
	to_: string;
	startMillis: number;
	home_team: string;
	away_team: string;
	tournament: string;
	place_name: string;
}

export class UpstreamError extends Error {
	reason: string;

	constructor(reason: string) {
		super(`Banedagboka upstream failed: ${reason}`);
		this.name = 'UpstreamError';
		this.reason = reason;
	}
}

function text(value: unknown): string | null {
	if (typeof value !== 'string') {
		return null;
	}
	const collapsed = value.replace(/\s+/g, ' ').trim();
	return collapsed === '' ? null : collapsed.slice(0, MAX_TEXT_CHARS);
}

function positiveId(value: unknown): number | null {
	const n = typeof value === 'number'
		? value
		: typeof value === 'string' && /^\s*\d+\s*$/.test(value) ? Number(value) : NaN;
	return Number.isSafeInteger(n) && n > 0 ? n : null;
}

function osloTime(day: { year: number; month: number; day: number }, hour: number, minute: number): DateTime {
	return DateTime.fromObject({...day, hour, minute}, {zone: OSLO_ZONE});
}

/**
 * One upstream row → a match, or null when the row is a reservation or anything needed is missing or
 * unreadable. The times are naive Oslo wall-clock values: the date comes from `matchDate`, start and end
 * from `detailedTime`, and an end before the start means the match ends after midnight.
 */
export function parseMatchRow(row: unknown): BanedagbokaMatch | null {
	if (!row || typeof row !== 'object') {
		return null;
	}
	const r = row as Record<string, unknown>;
	// Reservations carry a free-text purpose; the MVP shows matches only.
	if (r.isReservation === true) {
		return null;
	}
	const matchId = positiveId(r.matchId);
	const home = text(r.homeTeamName);
	const away = text(r.awayTeamName);
	const date = typeof r.matchDate === 'string' ? MATCH_DATE.exec(r.matchDate) : null;
	const time = typeof r.detailedTime === 'string' ? TIME_RANGE.exec(r.detailedTime) : null;
	if (matchId === null || !home || !away || !date || !time) {
		return null;
	}

	const day = {year: Number(date[1]), month: Number(date[2]), day: Number(date[3])};
	const start = osloTime(day, Number(time[1]), Number(time[2]));
	let end = osloTime(day, Number(time[3]), Number(time[4]));
	if (!start.isValid || !end.isValid) {
		return null;
	}
	if (end < start) {
		const next = start.startOf('day').plus({days: 1});
		end = osloTime({year: next.year, month: next.month, day: next.day}, Number(time[3]), Number(time[4]));
	}
	if (!end.isValid || end <= start) {
		return null;
	}

	return {
		matchId,
		from_: start.toISO({suppressMilliseconds: true})!,
		to_: end.toISO({suppressMilliseconds: true})!,
		startMillis: start.toMillis(),
		home_team: home,
		away_team: away,
		tournament: text(r.tournamentName) ?? '',
		place_name: text(r.placeName) ?? '',
	};
}

/**
 * The upstream body for one venue and the week starting `monday` → the matches that START in that week,
 * deduplicated by matchId. Throws UpstreamError('bad_shape') when the body is not the expected object.
 */
export function parseWeekResponse(body: unknown, monday: string): { matches: BanedagbokaMatch[]; dropped: number } {
	const rows = body && typeof body === 'object' ? (body as Record<string, unknown>).matches : undefined;
	if (!Array.isArray(rows)) {
		throw new UpstreamError('bad_shape');
	}
	const weekStart = DateTime.fromISO(monday, {zone: OSLO_ZONE}).toMillis();
	const weekEnd = DateTime.fromISO(monday, {zone: OSLO_ZONE}).plus({weeks: 1}).toMillis();

	const byId = new Map<number, BanedagbokaMatch>();
	let dropped = 0;
	for (const row of rows) {
		const match = parseMatchRow(row);
		if (!match) {
			dropped++;
			continue;
		}
		if (match.startMillis < weekStart || match.startMillis >= weekEnd || byId.has(match.matchId)) {
			continue;
		}
		byId.set(match.matchId, match);
	}
	return {matches: [...byId.values()].sort((a, b) => a.startMillis - b.startMillis), dropped};
}

/**
 * `tom` is the next Monday, so the week is covered whether the upstream reads it as inclusive or
 * exclusive; parseWeekResponse keeps only the matches that start inside the week.
 */
export function buildUpstreamUrl(origin: string, venueUnitId: number, monday: string): string {
	const nextMonday = DateTime.fromISO(monday, {zone: OSLO_ZONE}).plus({weeks: 1}).toISODate()!;
	const url = new URL(BANEDAGBOKA_PATH, origin);
	url.search = new URLSearchParams({fom: monday, tom: nextMonday, ids: String(venueUnitId)}).toString();
	return url.toString();
}

/**
 * The origin to call: the live one, or — only when not in production — a stub given by the test seam.
 * Returns null for an unusable override, so a misconfigured test never falls through to the live upstream.
 */
export function resolveUpstreamOrigin(nodeEnv: string | undefined, override: string | undefined): string | null {
	if (nodeEnv === 'production' || !override) {
		return BANEDAGBOKA_ORIGIN;
	}
	try {
		const url = new URL(override);
		return url.protocol === 'http:' || url.protocol === 'https:' ? url.origin : null;
	} catch {
		return null;
	}
}

export interface BanedagbokaClientOptions {
	fetchImpl?: typeof fetch;
	/** The clock for the cache TTL. */
	now?: () => number;
	timeoutMs?: number;
	ttlMs?: number;
	maxEntries?: number;
	maxParallel?: number;
	log?: (line: string) => void;
}

export interface BanedagbokaClient {
	/**
	 * The matches starting in the week of `monday` at the venue. Served from memory for the TTL after a
	 * success; rejects with UpstreamError on any failure, which is never cached.
	 */
	getWeek(origin: string, venueUnitId: number, monday: string): Promise<BanedagbokaMatch[]>;
	cacheSize(): number;
}

export function createBanedagbokaClient(options: BanedagbokaClientOptions = {}): BanedagbokaClient {
	const fetchImpl = options.fetchImpl ?? ((input: RequestInfo | URL, init?: RequestInit) => fetch(input, init));
	const now = options.now ?? Date.now;
	const timeoutMs = options.timeoutMs ?? UPSTREAM_TIMEOUT_MS;
	const ttlMs = options.ttlMs ?? CACHE_TTL_MS;
	const maxEntries = options.maxEntries ?? CACHE_MAX_ENTRIES;
	const maxParallel = options.maxParallel ?? MAX_PARALLEL_UPSTREAM;
	const log = options.log ?? ((line: string) => console.info(line));

	const cache = new Map<string, { expires: number; matches: BanedagbokaMatch[] }>();
	const inflight = new Map<string, Promise<BanedagbokaMatch[]>>();

	// A counting semaphore. A released slot is handed straight to the next waiter, so the
	// number of upstream calls in flight never exceeds maxParallel.
	let active = 0;
	const waiting: (() => void)[] = [];
	const acquire = (): Promise<void> => {
		if (active < maxParallel) {
			active++;
			return Promise.resolve();
		}
		return new Promise<void>(resolve => waiting.push(resolve));
	};
	const release = (): void => {
		const next = waiting.shift();
		if (next) {
			next();
		} else {
			active--;
		}
	};

	const store = (key: string, matches: BanedagbokaMatch[]): void => {
		const at = now();
		cache.forEach((entry, k) => {
			if (entry.expires <= at) {
				cache.delete(k);
			}
		});
		while (cache.size >= maxEntries) {
			const oldest = cache.keys().next().value;
			if (oldest === undefined) {
				break;
			}
			cache.delete(oldest);
		}
		cache.set(key, {expires: at + ttlMs, matches});
	};

	const fetchWeek = async (origin: string, venueUnitId: number, monday: string): Promise<BanedagbokaMatch[]> => {
		await acquire();
		const started = Date.now();
		const tag = `[external-matches] upstream venue=${venueUnitId} week=${monday}`;
		try {
			let response: Response;
			try {
				response = await fetchImpl(buildUpstreamUrl(origin, venueUnitId, monday), {
					method: 'GET',
					headers: {
						'Accept': 'application/json',
						'X-Requested-With': 'XMLHttpRequest',
						'User-Agent': USER_AGENT,
					},
					cache: 'no-store',
					redirect: 'error',
					signal: AbortSignal.timeout(timeoutMs),
				});
			} catch (error) {
				throw new UpstreamError((error as Error)?.name === 'TimeoutError' ? 'timeout' : 'network');
			}
			if (!response.ok) {
				await response.body?.cancel().catch(() => undefined);
				throw new UpstreamError(`http_${response.status}`);
			}
			let raw: string;
			try {
				raw = await response.text();
			} catch (error) {
				throw new UpstreamError((error as Error)?.name === 'TimeoutError' ? 'timeout' : 'network');
			}
			if (raw.length > MAX_BODY_CHARS) {
				throw new UpstreamError('too_large');
			}
			let body: unknown;
			try {
				body = JSON.parse(raw);
			} catch {
				throw new UpstreamError('invalid_json');
			}
			const {matches, dropped} = parseWeekResponse(body, monday);
			log(`${tag} result=ok matches=${matches.length} dropped=${dropped} ms=${Date.now() - started}`);
			return matches;
		} catch (error) {
			const failure = error instanceof UpstreamError ? error : new UpstreamError('unexpected');
			log(`${tag} result=error reason=${failure.reason} ms=${Date.now() - started}`);
			throw failure;
		} finally {
			release();
		}
	};

	return {
		getWeek(origin, venueUnitId, monday) {
			const key = `${origin}|bdb:${venueUnitId}:${monday}`;
			const hit = cache.get(key);
			if (hit) {
				if (hit.expires > now()) {
					return Promise.resolve(hit.matches);
				}
				cache.delete(key);
			}
			const pending = inflight.get(key);
			if (pending) {
				return pending;
			}
			const request = (async () => {
				try {
					const matches = await fetchWeek(origin, venueUnitId, monday);
					store(key, matches);
					return matches;
				} finally {
					inflight.delete(key);
				}
			})();
			inflight.set(key, request);
			return request;
		},
		cacheSize() {
			return cache.size;
		},
	};
}
