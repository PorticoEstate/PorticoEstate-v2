#!/usr/bin/env python3
"""
Mutation check for tests/applicant-status-only-withdraw/run_pg.php (operator rulings 2026-11-25: «close both», «Cart only»).

One deliberate defect at a time, applied to a TEMP COPY of the files the harness loads (never to the tree), and the
harness must go red for each. The unmutated copy must be green first. Every replacement must match exactly once. A
defect counts as caught only when the harness exits 1 with a FAIL line; any other exit (a crash, a skip, a timeout) is a
CRASH and fails this run.

BASE row: the two controllers as they were at the base commit (STATUS_BASE, default f79b908b6) must be RED, and the
rows that fail are listed: they are the defect, shown on the harness's own scratch database.
PREV row: the controller, service and repository as they were before the «Cart only» change (STATUS_PREV, default
2693a54cf) must be RED: the rows that fail are the hole the cart-only guard closes (PATCH and PUT on a submitted
application, the race rows, the cascade into a submitted parent).

The EQUIVALENT rows keep the property (the same rule written another way, the guard in another place that is still
before the first write) and the harness must stay GREEN on them: it judges what the code does, not how it is spelled.

Usage:  HD_PG_PASS=... python3 tests/applicant-status-only-withdraw/mutate.py
Env (optional): STATUS_ROOT = tree to copy from (default: this repo). STATUS_BASE, STATUS_PREV, PHP_BIN, MUTATE_TIMEOUT
(seconds, 240). On macOS point TMPDIR at a real path (not /var/folders, a symlink): the harness compares class file paths.
Needs the same things as the harness (HD_PG_PASS, docker with the portico_postgres container).
"""
import os
import shutil
import subprocess
import sys
import tempfile

HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.abspath(os.path.join(HERE, "..", ".."))
ROOT = os.path.abspath(os.environ.get("STATUS_ROOT", REPO))
BASE = os.environ.get("STATUS_BASE", "f79b908b6")
PREV = os.environ.get("STATUS_PREV", "2693a54cf")
PHP = os.environ.get("PHP_BIN", "php")
TIMEOUT = int(os.environ.get("MUTATE_TIMEOUT", "240"))

COMMENTS = "src/modules/bookingfrontend/controllers/applications/CommentsController.php"
APPLICATION = "src/modules/bookingfrontend/controllers/applications/ApplicationController.php"
REPOSITORY = "src/modules/bookingfrontend/repositories/ApplicationRepository.php"
SERVICE = "src/modules/bookingfrontend/services/applications/ApplicationService.php"
PHP_FILES = [COMMENTS, APPLICATION, REPOSITORY, SERVICE]

GUARD = (
    "            if ($newStatus !== 'CANCELLED') {\n"
    "                return ResponseHelper::sendErrorResponse([\n"
    "                    'error' => 'An applicant may only withdraw an application (status CANCELLED)'\n"
    "                ], 403, $response);\n"
    "            }\n"
)
WRITE = (
    "            $createdComments = $this->commentsService->addStatusChangeComment(\n"
    "                $applicationId,\n"
    "                $newStatus,\n"
    "                $additionalComment,\n"
    "                $author\n"
    "            );\n"
)
DEADLINE = (
    "            if ($newStatus === 'CANCELLED') {\n"
    "                $blockedError = $this->getCancellationBlockedError($applicationId);\n"
    "                if ($blockedError !== null) {\n"
    "                    return ResponseHelper::sendErrorResponse(['error' => $blockedError], 409, $response);\n"
    "                }\n"
    "            }\n"
)
DEACTIVATE = (
    "            if ($newStatus === 'CANCELLED') {\n"
    "                $this->applicationService->applicationRepository->deactivateAssociatedEntities($applicationId);\n"
    "            }\n"
)
COMMENT_ANCHOR = "            // Get optional additional comment\n"
UNSET = "            unset($data['status']);\n"
PATCH_CALL = "            $this->applicationService->patchApplication($data);\n"
ALLOWED = "            'status', 'name', 'contact_name', 'contact_email', 'contact_phone',\n"


