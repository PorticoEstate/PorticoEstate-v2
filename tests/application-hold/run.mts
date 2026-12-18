/**
 * What holds a timeslot, and why: one rule, checked everywhere it is used.
 *
 *   node tests/application-hold/run.mts            (needs Docker's portico_postgres for part 1; SKIP_PG=1 skips it)
 *
 * A citizen's timeslot submit (Node booking.service.ts processBooking) refuses a slot an application holds: one on
 * the resource that overlaps it, is active and is neither REJECTED nor CANCELLED. The citizen calendar (three lanes:
 * Node freetime.service.ts, PHP bookingfrontend FreeTimeService, legacy booking_bobooking) and the case officer's
 * date rows (booking ApplicationService::slotApplicationHolds) show those holds. The rule is written once per
 * language: ApplicationHold.php (PHP) and application-hold.ts (Node). This harness holds them to each other:
 *
 *   1. Postgres: the PHP predicate, the Node predicate and processBooking's own refusal query select the same
 *      applications for every slot in fixtures.json, and the expected ones (fixtures computed in this file).
 *      Run in a scratch database (pe_apphold_harness) through `docker exec portico_postgres psql`.
 *   2. The three calendar lanes, run for real over fixtures.json (SQLite in memory; lanes.php for the PHP two, the
 *      compiled Node service here): each slot's answer [overlap status, hold] is the expected one, for a logged-in
 *      citizen and for an anonymous visitor, and the three lanes answer alike. No calendar entry carries an id, a
 *      status, a name or a session.
 *   3. The case officer's rows: other applications with applicant and status, carts counted, the row's own and
 *      rejected/cancelled/inactive ones left out; holds_slot only for a holding application on a timeslot resource.
 *   4. The wiring, by source pattern: each lane adds the holds, the gateway passes the server-side ssn, processBooking
 *      describes the hold after its refusal, the dates API serves the officer fields, the client shows them.
 *
 * Env: APP_HOLD_ROOT = tree under test (default this repository); APP_HOLD_WS_MODULES = the websocket node_modules
 * (default <this repository>/src/WebSocket/node/node_modules); PHP_BIN (default php).
 * Exit code: 0 all pass, 1 any failure, 2 the harness itself could not run.
 */
import {execFileSync, spawnSync} from 'node:child_process';
import {existsSync, mkdtempSync, readFileSync, rmSync, symlinkSync} from 'node:fs';
import {createRequire} from 'node:module';
import {tmpdir} from 'node:os';
import {dirname, join, resolve} from 'node:path';
import {fileURLToPath} from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const repo = resolve(here, '../..');
const root = resolve(process.env.APP_HOLD_ROOT ?? repo);
const wsModules = process.env.APP_HOLD_WS_MODULES ?? join(repo, 'src/WebSocket/node/node_modules');
const php = process.env.PHP_BIN ?? 'php';
const fixtures = JSON.parse(readFileSync(join(here, 'fixtures.json'), 'utf8'));

