/**
 * TEMPORARY, to be removed (part of GH issue 1583): a hidden diagnostics endpoint for the test server, where
 * api/external-matches answers `unavailable` for every week and the Next logs cannot be read. It is deployed once,
 * called once with the token, and then removed by a revert commit. It changes nothing: the probes use clients of
 * their own, so the route's caches, breakers and token are left as they are.
 *
 * GET api/em-diag-7c3f9a2e[?venue=<id>][&building=<id>] with the header X-Diag-Token.
 *
 * - The gate: the method is GET, the clock is not past DEADLINE_MS, and the SHA-256 of X-Diag-Token equals
 *   TOKEN_SHA256 (compared in constant time). Anything else, on every method, is answered as Next answers a path it
 *   does not know (notFound), so without the token the route looks like no route at all.
 * - Nothing here logs. The token is never stored or echoed, and the request headers are copied into the answer
 *   only from an allow-list that does not include it.
 * - The answer holds diagnostics only, never a secret: the values of the source's settings except
 *   NIF_CLIENT_SECRET, of which only its shape and the first 8 hex of its SHA-256; the process; what the route
 *   would select; and live probes, which return statuses, counts and error codes, never a body, a token or a header.
 * - The probes run once per PROBE_INTERVAL_MS per process, one after another, each with its own timeout and all
 *   within PROBE_BUDGET_MS. Within the interval the last run's probes are answered with `cached: true`, so the
 *   endpoint cannot be used to spend NIF's yearly calls. handball.no is probed only when the selector picks it,
 *   that is when the route is already calling it; otherwise only its name is resolved.
 */
import {createHash, timingSafeEqual} from 'crypto';
import {lookup} from 'dns/promises';
import {readFile} from 'fs/promises';
import {hostname} from 'os';
import path from 'path';
import {parse as parseQuery} from 'querystring';
import {deflateSync, gzipSync} from 'zlib';
import {NextRequest, NextResponse} from 'next/server';
import {DateTime} from 'luxon';
import {fetchSSRBuildingResources} from '@/service/api/building-ssr';
import {
	createBanedagbokaClient,
	resolveUpstreamOrigin,
	UPSTREAM_TIMEOUT_MS,
} from '@/service/external-matches/banedagboka';
import type {BanedagbokaClient} from '@/service/external-matches/banedagboka';
import {selectBanedagbokaSource} from '@/service/external-matches/external-matches-source';
import {
	createNifTokenProvider,
	createNifVenueMatchesClient,
	NIF_TOKEN_TIMEOUT_MS,
	NIF_UPSTREAM_TIMEOUT_MS,
	NifUpstreamError,
	resolveNifConfig,
} from '@/service/external-matches/nif-venue-matches';
import type {NifConfig, NifTokenProvider} from '@/service/external-matches/nif-venue-matches';
import {parsePositiveInt4} from '@/service/external-matches/request-bounds';

export const dynamic = 'force-dynamic';

/** SHA-256 of the token, which is not in the repository. */
const TOKEN_SHA256 = Buffer.from('7f5ee6bd280ef56e13769b037096c2707a241de69f2fda2f1aac3801a97eb8dc', 'hex');
/** After this the gate never opens, whatever the token. */
const DEADLINE_MS = Date.parse('2026-12-23T23:59:59+01:00');

const PROBE_INTERVAL_MS = 30_000;
const PROBE_TIMEOUT_MS = 6_000;
const DNS_TIMEOUT_MS = 2_000;
const PROBE_BUDGET_MS = 20_000;
/** A probe is skipped, not started, when less than this is left of the budget. */
const MIN_PROBE_MS = 250;
const DEFAULT_VENUE = 5129;
const DEFAULT_BUILDING = 74;
const DNS_HOSTS = ['id.nif.no', 'data.nif.no', 'www.handball.no'];
const OSLO_ZONE = 'Europe/Oslo';

