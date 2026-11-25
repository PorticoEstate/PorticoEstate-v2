#!/usr/bin/env python3
"""
Mutation check for the «Deaktiver søknad» harnesses (run_pg.php, run_node.mjs), ref #1567.

One deliberate defect at a time, applied to a TEMP COPY of the files the harnesses load (never to the tree), and the
harness that covers it must go red for each. The baseline on the same copy must be green first, and every replacement
must match exactly once. A defect counts as caught only when the harness exits 1 with a FAIL line; any other exit (a
crash, a skip, a timeout) is a CRASH and fails this run.

The two EQUIVALENT rows keep the property (the same predicate spelled another way) and the harness must stay GREEN on
them: they show it judges what the predicate does, not how it is written.

Usage:  HD_PG_PASS=... python3 tests/application-deactivated/mutate.py
Env (optional): DEACT_ROOT = tree to copy from (default: this repo). PHP_BIN, NODE_BIN, MUTATE_TIMEOUT (seconds, 240).
Needs the same things as the harnesses (HD_PG_PASS, docker with the portico_postgres container).
"""
import os
import shutil
import subprocess
import sys
import tempfile

HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.abspath(os.path.join(HERE, "..", ".."))
ROOT = os.path.abspath(os.environ.get("DEACT_ROOT", REPO))
PHP = os.environ.get("PHP_BIN", "php")
NODE = os.environ.get("NODE_BIN", "node")
TIMEOUT = int(os.environ.get("MUTATE_TIMEOUT", "240"))

PHP_FILES = [
    "src/modules/bookingfrontend/helpers/ApplicationDeactivation.php",
    "src/modules/bookingfrontend/helpers/ApplicationDeactivatedException.php",
    "src/modules/bookingfrontend/services/applications/ApplicationService.php",
    "src/modules/bookingfrontend/controllers/applications/ApplicationController.php",
    "src/modules/bookingfrontend/controllers/applications/CheckoutController.php",
]
NODE_DIR = "src/WebSocket/node/src"

GUARD = "src/modules/bookingfrontend/helpers/ApplicationDeactivation.php"
SERVICE = "src/modules/bookingfrontend/services/applications/ApplicationService.php"
NODE_PRED = NODE_DIR + "/modules/booking/application-deactivation.ts"
NODE_SERVICE = NODE_DIR + "/modules/booking/booking.service.ts"

PHP_RESOURCE_ARM = "{$resource}.deactivate_application <> 0\n\t\t\tOR EXISTS ("
PHP_BUILDING_ARM = "\t\t\tOR EXISTS (\n\t\t\t\tSELECT 1\n\t\t\t\tFROM bb_building_resource deact_br\n\t\t\t\tJOIN bb_building deact_b ON deact_b.id = deact_br.building_id\n\t\t\t\tWHERE deact_br.resource_id = {$resource}.id AND deact_b.deactivate_application <> 0\n\t\t\t))"

