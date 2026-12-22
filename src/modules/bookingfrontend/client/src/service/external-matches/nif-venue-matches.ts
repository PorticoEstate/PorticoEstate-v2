/**
 * Server-side adapter for NIF's official venue matches, «Anleggsregister - ScheduledMatches»
 * (part of GH issue 1583): the second Banedagboka source, chosen with BANEDAGBOKA_SOURCE=nif.
 *
 * Used only by the Next route `api/external-matches`; never import it from client code.
 * It is self-contained (luxon and type-only imports) so `node --test` can load it directly.
 *
 * - The contract is NIF's swagger (data.nif.no/swagger/v1/swagger.json, operation
 *   ScheduledMatches.GetMatchesByVenue): GET <path>?VenueUnitId=<id> answers a JSON array of matches,
 *   or 204 when there are none. It lists the matches to come only («in the future»), with no date range.
 * - Access is OIDC client credentials: a token from the NIF identity host that belongs to the data host,
 *   the client id and secret sent as a Basic auth header (NIF's auth page). The token is kept until
 *   shortly before it expires, and one refresh is shared by every caller.
 * - The client id, the secret and the token are never logged and never leave this module: a failure is
 *   logged as a status and, for the token endpoint, an OAuth error code from an allow-list, never a body.
 * - One upstream call per VENUE, not per week: the answer is kept per venue and the requested weeks are
 *   cut from it here. Successes are kept in process memory only: answered without an upstream call for the
 *   TTL (900 s by default, as NIF caps the calls per year), then kept as the last good answer for a failure.
 *   An answer is kept at most max(TTL, 1 h) from its fetch (LAST_GOOD_MAX_AGE_MS): the last good answer is
 *   served for what is left of that hour after the TTL, and a TTL of 1 h or more leaves no such window, so
 *   NIF_CACHE_TTL_S keeps its meaning over its whole range (300 to 21 600 s).
 * - A failure opens a per-venue breaker, as for handball.no, but its longest cooldown is the TTL: a failing
 *   venue is never asked more often than a healthy one. A week that has ended is answered empty without
 *   asking, as NIF lists no past matches.
 * - Rows are parsed defensively in Europe/Oslo and reduced to the same allow-list as handball.no's: the
 *   organisation ids, the venue's position and its free-text comment are never passed on.
 * - A failure is a token failure, a transport error, a timeout, a non-2xx answer, a body that is too large,
 *   not JSON or not an array, or rows present but none readable (the upstream has changed its shape).
 *   An empty array and a 204 are a success.
 */
import {DateTime} from 'luxon';
import type {BanedagbokaClient, BanedagbokaMatch, CourtsResult, WeekResult} from './banedagboka';

const OSLO_ZONE = 'Europe/Oslo';

/**
 * The only data hosts the source may call, each with the token endpoint that issues its tokens
 * (NIF's auth page: id.nif.no for production, iddst.nif.no for the DST staging host).
 */
export const NIF_ENVIRONMENTS: ReadonlyMap<string, string> = new Map([
	['https://data.nif.no', 'https://id.nif.no/connect/token'],
	['https://datadst.nif.no', 'https://iddst.nif.no/connect/token'],
]);
export const NIF_DEFAULT_DATA_ORIGIN = 'https://data.nif.no';

/**
 * NIF's docs disagree on the method's path and scope. The method page (DDTII 710017033) and the swagger give
 * /api/v1/venues/ScheduledMatches with scope data_venuematch_read; the AR overview (DDTII 335249472) gives
 * /api/v1/venues/shceduledmatches/ByVenue with data_venuematches_read, and the swagger has neither of those.
 * Both are configurable (NIF_VENUE_MATCHES_PATH, NIF_SCOPE); the defaults are the method page's, which the
 * swagger confirms. The path may only be one of these two.
 */
export const NIF_VENUE_MATCHES_PATHS: readonly string[] = ['/api/v1/venues/ScheduledMatches', '/api/v1/venues/shceduledmatches/ByVenue'];
export const NIF_DEFAULT_SCOPE = 'data_venuematch_read';

/**
 * The client id NIF issued to Aktiv kommune. It is not a secret (only NIF_CLIENT_SECRET is), so it is built in
 * rather than set per installation, and the environment variable NIF_CLIENT_ID is no longer read. NIF compares it
 * case-sensitively: «Aktivkommune» is refused with invalid_client.
 */
