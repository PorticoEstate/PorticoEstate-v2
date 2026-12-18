#!/usr/bin/env python3
"""
Mutation check for tests/application-hold/run.mts.

One deliberate defect at a time, applied to a TEMP COPY of the files the harness reads (never to the tree), and
run.mts must go red (exit 1) for each. The unmutated copy must be green first, and every replacement must match
exactly once. Any other exit (a crash, exit 2) fails this run.

Usage:  python3 tests/application-hold/mutate.py
Needs what run.mts needs (php, node, Docker's portico_postgres); SKIP_PG=1 skips the Postgres part, and with it
the mutations only that part can see.
"""
import os
import shutil
import subprocess
import sys
import tempfile

HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.abspath(os.path.join(HERE, "..", ".."))
RUN = os.path.join(HERE, "run.mts")
SKIP_PG = bool(os.environ.get("SKIP_PG"))

HOLD_PHP = "src/modules/booking/helpers/ApplicationHold.php"
HOLD_TS = "src/WebSocket/node/src/modules/booking/application-hold.ts"
BOOKING_TS = "src/WebSocket/node/src/modules/booking/booking.service.ts"
FREETIME_TS = "src/WebSocket/node/src/modules/freetime/freetime.service.ts"
REST_PHP = "src/modules/bookingfrontend/services/FreeTimeService.php"
LEGACY_PHP = "src/modules/booking/inc/class.bobooking.inc.php"
OFFICER_PHP = "src/modules/booking/services/ApplicationService.php"
DATES_PHP = "src/modules/booking/controllers/ApplicationController.php"

# (name, file, old, new, needs Postgres)
MUTATIONS = [
    ("M1 PHP predicate lets CANCELLED hold", HOLD_PHP,
     "a.status NOT IN ('REJECTED', 'CANCELLED') AND ad.from_ < :hold_to",
     "a.status NOT IN ('REJECTED') AND ad.from_ < :hold_to", False),
    ("M2 Node predicate drops the start bound", HOLD_TS,
     "AND ad.from_ < ${toParam} AND ad.to_ > ${fromParam}",
     "AND ad.to_ > ${fromParam}", True),
    ("M3 processBooking's refusal drifts (CANCELLED holds there)", BOOKING_TS,
     "         AND a.status NOT IN ('REJECTED', 'CANCELLED')\n         AND a.active = 1\n         AND ((ad.from_ < $2",
     "         AND a.status NOT IN ('REJECTED')\n         AND a.active = 1\n         AND ((ad.from_ < $2", True),
    ("M4 Node calls an ACCEPTED application waiting", HOLD_TS,
     "const WAITING_STATUSES = ['NEW', 'PENDING'];",
     "const WAITING_STATUSES = ['NEW', 'PENDING', 'ACCEPTED'];", False),
    ("M5 PHP treats any session's cart line as the viewer's own", HOLD_PHP,
     "return $sameSession ? self::HOLD_OWN_CART : self::HOLD_IN_PROGRESS;",
     "return self::HOLD_OWN_CART;", False),
    ("M6 PHP ignores the national id number", HOLD_PHP,
     "if ($sameSession || ($ssn !== null && $ssn !== '' && ($row['customer_ssn'] ?? null) === $ssn))",
     "if ($sameSession)", False),
    ("M7 calendar entries carry the application id", HOLD_PHP,
     "\t\t\t\t\t'id' => null,\n\t\t\t\t\t'from_' => $row['from_'],",
     "\t\t\t\t\t'id' => $row['id'],\n\t\t\t\t\t'from_' => $row['from_'],", False),
    ("M8 legacy lane keeps the old overlap rule", LEGACY_PHP,
     "\t\t\t\t\t\t$overlap_hold = ApplicationHold::entryHold($event);\n\t\t\t\t\t\t$overlap = ApplicationHold::overlapStatus($overlap_hold);\n\t\t\t\t\t\tbreak;\n\t\t\t\t\t}\n\t\t\t\t\t// Check for complete containment",
     "\t\t\t\t\t\t$overlap = ($event['type'] == 'block' ||  $event['status'] == 'NEWPARTIAL1') ? 2 : 1;\n\t\t\t\t\t\tbreak;\n\t\t\t\t\t}\n\t\t\t\t\t// Check for complete containment", False),
    ("M9 PHP REST lane never adds the holds", REST_PHP,
     "\t\t$this->addApplicationHolds(\n",
     "\t\tif (false) $this->addApplicationHolds(\n", False),
    ("M10 Node lane drops overlap_hold from the slot", FREETIME_TS,
     "if (overlapResult.hold) timeslot.overlap_hold = overlapResult.hold;",
     "", False),
    ("M11 the officer row lists its own application", OFFICER_PHP,
     "\t\t\tif ($row['id'] === $appId)\n\t\t\t{\n\t\t\t\tcontinue;\n\t\t\t}\n",
     "", False),
    ("M12 the officer row says a rejected application holds", OFFICER_PHP,
     "'holds_slot'             => $takesTimeslots && ApplicationHold::isHolding((string) $app['status'], $app['active']),",
     "'holds_slot'             => $takesTimeslots,", False),
    ("M13 the dates API leaves out the competing applications", DATES_PHP,
     "$serialized['competing_applications'] = $holds['competing_applications'];",
     "$serialized['competing_applications'] = [];", False),
    ("M14 PHP reads holds only to the requested end", HOLD_PHP,
     "return $end->modify('+' . ($days + 1) . ' days');",
     "return $end;", False),
    ("M15 Node lane reads holds only to the requested end", FREETIME_TS,
     "allEvents, resourceIds, _from, holdWindowEnd(_to, resources, stopOnEndDate), sessionId, ssn,",
     "allEvents, resourceIds, _from, _to, sessionId, ssn,", False),
]


