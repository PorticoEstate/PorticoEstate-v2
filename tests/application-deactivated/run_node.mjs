/**
 * «Deaktiver søknad» on a building or a resource refuses a timeslot booking in the Node booking queue (ref #1567).
 *
 *   HD_PG_PASS=... node tests/application-deactivated/run_node.mjs
 *
 * The REAL BookingService.processBooking() of the tree under test (compiled with that tree's own tsc) runs against a
 * REAL PostgreSQL: a SCRATCH database (deact_node_<pid>_<6 hex>) cloned schema-only from the test database
 * (pg_dump -s, read only) and dropped at the end. Nothing of the application's own database is written. The three
 * services BookingService is built with are inert stand-ins: processBooking() uses none of them, only the pg client.
 *
 * The rule is about the building the booking is made under (every entry of the queue names one: the WebSocket
 * create_simple_application, the Redis route behind REST POST /applications/simple, createSimpleBooking), plus the
 * resource's own flag, plus a named building that does not hold the resource.
 *
 * Arms (each booking is a fresh slot for a fresh session, so none of them can collide with another):
 *   C  controls: building 0 + resource 0 -> the booking is CREATED (a NEWPARTIAL1 application, one block, one
 *      application_resource row). Without this a green refusal below could be a refusal for another reason.
 *      A non-timeslot resource is refused with ITS OWN message, not the deactivation key, so the key is the
 *      deactivation's alone. C3: a resource held by an OPEN and a CLOSED building, booked under the open one -> CREATED
 *      (the closed building elsewhere does not refuse it).
 *   R  refusals: building 1 / resource 1 / both / the same shared resource booked under the CLOSED building / a named
 *      building that does not hold the resource (open, holds nothing; and one that does not exist) ->
 *      TranslatableError with translationKey 'application_deactivated', and NOTHING is written: no application, no
 *      block, no application_resource row. Each arm is isolated: R1 only the building flag is set, R2 only the resource
 *      flag, R5 only the named building is unrelated.
 *   S  source: every SELECT in booking.service.ts that reads `r.simple_booking = 1` carries the predicate with the
 *      booking's building, so a copy of the lookup cannot be added without it (the deprecated createSimpleBooking()
 *      has one).
 *
 * Env: HD_PG_PASS (required) · HD_PG_HOST 127.0.0.1 · HD_PG_PORT 5435 · HD_PG_USER postgres ·
 *      HD_PG_CONTAINER portico_postgres (docker; pg_dump runs in it) · HD_PG_SOURCE_DB portico_ebe ·
 *      DEACT_ROOT = tree holding src/WebSocket/node/src (default: this repo) ·
 *      DEACT_NODE_MODULES (default: this repo's src/WebSocket/node/node_modules).
 * Exit code: 0 all pass, 1 any failure, 3 skipped (no password, no docker, no database).
 */

import { spawnSync } from 'node:child_process';
import { createRequire } from 'node:module';
import crypto from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const repo = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
const root = process.env.DEACT_ROOT || repo;
const nodeModules = process.env.DEACT_NODE_MODULES || path.join(repo, 'src/WebSocket/node/node_modules');
const pass = process.env.HD_PG_PASS;
const host = process.env.HD_PG_HOST || '127.0.0.1';
const port = Number(process.env.HD_PG_PORT || 5435);
const user = process.env.HD_PG_USER || 'postgres';
const container = process.env.HD_PG_CONTAINER || 'portico_postgres';
const sourceDb = process.env.HD_PG_SOURCE_DB || 'portico_ebe';

if (!pass) {
  console.log('Node deactivation harness: SKIPPED (set HD_PG_PASS; it needs a real Postgres with CREATEDB and docker)');
  process.exit(3);
}

const require = createRequire(path.join(nodeModules, 'x.js'));
const { Client } = require('pg');