export const NIF_CLIENT_ID = 'AktivKommune';
/** Logged once per process by the route when NIF_CLIENT_ID is still set (see ignoredClientIdLogLine). */
export const NIF_CLIENT_ID_IGNORED_LINE = '[external-matches] NIF_CLIENT_ID is no longer read; the client id is built in';

/** NIF caps the calls per method per year (200 000), so the venue answer is kept 3 × longer than handball.no's. */
export const NIF_CACHE_TTL_MS = 900_000;
export const NIF_CACHE_TTL_MIN_S = 300;
export const NIF_CACHE_TTL_MAX_S = 21_600;
/** One call answers every week of the venue, so it may take longer than one week from handball.no. */
export const NIF_UPSTREAM_TIMEOUT_MS = 6_000;
export const NIF_TOKEN_TIMEOUT_MS = 4_000;
/** A token is renewed this long before it expires, or at half its lifetime when that is shorter. */
export const NIF_TOKEN_REFRESH_MARGIN_MS = 60_000;
/** For a token answer without `expires_in`: OIDC recommends it, but does not require it. */
export const NIF_TOKEN_DEFAULT_LIFETIME_S = 300;
/**
 * How long after its fetch an answer is kept: the last good answer for a failure until then, counted from the
 * success, never from a serve. The client uses max(TTL, this), so a TTL above it is never cut short: an answer is
 * always fresh for the whole TTL, and the window for the last good answer after it is max(TTL, 1 h) − TTL ≥ 0.
 */
export const LAST_GOOD_MAX_AGE_MS = 3_600_000;
/** Venue successes kept in memory; the oldest success is evicted first. */
export const CACHE_MAX_ENTRIES = 1_000;
export const MAX_PARALLEL_UPSTREAM = 4;
export const BREAKER_BASE_COOLDOWN_MS = 30_000;
const MAX_BODY_CHARS = 2_000_000;
const MAX_ERROR_BODY_CHARS = 16_384;
const MAX_TOKEN_BODY_CHARS = 65_536;
const MAX_TEXT_CHARS = 200;
/** Printable ASCII, at most 1 024 characters: a credential is sent in a header. */
const CREDENTIAL = /^[\x20-\x7E]{1,1024}$/;
/** RFC 6750 b64token: what a bearer token may contain, so a stored token can never break a header. */
const BEARER_TOKEN = /^[A-Za-z0-9\-._~+/]{1,16384}=*$/;
/** RFC 6749 §5.2: the only token-endpoint error codes that are logged; anything else is logged as its status. */
const OAUTH_ERROR_CODES = new Set(['invalid_request', 'invalid_client', 'invalid_grant', 'unauthorized_client', 'unsupported_grant_type', 'invalid_scope']);
const MAX_SCOPE_CHARS = 1_024;
/** Space-separated scope tokens, as RFC 6749 §3.3 allows, without quotes or backslashes. */
const SCOPE = /^[\x21\x23-\x5B\x5D-\x7E]+( [\x21\x23-\x5B\x5D-\x7E]+)*$/;
/** `2024-01-13T00:00:00`: a naive local date; only the date part is used. */
const MATCH_DATE = /^(\d{4})-(\d{2})-(\d{2})(?:T|$)/;
/**
 * The class suffix NIF ends a team name with, « - <class> <team number>»: «Gøy HK 7 - KSr 7», «Åsane - G09 1».
 * Measured at venue 33848 on 2026-12-16 (142 rows, 284 team names, every one of them ending in it): the age
 * classes G07, G08, G09, J08, J11, J12, J13 and J20 (gender letter and two digits) and the senior classes KSr,
 * KS-, MSr and MS-. Anchored at the end and limited to those two shapes, so a club name with « - » in it is
 * never cut, and a class of another shape is left on the name rather than guessed at. Captures the class code
 * and the team number.
 */
const NIF_CLASS_SUFFIX = / - ([GJ]\d{2}|[KM]S[r-]) (\d{1,2})$/;

export class NifUpstreamError extends Error {
	reason: string;