def copy_tree(dest):
    for rel in ["src/modules/booking", "src/modules/bookingfrontend/services", "src/modules/bookingfrontend/helpers",
                "src/modules/bookingfrontend/client/src", "src/WebSocket/node/src", "tests/application-hold"]:
        shutil.copytree(os.path.join(REPO, rel), os.path.join(dest, rel), symlinks=True)
    shutil.copy(os.path.join(REPO, "src/WebSocket/node/tsconfig.json"), os.path.join(dest, "src/WebSocket/node/tsconfig.json"))
    os.symlink(os.path.join(REPO, "src/WebSocket/node/node_modules"), os.path.join(dest, "src/WebSocket/node/node_modules"))


def run(root):
    env = dict(os.environ, APP_HOLD_ROOT=root, APP_HOLD_VENDOR=os.path.join(REPO, "vendor"),
               APP_HOLD_WS_MODULES=os.path.join(REPO, "src/WebSocket/node/node_modules"))
    p = subprocess.run(["node", RUN], env=env, capture_output=True, text=True, timeout=600)
    fails = [line for line in p.stdout.splitlines() if line.startswith("FAIL")]
    return p.returncode, fails, p.stdout + p.stderr


def main():
    bad = 0
    with tempfile.TemporaryDirectory(prefix="apphold-mut-") as tmp:
        base = os.path.join(tmp, "base")
        copy_tree(base)
        rc, fails, out = run(base)
        print(f"{'PASS' if rc == 0 else 'FAIL'}  baseline copy is green (exit {rc})")
        if rc != 0:
            print(out[-3000:])
            return 1
        for name, rel, old, new, needs_pg in MUTATIONS:
            if needs_pg and SKIP_PG:
                print(f"SKIP  {name} (needs Postgres)")
                continue
            root = os.path.join(tmp, name.split()[0])
            copy_tree(root)
            path = os.path.join(root, rel)
            text = open(path, encoding="utf-8").read()
            if text.count(old) != 1:
                print(f"FAIL  {name}: the replacement matches {text.count(old)} times in {rel}")
                bad += 1
                continue
            open(path, "w", encoding="utf-8").write(text.replace(old, new))
            rc, fails, out = run(root)
            caught = rc == 1 and fails
            print(f"{'PASS' if caught else 'FAIL'}  {name}: exit {rc}, {len(fails)} FAIL line(s)"
                  + (f"; first: {fails[0][6:120]}" if fails else ""))
            if not caught:
                bad += 1
                if rc not in (0, 1):
                    print(out[-2000:])
    print("\nALL MUTATIONS CAUGHT" if not bad else f"\n{bad} NOT CAUGHT")
    return 1 if bad else 0


if __name__ == "__main__":
    sys.exit(main())
