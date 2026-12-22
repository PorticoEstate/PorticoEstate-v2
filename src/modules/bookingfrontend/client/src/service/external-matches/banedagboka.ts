/**
 * Server-side adapter for Banedagboka, the match diary on handball.no (part of GH issue 1583).
 *
 * Used only by the Next route `api/external-matches`; never import it from client code.
 * It is self-contained (luxon and type-only imports) so `node --test` can load it directly.
 *
 * - The upstream host and path are fixed here; only the venue id and two dates vary.
 * - Rows are parsed defensively in Europe/Oslo and reduced to an allow-list of fields: referees and
 *   reservations are never passed on.
 * - Successes are kept in process memory only: answered without an upstream call for a hard TTL, then
 *   kept as the last good answer for an upstream failure. A failure is never stored.
 * - A failure opens a per-venue breaker: no upstream call for that venue until its cooldown has passed,
 *   then one retry, made lazily by the next request. No timers, so nothing is called while nobody asks.
 * - A failure is a transport error, a timeout, a non-2xx answer, a body that is too large, not JSON or
 *   without a `matches` array, or a body with non-reservation rows present but none readable (the upstream
 *   has changed its shape; a reservation row that kept its shape does not make it a success). A well-formed
 *   empty answer is a success, and so is a week of reservations only.
 */
import {DateTime} from 'luxon';

const OSLO_ZONE = 'Europe/Oslo';

/** The live upstream. Under `next dev` or a test run the route may replace it with a stub origin (a test seam). */
export const BANEDAGBOKA_ORIGIN = 'https://www.handball.no';
const BANEDAGBOKA_PATH = '/api/AjaxData/SortedMatchesReservationsForVenue';
/** A generic User-Agent: no product, installation or municipality name. */
const USER_AGENT = 'Mozilla/5.0';

export const UPSTREAM_TIMEOUT_MS = 4_000;
/** A success is answered from memory, without asking the upstream, for this long. */
export const CACHE_TTL_MS = 300_000;
/**
 * After the TTL, a success is still kept as the venue × week's last good answer, served when the upstream
 * fails or the venue is cooling down, for up to 1 h from the success. Counted from the success, never from a
 * serve, so a long outage ends in `unavailable` instead of ever-older matches shown as current.
 */
export const LAST_GOOD_MAX_AGE_MS = 3_600_000;
/** Venue × week successes kept in memory; the oldest success is evicted first. */
export const CACHE_MAX_ENTRIES = 1_000;
export const MAX_PARALLEL_UPSTREAM = 4;
/** A venue's first failure stops its upstream calls for 30 s; each further failure doubles that, up to 300 s. */
export const BREAKER_BASE_COOLDOWN_MS = 30_000;
export const BREAKER_MAX_COOLDOWN_MS = 300_000;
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
	/** The team name as the upstream gives it, set only when `home_team` differs from it (NIF's class suffix). */
	home_team_full?: string;
	away_team_full?: string;
	tournament: string;
	/** The court the match is played on (handball.no `placeName`, NIF `activityAreaName`); '' when not given. */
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

/** A reservation row: read, and left out on purpose, as it carries a free-text purpose and the MVP shows matches only. */
function isReservationRow(row: unknown): boolean {
	return !!row && typeof row === 'object' && (row as Record<string, unknown>).isReservation === true;
}

/**
 * One upstream row → a match, or null when the row is a reservation or anything needed is missing or
 * unreadable. The times are naive Oslo wall-clock values: the date comes from `matchDate`, start and end
 * from `detailedTime`, and an end before the start means the match ends after midnight.
 */