/*
 * Next's own answer to a path it does not know, as measured on a production build of this client (the standalone
 * server.js, Next 14.2.35), on every method: 404, and
 * - the prerendered not-found page (<distDir>/server/app/_not-found.html) rendered for the request: its `urlParts` are
 *   the request's path and query split at '/' (app-render's prepareInitialCanonicalUrl), and its page segment carries
 *   the query as JSON (addSearchParamsIfPageSegment), with Cache-Control, Vary, X-Powered-By and Content-Type;
 * - for a request with `RSC: 1`, the prerendered flight data (_not-found.rsc) as it is, without X-Powered-By;
 * - compressed with gzip or deflate when the request accepts it, except on HEAD (Next's compression middleware).
 * Next adds Service-Worker-Allowed (next.config.mjs) and `Vary: RSC, Next-Router-State-Tree, Next-Router-Prefetch` to
 * this answer as to any route's, so only Accept-Encoding is added to Vary here.
 * What a route cannot copy: the header names' case and order, Vary as two lines instead of one, the compressed bytes
 * (Next flushes the page in chunks), a bare trailing '?', and a method Next does not know (PROPFIND …), which Next
 * answers 400 before this code runs. The token is the protection; this is only so the route is not advertised.
 */
const NOT_FOUND_CACHE_CONTROL = 'private, no-cache, no-store, max-age=0, must-revalidate';
/** The query names Next removes before it renders (internal-utils.ts stripInternalQueries). */
const NEXT_INTERNAL_QUERY_NAMES = ['__nextFallback', '__nextLocale', '__nextInferredLocaleFromDefault', '__nextDefaultLocale', '__nextIsNotFound', '_rsc'];
/** React's escaping of flight data inside the page's inline scripts (htmlEscapeJsonString). */
const HTML_SCRIPT_ESCAPES: Record<string, string> = {'&': '\\u0026', '>': '\\u003e', '<': '\\u003c', '\u2028': '\\u2028', '\u2029': '\\u2029'};

/** Flight JSON as the page's inline scripts carry it: inside a JS string, escaped for HTML. */
function inScript(json: string): string {
	return JSON.stringify(json).slice(1, -1).replace(/[&<>\u2028\u2029]/g, char => HTML_SCRIPT_ESCAPES[char]);
}

const PRERENDERED_URL_PARTS = inScript(`"urlParts":${JSON.stringify(['', '_not-found'])}`);
const PRERENDERED_PAGE_SEGMENT = inScript(`[${JSON.stringify('__PAGE__')},{}]`);

let notFoundPage: Promise<{ html: string; rsc: string } | null> | null = null;

/** The distDir the server runs from: the standalone server's own config, else as next.config.mjs sets it. */
function distDir(): string {
	try {
		const standalone = JSON.parse(process.env.__NEXT_PRIVATE_STANDALONE_CONFIG ?? '{}') as { distDir?: unknown };
		if (typeof standalone.distDir === 'string' && standalone.distDir !== '') {
			return standalone.distDir;
		}
	} catch {
		// Not a standalone server.
	}
	return process.env.NEXT_DIST_DIR || '.next';
}

/** The not-found page as Next renders it for this request's path and query. */
function notFoundHtml(prerendered: string, request: NextRequest): string {
	// A bare '?' is lost here (the route sees the URL re-serialised), so for `…/em-diag-7c3f9a2e?` the page differs.
	const {pathname, search} = request.nextUrl;
	const query: Record<string, unknown> = {...parseQuery(search.slice(1))};
	NEXT_INTERNAL_QUERY_NAMES.forEach(name => delete query[name]);
	const queryJson = JSON.stringify(query);
	const segment = queryJson === '{}' ? '__PAGE__' : `__PAGE__?${queryJson}`;
	return prerendered
		.replace(PRERENDERED_URL_PARTS, () => inScript(`"urlParts":${JSON.stringify((pathname + search).split('/'))}`))
		.replace(PRERENDERED_PAGE_SEGMENT, () => inScript(`[${JSON.stringify(segment)},{}]`));
}

/** The encoding Next's compression middleware would choose: gzip, else deflate, when accepted with q > 0. */
function acceptedEncoding(header: string | null): 'gzip' | 'deflate' | null {
	const accepted = new Map<string, number>();
	for (const entry of (header ?? '').split(',')) {
		const [coding, ...params] = entry.trim().toLowerCase().split(';');
		const q = params.map(param => /^\s*q=([\d.]+)\s*$/.exec(param)).find(match => match !== null);
		if (coding !== '') {
			accepted.set(coding, q ? Number(q[1]) : 1);
		}
	}
	const quality = (coding: string) => accepted.get(coding) ?? accepted.get('*') ?? 0;
	return quality('gzip') > 0 ? 'gzip' : quality('deflate') > 0 ? 'deflate' : null;
}