	constructor(reason: string) {
		super(`NIF upstream failed: ${reason}`);
		this.name = 'NifUpstreamError';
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

/** An HHMM time as NIF gives it (1420 is 14:20, 930 is 09:30), as a number or a string of digits; null otherwise. */
export function parseHhmm(value: unknown): { hour: number; minute: number } | null {
	const n = typeof value === 'number'
		? value
		: typeof value === 'string' && /^\s*\d{1,4}\s*$/.test(value) ? Number(value) : NaN;
	if (!Number.isInteger(n) || n < 0) {
		return null;
	}
	const hour = Math.floor(n / 100);
	const minute = n % 100;
	return hour <= 23 && minute <= 59 ? {hour, minute} : null;
}

/**
 * How a NIF team name is shown, from its parts on either side of « - <class> <team number>», and the one place
 * that is decided: the club part, the class code and the team number, without the « - ». The class keeps a club's
 * G08 1 and J08 1 apart and the number its teams 1, 2 and 3, so two names with a class suffix never share one.
 */
function shownNifTeamName(club: string, classCode: string, teamNumber: string): string {
	return `${club} ${classCode} ${teamNumber}`;
}

/**
 * A NIF team name as the calendar shows it, without the « - » before the class suffix: «Bergensdalen Idrettslag -
 * J08 1» → «Bergensdalen Idrettslag J08 1», «Gøy HK 7 - KSr 7» → «Gøy HK 7 KSr 7» (see shownNifTeamName); any
 * other name as it is. `name` is already collapsed and trimmed (see text()).
 */
export function nifTeamDisplayName(name: string): string {
	const suffix = NIF_CLASS_SUFFIX.exec(name);
	return suffix && suffix.index > 0 ? shownNifTeamName(name.slice(0, suffix.index), suffix[1], suffix[2]) : name;
}

/**
 * One NIF row → a match, or null when anything needed is missing or unreadable. The times are naive Oslo
 * wall-clock values: the date comes from `matchDate`, start and end from the HHMM `matchStartTime` and
 * `matchEndTime`, and an end before the start means the match ends after midnight. A row without an end
 * time is unreadable, as with handball.no. `activityAreaName` (the court) is the place.
 *
 * The team names lose the « - » before their class suffix; the name as NIF gives it is kept as `home_team_full` /
 * `away_team_full` when it differs, for the tooltip.
 */
export function parseNifMatchRow(row: unknown): BanedagbokaMatch | null {
	if (!row || typeof row !== 'object') {
		return null;
	}
	const r = row as Record<string, unknown>;
	const matchId = positiveId(r.matchId);
	const home = text(r.hometeam);
	const away = text(r.awayteam);
	const date = typeof r.matchDate === 'string' ? MATCH_DATE.exec(r.matchDate) : null;
	const from = parseHhmm(r.matchStartTime);
	const to = parseHhmm(r.matchEndTime);
	if (matchId === null || !home || !away || !date || !from || !to) {
		return null;
	}

	const day = {year: Number(date[1]), month: Number(date[2]), day: Number(date[3])};
	const start = osloTime(day, from.hour, from.minute);
	let end = osloTime(day, to.hour, to.minute);
	if (!start.isValid || !end.isValid) {
		return null;
	}
	if (end < start) {
		const next = start.startOf('day').plus({days: 1});
		end = osloTime({year: next.year, month: next.month, day: next.day}, to.hour, to.minute);
	}
	if (!end.isValid || end <= start) {
		return null;
	}

	const homeShort = nifTeamDisplayName(home);
	const awayShort = nifTeamDisplayName(away);
	return {
		matchId,
		from_: start.toISO({suppressMilliseconds: true})!,
		to_: end.toISO({suppressMilliseconds: true})!,
		startMillis: start.toMillis(),
		home_team: homeShort,
		away_team: awayShort,
		...(homeShort !== home ? {home_team_full: home} : {}),
		...(awayShort !== away ? {away_team_full: away} : {}),
		tournament: text(r.tournamentName) ?? '',
		place_name: text(r.activityAreaName) ?? '',
	};
}

/**
 * The upstream body for one venue → its matches, deduplicated by matchId and sorted by start; `unreadable`
 * counts the rows that gave no match.
 *
 * Throws NifUpstreamError('bad_shape') when the body is not an array, and NifUpstreamError('schema') when it
 * has rows but not one of them is readable: that is the upstream changing its shape, and answering it as a
 * venue without matches would replace the last good answer and end the breaker. An empty array is a success.
 */
export function parseVenueResponse(body: unknown): { matches: BanedagbokaMatch[]; unreadable: number } {
	if (!Array.isArray(body)) {
		throw new NifUpstreamError('bad_shape');
	}
	const byId = new Map<number, BanedagbokaMatch>();
	let unreadable = 0;
	for (const row of body) {
		const match = parseNifMatchRow(row);
		if (!match) {
			unreadable++;
		} else if (!byId.has(match.matchId)) {
			byId.set(match.matchId, match);
		}
	}
	if (body.length > 0 && unreadable === body.length) {
		throw new NifUpstreamError('schema');
	}
	return {
		matches: [...byId.values()].sort((a, b) => a.startMillis - b.startMillis),
		unreadable,
	};
}

export function buildVenueMatchesUrl(origin: string, path: string, venueUnitId: number): string {
	const url = new URL(path, origin);
	url.search = new URLSearchParams({VenueUnitId: String(venueUnitId)}).toString();
	return url.toString();
}

export interface NifConfig {
	/** One of NIF_ENVIRONMENTS' data hosts, or the test seam's stub when the build's NODE_ENV is development or test. */
	dataOrigin: string;
	tokenUrl: string;
	path: string;
	clientId: string;
	clientSecret: string;
	scope: string;
	ttlMs: number;
}

/**
 * The variables resolveNifConfig reads at run time; the route passes process.env, so any other variable may be
 * present. NODE_ENV is deliberately not read from here, even when present: it is resolveNifConfig's own argument
 * (see there).
 */
export interface NifEnv {
	[name: string]: string | undefined;
	NIF_CLIENT_SECRET?: string;
	NIF_SCOPE?: string;
	NIF_DATA_BASE_URL?: string;
	NIF_VENUE_MATCHES_PATH?: string;
	NIF_CACHE_TTL_S?: string;
	EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN?: string;
}

function credential(value: string | undefined): string | null {
	const trimmed = (value ?? '').trim();
	return CREDENTIAL.test(trimmed) ? trimmed : null;
}

/**
 * The line to log once per process when NIF_CLIENT_ID is still set to a value (an installation set up before the
 * client id was built in), else null. Only whether it is set is read, never its value, and the line never repeats it.
 */
export function ignoredClientIdLogLine(env: NifEnv): string | null {
	return (env.NIF_CLIENT_ID ?? '').trim() !== '' ? NIF_CLIENT_ID_IGNORED_LINE : null;
}

/**
 * The NIF source's settings from the environment, or why it cannot run. An error names the variable, never
 * its value: a value may be a secret, or carry one.
 *
 * - The client id is always NIF_CLIENT_ID, the constant: the environment variable of that name is not read, so
 *   whether the source can run depends on the secret and the settings below only.
 * - NIF_DATA_BASE_URL may only be one of NIF_ENVIRONMENTS' hosts (default https://data.nif.no), and the token
 *   endpoint is the one that belongs to it: the client secret is never sent anywhere else.
 * - EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN points both at a stub (data at its origin, the token at
 *   <origin>/connect/token), honoured only when `nodeEnv` is `development` or `test`, as for handball.no. Any
 *   other value, unset included, counts as production: a server started without one never sends the client
 *   secret to a stub.
 * - `nodeEnv` is the route's literal `process.env.NODE_ENV`, which Next replaces with the build's value when it
 *   compiles the route, exactly as for handball.no (resolveUpstreamOrigin). A production build therefore ignores
 *   the seam whatever launches it: `next start` keeps a NODE_ENV=development exported at run time, and the
 *   standalone server.js forces production, but neither reaches this decision. Never pass `env.NODE_ENV` here.
 */
export function resolveNifConfig(env: NifEnv, nodeEnv: string | undefined): { config: NifConfig } | { error: string } {
	const clientId = NIF_CLIENT_ID;
	const clientSecret = credential(env.NIF_CLIENT_SECRET);
	if (clientSecret === null) {
		return {error: 'NIF_CLIENT_SECRET is missing or not usable'};
	}
	const scope = (env.NIF_SCOPE ?? '').trim() || NIF_DEFAULT_SCOPE;
	if (!SCOPE.test(scope) || scope.length > MAX_SCOPE_CHARS) {
		return {error: 'NIF_SCOPE is not a list of scope names'};
	}
	const path = (env.NIF_VENUE_MATCHES_PATH ?? '').trim() || NIF_VENUE_MATCHES_PATHS[0];
	if (!NIF_VENUE_MATCHES_PATHS.includes(path)) {
		return {error: `NIF_VENUE_MATCHES_PATH is not one of ${NIF_VENUE_MATCHES_PATHS.join(', ')}`};
	}
	const ttlRaw = (env.NIF_CACHE_TTL_S ?? '').trim();
	const ttlS = ttlRaw === '' ? NIF_CACHE_TTL_MS / 1000 : /^\d{1,6}$/.test(ttlRaw) ? Number(ttlRaw) : NaN;
	if (!(ttlS >= NIF_CACHE_TTL_MIN_S && ttlS <= NIF_CACHE_TTL_MAX_S)) {
		return {error: `NIF_CACHE_TTL_S is not a whole number of seconds from ${NIF_CACHE_TTL_MIN_S} to ${NIF_CACHE_TTL_MAX_S}`};
	}

	let dataOrigin = ((env.NIF_DATA_BASE_URL ?? '').trim() || NIF_DEFAULT_DATA_ORIGIN).replace(/\/$/, '');
	let tokenUrl = NIF_ENVIRONMENTS.get(dataOrigin);
	if (tokenUrl === undefined) {
		return {error: `NIF_DATA_BASE_URL is not one of ${[...NIF_ENVIRONMENTS.keys()].join(', ')}`};
	}
	const override = env.EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN;
	if ((nodeEnv === 'development' || nodeEnv === 'test') && override) {
		let stub: URL | null;
		try {
			stub = new URL(override);
		} catch {
			stub = null;
		}
		if (stub === null || (stub.protocol !== 'http:' && stub.protocol !== 'https:')) {
			return {error: 'EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN is not an http(s) URL'};
		}
		dataOrigin = stub.origin;
		tokenUrl = new URL('/connect/token', stub.origin).toString();
	}

	return {config: {dataOrigin, tokenUrl, path, clientId, clientSecret, scope, ttlMs: ttlS * 1000}};
}

/** The cooldown after the `failures`-th consecutive failure: 30 s, doubling, up to `maxMs`. */
export function nifCooldownMs(failures: number, baseMs: number, maxMs: number): number {
	if (failures < 1) {
		return 0;
	}
	return Math.min(maxMs, baseMs * 2 ** Math.min(failures - 1, 30));
}

export interface NifTokenProviderOptions {
	tokenUrl: string;
	clientId: string;
	clientSecret: string;
	scope: string;
	fetchImpl?: typeof fetch;
	now?: () => number;
	timeoutMs?: number;
	baseCooldownMs?: number;
	maxCooldownMs?: number;
	log?: (line: string) => void;
}

export interface NifTokenProvider {
	/**
	 * A bearer token: the cached one until shortly before it expires, otherwise one fetch shared by every
	 * caller. After a failure, rejects with the same reason and no call until the cooldown has passed.
	 * Rejects with NifUpstreamError only.
	 */
	getToken(): Promise<string>;
	/** Drops `token` if it is the cached one: the data host refused it, so the next caller fetches another. */
	invalidate(token: string): void;
}

async function readLimited(response: Response, limit: number): Promise<string | null> {
	const raw = await response.text();
	return raw.length > limit ? null : raw;
}

/** The token endpoint's OAuth error code when it is one of the standard ones, else null. Never the body. */
async function oauthErrorCode(response: Response): Promise<string | null> {
	try {
		const raw = await readLimited(response, MAX_ERROR_BODY_CHARS);
		const code = raw === null ? null : (JSON.parse(raw) as Record<string, unknown>)?.error;
		return typeof code === 'string' && OAUTH_ERROR_CODES.has(code) ? code : null;
	} catch {
		return null;
	}
}

export function createNifTokenProvider(options: NifTokenProviderOptions): NifTokenProvider {
	const fetchImpl = options.fetchImpl ?? ((input: RequestInfo | URL, init?: RequestInit) => fetch(input, init));
	const now = options.now ?? Date.now;
	const timeoutMs = options.timeoutMs ?? NIF_TOKEN_TIMEOUT_MS;
	const baseCooldownMs = options.baseCooldownMs ?? BREAKER_BASE_COOLDOWN_MS;
	const maxCooldownMs = options.maxCooldownMs ?? NIF_CACHE_TTL_MS;
	const log = options.log ?? ((line: string) => console.info(line));
	// RFC 6749 §2.3.1: each part form-encoded, then Basic. Built once; never logged.
	const basic = `Basic ${btoa(`${encodeURIComponent(options.clientId)}:${encodeURIComponent(options.clientSecret)}`)}`;
	const form = new URLSearchParams({grant_type: 'client_credentials', scope: options.scope}).toString();
	const tag = '[external-matches] nif token';

	let cached: { token: string; renewAt: number } | null = null;
	let inflight: Promise<string> | null = null;
	let failure: { failures: number; openUntil: number; reason: string } | null = null;

	const request = async (): Promise<{ token: string; lifetimeS: number }> => {
		let response: Response;
		try {
			response = await fetchImpl(options.tokenUrl, {
				method: 'POST',
				headers: {
					'Authorization': basic,
					'Content-Type': 'application/x-www-form-urlencoded',
					'Accept': 'application/json',
				},
				body: form,
				cache: 'no-store',
				redirect: 'error',
				signal: AbortSignal.timeout(timeoutMs),
			});
		} catch (error) {
			throw new NifUpstreamError((error as Error)?.name === 'TimeoutError' ? 'token_timeout' : 'token_network');
		}
		if (!response.ok) {
			const code = await oauthErrorCode(response);
			throw new NifUpstreamError(code !== null ? `token_${code}` : `token_http_${response.status}`);
		}
		let raw: string | null;
		try {
			raw = await readLimited(response, MAX_TOKEN_BODY_CHARS);
		} catch (error) {
			throw new NifUpstreamError((error as Error)?.name === 'TimeoutError' ? 'token_timeout' : 'token_network');
		}
		let body: unknown = null;
		try {
			body = raw === null ? null : JSON.parse(raw);
		} catch {
			body = null;
		}
		const fields = body && typeof body === 'object' ? body as Record<string, unknown> : {};
		const token = fields.access_token;
		const type = fields.token_type;
		if (typeof token !== 'string' || !BEARER_TOKEN.test(token)
			|| (type !== undefined && (typeof type !== 'string' || type.toLowerCase() !== 'bearer'))) {
			throw new NifUpstreamError('token_bad_shape');
		}
		return {token, lifetimeS: positiveId(fields.expires_in) ?? NIF_TOKEN_DEFAULT_LIFETIME_S};
	};

	const refresh = async (): Promise<string> => {
		try {
			const {token, lifetimeS} = await request();
			const lifetimeMs = lifetimeS * 1000;
			cached = {token, renewAt: now() + Math.max(lifetimeMs - NIF_TOKEN_REFRESH_MARGIN_MS, lifetimeMs / 2)};
			if (failure !== null) {
				log(`${tag} recovered after failures=${failure.failures}`);
				failure = null;
			}
			log(`${tag} result=ok expires_in_s=${lifetimeS}`);
			return token;
		} catch (error) {
			const reason = error instanceof NifUpstreamError ? error.reason : 'token_unexpected';
			const failures = (failure?.failures ?? 0) + 1;
			const cooldownMs = nifCooldownMs(failures, baseCooldownMs, maxCooldownMs);
			failure = {failures, openUntil: now() + cooldownMs, reason};
			log(`${tag} result=error reason=${reason} failures=${failures} cooldown_s=${cooldownMs / 1000}`);
			throw new NifUpstreamError(reason);
		}
	};

	return {
		getToken() {
			if (cached !== null && now() < cached.renewAt) {
				return Promise.resolve(cached.token);
			}
			if (inflight !== null) {
				return inflight;
			}
			if (failure !== null && now() < failure.openUntil) {
				return Promise.reject(new NifUpstreamError(failure.reason));
			}
			const pending = refresh().finally(() => {
				inflight = null;
			});
			inflight = pending;
			return pending;
		},
		invalidate(token) {
			if (cached?.token === token) {
				cached = null;
			}
		},
	};
}

export interface NifVenueMatchesClientOptions {
	/** One of NIF_VENUE_MATCHES_PATHS. */
	path: string;
	tokens: NifTokenProvider;
	fetchImpl?: typeof fetch;
	/** The clock for the TTL, the last-good age, the breaker cooldowns and which weeks have ended. */
	now?: () => number;
	timeoutMs?: number;
	ttlMs?: number;
	/** LAST_GOOD_MAX_AGE_MS by default; the client keeps an answer max(ttlMs, this) from its fetch. */
	lastGoodMaxAgeMs?: number;
	maxEntries?: number;
	maxParallel?: number;
	baseCooldownMs?: number;
	/** The longest cooldown; the TTL by default, so a failing venue is never asked more often than a healthy one. */
	maxCooldownMs?: number;
	log?: (line: string) => void;
}

/**
 * The same interface as the handball.no client, so the route's handler serves either. `getWeek` answers the
 * matches that start in the week of `monday`, and `courts` the courts of every match to come, both cut from the
 * venue's one answer; `cacheSize` counts venues.
 */
export function createNifVenueMatchesClient(options: NifVenueMatchesClientOptions): BanedagbokaClient {
	const fetchImpl = options.fetchImpl ?? ((input: RequestInfo | URL, init?: RequestInit) => fetch(input, init));
	const now = options.now ?? Date.now;
	const timeoutMs = options.timeoutMs ?? NIF_UPSTREAM_TIMEOUT_MS;
	const ttlMs = options.ttlMs ?? NIF_CACHE_TTL_MS;
	// Never shorter than the TTL: an answer evicted at its max age before its TTL had run out would be fetched
	// again early, and NIF_CACHE_TTL_S above 1 h would silently mean 1 h.
	const lastGoodMaxAgeMs = Math.max(ttlMs, options.lastGoodMaxAgeMs ?? LAST_GOOD_MAX_AGE_MS);
	const maxEntries = options.maxEntries ?? CACHE_MAX_ENTRIES;
	const maxParallel = options.maxParallel ?? MAX_PARALLEL_UPSTREAM;
	const baseCooldownMs = options.baseCooldownMs ?? BREAKER_BASE_COOLDOWN_MS;
	const maxCooldownMs = options.maxCooldownMs ?? ttlMs;
	const log = options.log ?? ((line: string) => console.info(line));
	const {tokens, path} = options;

	/** Venue → its last success: fresh for the TTL, then the last good answer until max(TTL, 1 h) from its fetch. */
	const successes = new Map<string, { at: number; matches: BanedagbokaMatch[] }>();
	/** One call per venue at a time: every week of the venue waits for the same answer. */
	const inflight = new Map<string, Promise<WeekResult>>();
	const breakers = new Map<string, { failures: number; openUntil: number }>();

	// A counting semaphore across venues, as for handball.no.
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

	/** One upstream call; throws NifUpstreamError on any failure. The caller holds a semaphore slot. */
	const fetchVenue = async (origin: string, venueUnitId: number, tag: string): Promise<BanedagbokaMatch[]> => {
		const token = await tokens.getToken();
		const started = Date.now();
		let response: Response;
		try {
			response = await fetchImpl(buildVenueMatchesUrl(origin, path, venueUnitId), {
				method: 'GET',
				headers: {
					'Accept': 'application/json',
					'Authorization': `Bearer ${token}`,
				},
				cache: 'no-store',
				redirect: 'error',
				signal: AbortSignal.timeout(timeoutMs),
			});
		} catch (error) {
			throw new NifUpstreamError((error as Error)?.name === 'TimeoutError' ? 'timeout' : 'network');
		}
		if (response.status === 204) {
			log(`${tag} result=ok upcoming=0 unreadable=0 ms=${Date.now() - started}`);
			return [];
		}
		if (!response.ok) {
			if (response.status === 401) {
				tokens.invalidate(token);
			}
			await response.body?.cancel().catch(() => undefined);
			throw new NifUpstreamError(`http_${response.status}`);
		}
		let raw: string | null;
		try {
			raw = await readLimited(response, MAX_BODY_CHARS);
		} catch (error) {
			throw new NifUpstreamError((error as Error)?.name === 'TimeoutError' ? 'timeout' : 'network');
		}
		if (raw === null) {
			throw new NifUpstreamError('too_large');
		}
		let body: unknown;
		try {
			body = JSON.parse(raw);
		} catch {
			throw new NifUpstreamError('invalid_json');
		}
		const {matches, unreadable} = parseVenueResponse(body);
		// Logged per upstream call, never per request: unreadable > 0 here is the upstream's shape drifting
		// for some rows only, which is still a success.
		log(`${tag} result=ok upcoming=${matches.length} unreadable=${unreadable} ms=${Date.now() - started}`);
		return matches;
	};

	const attempt = async (origin: string, venueUnitId: number, key: string): Promise<WeekResult> => {
		await acquire();
		const tag = `[external-matches] nif venue=${venueUnitId}`;
		try {
			const matches = await fetchVenue(origin, venueUnitId, tag);
			remember(key, matches);
			const breaker = breakers.get(key);
			if (breaker !== undefined) {
				breakers.delete(key);
				log(`${tag} recovered after failures=${breaker.failures}`);
			}
			return {state: 'ok', matches};
		} catch (error) {
			const failures = (breakers.get(key)?.failures ?? 0) + 1;
			const cooldownMs = nifCooldownMs(failures, baseCooldownMs, maxCooldownMs);
			breakers.set(key, {failures, openUntil: now() + cooldownMs});
			log(`${tag} result=error reason=${error instanceof NifUpstreamError ? error.reason : 'unexpected'} failures=${failures} cooldown_s=${cooldownMs / 1000}`);
			return lastGood(key);
		} finally {
			release();
		}
	};

	/** Every match to come at the venue: fresh, kept, from one shared upstream call, or the last good answer. */
	const getVenue = (origin: string, venueUnitId: number): Promise<WeekResult> => {
		const key = `${origin}|nif:${venueUnitId}`;
		const entry = successes.get(key);
		if (entry && now() - entry.at < ttlMs) {
			return Promise.resolve({state: 'ok', matches: entry.matches});
		}
		const pending = inflight.get(key);
		if (pending) {
			return pending;
		}
		const breaker = breakers.get(key);
		if (breaker !== undefined && now() < breaker.openUntil) {
			return Promise.resolve(lastGood(key));
		}
		const request = attempt(origin, venueUnitId, key).finally(() => inflight.delete(key));
		inflight.set(key, request);
		return request;
	};

	const courtNames = (matches: BanedagbokaMatch[]): string[] =>
		[...new Set(matches.map(match => match.place_name).filter(name => name !== ''))];

	return {
		getWeek(origin, venueUnitId, monday) {
			const weekStart = DateTime.fromISO(monday, {zone: OSLO_ZONE});
			const startMs = weekStart.toMillis();
			const endMs = weekStart.plus({weeks: 1}).toMillis();
			// NIF lists only the matches to come, so a week that has ended has none: answered empty, without
			// asking. The current week shows what NIF still lists for it.
			if (endMs <= now()) {
				return Promise.resolve({state: 'ok', matches: []});
			}
			return getVenue(origin, venueUnitId).then((result): WeekResult => {
				if (result.state === 'unavailable') {
					return result;
				}
				const matches = result.matches.filter(match => match.startMillis >= startMs && match.startMillis < endMs);
				return result.state === 'ok' ? {state: 'ok', matches} : {state: 'stale', matches, ageMs: result.ageMs};
			});
		},
		cacheSize() {
			return successes.size;
		},
		knownCourts(origin, venueUnitId) {
			const entry = successes.get(`${origin}|nif:${venueUnitId}`);
			if (!entry || now() - entry.at >= lastGoodMaxAgeMs) {
				return [];
			}
			return courtNames(entry.matches);
		},
		courts(origin, venueUnitId) {
			return getVenue(origin, venueUnitId).then((result): CourtsResult => result.state === 'unavailable'
				? result
				: {state: result.state, courts: courtNames(result.matches)});
		},
	};
}

/** The route's NIF client: the token provider and the venue client, with the TTL from the config. */
export function createNifClientFromConfig(config: NifConfig): BanedagbokaClient {
	return createNifVenueMatchesClient({
		path: config.path,
		ttlMs: config.ttlMs,
		tokens: createNifTokenProvider({
			tokenUrl: config.tokenUrl,
			clientId: config.clientId,
			clientSecret: config.clientSecret,
			scope: config.scope,
			maxCooldownMs: config.ttlMs,
		}),
	});
}