export function parseMatchRow(row: unknown): BanedagbokaMatch | null {
	if (!row || typeof row !== 'object' || isReservationRow(row)) {
		return null;
	}
	const r = row as Record<string, unknown>;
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
 * deduplicated by matchId. `dropped` counts the rows that gave no match (reservations and unreadable rows),
 * `unreadable` the rows that are neither a match nor a reservation.
 *
 * Throws UpstreamError('bad_shape') when the body is not the expected object, and UpstreamError('schema')
 * when it has non-reservation rows but every one of them is unreadable: that is the upstream changing its
 * shape, and answering it as a week without matches would replace the last good answer and end the
 * breaker. Reservation rows do not count either way, as a shape change can leave `isReservation` intact
 * while the match fields move. A row that is read and left out (a match outside the week, a duplicate) is
 * not unreadable, so an empty `matches` array, a week of reservations only or a week with no match in it
 * is still a success.
 */
export function parseWeekResponse(
	body: unknown,
	monday: string,
): { matches: BanedagbokaMatch[]; dropped: number; unreadable: number } {
	const rows = body && typeof body === 'object' ? (body as Record<string, unknown>).matches : undefined;
	if (!Array.isArray(rows)) {
		throw new UpstreamError('bad_shape');
	}
	const weekStart = DateTime.fromISO(monday, {zone: OSLO_ZONE}).toMillis();
	const weekEnd = DateTime.fromISO(monday, {zone: OSLO_ZONE}).plus({weeks: 1}).toMillis();

	const byId = new Map<number, BanedagbokaMatch>();
	let reservations = 0;
	let unreadable = 0;
	for (const row of rows) {
		const match = parseMatchRow(row);
		if (!match) {
			if (isReservationRow(row)) {
				reservations++;
			} else {
				unreadable++;
			}
			continue;
		}
		if (match.startMillis < weekStart || match.startMillis >= weekEnd || byId.has(match.matchId)) {
			continue;
		}
		byId.set(match.matchId, match);
	}
	// `reservations` counts exactly the rows flagged `isReservation: true`, readable or not (parseMatchRow
	// never reads one), so every other row is either a match or unreadable: `unreadable` counts a subset of
	// the `nonReservation` rows, and equals it only when not one of them could be read.
	const nonReservation = rows.length - reservations;
	if (nonReservation > 0 && unreadable === nonReservation) {
		throw new UpstreamError('schema');
	}
	return {
		matches: [...byId.values()].sort((a, b) => a.startMillis - b.startMillis),
		dropped: reservations + unreadable,
		unreadable,
	};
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
 * The origin to call: the live one, or a stub given by the test seam, honoured only when NODE_ENV is
 * `development` or `test`. Any other NODE_ENV, unset included, counts as production, so a server started
 * without one never follows the seam. The NIF source applies the same rule (resolveNifConfig).
 * Returns null for an unusable override, so a misconfigured test never falls through to the live upstream.
 */
export function resolveUpstreamOrigin(nodeEnv: string | undefined, override: string | undefined): string | null {
	if ((nodeEnv !== 'development' && nodeEnv !== 'test') || !override) {
		return BANEDAGBOKA_ORIGIN;
	}
	try {
		const url = new URL(override);
		return url.protocol === 'http:' || url.protocol === 'https:' ? url.origin : null;
	} catch {
		return null;
	}
}

/** The cooldown after a venue's `failures`-th consecutive failure: 30 s, 60 s, 120 s, 240 s, then 300 s. */
export function breakerCooldownMs(
	failures: number,
	baseMs: number = BREAKER_BASE_COOLDOWN_MS,
	maxMs: number = BREAKER_MAX_COOLDOWN_MS,
): number {
	if (failures < 1) {
		return 0;
	}
	return Math.min(maxMs, baseMs * 2 ** Math.min(failures - 1, 30));
}

/**
 * - ok: the upstream answered within the TTL (just now, or earlier and kept in memory)
 * - stale: the upstream failed or the venue is cooling down; the matches are the last success, `ageMs` old
 * - unavailable: as stale, but there is no success younger than the last-good max age
 */
export type WeekResult =
	| { state: 'ok'; matches: BanedagbokaMatch[] }
	| { state: 'stale'; matches: BanedagbokaMatch[]; ageMs: number }
	| { state: 'unavailable' };

/** A venue's distinct court names (non-empty `place_name`), with the state of the answer they are read from. */
export type CourtsResult =
	| { state: 'ok' | 'stale'; courts: string[] }
	| { state: 'unavailable' };

export interface BanedagbokaClientOptions {
	fetchImpl?: typeof fetch;
	/** The clock for the TTL, the last-good age and the breaker cooldowns. */
	now?: () => number;
	timeoutMs?: number;
	ttlMs?: number;
	lastGoodMaxAgeMs?: number;
	maxEntries?: number;
	maxParallel?: number;
	baseCooldownMs?: number;
	maxCooldownMs?: number;
	log?: (line: string) => void;
}

export interface BanedagbokaClient {
	/**
	 * The matches starting in the week of `monday` at the venue. Never rejects: an upstream failure, or a
	 * venue cooling down after one, answers with the last success (stale) or unavailable.
	 */
	getWeek(origin: string, venueUnitId: number, monday: string): Promise<WeekResult>;
	/** The venue × week successes held in memory. */
	cacheSize(): number;
	/**
	 * The distinct court names (non-empty `place_name`) in what is held in memory for the venue, fresh or last
	 * good; [] when nothing is held. Never calls the upstream: it is for the admin's court hint.
	 */
	knownCourts(origin: string, venueUnitId: number): string[];
	/**
	 * The venue's courts, for the admin's court table on a building. Shares the cache, the call in flight and the
	 * breaker with getWeek, so it calls the upstream only when getWeek would. Never rejects.
	 */
	courts(origin: string, venueUnitId: number): Promise<CourtsResult>;
}

/** A venue's breaker while it is failing; no entry means the venue calls the upstream normally. */
interface Breaker {
	failures: number;
	openUntil: number;
	/** The venue's one retry after the cooldown is in flight. */
	probing: boolean;
}

export function createBanedagbokaClient(options: BanedagbokaClientOptions = {}): BanedagbokaClient {
	const fetchImpl = options.fetchImpl ?? ((input: RequestInfo | URL, init?: RequestInit) => fetch(input, init));
	const now = options.now ?? Date.now;
	const timeoutMs = options.timeoutMs ?? UPSTREAM_TIMEOUT_MS;
	const ttlMs = options.ttlMs ?? CACHE_TTL_MS;
	const lastGoodMaxAgeMs = options.lastGoodMaxAgeMs ?? LAST_GOOD_MAX_AGE_MS;
	const maxEntries = options.maxEntries ?? CACHE_MAX_ENTRIES;
	const maxParallel = options.maxParallel ?? MAX_PARALLEL_UPSTREAM;
	const baseCooldownMs = options.baseCooldownMs ?? BREAKER_BASE_COOLDOWN_MS;
	const maxCooldownMs = options.maxCooldownMs ?? BREAKER_MAX_COOLDOWN_MS;
	const log = options.log ?? ((line: string) => console.info(line));

	/** Venue × week → its last success: fresh for the TTL, then the last good answer until its max age. */
	const successes = new Map<string, { at: number; matches: BanedagbokaMatch[] }>();
	const inflight = new Map<string, Promise<WeekResult>>();
	/** Keyed by venue, not venue × week: an outage is the venue's, and a six-week view must not make six retries. */
	const breakers = new Map<string, Breaker>();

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

	const remember = (key: string, matches: BanedagbokaMatch[]): void => {
		const at = now();
		successes.forEach((entry, k) => {
			if (at - entry.at >= lastGoodMaxAgeMs) {
				successes.delete(k);
			}
		});
		// Re-inserted at the end, so the map stays ordered oldest success first.
		successes.delete(key);
		while (successes.size >= maxEntries) {
			const oldest = successes.keys().next().value;
			if (oldest === undefined) {
				break;
			}
			successes.delete(oldest);
		}
		successes.set(key, {at, matches});
	};

	/** The answer when the upstream may not, or did not, answer. Never touches the success's timestamp. */
	const lastGood = (key: string): WeekResult => {
		const entry = successes.get(key);
		if (entry) {
			const ageMs = now() - entry.at;
			if (ageMs < lastGoodMaxAgeMs) {
				return {state: 'stale', matches: entry.matches, ageMs};
			}
			successes.delete(key);
		}
		return {state: 'unavailable'};
	};

	/** True while the venue cools down after a failure, or while its one retry is in flight. */
	const isBlocked = (venueKey: string): boolean => {
		const breaker = breakers.get(venueKey);
		return breaker !== undefined && (breaker.probing || now() < breaker.openUntil);
	};

	/** One log line per change of the venue's state: never one per request served while it is blocked. */
	const recordFailure = (venueKey: string, tag: string, reason: string, probe: Breaker | undefined): void => {
		const current = breakers.get(venueKey);
		if (current !== undefined && current !== probe) {
			// A parallel call for another week failed first and has already opened the breaker.
			return;
		}
		const failures = (current?.failures ?? 0) + 1;
		const cooldownMs = breakerCooldownMs(failures, baseCooldownMs, maxCooldownMs);
		breakers.set(venueKey, {failures, openUntil: now() + cooldownMs, probing: false});
		log(`${tag} result=error reason=${reason} failures=${failures} cooldown_s=${cooldownMs / 1000}`);
	};

	const recordSuccess = (venueKey: string, venueUnitId: number): void => {
		const breaker = breakers.get(venueKey);
		if (breaker !== undefined) {
			breakers.delete(venueKey);
			log(`[external-matches] upstream venue=${venueUnitId} recovered after failures=${breaker.failures}`);
		}
	};

	/** One upstream call; throws UpstreamError on any failure. The caller holds a semaphore slot. */
	const fetchWeek = async (origin: string, venueUnitId: number, monday: string, tag: string): Promise<BanedagbokaMatch[]> => {
		const started = Date.now();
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
		const {matches, dropped, unreadable} = parseWeekResponse(body, monday);
		// Logged per upstream call, never per request: unreadable > 0 here is the upstream's shape drifting
		// for some rows only, which is still a success.
		log(`${tag} result=ok matches=${matches.length} dropped=${dropped} unreadable=${unreadable} ms=${Date.now() - started}`);
		return matches;
	};

	const attempt = async (origin: string, venueUnitId: number, monday: string, key: string, venueKey: string): Promise<WeekResult> => {
		await acquire();
		let probe: Breaker | undefined;
		try {
			// The breaker may have opened while this call waited for a slot.
			if (isBlocked(venueKey)) {
				return lastGood(key);
			}
			// A breaker that is not blocking has cooled down: this call is the venue's one retry.
			probe = breakers.get(venueKey);
			if (probe !== undefined) {
				probe.probing = true;
			}
			const tag = `[external-matches] upstream venue=${venueUnitId} week=${monday}`;
			try {
				const matches = await fetchWeek(origin, venueUnitId, monday, tag);
				remember(key, matches);
				recordSuccess(venueKey, venueUnitId);
				return {state: 'ok', matches};
			} catch (error) {
				recordFailure(venueKey, tag, error instanceof UpstreamError ? error.reason : 'unexpected', probe);
				return lastGood(key);
			}
		} finally {
			// Only reached with the flag still set if something unexpected threw: never leave a venue blocked.
			if (probe !== undefined && breakers.get(venueKey) === probe) {
				probe.probing = false;
			}
			release();
		}
	};

	const knownCourts = (origin: string, venueUnitId: number): string[] => {
		const prefix = `${origin}|bdb:${venueUnitId}:`;
		const at = now();
		const courts = new Set<string>();
		successes.forEach((entry, key) => {
			if (!key.startsWith(prefix) || at - entry.at >= lastGoodMaxAgeMs) {
				return;
			}
			for (const match of entry.matches) {
				if (match.place_name !== '') {
					courts.add(match.place_name);
				}
			}
		});
		return [...courts];
	};

	return {
		getWeek(origin, venueUnitId, monday) {
			const venueKey = `${origin}|bdb:${venueUnitId}`;
			const key = `${venueKey}:${monday}`;
			const entry = successes.get(key);
			if (entry && now() - entry.at < ttlMs) {
				return Promise.resolve({state: 'ok', matches: entry.matches});
			}
			const pending = inflight.get(key);
			if (pending) {
				return pending;
			}
			if (isBlocked(venueKey)) {
				return Promise.resolve(lastGood(key));
			}
			const request = (async () => {
				try {
					return await attempt(origin, venueUnitId, monday, key, venueKey);
				} finally {
					inflight.delete(key);
				}
			})();
			inflight.set(key, request);
			return request;
		},
		cacheSize() {
			return successes.size;
		},
		knownCourts,
		// This source is asked per week and has no answer for a whole venue: only what is held, never a call.
		courts: (origin, venueUnitId) => Promise.resolve({state: 'ok', courts: knownCourts(origin, venueUnitId)}),
	};
}
