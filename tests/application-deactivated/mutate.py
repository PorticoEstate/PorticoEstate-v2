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
    "src/modules/bookingfrontend/repositories/ApplicationRepository.php",
    "src/modules/bookingfrontend/controllers/applications/ApplicationController.php",
    "src/modules/bookingfrontend/controllers/applications/CheckoutController.php",
]
NODE_DIR = "src/WebSocket/node/src"

GUARD = "src/modules/bookingfrontend/helpers/ApplicationDeactivation.php"
REPOSITORY = "src/modules/bookingfrontend/repositories/ApplicationRepository.php"
SERVICE = "src/modules/bookingfrontend/services/applications/ApplicationService.php"
NODE_PRED = NODE_DIR + "/modules/booking/application-deactivation.ts"
NODE_SERVICE = NODE_DIR + "/modules/booking/booking.service.ts"

CHECKOUT = "src/modules/bookingfrontend/controllers/applications/CheckoutController.php"
APPLICATION = "src/modules/bookingfrontend/controllers/applications/ApplicationController.php"

# The predicate's SQL in ApplicationDeactivation.php: the NAMED-building form (three arms) and the ANY form (no building named)
ANY_FORM_RESOURCE_ARM = 'return "({$resource}.deactivate_application <> 0\n\t\t\t\tOR EXISTS ('
ANY_FORM_BUILDING_ARM = "\t\t\t\tOR EXISTS (\n\t\t\t\t\tSELECT 1\n\t\t\t\t\tFROM bb_building_resource deact_br\n\t\t\t\t\tJOIN bb_building deact_b ON deact_b.id = deact_br.building_id\n\t\t\t\t\tWHERE deact_br.resource_id = {$resource}.id AND deact_b.deactivate_application <> 0\n\t\t\t\t))\";"
NAMED_RESOURCE_ARM = 'return "({$resource}.deactivate_application <> 0\n\t\t\tOR EXISTS (\n\t\t\t\tSELECT 1 FROM bb_building named_b'
NAMED_BUILDING_ARM = "\t\t\tOR EXISTS (\n\t\t\t\tSELECT 1 FROM bb_building named_b\n\t\t\t\tWHERE named_b.id = {$buildingId} AND named_b.deactivate_application <> 0\n\t\t\t)\n"
NAMED_HOLDS_ARM = "\t\t\tOR NOT EXISTS (\n\t\t\t\tSELECT 1 FROM bb_building_resource named_br\n\t\t\t\tWHERE named_br.building_id = {$buildingId} AND named_br.resource_id = {$resource}.id\n\t\t\t))\";"

CHECKOUT_ASK = "                $this->applicationService->assertCartAllowed($session_id);\n\n"
CHECKOUT_PRICE = ("                // A line whose price the applicant has not seen is priced first, and the\n"
                  "                // submit stops there (409), before anything is submitted\n"
                  "                $this->applicationService->stopIfPriceSetBeforeSubmit($session_id);\n")
VIPPS_PRICE = ("                // As at checkout: a line whose price the applicant has not seen is priced\n"
               "                // first, and the payment stops there (409), before anything is read for it\n"
               "                $this->applicationService->stopIfPriceSetBeforeSubmit($session_id);\n")