let failures = 0;
const check = (name: string, ok: boolean, detail = ''): void => {
	console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${ok || !detail ? '' : `  -- ${detail}`}`);
	if (!ok) failures++;
};
const same = (a: unknown, b: unknown): boolean => JSON.stringify(a) === JSON.stringify(b);
const src = (path: string): string => readFileSync(join(root, path), 'utf8');

type App = (typeof fixtures.applications)[number];
type Slot = (typeof fixtures.slots)[number];

// The rule itself, as the oracle the SQL copies are held to. Times compare as numbers, so the corrupt 5-digit
// years in the fixtures order as they do in Postgres.
const stamp = (s: string): number => {
	const [d, t] = s.split(' ');
	const [y, mo, da] = d.split('-').map(Number);
	const [h, mi, se] = t.split(':').map(Number);
	return ((((y * 12 + mo) * 31 + da) * 24 + h) * 60 + mi) * 60 + se;
};
const expectedIds = (slot: Slot): number[] => fixtures.applications
	.filter((a: App) => a.active === 1 && !['REJECTED', 'CANCELLED'].includes(a.status) && a.resource_id === slot.resource &&
		stamp(a.from_) < stamp(slot.to) && stamp(a.to_) > stamp(slot.from))
	.map((a: App) => a.id).sort((x: number, y: number) => x - y);

try {
	// ── Compile the Node side of the tree under test ──────────────────
	const build = mkdtempSync(join(tmpdir(), 'apphold-'));
	symlinkSync(wsModules, join(build, 'node_modules'));
	const tsc = join(wsModules, '.bin/tsc');
	const compiled = spawnSync(tsc, [
		'-p', join(root, 'src/WebSocket/node/tsconfig.json'), '--outDir', join(build, 'dist'),
		'--incremental', 'false', '--declaration', 'false', '--sourceMap', 'false', '--noEmitOnError', 'false',
	], {encoding: 'utf8'});
	const holdJs = join(build, 'dist/modules/booking/application-hold.js');
	const freetimeJs = join(build, 'dist/modules/freetime/freetime.service.js');
	if (!existsSync(holdJs) || !existsSync(freetimeJs)) {
		console.error(`could not compile the Node side:\n${compiled.stdout}${compiled.stderr}`);
		process.exit(2);
	}
	const require = createRequire(join(build, 'dist/index.js'));
	const hold = require(holdJs);
	const {FreeTimeService} = require(freetimeJs);

	// ── 1. Postgres: three SQL copies, one set of applications ────────
	if (process.env.SKIP_PG) {
		console.log('SKIP  1. Postgres comparison (SKIP_PG)');
	} else {
		const phpPredicate = execFileSync(php, ['-r',
			`require '${join(root, 'src/modules/booking/helpers/ApplicationHold.php')}'; echo App\\modules\\booking\\helpers\\ApplicationHold::PREDICATE_SQL;`],
		{encoding: 'utf8'});
		const submitMatch = src('src/WebSocket/node/src/modules/booking/booking.service.ts')
			.match(/const overlapResult = await client\.query\(\s*`([^`]+)`,\s*\[resourceId, to, from\]/);
		check('processBooking\'s refusal query is found in booking.service.ts', !!submitMatch);
		const submitSql = submitMatch ? submitMatch[1] : 'SELECT NULL WHERE false';

		const lit = (v: unknown): string => v === null ? 'NULL' : typeof v === 'number' ? String(v) : `'${String(v).replace(/'/g, "''")}'`;
		const join3 = 'FROM bb_application a JOIN bb_application_resource ar ON ar.application_id = a.id JOIN bb_application_date ad ON ad.application_id = a.id';
		const script: string[] = [
			'CREATE TABLE bb_application (id int PRIMARY KEY, status varchar, active int, session_id varchar, customer_ssn varchar, contact_name varchar, customer_organization_name varchar, customer_identifier_type varchar);',
			'CREATE TABLE bb_application_resource (application_id int, resource_id int);',
			'CREATE TABLE bb_application_date (application_id int, from_ timestamp, to_ timestamp);',
		];
		for (const a of fixtures.applications) {
			script.push(`INSERT INTO bb_application VALUES (${[a.id, a.status, a.active, a.session_id, a.customer_ssn, a.contact_name, a.customer_organization_name, a.customer_identifier_type].map(lit).join(', ')});`);
			script.push(`INSERT INTO bb_application_resource VALUES (${a.id}, ${a.resource_id});`);
			script.push(`INSERT INTO bb_application_date VALUES (${a.id}, ${lit(a.from_)}, ${lit(a.to_)});`);
		}
		fixtures.slots.forEach((slot: Slot, i: number) => {
			const f = lit(slot.from), t = lit(slot.to);
			const phpWhere = phpPredicate.replace(':hold_from', f).replace(':hold_to', t);
			const nodeWhere = hold.applicationHoldSql(f, t);
			const submit = submitSql.replace(/\$1/g, String(slot.resource)).replace(/\$2/g, t).replace(/\$3/g, f);
			for (const [kind, sql] of [
				['php', `SELECT a.id ${join3} WHERE ar.resource_id = ${slot.resource} AND ${phpWhere}`],
				['node', `SELECT a.id ${join3} WHERE ar.resource_id = ${slot.resource} AND ${nodeWhere}`],
				['submit_all', submit.replace(/LIMIT\s+1\s*$/i, '')],
				['submit', submit],
			]) {
				script.push(`SELECT '${i}|${kind}|-' UNION ALL SELECT '${i}|${kind}|' || q.id FROM (${sql}) q;`);
			}
		});
		const db = 'pe_apphold_harness';
		const psql = (database: string, sql: string): string => execFileSync('docker',
			['exec', '-i', 'portico_postgres', 'psql', '-U', 'postgres', '-d', database, '-X', '-q', '-A', '-t', '-v', 'ON_ERROR_STOP=1'],
			{input: sql, encoding: 'utf8'});
		psql('postgres', `DROP DATABASE IF EXISTS ${db};\nCREATE DATABASE ${db};\n`);
		const rows = psql(db, script.join('\n') + '\n').split('\n').filter(Boolean);
		const got: Record<string, number[]> = {};
		for (const row of rows) {
			const [i, kind, id] = row.split('|');
			got[`${i}|${kind}`] ??= [];
			if (id !== '-') got[`${i}|${kind}`].push(Number(id));
		}
		fixtures.slots.forEach((slot: Slot, i: number) => {
			const sorted = (k: string) => [...(got[`${i}|${k}`] ?? [])].sort((x, y) => x - y);
			const expected = expectedIds(slot);
			check(`1. PG «${slot.name}»: PHP predicate selects ${JSON.stringify(expected)}`, same(sorted('php'), expected), JSON.stringify(sorted('php')));
			check(`1. PG «${slot.name}»: Node predicate = PHP predicate`, same(sorted('node'), sorted('php')), JSON.stringify(sorted('node')));
			check(`1. PG «${slot.name}»: processBooking's query = PHP predicate`, same(sorted('submit_all'), sorted('php')), JSON.stringify(sorted('submit_all')));
			check(`1. PG «${slot.name}»: processBooking refuses iff something holds`, (sorted('submit').length > 0) === (expected.length > 0));
		});
		// The control: the check above can see a hold at all
		check('1. PG control: some slot is held, some is free', fixtures.slots.some((s: Slot) => expectedIds(s).length > 0) && fixtures.slots.some((s: Slot) => expectedIds(s).length === 0));
	}

	// ── 2. The three calendar lanes ───────────────────────────────────
	const phpRun = spawnSync(php, [join(here, 'lanes.php')], {encoding: 'utf8', env: {...process.env, APP_HOLD_ROOT: root, APP_HOLD_VENDOR: process.env.APP_HOLD_VENDOR ?? join(repo, 'vendor')}});
	if (phpRun.status !== 0) {
		console.error(`lanes.php could not run (exit ${phpRun.status}):\n${phpRun.stdout}${phpRun.stderr}`);
		process.exit(2);
	}
	const phpOut = JSON.parse(phpRun.stdout);

	// Node: the compiled FreeTimeService over the same fixtures, in SQLite
	const {DatabaseSync} = await import('node:sqlite');
	const sqlite = new DatabaseSync(':memory:');
	sqlite.exec(`CREATE TABLE bb_application (id INTEGER PRIMARY KEY, status TEXT, active INTEGER, session_id TEXT, customer_ssn TEXT);
		CREATE TABLE bb_application_resource (application_id INTEGER, resource_id INTEGER);
		CREATE TABLE bb_application_date (application_id INTEGER, from_ TEXT, to_ TEXT);`);
	for (const a of fixtures.applications) {
		sqlite.prepare('INSERT INTO bb_application VALUES (?, ?, ?, ?, ?)').run(a.id, a.status, a.active, a.session_id, a.customer_ssn);
		sqlite.prepare('INSERT INTO bb_application_resource VALUES (?, ?)').run(a.id, a.resource_id);
		sqlite.prepare('INSERT INTO bb_application_date VALUES (?, ?, ?)').run(a.id, a.from_, a.to_);
	}
	const fakeDb = {query: async (sql: string, params: unknown[] = []) => ({rows: sqlite.prepare(sql.replace(/\$(\d+)/g, '?$1')).all(...(params as any[]))})};
	const service = new FreeTimeService(fakeDb);
	const local = (s: string): Date => new Date(s.replace(' ', 'T'));
	const nodeOut: Record<string, Record<string, unknown[]>> = {};
	const nodeLeaks: string[] = [];
	for (const [viewer, who] of Object.entries(fixtures.viewers as Record<string, {session_id: string | null; ssn: string | null}>)) {
		const events = {results: [] as any[]};
		await service.getApplicationHolds(events, fixtures.resources, local(fixtures.window.from), local(fixtures.window.to), who.session_id, who.ssn);
		for (const entry of events.results) {
			for (const [field, value] of Object.entries(entry)) {
				if (!['from_', 'to_', 'type', 'hold', 'resources'].includes(field) && value !== null) nodeLeaks.push(field);
			}
		}
		nodeOut[viewer] = {};
		for (const slot of fixtures.slots) {
			if (slot.pg_only) continue;
			const r = service.checkIfResourceIsTaken({id: slot.resource, booking_buffer_deadline: 0}, local(slot.from), local(slot.to), events);
			nodeOut[viewer][slot.name] = r ? [r.status, r.hold ?? null] : [r, null];
		}
	}

	for (const [viewer] of Object.entries(fixtures.viewers)) {
		for (const slot of fixtures.slots) {
			if (slot.pg_only) continue;
			const expected = slot.expect[viewer];
			const lanes = {node: nodeOut[viewer][slot.name], rest: phpOut.rest[viewer][slot.name], legacy: phpOut.legacy[viewer][slot.name]};
			for (const [lane, answer] of Object.entries(lanes)) {
				check(`2. ${lane} lane, ${viewer}, «${slot.name}» → ${JSON.stringify(expected)}`, same(answer, expected), JSON.stringify(answer));
			}
			check(`2. three lanes alike, ${viewer}, «${slot.name}»`, same(lanes.node, lanes.rest) && same(lanes.rest, lanes.legacy), JSON.stringify(lanes));
		}
	}
	check('2. no Node calendar entry carries an id, status, name or session', nodeLeaks.length === 0, nodeLeaks.join(','));
	check('2. no PHP REST calendar entry carries an id, status, name or session', phpOut.rest._leaks.length === 0, phpOut.rest._leaks.join(','));
	check('2. no legacy calendar entry carries an id, status, name or session', phpOut.legacy._leaks.length === 0, phpOut.legacy._leaks.join(','));
	check('2. control: the lanes produced hold entries at all', phpOut.rest._entries.citizen > 0 && phpOut.legacy._entries.citizen > 0);

	// ── 2b. How far the lanes read holds: as far as their last timeslot reaches ──
	const fmt = (d: Date): string => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')} ` +
		`${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}:${String(d.getSeconds()).padStart(2, '0')}`;
	for (const c of fixtures.window_end) {
		const nodeEnd = fmt(hold.holdWindowEnd(local(c.to), c.resources.map((r: any) => ({...r, to: local(r.to)})), c.stop_on_end_date));
		check(`2b. Node window end, «${c.name}» → ${c.expect}`, nodeEnd === c.expect, nodeEnd);
		check(`2b. PHP window end, «${c.name}» → ${c.expect}`, phpOut.window_end?.[c.name] === c.expect, String(phpOut.window_end?.[c.name]));
	}

	// ── 3. The case officer's rows ─────────────────────────────────────
	for (const c of fixtures.officer) {
		const got = phpOut.officer[c.name];
		check(`3. officer «${c.name}»: holds_slot ${c.expect.holds_slot}`, got?.holds_slot === c.expect.holds_slot, JSON.stringify(got?.holds_slot));
		check(`3. officer «${c.name}»: competing ${JSON.stringify(c.expect.competing)}`, same(got?.competing, c.expect.competing), JSON.stringify(got?.competing));
		check(`3. officer «${c.name}»: ${c.expect.carts} cart(s), time only`, got?.carts === c.expect.carts &&
			got.cart_keys.every((k: string[]) => same(k, ['from_', 'to_'])), JSON.stringify(got));
	}

	// ── 4. The wiring, by source pattern ───────────────────────────────
	const wiring: Array<[string, string, RegExp]> = [
		['Node lane adds the holds after its partials and blocks, as far as its timeslots reach', 'src/WebSocket/node/src/modules/freetime/freetime.service.ts', /getPartials\([^)]*\);\s*(?:\/\/[^\n]*\n\s*)*await this\.getApplicationHolds\(\s*allEvents, resourceIds, _from, holdWindowEnd\(_to, resources, stopOnEndDate\), sessionId, ssn,\s*\)/],
		['Node lane sends overlap_hold', 'src/WebSocket/node/src/modules/freetime/freetime.service.ts', /timeslot\.overlap_hold = overlapResult\.hold/],
		['gateway passes the server-resolved ssn to the Node lane', 'src/WebSocket/node/src/modules/gateway/portico.gateway.ts', /stopOnEndDate \?\? false,\s*(?:\/\/[^\n]*\n\s*)*session\?\.userInfo\?\.ssn \?\? null,\s*\)/],
		['processBooking describes the hold after its refusal', 'src/WebSocket/node/src/modules/booking/booking.service.ts', /if \(overlapResult\.rows\.length > 0\) \{\s*await client\.query\('ROLLBACK'\);[\s\S]{0,200}describeApplicationHold\(/],
		['PHP REST lane adds the holds after merging all entries, as far as its timeslots reach', 'src/modules/bookingfrontend/services/FreeTimeService.php', /\(array\)\(\$bookings\['results'\] \?\? \[\]\)\s*\);\s*(?:\/\/[^\n]*\n\s*)*\$this->tick\('application_holds_start'\);\s*\$this->addApplicationHolds\(\s*\$events,\s*\$resourceIds,\s*\$_from,\s*ApplicationHold::windowEnd\(\$_to, \$resources, \$stopOnEndDate\),/],
		['PHP REST lane sends overlap_hold', 'src/modules/bookingfrontend/services/FreeTimeService.php', /\$timeslot\['overlap_hold'\] = \$overlapHold/],
		['legacy lane adds the holds after merging all entries, as far as its timeslots reach', 'src/modules/booking/inc/class.bobooking.inc.php', /\(array\)\$bookings\['results'\]\);\s*\/\*\*[\s\S]*?\*\/\s*\$this->add_application_holds\(\s*\$events,\s*\\App\\Database\\Db::getInstance\(\),\s*array_column\(\(array\)\$resources\['results'\], 'id'\),\s*\$_from,\s*ApplicationHold::windowEnd\(\$_to, \(array\)\$resources\['results'\], \(bool\)\$stop_on_end_date\),/],
		['legacy lane sends overlap_hold', 'src/modules/booking/inc/class.bobooking.inc.php', /\$timeslot\['overlap_hold'\] = \$overlap_hold/],
		['the dates API serves the officer fields', 'src/modules/booking/controllers/ApplicationController.php', /\$holds = \$this->service->slotApplicationHolds\(\$app, \$resources, \$date\['from_'\], \$date\['to_'\]\);\s*\$serialized\['holds_slot'\] = \$holds\['holds_slot'\];\s*\$serialized\['competing_applications'\] = \$holds\['competing_applications'\];\s*\$serialized\['cart_holds'\] = \$holds\['cart_holds'\];/],
		['the officer page draws them', 'src/modules/booking/html/base/application/show/application_show.js', /collisionTag \+= holdsListHtml\(d\);/],
		['the client labels a held slot', 'src/modules/bookingfrontend/client/src/components/building-calendar/views/timeslots/card/time-slot-card.tsx', /switch \(slot\.overlap_hold\)/],
		['the client shows a REST refusal with its translation', 'src/modules/bookingfrontend/client/src/components/building-calendar/views/timeslots/timeslot-view.tsx', /error instanceof SimpleBookingRefusal[\s\S]{0,200}t\(`bookingfrontend\.\$\{error\.translationKey\}`, error\.translationParams\)/],
		['a server message toast fills the translation\'s placeholders', 'src/modules/bookingfrontend/client/src/components/server-messages/server-message-toast-handler.tsx', /t\(message\.text, message\.params\)/],
	];
	for (const [name, file, pattern] of wiring) {
		check(`4. ${name}`, pattern.test(src(file)), file);
	}

	rmSync(build, {recursive: true, force: true});
} catch (err) {
	console.error('harness crashed:', err);
	process.exit(2);
}

console.log(failures ? `\n${failures} FAILED` : '\nALL PASS');
process.exit(failures ? 1 : 0);