# «Cart only»: the guard lives in the SERVICE (a locked read inside the transaction that writes); found by its text
PATCH_GUARD = "            $this->assertInCart((int)$data['id']);\n\n            // Handle main application data\n"
PATCH_MAIN = "            // Handle main application data\n"
PATCH_WRITE = "            $this->applicationRepository->patchApplicationMainData($data);\n"
PATCH_END = (
    "                $this->applicationRepository->saveApplicationAgeGroups($data['id'], $transformedAgegroups);\n"
    "            }\n"
    "\n"
    "            $this->db->commit();\n"
)
PUT_GUARD = (
    "            $this->assertInCart((int)$data['id']);\n"
    "            $id = $this->applicationRepository->savePartialApplication($data);\n"
)
PUT_WRITE = "            $id = $this->applicationRepository->savePartialApplication($data);\n"
PUT_END = "            $this->db->commit();\n\n            return $id;\n"
GUARD_LINE = "            $this->assertInCart((int)$data['id']);\n"
IS_IN_CART = "        return $stmt->fetchColumn() === 'NEWPARTIAL1';\n"
LOCK = "SELECT status FROM bb_application WHERE id = :id FOR UPDATE"
CASCADE = "        AND status = 'NEWPARTIAL1'\";"
CATCH_PUT = (
    "                ->withHeader('Content-Type', 'application/json');\n"
    "\n"
    "\n"
    "        } catch (ApplicationDeactivatedException $e) {\n"
    "            // «Deaktiver søknad» is set on a resource or its building; nothing was changed (ref #1567)\n"
    "            return ResponseHelper::sendErrorResponse($e->toResponseBody(), 422);\n"
    "        } catch (NotInCartException $e) {\n"
    "            return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 403);\n"
    "        } catch (PriceChoiceException $e) {"
)
CATCH_PATCH = (
    "                ->withHeader('Content-Type', 'application/json');\n"
    "\n"
    "        } catch (ApplicationDeactivatedException $e) {\n"
    "            // «Deaktiver søknad» is set on a resource or its building; nothing was changed (ref #1567)\n"
    "            return ResponseHelper::sendErrorResponse($e->toResponseBody(), 422);\n"
    "        } catch (NotInCartException $e) {\n"
    "            return ResponseHelper::sendErrorResponse(['error' => $e->getMessage()], 403);\n"
    "        } catch (PriceChoiceException $e) {"
)


def allow(value):
    return [(COMMENTS, "if ($newStatus !== 'CANCELLED') {", "if (!in_array($newStatus, ['CANCELLED', '%s'], true)) {" % value)]


