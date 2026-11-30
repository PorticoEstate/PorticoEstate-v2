#!/usr/bin/env python3
"""
Mutation check for tests/legacy-application-writers-retired/run.php (task 50998; pe-pm forum/pe-tasks-sonnet/51000).

One deliberate defect at a time in a TEMP COPY of the code the harness reads (never in the tree): StartPoint.php, the
helpers it loads and the phpgwapi/inc classes LegacyObjectHandler includes. The harness must be GREEN on the unmutated
copy, then RED on each mutated copy, and the rows named for that mutation must be among the red ones. Every
replacement must match exactly once. Any other outcome (a crash, no red row, an unnamed row only) fails the run.

The first mutation is the one the brief asks for: remove the retirement and the POST rows go red.

Usage:  python3 -I tests/legacy-application-writers-retired/mutate.py      (PHP_BIN overrides the binary)
Exit:   0 every mutation caught by the rows named for it, 1 otherwise.
"""
import os
import shutil
import subprocess
import sys
import tempfile

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.abspath(os.path.join(HERE, "..", ".."))
PHP = os.environ.get("PHP_BIN", "php")

# Everything the harness reads from HD_ROOT (vendor/ comes from this repo).
COPY = [
    "src/helpers",
    "src/modules/phpgwapi/inc",
    "src/modules/phpgwapi/controllers/StartPoint.php",
    "src/modules/bookingfrontend/inc/class.uiapplication.inc.php",  # row S reads its public_functions
    "src/modules/booking/inc/class.uiapplication.inc.php",  # row S reads the writes of update_contact_informtation() and the officer's public_functions
]
SP = "src/modules/phpgwapi/controllers/StartPoint.php"

EXECUTE_CALL = ("\t\tif ($app == 'bookingfrontend' && ($retired = $this->retired_legacy_writer($response)))\n"
                "\t\t{\n\t\t\treturn $retired;\n\t\t}\n\n")
RUN_CALL = ("\t\tif ($retired = $this->retired_legacy_writer($response))\n"
            "\t\t{\n\t\t\treturn $retired;\n\t\t}\n\n")
VERB_GUARD = ("\t\tif ($verb === 'GET' || $verb === 'HEAD')\n"
              "\t\t{\n\t\t\treturn null;\n\t\t}\n")
RESOLVE = ("\t\t$menuaction = $this->resolved_menuaction();\n"
           "\t\tif (!in_array($menuaction, self::RETIRED_LEGACY_WRITERS, true))\n")
LIST_END = "\t\t'bookingfrontend.uiapplication.update_contact_informtation',\n\t];"
CHECKOUT = "? $this->legacy_add_target() : '/bookingfrontend/client/checkout'"
GET_ADD = ("\t\t\t\t// The legacy «new application» form: its submit is retired (retired_legacy_writer), so do not open it\n"
           "\t\t\t\tif ($this->resolved_menuaction() === 'bookingfrontend.uiapplication.add')\n"
           "\t\t\t\t{\n"
           "\t\t\t\t\treturn $this->redirect_to_next_client($response, $this->legacy_add_target());\n"
           "\t\t\t\t}\n\n")
BUILDING = "$building_id = filter_var($_GET['building_id'] ?? $_POST['building_id'] ?? null, FILTER_VALIDATE_INT);"
TARGET = "return ($building_id !== false && $building_id > 0) ? \"/bookingfrontend/client/building/{$building_id}\" : '/bookingfrontend/client/';"