# (id, harness, file, description, old, new, expected)
MUTATIONS = [
    # ---- PHP ----
    ("P1", "php", GUARD, "the building arm is dropped",
     PHP_BUILDING_ARM, "\t\t\t)", "red"),
    ("P2", "php", GUARD, "the resource arm is dropped",
     PHP_RESOURCE_ARM, "0 = 1\n\t\t\tOR EXISTS (", "red"),
    ("P3", "php", SERVICE, "the checkout re-check is skipped",
     "            $this->assertApplicationAllowed($cartResourceIds);\n", "", "red"),
    ("P4", "php", SERVICE, "savePartialApplication() does not check (create and update)",
     "        if (isset($data['resources']))\n        {\n            $this->assertApplicationAllowed($data['resources']);\n        }\n\n        return $this->applicationRepository->savePartialApplication($data);",
     "        return $this->applicationRepository->savePartialApplication($data);", "red"),
    ("P5", "php", SERVICE, "patchApplication() does not check",
     "        // A patch that replaces the resources is a create path for them too (ref #1567)\n        if (isset($data['resources']))\n        {\n            $this->assertApplicationAllowed($data['resources']);\n        }\n", "", "red"),
    ("P6", "php", SERVICE, "the twin's lookup does not select the predicate",
     "ApplicationDeactivation::deactivatedSql('r') . \" AS application_deactivated", "'false' . \" AS application_deactivated", "red"),
    ("P7", "php", SERVICE, "the twin does not refuse a flagged resource",
     "        if (!empty($resource['application_deactivated']))\n        {\n            return [", "        if (false)\n        {\n            return [", "red"),
    ("P8", "php", SERVICE, "validateCheckout() does not report it",
     "            if (!empty($refusedResources)) {\n                $result['valid'] = false;", "            if (false) {\n                $result['valid'] = false;", "red"),
    ("P9", "php", GUARD, "a bool id is not read as an id",
     "is_int($resource) || is_bool($resource) ||", "is_int($resource) ||", "red"),
    ("P10", "php", GUARD, "a numeric string is not read as an id",
     " || (is_string($resource) && is_numeric($resource)))", ")", "red"),
    ("P11", "php", "src/modules/bookingfrontend/controllers/applications/ApplicationController.php",
     "createPartial lets the exception become a 500",
     "        } catch (ApplicationDeactivatedException $e) {\n            // «Deaktiver søknad» is set on a resource or its building; nothing was changed (ref #1567)\n            return ResponseHelper::sendErrorResponse($e->toResponseBody(), 422);\n        } catch (PriceChoiceException $e) {\n            return ResponseHelper::sendErrorResponse($e->toResponseBody(), 422);\n        } catch (Exception $e) {\n            return ResponseHelper::sendErrorResponse(\n                ['error' => \"Error creating partial application: \"",
     "        } catch (PriceChoiceException $e) {\n            return ResponseHelper::sendErrorResponse($e->toResponseBody(), 422);\n        } catch (Exception $e) {\n            return ResponseHelper::sendErrorResponse(\n                ['error' => \"Error creating partial application: \"", "red"),
    ("PE1", "php", GUARD, "EQUIVALENT: the resource arm spelled `= 1` (the column holds 0 or 1)",
     "{$resource}.deactivate_application <> 0\n\t\t\tOR EXISTS (", "{$resource}.deactivate_application = 1\n\t\t\tOR EXISTS (", "green"),
    # ---- Node ----
    ("N1", "node", NODE_PRED, "the building arm is dropped",
     "  OR EXISTS (\n    SELECT 1\n    FROM bb_building_resource deact_br\n    JOIN bb_building deact_b ON deact_b.id = deact_br.building_id\n    WHERE deact_br.resource_id = r.id AND deact_b.deactivate_application <> 0\n  )\n)", ")", "red"),
    ("N2", "node", NODE_PRED, "the resource arm is dropped",
     "r.deactivate_application <> 0\n  OR EXISTS (", "FALSE\n  OR EXISTS (", "red"),
    ("N3", "node", NODE_SERVICE, "processBooking selects the flag but does not refuse",
     "      if (resource.application_deactivated) {\n        await client.query('ROLLBACK');\n        throw new TranslatableError('Applications are deactivated for this resource', APPLICATION_DEACTIVATED_KEY);\n      }\n", "", "red"),
    ("N4", "node", NODE_SERVICE, "processBooking refuses with a plain Error (no translation key)",
     "        await client.query('ROLLBACK');\n        throw new TranslatableError('Applications are deactivated for this resource', APPLICATION_DEACTIVATED_KEY);",
     "        await client.query('ROLLBACK');\n        throw new Error('Applications are deactivated for this resource');", "red"),
    ("N5", "node", NODE_SERVICE, "the deprecated twin does not refuse",
     "      // «Deaktiver søknad» on the building OR the resource refuses the booking\n      if (resource.application_deactivated) {\n        throw new TranslatableError('Applications are deactivated for this resource', APPLICATION_DEACTIVATED_KEY);\n      }\n", "", "red"),
    ("NE1", "node", NODE_PRED, "EQUIVALENT: the resource arm spelled `= 1`",
     "r.deactivate_application <> 0\n  OR EXISTS (", "r.deactivate_application = 1\n  OR EXISTS (", "green"),
]