# (id, description, [(file, old, new), ...], expected)
MUTATIONS = [
    # ---- the status PUT ----
    ("M1", "the PUT guard is dropped", [(COMMENTS, GUARD, "")], "red"),
    ("M2a", "the PUT lets ACCEPTED through", allow("ACCEPTED"), "red"),
    ("M2b", "the PUT lets REJECTED through", allow("REJECTED"), "red"),
    ("M2c", "the PUT lets PENDING through", allow("PENDING"), "red"),
    ("M2d", "the PUT lets NEW through", allow("NEW"), "red"),
    ("M3", "the PUT guard sits AFTER the comment and status write (a 403 that has already written)",
     [(COMMENTS, GUARD, ""), (COMMENTS, WRITE, WRITE + GUARD)], "red"),
    ("M4", "the PUT guard reads the raw value (case-sensitive): «cancelled» is refused",
     [(COMMENTS, "if ($newStatus !== 'CANCELLED') {", "if ($data['status'] !== 'CANCELLED') {")], "red"),
    ("M5", "the PUT guard refuses everything, CANCELLED too", [(COMMENTS, "if ($newStatus !== 'CANCELLED') {", "if (true) {")], "red"),
    ("M6", "the deadline / already-started 409 is dropped (pinned behaviour)", [(COMMENTS, DEADLINE, "")], "red"),
    ("M7", "the schedule deactivation on CANCELLED is dropped (pinned behaviour)", [(COMMENTS, DEACTIVATE, "")], "red"),
    ("M8", "the gate (canUpdateStatus) is bypassed: a wrong secret now reaches the guard instead of being refused by the gate",
     [(COMMENTS, "if (!$this->applicationHelper->canUpdateStatus($application, $request)) {", "if (false) {")], "red"),
    ("E1", "EQUIVALENT: the PUT guard moved to just before the comment text is read (still before the first write)",
     [(COMMENTS, GUARD, ""), (COMMENTS, COMMENT_ANCHOR, GUARD + "\n" + COMMENT_ANCHOR)], "green"),
    ("E2", "EQUIVALENT: the PUT guard spelled with in_array",
     [(COMMENTS, "if ($newStatus !== 'CANCELLED') {", "if (!in_array($newStatus, ['CANCELLED'], true)) {")], "green"),
    # ---- the PATCH ----
    ("M10", "the PATCH keeps the status in the body", [(APPLICATION, UNSET, "")], "red"),
    ("M11", "the PATCH drops the status AFTER the service has patched", [(APPLICATION, UNSET, ""), (APPLICATION, PATCH_CALL, PATCH_CALL + UNSET)], "red"),
    ("M12", "the PATCH drops only ACCEPTED",
     [(APPLICATION, UNSET, "            if (($data['status'] ?? null) === 'ACCEPTED') { unset($data['status']); }\n")], "red"),
    ("M13", "the WRONG fix: 'status' is taken out of the repository's $allowedFields and the controller keeps the body as it is (checkout breaks)",
     [(APPLICATION, UNSET, ""), (REPOSITORY, ALLOWED, "            'name', 'contact_name', 'contact_email', 'contact_phone',\n")], "red"),
    ("M14", "the PATCH refuses a status with 422 instead of ignoring it",
     [(APPLICATION, UNSET, "            if (array_key_exists('status', $data)) { return ResponseHelper::sendErrorResponse(['error' => 'status is not patchable'], 422); }\n")], "red"),
    ("M15", "the PATCH keeps only the id of the body: the other fields of the same patch are lost with the status",
     [(APPLICATION, UNSET, "            $data = array_intersect_key($data, ['id' => 1]);\n")], "red"),
    ("E3", "EQUIVALENT: the PATCH strip spelled with array_diff_key",
     [(APPLICATION, UNSET, "            $data = array_diff_key($data, ['status' => true]);\n")], "green"),
    # ---- «Cart only»: PATCH and PUT /partials/{id}: the locked read in the service, the 403 in the controller ----
    ("C1", "the PATCH guard is dropped", [(SERVICE, PATCH_GUARD, PATCH_MAIN)], "red"),
    ("C2", "the PUT guard is dropped", [(SERVICE, PUT_GUARD, PUT_WRITE)], "red"),
    ("C3", "the PATCH guard runs AFTER the commit (a 403 for a write that is already stored)",
     [(SERVICE, PATCH_GUARD, PATCH_MAIN), (SERVICE, PATCH_END, PATCH_END + GUARD_LINE)], "red"),
    ("C4", "the PUT guard runs AFTER the commit (a 403 for a write that is already stored)",
     [(SERVICE, PUT_GUARD, PUT_WRITE), (SERVICE, PUT_END, "            $this->db->commit();\n" + GUARD_LINE + "\n            return $id;\n")], "red"),
    ("C5", "the guard reads the row WITHOUT the lock: a checkout can change the status right after the read",
     [(REPOSITORY, LOCK, LOCK.replace(" FOR UPDATE", ""))], "red"),
    ("C6", "the guard refuses only ACCEPTED", [(REPOSITORY, IS_IN_CART, "        return $stmt->fetchColumn() !== 'ACCEPTED';\n")], "red"),
    ("C7", "the guard refuses only NEW and ACCEPTED: PENDING, REJECTED and CANCELLED get through",
     [(REPOSITORY, IS_IN_CART, "        return !in_array($stmt->fetchColumn(), ['NEW', 'ACCEPTED'], true);\n")], "red"),
    ("C8", "the guard refuses everything, a cart application too", [(REPOSITORY, IS_IN_CART, "        return false;\n")], "red"),
    ("C10", "the controller does not answer NotInCartException on PATCH (a 500)", [(APPLICATION, CATCH_PATCH, CATCH_PATCH.split("        } catch (NotInCartException")[0] + "        } catch (PriceChoiceException $e) {")], "red"),
    ("C11", "the controller does not answer NotInCartException on PUT (a 500)", [(APPLICATION, CATCH_PUT, CATCH_PUT.split("        } catch (NotInCartException")[0] + "        } catch (PriceChoiceException $e) {")], "red"),
    ("C12", "the child's dates may re-derive a SUBMITTED parent's from_ (the condition is not in the UPDATE)",
     [(REPOSITORY, CASCADE, "\";")], "red"),
    ("E4", "EQUIVALENT: the PATCH guard after the main-data UPDATE, inside the transaction (a refusal rolls the UPDATE back)",
     [(SERVICE, PATCH_GUARD, PATCH_MAIN), (SERVICE, PATCH_WRITE, PATCH_WRITE + GUARD_LINE)], "green"),
    ("E5", "EQUIVALENT: the status test spelled with in_array",
     [(REPOSITORY, IS_IN_CART, "        return in_array($stmt->fetchColumn(), ['NEWPARTIAL1'], true);\n")], "green"),
]