async function notFound(request: NextRequest): Promise<Response> {
	const dir = path.resolve(process.cwd(), distDir(), 'server', 'app');
	notFoundPage ??= Promise.all([readFile(path.join(dir, '_not-found.html'), 'utf8'), readFile(path.join(dir, '_not-found.rsc'), 'utf8')])
		.then(([html, rsc]) => ({html, rsc}))
		.catch(() => null);
	const page = await notFoundPage;
	const rsc = request.headers.get('rsc') === '1';
	const headers: Record<string, string> = {'Cache-Control': NOT_FOUND_CACHE_CONTROL, 'Vary': 'Accept-Encoding'};
	if (!rsc) {
		headers['X-Powered-By'] = 'Next.js';
	}
	headers['Content-Type'] = rsc ? 'text/x-component' : 'text/html; charset=utf-8';
	const body = page === null ? '' : rsc ? page.rsc : notFoundHtml(page.html, request);
	const encoding = request.method === 'HEAD' ? null : acceptedEncoding(request.headers.get('accept-encoding'));
	if (encoding === null) {
		return new Response(body, {status: 404, headers});
	}
	headers['Content-Encoding'] = encoding;
	return new Response(encoding === 'gzip' ? gzipSync(body) : deflateSync(body), {status: 404, headers});
}

function gateOpens(request: NextRequest): boolean {
	if (request.method !== 'GET' || !(Date.now() <= DEADLINE_MS)) {
		return false;
	}
	const token = request.headers.get('x-diag-token');
	if (token === null) {
		return false;
	}
	return timingSafeEqual(createHash('sha256').update(token, 'utf8').digest(), TOKEN_SHA256);
}

const IDENTIFIER = /^[A-Za-z0-9_.-]{1,64}$/;

/** An error as `name/code` (TypeError/ENOTFOUND, TimeoutError), from the error or its cause; never a message or a stack. */
function errorName(error: unknown): string {
	const outer = (error ?? {}) as { name?: unknown; code?: unknown; cause?: unknown };
	const cause = (outer.cause ?? {}) as { name?: unknown; code?: unknown; errors?: unknown };
	// A connection tried on several addresses fails with an AggregateError of one error per address.
	const first = (Array.isArray(cause.errors) ? cause.errors[0] ?? {} : {}) as { code?: unknown };
	const pick = (...values: unknown[]): string | null => {
		const found = values.find(value => typeof value === 'string' && IDENTIFIER.test(value));
		return typeof found === 'string' ? found : null;
	};
	const name = pick(cause.name, outer.name) ?? 'Error';
	const code = pick(cause.code, outer.code, first.code);
	return code === null ? name : `${name}/${code}`;
}

function withTimeout<T>(promise: Promise<T>, ms: number): Promise<T> {
	let timer: ReturnType<typeof setTimeout> | undefined;
	const timeout = new Promise<never>((_, reject) => {
		timer = setTimeout(() => reject(Object.assign(new Error('timeout'), {name: 'TimeoutError'})), ms);
	});
	return Promise.race([promise, timeout]).finally(() => clearTimeout(timer));
}

function startsOrEndsWith(value: string, pattern: RegExp): boolean {
	return value.length > 0 && (pattern.test(value[0]) || pattern.test(value[value.length - 1]));
}