def build_copy(dest):
    """A copy of the tree where the files a row can mutate are real files and the rest of src/ is linked, so a PHP
    class still loads from DEACT_ROOT; the websocket server's source is copied whole (tsc needs it under one root)."""
    real = set(PHP_FILES)

    def overlay(rel):
        src_dir = os.path.join(ROOT, rel)
        dst_dir = os.path.join(dest, rel)
        os.makedirs(dst_dir, exist_ok=True)
        for entry in os.listdir(src_dir):
            entry_rel = os.path.join(rel, entry)
            full = os.path.join(src_dir, entry)
            target = os.path.join(dst_dir, entry)
            if entry_rel in real:
                shutil.copy2(full, target)
            elif any(f.startswith(entry_rel + os.sep) for f in real):
                overlay(entry_rel)
            else:
                os.symlink(full, target)

    overlay("src")
    # the websocket server: replace the link made above by a real copy
    node_dst = os.path.join(dest, NODE_DIR)
    node_parent = os.path.dirname(node_dst)
    # src/WebSocket may itself be a link: make it a real directory holding a real node/src
    ws_link = os.path.join(dest, "src", "WebSocket")
    if os.path.islink(ws_link):
        os.unlink(ws_link)
        os.makedirs(ws_link)
        for entry in os.listdir(os.path.join(ROOT, "src", "WebSocket")):
            if entry != "node":
                os.symlink(os.path.join(ROOT, "src", "WebSocket", entry), os.path.join(ws_link, entry))
    os.makedirs(os.path.join(ws_link, "node"), exist_ok=True)
    shutil.copytree(os.path.join(ROOT, NODE_DIR), node_dst, dirs_exist_ok=True)


def replace_once(path, old, new):
    text = open(path, encoding="utf-8").read()
    n = text.count(old)
    if n != 1:
        return f"expected exactly one match, found {n}"
    open(path, "w", encoding="utf-8").write(text.replace(old, new, 1))
    return None


def run(harness, root):
    env = dict(os.environ, DEACT_ROOT=root)
    cmd = [PHP, os.path.join(HERE, "run_pg.php")] if harness == "php" else [NODE, os.path.join(HERE, "run_node.mjs")]
    try:
        p = subprocess.run(cmd, env=env, capture_output=True, text=True, timeout=TIMEOUT)
    except subprocess.TimeoutExpired:
        return "TIMEOUT", ""
    out = p.stdout + p.stderr
    if p.returncode == 0:
        return "green", out
    if p.returncode == 1 and "FAIL" in out:
        return "red", out
    return f"CRASH(rc={p.returncode})", out


def main():
    if not os.environ.get("HD_PG_PASS"):
        print("mutate.py: SKIPPED (set HD_PG_PASS)")
        return 3
    bad = 0
    work = tempfile.mkdtemp(prefix="deact-mut-")
    try:
        # baseline: the unmutated copy must be green for both harnesses
        for harness in ("php", "node"):
            base = os.path.join(work, f"base-{harness}")
            build_copy(base)
            state, out = run(harness, base)
            print(f"BASELINE {harness}: {state}")
            if state != "green":
                print(out[-1500:])
                return 1
        for mid, harness, rel, desc, old, new, expected in MUTATIONS:
            dest = os.path.join(work, mid)
            build_copy(dest)
            target = os.path.join(dest, rel)
            if os.path.islink(target):
                print(f"{mid}: SETUP ERROR (the file is a link, not a copy): {rel}")
                bad += 1
                continue
            err = replace_once(target, old, new)
            if err:
                print(f"{mid}: SETUP ERROR ({err}) -- {desc}")
                bad += 1
                continue
            state, out = run(harness, dest)
            ok = state == expected
            fails = [l for l in out.splitlines() if l.startswith("FAIL")]
            print(f"{mid}: {'OK ' if ok else 'BAD'} expected {expected}, got {state}  [{harness}] {desc}"
                  + (f"  ({len(fails)} FAIL lines, first: {fails[0][:110]})" if fails else ""))
            if not ok:
                bad += 1
                if state.startswith("CRASH") or state == "TIMEOUT":
                    print(out[-800:])
            shutil.rmtree(dest, ignore_errors=True)
    finally:
        shutil.rmtree(work, ignore_errors=True)
    print(f"\n{len(MUTATIONS) - bad}/{len(MUTATIONS)} mutation rows as expected")
    return 0 if bad == 0 else 1


if __name__ == "__main__":
    sys.exit(main())