# (id, description, [(old, new), ...], rows that must be red: a FAIL line must start with one of these prefixes)
MUTATIONS = [
    ("M1", "remove the retirement from execute() (the /bookingfrontend/ route)",
     [(EXECUTE_CALL, "")], ["R1 ", "R2 ", "R5a ", "R6 execute", "R7 execute"]),
    ("M2", "remove the retirement from run() (the generic / route)",
     [(RUN_CALL, "")], ["R3 ", "R4 ", "R5b ", "R6 run", "R7 run", "R8 "]),
    ("M3", "retire the case-officer add too (booking.uiapplication.add joins the list)",
     [(LIST_END, "\t\t'bookingfrontend.uiapplication.update_contact_informtation',\n\t\t'booking.uiapplication.add',\n\t];")], ["O1 ", "O2 ", "S "]),
    ("M4", "compare the menuaction case-sensitively (no strtolower)",
     [("return strtolower(\"{$this->app}.{$this->class}.{$this->method}\");", "return \"{$this->app}.{$this->class}.{$this->method}\";")], ["R8 "]),
    ("M5", "retire a GET and a HEAD too (no verb guard)",
     [(VERB_GUARD, "")], ["G2 ", "G3 ", "G4 ", "G5 ", "G6 "]),
    ("M6", "retire only the POST verb (PUT, PATCH, DELETE and a missing method fall through)",
     [(VERB_GUARD, "\t\tif ($verb !== 'POST')\n\t\t{\n\t\t\treturn null;\n\t\t}\n")], ["R6 "]),
    ("M7", "send add_contact to the Next client home instead of the checkout",
     [(": '/bookingfrontend/client/checkout'\n\t\t);", ": '/bookingfrontend/client/'\n\t\t);")], ["R2 ", "R4 ", "R5a ", "R6 ", "R7 execute POST add_contact", "R8 run POST BookingFrontend", "R9 POST add_contact"]),
    ("M8", "decide on the GET menuaction only (the dispatcher also takes it from the POST body, and ignores a fourth segment)",
     [(RESOLVE, "\t\t$menuaction = strtolower((string)($_GET['menuaction'] ?? ''));\n\t\tif (!in_array($menuaction, self::RETIRED_LEGACY_WRITERS, true))\n")], ["R5a ", "R5b ", "R7 "]),
    ("M9", "answer 200 with a Location instead of a 303",
     [("->withStatus(303)", "->withStatus(200)")], ["R1 ", "R2 ", "R3 ", "R4 "]),
    ("M10", "retire on every frontend entry, not only /bookingfrontend/",
     [("if ($app == 'bookingfrontend' && ($retired", "if (($retired")], ["X "]),
    ("M11", "do not redirect GET add (the legacy form opens again)",
     [(GET_ADD, "")], ["A1 ", "A2 ", "A3 ", "R9 POST add Location equals the GET"]),
    ("M12", "take building_id with an (int) cast instead of the strict integer check",
     [(BUILDING, "$building_id = (int)($_GET['building_id'] ?? $_POST['building_id'] ?? 0);")], ["A3 "]),
    ("M13", "always land on the home page, whatever building the link names",
     [(TARGET, "return '/bookingfrontend/client/';")], ["A1 "]),   # the R rows compare the POST with the GET, A1 pins the absolute target
    ("M14", "send add_contact to the same target as add (the building or the home page)",
     [(CHECKOUT, "? $this->legacy_add_target() : $this->legacy_add_target()")], ["R2 ", "R4 ", "R5a ", "R6 execute", "R9 POST add_contact"]),
    # update_contact_informtation, the contact page's submit handler (forum/pe-tasks/54160 A2, fact 54099)
    ("M15", "do not retire update_contact_informtation (it leaves the list: a POST reaches its handler and writes the body's customer_ssn again)",
     [(LIST_END, "\t];")], ["R10 ", "S "]),
    ("M16", "retire the case-officer spelling of update_contact_informtation too (booking.uiapplication.update_contact_informtation joins the list)",
     [(LIST_END, "\t\t'bookingfrontend.uiapplication.update_contact_informtation',\n\t\t'booking.uiapplication.update_contact_informtation',\n\t];")], ["O4 ", "S "]),
]


def run_harness(root):
    env = dict(os.environ, HD_ROOT=root)
    proc = subprocess.run([PHP, os.path.join(HERE, "run.php")], env=env, capture_output=True, text=True)
    return proc.returncode, proc.stdout + proc.stderr


def make_copy(dest):
    for rel in COPY:
        src = os.path.join(ROOT, rel)
        dst = os.path.join(dest, rel)
        os.makedirs(os.path.dirname(dst), exist_ok=True)
        if os.path.isdir(src):
            shutil.copytree(src, dst, symlinks=True)
        else:
            shutil.copy2(src, dst)


def main():
    work = tempfile.mkdtemp(prefix="mut-legacy-writers-")
    failed = []
    try:
        base = os.path.join(work, "base")
        make_copy(base)
        code, out = run_harness(base)
        green = code == 0 and out.rstrip().splitlines()[-1].startswith("GREEN")
        print(f"BASELINE (unmutated copy): {'GREEN' if green else 'NOT GREEN'}")
        if not green:
            print(out[-2000:])
            return 1
        for mid, desc, edits, rows in MUTATIONS:
            root = os.path.join(work, mid)
            make_copy(root)
            path = os.path.join(root, SP)
            text = open(path, encoding="utf-8").read()
            for old, new in edits:
                if text.count(old) != 1:
                    print(f"{mid}: replacement matches {text.count(old)} times, not once: {old[:70]!r}")
                    failed.append(mid)
                    break
                text = text.replace(old, new)
            else:
                open(path, "w", encoding="utf-8").write(text)
                code, out = run_harness(root)
                fails = [line[6:] for line in out.splitlines() if line.startswith("FAIL  ")]
                hit = sorted({r for r in rows if any(f.startswith(r) for f in fails)})
                missing = [r for r in rows if r not in hit]
                ok = code == 1 and bool(fails) and not missing
                print(f"{mid} {'CAUGHT ' if ok else 'MISSED '} {desc}: {len(fails)} red rows; named rows red: {hit}"
                      + (f"; NAMED BUT NOT RED: {missing}" if missing else ""))
                if not ok:
                    failed.append(mid)
    finally:
        shutil.rmtree(work, ignore_errors=True)
    print("ALL CAUGHT" if not failed else f"FAILED: {failed}")
    return 1 if failed else 0


if __name__ == "__main__":
    sys.exit(main())