/** NIF_CLIENT_SECRET's shape and a 32-bit tag of it, so it can be compared with a known copy; never its value. */
function secretShape(value: string | undefined) {
	if (value === undefined) {
		return {set: false};
	}
	return {
		set: true,
		length: value.length,
		whitespace_at_start_or_end: startsOrEndsWith(value, /\s/),
		quote_at_start_or_end: startsOrEndsWith(value, /["']/),
		sha256_first8: createHash('sha256').update(value, 'utf8').digest('hex').slice(0, 8),
	};
}

async function readText(file: string): Promise<string | null> {
	try {
		return (await readFile(path.resolve(process.cwd(), file), 'utf8')).trim().slice(0, 100);
	} catch {
		return null;
	}
}

/** How the request reached the server; the token header is not among these. */
function requestShape(request: NextRequest) {
	const header = (name: string) => request.headers.get(name);
	return {
		x_forwarded_for: header('x-forwarded-for'),
		x_real_ip: header('x-real-ip'),
		forwarded: header('forwarded'),
		x_forwarded_host: header('x-forwarded-host'),
		x_forwarded_proto: header('x-forwarded-proto'),
		x_forwarded_port: header('x-forwarded-port'),
		via: header('via'),
		host: header('host'),
		// Next sets this only on hosting platforms that provide it; the socket itself is not reachable from a route.
		next_request_ip: request.ip ?? null,
	};
}

function envSnapshot() {
	const env = process.env;
	const value = (name: string) => env[name] ?? null;
	return {
		BANEDAGBOKA_SOURCE: value('BANEDAGBOKA_SOURCE'),
		EXTERNAL_MATCHES_DISABLED: value('EXTERNAL_MATCHES_DISABLED'),
		NIF_CLIENT_ID: value('NIF_CLIENT_ID'),
		NIF_SCOPE: value('NIF_SCOPE'),
		NIF_DATA_BASE_URL: value('NIF_DATA_BASE_URL'),
		NIF_VENUE_MATCHES_PATH: value('NIF_VENUE_MATCHES_PATH'),
		NIF_CACHE_TTL_S: value('NIF_CACHE_TTL_S'),
		// The build's value is what the route decides by (route-upstream.ts); the run-time one is the launcher's.
		NODE_ENV: {build: process.env.NODE_ENV ?? null, runtime: value('NODE_ENV')},
		EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN_set: !!env.EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN,
		NIF_CLIENT_SECRET: secretShape(env.NIF_CLIENT_SECRET),
	};
}

async function processSnapshot() {
	const uptimeS = process.uptime();
	return {
		uptime_s: Math.round(uptimeS),
		started_at: new Date(Date.now() - uptimeS * 1000).toISOString(),
		hostname: hostname(),
		pid: process.pid,
		node: process.version,
		build_id: await readText(path.join(distDir(), 'BUILD_ID')),
		git_commit_id: await readText('.git-commit-id'),
		build_time: await readText('.build-time'),
	};
}

/** The NIF settings as resolveNifConfig reads them, without the client id and secret; or why NIF cannot run. */
function nifSelection(): { config: NifConfig; shown: object } | { error: string } {
	const resolved = resolveNifConfig(process.env, process.env.NODE_ENV);
	if ('error' in resolved) {
		return resolved;
	}
	const {dataOrigin, tokenUrl, path: venuePath, scope, ttlMs} = resolved.config;
	return {config: resolved.config, shown: {data_origin: dataOrigin, token_url: tokenUrl, path: venuePath, scope, ttl_s: ttlMs / 1000}};
}

/** What the route would do with this environment, decided by the module's own selector and validation. */
function routeSelection() {
	const source = selectBanedagbokaSource(process.env.BANEDAGBOKA_SOURCE);
	const nif = nifSelection();
	return {
		disabled: process.env.EXTERNAL_MATCHES_DISABLED === '1',
		source: source ?? 'none: neither handball nor nif, every venue is unavailable',
		nif: 'error' in nif ? {cannot_run: nif.error} : nif.shown,
		handball_origin: resolveUpstreamOrigin(process.env.NODE_ENV, process.env.EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN),
		route_timeouts_ms: {nif_token: NIF_TOKEN_TIMEOUT_MS, nif_data: NIF_UPSTREAM_TIMEOUT_MS, handball: UPSTREAM_TIMEOUT_MS},
	};
}

/** The route's own upstream, as route-upstream.ts keeps it on globalThis; read without creating it. */
function inProcessState(venue: number) {
	const held = globalThis as typeof globalThis & {
		__externalMatchesUpstream?: { client: Partial<BanedagbokaClient>; origin: () => string | null };
		__banedagbokaClient?: BanedagbokaClient;
	};
	const upstream = held.__externalMatchesUpstream;
	const breakers = 'not reachable: the breakers, their cooldowns and the last failure reason are private to the client';
	if (upstream === undefined) {
		return {selected: false, note: 'no api/external-matches request has selected an upstream in this process yet', breakers};
	}
	const origin = upstream.origin();
	const live = typeof upstream.client.cacheSize === 'function';
	return {
		selected: true,
		// unavailableClient (external-matches-source.ts) has no cacheSize, and route-upstream.ts gives it this origin.
		client: live ? 'a live client' : 'unavailableClient: the selected source cannot run, every venue is unavailable',
		origin: origin === 'unconfigured:' ? 'unconfigured: (the source cannot run)' : origin,
		cache_size: live ? upstream.client.cacheSize!() : null,
		known_courts_at_venue: origin !== null && upstream.client.knownCourts ? upstream.client.knownCourts(origin, venue).length : null,
		handball_client_created: held.__banedagbokaClient !== undefined,
		breakers,
	};
}

interface Capture {
	status?: number;
	bytes?: number;
	rows?: number | string;
	error?: string;
}

/**
 * A fetch for a client under probe: records the status, the error's name/code and, when `inspect` is set, the body's
 * size and row count, and hands the client the same answer. A token answer is never inspected.
 */
function capturingFetch(capture: Capture, inspect?: (body: unknown) => number | string): typeof fetch {
	return async (input, init) => {
		let response: Response;
		try {
			response = await fetch(input, init);
		} catch (error) {
			capture.error = errorName(error);
			throw error;
		}
		capture.status = response.status;
		if (inspect === undefined) {
			return response;
		}
		let text: string;
		try {
			text = await response.text();
		} catch (error) {
			capture.error = errorName(error);
			throw error;
		}
		capture.bytes = Buffer.byteLength(text, 'utf8');
		try {
			capture.rows = text === '' ? 0 : inspect(JSON.parse(text));
		} catch {
			capture.rows = 'not JSON';
		}
		const nullBody = response.status === 204 || response.status === 304;
		return new Response(nullBody ? null : text, {status: response.status, statusText: response.statusText, headers: response.headers});
	};
}

type Probe = Record<string, unknown>;

async function runProbes(venue: number, building: number): Promise<Probe> {
	const budgetEnd = Date.now() + PROBE_BUDGET_MS;
	const slot = (cap: number): number | null => {
		const left = Math.min(cap, budgetEnd - Date.now());
		return left < MIN_PROBE_MS ? null : left;
	};
	const skipped = {skipped: `the ${PROBE_BUDGET_MS / 1000} s budget for all probes was spent`};
	const timed = async (cap: number, run: (timeoutMs: number) => Promise<Probe>): Promise<Probe> => {
		const timeoutMs = slot(cap);
		if (timeoutMs === null) {
			return skipped;
		}
		const started = Date.now();
		try {
			return {...await run(timeoutMs), ms: Date.now() - started};
		} catch (error) {
			return {ok: false, error: errorName(error), ms: Date.now() - started};
		}
	};
	const probes: Probe = {venue, building, monday: DateTime.now().setZone(OSLO_ZONE).startOf('week').toISODate()};

	// The building's linked venues, as the route resolves them (its first step; a failure there is `unavailable`).
	probes.linked_venues = await timed(PROBE_TIMEOUT_MS, async timeoutMs => {
		const resources = await withTimeout(fetchSSRBuildingResources(building), timeoutMs);
		const venues: Record<string, { resources: number; court_filters: number }> = {};
		for (const resource of resources) {
			const id = resource.banedagbok_venue_unit_id;
			if (typeof id !== 'number' || !Number.isSafeInteger(id) || id <= 0) {
				continue;
			}
			const entry = venues[id] ??= {resources: 0, court_filters: 0};
			entry.resources++;
			if (typeof resource.banedagbok_court_name === 'string' && resource.banedagbok_court_name.trim() !== '') {
				entry.court_filters++;
			}
		}
		return {ok: true, resources: resources.length, venues};
	});

	const dns: Probe = {};
	for (const host of DNS_HOSTS) {
		dns[host] = await timed(DNS_TIMEOUT_MS, async timeoutMs => {
			const addresses = await withTimeout(lookup(host, {all: true}), timeoutMs);
			return {
				ok: true,
				ipv4: addresses.filter(address => address.family === 4).length,
				ipv6: addresses.filter(address => address.family === 6).length,
			};
		});
	}
	probes.dns = dns;

	const source = selectBanedagbokaSource(process.env.BANEDAGBOKA_SOURCE);
	const monday = probes.monday as string;

	// Only when the route already calls handball.no: it is covered by no data agreement.
	if (source === 'handball') {
		probes.handball = await timed(PROBE_TIMEOUT_MS, async timeoutMs => {
			const origin = resolveUpstreamOrigin(process.env.NODE_ENV, process.env.EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN);
			if (origin === null) {
				return {ok: false, skipped: 'EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN is not an http(s) URL'};
			}
			const capture: Capture = {};
			const lines: string[] = [];
			const client = createBanedagbokaClient({
				timeoutMs,
				fetchImpl: capturingFetch(capture, body => {
					const rows = (body as { matches?: unknown } | null)?.matches;
					return Array.isArray(rows) ? rows.length : 'no matches array';
				}),
				log: line => lines.push(line),
			});
			const result = await client.getWeek(origin, venue, monday);
			return {
				state: result.state,
				matches_in_week: result.state === 'unavailable' ? null : result.matches.length,
				...capture,
				reason: reasonFrom(lines),
			};
		});
	} else {
		probes.handball = {skipped: 'the selector does not pick handball, so the route does not call handball.no'};
	}

	const nif = nifSelection();
	if ('error' in nif) {
		probes.nif_token = {skipped: `NIF cannot run: ${nif.error}`};
		probes.nif_venue_matches = probes.nif_token;
		return probes;
	}
	const {config} = nif;
	// The probe's own provider: the token stays in it, and the venue probe below reuses it without a second call.
	const token: { provider?: NifTokenProvider } = {};
	probes.nif_token = await timed(PROBE_TIMEOUT_MS, async timeoutMs => {
		const capture: Capture = {};
		const provider = createNifTokenProvider({
			tokenUrl: config.tokenUrl,
			clientId: config.clientId,
			clientSecret: config.clientSecret,
			scope: config.scope,
			fetchImpl: capturingFetch(capture),
			timeoutMs,
			log: () => undefined,
		});
		try {
			await provider.getToken();
			token.provider = provider;
			return {ok: true, ...capture};
		} catch (error) {
			// The provider's reason: token_<OAuth code from its allow-list>, token_http_<status>, token_timeout, ….
			return {ok: false, ...capture, reason: error instanceof NifUpstreamError ? error.reason : errorName(error)};
		}
	});
	const tokens = token.provider;
	if (tokens === undefined) {
		probes.nif_venue_matches = {skipped: 'no token'};
		return probes;
	}
	probes.nif_venue_matches = await timed(PROBE_TIMEOUT_MS, async timeoutMs => {
		const capture: Capture = {};
		const lines: string[] = [];
		const client = createNifVenueMatchesClient({
			path: config.path,
			tokens,
			timeoutMs,
			fetchImpl: capturingFetch(capture, body => Array.isArray(body) ? body.length : 'not an array'),
			log: line => lines.push(line),
		});
		const result = await client.getWeek(config.dataOrigin, venue, monday);
		return {
			state: result.state,
			matches_in_week: result.state === 'unavailable' ? null : result.matches.length,
			...capture,
			reason: reasonFrom(lines),
		};
	});
	return probes;
}

/** The `reason=` of a client's log line (`ok` for a success): the module's own failure classification. */
function reasonFrom(lines: string[]): string | null {
	for (const line of lines) {
		const reason = / reason=([A-Za-z0-9_]+)/.exec(line);
		if (reason) {
			return reason[1];
		}
		if (/ result=ok /.test(line)) {
			return 'ok';
		}
	}
	return null;
}

interface ProbeRun {
	startedAt: number;
	venue: number;
	building: number;
	result: Promise<Probe>;
}

// On globalThis, as route-upstream.ts keeps its state: `next dev` re-evaluates route modules.
const runs = globalThis as typeof globalThis & { __emDiagProbeRun?: ProbeRun };

async function diagnostics(request: NextRequest) {
	const params = request.nextUrl.searchParams;
	const venue = parsePositiveInt4(params.get('venue')) ?? DEFAULT_VENUE;
	const building = parsePositiveInt4(params.get('building')) ?? DEFAULT_BUILDING;
	const now = Date.now();
	const last = runs.__emDiagProbeRun;
	const cached = last !== undefined && now - last.startedAt < PROBE_INTERVAL_MS;
	const run = cached ? last : runs.__emDiagProbeRun = {startedAt: now, venue, building, result: runProbes(venue, building)};
	return {
		now: new Date(now).toISOString(),
		deadline: new Date(DEADLINE_MS).toISOString(),
		request: requestShape(request),
		env: envSnapshot(),
		process: await processSnapshot(),
		route: routeSelection(),
		in_process: inProcessState(run.venue),
		cached,
		probes_started_at: new Date(run.startedAt).toISOString(),
		probes: await run.result,
	};
}

async function answer(request: NextRequest): Promise<Response> {
	if (!gateOpens(request)) {
		return notFound(request);
	}
	return NextResponse.json(await diagnostics(request), {headers: {'Cache-Control': 'no-store'}});
}

export const GET = answer;
export const HEAD = answer;
export const POST = answer;
export const PUT = answer;
export const PATCH = answer;
export const DELETE = answer;
export const OPTIONS = answer;