def build_copy(dest):
    """A copy of the tree where the files a row can mutate are real files and the rest of src/ is linked, so a PHP
    class still loads from STATUS_ROOT."""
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


def replace_once(path, old, new):
    text = open(path, encoding="utf-8").read()
    n = text.count(old)
    if n != 1:
        return f"expected exactly one match, found {n}"
    open(path, "w", encoding="utf-8").write(text.replace(old, new, 1))
    return None


def run(root):
    env = dict(os.environ, STATUS_ROOT=root)
    try:
        p = subprocess.run([PHP, os.path.join(HERE, "run_pg.php")], env=env, capture_output=True, text=True, timeout=TIMEOUT)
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
    work = tempfile.mkdtemp(prefix="status-mut-")
    try:
        base = os.path.join(work, "baseline")
        build_copy(base)
        state, out = run(base)
        print(f"BASELINE (the tree under test): {state}")
        if state != "green":
            print(out[-1500:])
            return 1

        # BASE / PREV: the controllers as they were at the base commit, and as they were before the cart-only change
        for label, sha, rels in (("BASE", BASE, (COMMENTS, APPLICATION, SERVICE, REPOSITORY)), ("PREV", PREV, (APPLICATION, SERVICE, REPOSITORY))):
            dest = os.path.join(work, "base-" + label)
            build_copy(dest)
            for rel in rels:
                old = subprocess.run(["git", "-C", REPO, "show", f"{sha}:{rel}"], capture_output=True, text=True)
                if old.returncode != 0:
                    print(f"{label}: SETUP ERROR (git show {sha}:{rel}): {old.stderr.strip()}")
                    return 1
                open(os.path.join(dest, rel), "w", encoding="utf-8").write(old.stdout)
            state, out = run(dest)
            fails = [l for l in out.splitlines() if l.startswith("FAIL")]
            passes = [l for l in out.splitlines() if l.startswith("PASS")]
            ok = state == "red"
            print(f"{label} {sha}: {'OK ' if ok else 'BAD'} expected red, got {state} ({len(fails)} FAIL, {len(passes)} PASS)")
            for line in fails:
                print("    " + line[:170])
            if not ok:
                bad += 1
            shutil.rmtree(dest, ignore_errors=True)

        for mid, desc, edits, expected in MUTATIONS:
            dest = os.path.join(work, mid)
            build_copy(dest)
            err = None
            for rel, old, new in edits:
                target = os.path.join(dest, rel)
                if os.path.islink(target):
                    err = f"the file is a link, not a copy: {rel}"
                    break
                err = replace_once(target, old, new)
                if err:
                    break
            if err:
                print(f"{mid}: SETUP ERROR ({err}) -- {desc}")
                bad += 1
                continue
            state, out = run(dest)
            ok = state == expected
            fails = [l for l in out.splitlines() if l.startswith("FAIL")]
            print(f"{mid}: {'OK ' if ok else 'BAD'} expected {expected}, got {state}  {desc}"
                  + (f"  ({len(fails)} FAIL lines, first: {fails[0][:100]})" if fails else ""))
            if not ok:
                bad += 1
                if state.startswith("CRASH") or state == "TIMEOUT":
                    print(out[-800:])
            shutil.rmtree(dest, ignore_errors=True)
    finally:
        shutil.rmtree(work, ignore_errors=True)
    total = len(MUTATIONS) + 2
    print(f"\n{total - bad}/{total} rows as expected (base + prev + {len(MUTATIONS)} mutation rows)")
    return 0 if bad == 0 else 1


if __name__ == "__main__":
    sys.exit(main())