# (id, harness, file, description, old, new, expected)
MUTATIONS = [
    # ---- PHP: the arms of the predicate ----
    ("P1", "php", GUARD, "no building named: the any-holding-building arm is dropped",
     ANY_FORM_BUILDING_ARM, "\t\t\t\t)\";", "red"),
    ("P2", "php", GUARD, "no building named: the resource arm is dropped",
     ANY_FORM_RESOURCE_ARM, 'return "(0 = 1\n\t\t\t\tOR EXISTS (', "red"),
    ("P2b", "php", GUARD, "building named: the resource arm is dropped",
     NAMED_RESOURCE_ARM, 'return "(0 = 1\n\t\t\tOR EXISTS (\n\t\t\t\tSELECT 1 FROM bb_building named_b', "red"),
    ("P12", "php", GUARD, "building named: the named building's flag arm is dropped",
     NAMED_BUILDING_ARM, "", "red"),
    ("P13", "php", GUARD, "building named: the «named building does not hold the resource» arm is dropped",
     NAMED_HOLDS_ARM, "\t\t\t)\";", "red"),
    ("P14", "php", GUARD, "the named building is ignored: always the any-holding-building rule (the 50638 deviation)",
     "self::deactivatedSql('r', self::buildingId($buildingId))", "self::deactivatedSql('r', null)", "red"),
    ("P15", "php", GUARD, "a cart is judged without each application's building",
     "$this->deactivated($application['resources'] ?? [], $application['building_id'] ?? null)",
     "$this->deactivated($application['resources'] ?? [])", "red"),
    ("P9", "php", GUARD, "a bool id is not read as an id",
     "is_int($resource) || is_bool($resource) ||", "is_int($resource) ||", "red"),
    ("P10", "php", GUARD, "a numeric string is not read as an id",
     " || (is_string($resource) && is_numeric($resource)))", ")", "red"),
    ("P20", "php", GUARD, "a building id of 0 or less counts as a building (so «no building» is judged by arm 3)",
     "is_numeric($buildingId) && (int)$buildingId > 0 ? (int)$buildingId : null", "is_numeric($buildingId) ? (int)$buildingId : null", "red"),
    ("P21", "php", GUARD, "a bool building id is not read as the id it is stored as (`true` is judged as no building, stored as building 1)",
     "\t\tif (is_bool($buildingId))\n\t\t{\n\t\t\t$buildingId = (int)$buildingId;\n\t\t}\n\n", "", "red"),
    ("P22", "php", REPOSITORY, "the stored building name is resolved by the repository's own reading again (`true` is no building: building 1 is stored with no name)",
     "        $buildingId = ApplicationDeactivation::buildingId($buildingId);\n        if ($buildingId === null)\n",
     "        if (!is_numeric($buildingId) || (int)$buildingId <= 0)\n", "red"),
    # ---- PHP: the entry points ----
    ("P3", "php", SERVICE, "the checkout re-check inside the transaction is skipped",
     "            (new ApplicationDeactivation($this->db))->assertAllowedIn($applications);\n", "", "red"),
    ("P4", "php", SERVICE, "savePartialApplication() does not check (create and update)",
     "        if (isset($data['resources']))\n        {\n            $this->assertApplicationAllowed($data['resources'], $data['building_id'] ?? null);\n        }\n\n        if (empty($data['id']))\n        {\n            return $this->applicationRepository->savePartialApplication($data);\n        }",
     "        if (empty($data['id']))\n        {\n            return $this->applicationRepository->savePartialApplication($data);\n        }", "red"),
    ("P4b", "php", SERVICE, "savePartialApplication() checks without the payload's building",
     "$this->assertApplicationAllowed($data['resources'], $data['building_id'] ?? null);",
     "$this->assertApplicationAllowed($data['resources']);", "red"),
    ("P5", "php", SERVICE, "patchApplication() does not check",
     "            $stored = $this->applicationRepository->getApplicationById((int)($data['id'] ?? 0));\n            $this->assertApplicationAllowed($data['resources'], $stored['building_id'] ?? null);\n", "", "red"),
    ("P5b", "php", SERVICE, "patchApplication() judges under the building the PAYLOAD carries, not the stored one",
     "$this->assertApplicationAllowed($data['resources'], $stored['building_id'] ?? null);",
     "$this->assertApplicationAllowed($data['resources'], $data['building_id'] ?? null);", "red"),
    ("P5c", "php", SERVICE, "patchApplication() judges under no building",
     "$this->assertApplicationAllowed($data['resources'], $stored['building_id'] ?? null);",
     "$this->assertApplicationAllowed($data['resources']);", "red"),
    ("P6", "php", SERVICE, "the twin's lookup does not select the predicate",
     "ApplicationDeactivation::deactivatedSql('r') . \" AS application_deactivated", "'false' . \" AS application_deactivated", "red"),
    ("P7", "php", SERVICE, "the twin does not refuse a flagged resource",
     "        if (!empty($resource['application_deactivated']))\n        {\n            return [", "        if (false)\n        {\n            return [", "red"),
    ("P8", "php", SERVICE, "validateCheckout() does not report it",
     "            if (!empty($refusedResources)) {\n                $result['valid'] = false;", "            if (false) {\n                $result['valid'] = false;", "red"),
    ("P8b", "php", SERVICE, "validateCheckout() judges without the application's building",
     "                array_column($application['resources'], 'id'),\n                $application['building_id'] ?? null\n            );",
     "                array_column($application['resources'], 'id')\n            );", "red"),
    ("P11", "php", APPLICATION,
     "createPartial lets the exception become a 500",
     "        } catch (ApplicationDeactivatedException $e) {\n            // «Deaktiver søknad» is set on a resource or its building; nothing was changed (ref #1567)\n            return ResponseHelper::sendErrorResponse($e->toResponseBody(), 422);\n        } catch (PriceChoiceException $e) {\n            return ResponseHelper::sendErrorResponse($e->toResponseBody(), 422);\n        } catch (Exception $e) {\n            return ResponseHelper::sendErrorResponse(\n                ['error' => \"Error creating partial application: \"",
     "        } catch (PriceChoiceException $e) {\n            return ResponseHelper::sendErrorResponse($e->toResponseBody(), 422);\n        } catch (Exception $e) {\n            return ResponseHelper::sendErrorResponse(\n                ['error' => \"Error creating partial application: \"", "red"),
    # ---- PHP: the ORDER at checkout (a refusal makes no write) ----
    ("P16", "php", SERVICE, "assertCartAllowed() asks about an empty cart",
     "(new ApplicationDeactivation($this->db))->assertAllowedIn($this->getPartialApplications($session_id));",
     "(new ApplicationDeactivation($this->db))->assertAllowedIn([]);", "red"),
    ("P17", "php", CHECKOUT, "checkout() asks assertCartAllowed() AFTER stopIfPriceSetBeforeSubmit() (the price is stored first)",
     CHECKOUT_ASK + CHECKOUT_PRICE,
     CHECKOUT_PRICE + "                $this->applicationService->assertCartAllowed($session_id);\n", "red"),
    ("P18", "php", CHECKOUT, "initiateVippsPayment() asks assertCartAllowed() AFTER stopIfPriceSetBeforeSubmit()",
     CHECKOUT_ASK + VIPPS_PRICE,
     VIPPS_PRICE + "                $this->applicationService->assertCartAllowed($session_id);\n", "red"),
    ("P19", "php", CHECKOUT, "checkout() does not ask assertCartAllowed() at all (only the check inside the transaction is left)",
     CHECKOUT_ASK + CHECKOUT_PRICE, CHECKOUT_PRICE, "red"),
    # ---- PHP: equivalent spellings, the harness must stay green ----
    ("PE1", "php", GUARD, "EQUIVALENT: the named form's resource arm spelled `= 1` (the column holds 0 or 1)",
     NAMED_RESOURCE_ARM, 'return "({$resource}.deactivate_application = 1\n\t\t\tOR EXISTS (\n\t\t\t\tSELECT 1 FROM bb_building named_b', "green"),
    ("PE2", "php", GUARD, "EQUIVALENT: the named building's flag spelled `= 1`",
     "named_b.deactivate_application <> 0", "named_b.deactivate_application = 1", "green"),
    # ---- Node ----
    ("N1", "node", NODE_PRED, "the named building's flag arm is dropped",
     "  OR EXISTS (\n    SELECT 1\n    FROM bb_building named_b\n    WHERE named_b.id = ${buildingParam} AND named_b.deactivate_application <> 0\n  )\n", "", "red"),
    ("N2", "node", NODE_PRED, "the resource arm is dropped",
     "r.deactivate_application <> 0\n  OR EXISTS (", "FALSE\n  OR EXISTS (", "red"),
    ("N6", "node", NODE_PRED, "the «named building does not hold the resource» arm is dropped",
     "  OR NOT EXISTS (\n    SELECT 1\n    FROM bb_building_resource named_br\n    WHERE named_br.building_id = ${buildingParam} AND named_br.resource_id = r.id\n  )\n", "", "red"),
    ("N7", "node", NODE_PRED, "the named building's flag is replaced by ANY holding building's flag (the 50638 deviation)",
     "    FROM bb_building named_b\n    WHERE named_b.id = ${buildingParam} AND named_b.deactivate_application <> 0",
     "    FROM bb_building_resource deact_br JOIN bb_building named_b ON named_b.id = deact_br.building_id\n    WHERE deact_br.resource_id = r.id AND named_b.deactivate_application <> 0", "red"),
    ("N3", "node", NODE_SERVICE, "processBooking selects the flag but does not refuse",
     "      if (resource.application_deactivated) {\n        await client.query('ROLLBACK');\n        throw new TranslatableError('Applications are deactivated for this resource', APPLICATION_DEACTIVATED_KEY);\n      }\n", "", "red"),
    ("N4", "node", NODE_SERVICE, "processBooking refuses with a plain Error (no translation key)",
     "        await client.query('ROLLBACK');\n        throw new TranslatableError('Applications are deactivated for this resource', APPLICATION_DEACTIVATED_KEY);",
     "        await client.query('ROLLBACK');\n        throw new Error('Applications are deactivated for this resource');", "red"),
    ("N5", "node", NODE_SERVICE, "the deprecated twin does not refuse",
     "      if (resource.application_deactivated) {\n        throw new TranslatableError('Applications are deactivated for this resource', APPLICATION_DEACTIVATED_KEY);\n      }\n", "", "red"),
    ("NE1", "node", NODE_PRED, "EQUIVALENT: the resource arm spelled `= 1`",
     "r.deactivate_application <> 0\n  OR EXISTS (", "r.deactivate_application = 1\n  OR EXISTS (", "green"),
    ("NE2", "node", NODE_PRED, "EQUIVALENT: the named building's flag spelled `= 1`",
     "named_b.deactivate_application <> 0", "named_b.deactivate_application = 1", "green"),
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