let failures = 0;
let total = 0;
const check = (name, ok, detail = '') => {
  total++;
  if (!ok) failures++;
  console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${ok || !detail ? '' : '  -- ' + detail}`);
};

const scratch = `deact_node_${process.pid}_${crypto.randomBytes(3).toString('hex')}`;
const clients = [];
const connect = async (database) => {
  const c = new Client({ host, port, user, password: pass, database });
  c.on('error', () => {}); // a connection ended by the cleanup below is not a failure
  await c.connect();
  clients.push(c);
  return c;
};

const tmpOut = fs.mkdtempSync(path.join(os.tmpdir(), 'deact-node-'));
let admin = null;
let exit = 1;

try {
  try {
    admin = await connect('postgres');
    await admin.query(`CREATE DATABASE "${scratch}" TEMPLATE template0`);
  } catch (e) {
    console.log(`Node deactivation harness: SKIPPED (cannot create a scratch database: ${e.message})`);
    process.exit(3);
  }

  // The schema of the test database, read only, restored in the container into the scratch database.
  const dump = spawnSync('docker', ['exec', container, 'sh', '-c',
    `pg_dump -U ${user} -s ${sourceDb} | psql -q -U ${user} -d ${scratch}`], { encoding: 'utf8' });
  if (dump.error || /could not|no such container|does not exist/i.test(dump.stderr || '')) {
    console.log(`Node deactivation harness: SKIPPED (cannot clone the schema: ${(dump.stderr || dump.error?.message || '').slice(0, 200)})`);
    process.exit(3);
  }

  // Compile the tree under test, only what booking.service.ts imports.
  const tsc = path.join(nodeModules, '.bin', 'tsc');
  const entry = path.join(root, 'src/WebSocket/node/src/modules/booking/booking.service.ts');
  const compiled = spawnSync(tsc, [
    '--outDir', tmpOut, '--rootDir', path.join(root, 'src/WebSocket/node/src'),
    '--target', 'ES2022', '--module', 'commonjs', '--moduleResolution', 'node',
    '--experimentalDecorators', '--emitDecoratorMetadata', '--esModuleInterop', '--skipLibCheck',
    '--typeRoots', path.join(nodeModules, '@types'), '--incremental', 'false', entry,
  ], { encoding: 'utf8', env: { ...process.env, NODE_PATH: nodeModules } });
  const serviceJs = path.join(tmpOut, 'modules/booking/booking.service.js');
  if (!fs.existsSync(serviceJs)) {
    check('the tree under test compiles to booking.service.js', false, (compiled.stdout || compiled.stderr || '').slice(0, 400));
    throw new Error('no compiled output');
  }
  process.env.NODE_PATH = nodeModules;
  (await import('node:module')).default._initPaths();
  require('reflect-metadata');
  const { BookingService, TranslatableError } = require(serviceJs);
  const svc = new BookingService({}, {}, {});

  const db = await connect(scratch);
  const db2 = await connect(scratch); // a second connection: sees only what was committed

  // ---- fixtures: two buildings (0 / 1), resources for each flag combination ----
  const activity = (await db.query(`INSERT INTO bb_activity (name, description, active) VALUES ('deact', '', 1) RETURNING id`)).rows[0].id;
  const building = async (name, flag) => (await db.query(
    `INSERT INTO bb_building (name, activity_id, homepage, phone, deactivate_application) VALUES ($1, $2, '', '', $3) RETURNING id`,
    [name, activity, flag])).rows[0].id;
  const resource = async (name, flag, { simple = 1 } = {}) => (await db.query(
    `INSERT INTO bb_resource (name, activity_id, active, simple_booking, deactivate_application) VALUES ($1, $2, 1, $3, $4) RETURNING id`,
    [name, activity, simple, flag])).rows[0].id;
  const place = (resourceId, buildingId) => db.query(
    `INSERT INTO bb_building_resource (building_id, resource_id) VALUES ($1, $2)`, [buildingId, resourceId]);

  const b0 = await building('Bygg 0', 0);
  const b1 = await building('Bygg 1', 1);
  const b2 = await building('Bygg 2 (åpent, holder ingen ressurs)', 0);
  const rNN = await resource('bygg0 ressurs0', 0); await place(rNN, b0);
  const rBN = await resource('bygg1 ressurs0', 0); await place(rBN, b1);
  const rNR = await resource('bygg0 ressurs1', 1); await place(rNR, b0);
  const rBR = await resource('bygg1 ressurs1', 1); await place(rBR, b1);
  const rSH = await resource('delt bygg0+bygg1', 0); await place(rSH, b0); await place(rSH, b1);
  const rNS = await resource('ikke tidsslot', 0, { simple: 0 }); await place(rNS, b0);
  const owner = (await db.query(
    `INSERT INTO phpgw_accounts (account_lid, account_pwd, account_firstname, account_lastname, account_expires)
     VALUES ('deact-owner', 'x', 'Deact', 'Owner', -1) RETURNING account_id`)).rows[0].account_id;

  let n = 0;
  const book = async (resourceId, buildingId) => {
    n++;
    const day = String(1 + n).padStart(2, '0');
    const job = {
      resourceId, buildingId, from: `2099-01-${day} 10:00:00`, to: `2099-01-${day} 11:00:00`,
      sessionId: `deact-session-${n}`, ownerId: owner, ssn: null,
    };
    try {
      const result = await svc.processBooking(db, job);
      return { ok: true, result, job };
    } catch (err) {
      await db.query('ROLLBACK').catch(() => {});
      return { ok: false, err, job };
    }
  };
  const written = async (resourceId, sessionId) => {
    const q = async (sql, p) => Number((await db2.query(sql, p)).rows[0].count);
    return {
      apps: await q(`SELECT COUNT(*) AS count FROM bb_application WHERE session_id = $1`, [sessionId]),
      blocks: await q(`SELECT COUNT(*) AS count FROM bb_block WHERE session_id = $1 AND resource_id = $2`, [sessionId, resourceId]),
      links: await q(`SELECT COUNT(*) AS count FROM bb_application_resource ar JOIN bb_application a ON a.id = ar.application_id WHERE a.session_id = $1`, [sessionId]),
    };
  };

  // ---- C: controls ----
  const c1 = await book(rNN, b0);
  check('C1 building 0 + resource 0: the booking is created (NEWPARTIAL1)', c1.ok && c1.result?.status === 'NEWPARTIAL1',
    c1.ok ? JSON.stringify(c1.result) : String(c1.err?.message));
  if (c1.ok) {
    const w = await written(rNN, c1.job.sessionId);
    check('C1 it wrote one application, one application_resource row and one block', w.apps === 1 && w.links === 1 && w.blocks === 1, JSON.stringify(w));
  }
  // C3: the room is also listed under a CLOSED building, and is booked under the open one: allowed
  const c3 = await book(rSH, b0);
  check('C3 a resource held by an open and a closed building, booked under the open one: the booking is created',
    c3.ok && c3.result?.status === 'NEWPARTIAL1', c3.ok ? JSON.stringify(c3.result) : `${c3.err?.message} / ${c3.err?.translationKey}`);
  if (c3.ok) {
    const w = await written(rSH, c3.job.sessionId);
    check('C3 it wrote one application, one application_resource row and one block', w.apps === 1 && w.links === 1 && w.blocks === 1, JSON.stringify(w));
  }
  const c2 = await book(rNS, b0);
  check('C2 a non-timeslot resource is refused with its own message, not the deactivation key',
    !c2.ok && /does not support simple booking/.test(c2.err.message) && c2.err.translationKey !== 'application_deactivated',
    c2.ok ? 'it was created' : `${c2.err.message} / ${c2.err.translationKey}`);

  // ---- R: refusals ----
  const arms = [
    ['R1 building 1 + resource 0', rBN, b1],
    ['R2 building 0 + resource 1', rNR, b0],
    ['R3 building 1 + resource 1', rBR, b1],
    ['R4 resource held by buildings 0 and 1, booked under building 1 (the closed one)', rSH, b1],
    ['R5 an open resource of building 0, booked under building 2 (open, but it does not hold the resource)', rNN, b2],
    ['R6 the same resource booked under a building id that does not exist', rNN, 2147483000],
  ];
  for (const [name, rid, bid] of arms) {
    const r = await book(rid, bid);
    const refused = !r.ok && r.err instanceof TranslatableError && r.err.translationKey === 'application_deactivated';
    check(`${name}: refused with translationKey application_deactivated`, refused, r.ok ? `CREATED ${JSON.stringify(r.result)}` : `${r.err?.message} / ${r.err?.translationKey}`);
    const w = await written(rid, r.job.sessionId);
    check(`${name}: nothing was written`, w.apps === 0 && w.blocks === 0 && w.links === 0, JSON.stringify(w));
  }

  // ---- S: every lookup of a timeslot resource carries the predicate ----
  const src = fs.readFileSync(path.join(root, 'src/WebSocket/node/src/modules/booking/booking.service.ts'), 'utf8');
  const lookups = [...src.matchAll(/`SELECT r\.\*[^`]*?r\.simple_booking = 1`/gs)].map((m) => m[0]);
  check('S1 the source has at least two timeslot-resource lookups (processBooking and the deprecated one)', lookups.length >= 2, `found ${lookups.length}`);
  check('S2 every such lookup selects the predicate, with the booking\'s building', lookups.length > 0
    && lookups.every((q) => q.includes("applicationDeactivatedSql('$2')") && /\[resourceId, buildingId\]/.test(src.slice(src.indexOf(q), src.indexOf(q) + q.length + 40))),
    `${lookups.filter((q) => !q.includes("applicationDeactivatedSql('$2')")).length} without`);
  check('S3 each is followed by a refusal on application_deactivated', (src.match(/resource\.application_deactivated/g) || []).length >= lookups.length,
    `refusals ${(src.match(/resource\.application_deactivated/g) || []).length}, lookups ${lookups.length}`);

  exit = failures === 0 ? 0 : 1;
  console.log(`\n${total - failures}/${total} passed`);
} catch (e) {
  console.log(`ABORT: ${e.stack || e.message}`);
  exit = 1;
} finally {
  try { fs.rmSync(tmpOut, { recursive: true, force: true }); } catch {}
  for (const c of clients) { if (c !== admin) await c.end().catch(() => {}); }
  if (admin) {
    await admin.query(`SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '${scratch}'`).catch(() => {});
    await admin.query(`DROP DATABASE IF EXISTS "${scratch}"`).catch(() => {});
    await admin.end().catch(() => {});
  }
}
process.exit(exit);
