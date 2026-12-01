#!/usr/bin/env python3
"""
Mutation check for tests/closing-axis-label/run.mts (#1537, GO pe-pm 48080).

One deliberate defect at a time, applied to a TEMP COPY of the file it names (the helper util/closing-axis-label.ts, the
view, or the module stylesheet). The harness runs on each copy through CLIENT_SRC; the working tree is never written. The unmutated copy must be green first, every
replacement must match exactly once, and a mutant counts as KILLED only when all hold:
  - the harness exits 1 (0 = it stayed green; 2 = it crashed, and a crash kills nothing);
  - it prints no CRASH line;
  - it prints FAIL on every row the defect breaks ("must fail" below);
  - it prints ok on every row the defect leaves alone ("must stay ok" below).
So a mutant that turns everything red is not a kill of its own rows.

  M1  exclusive bound reinstated: the label is the slot one slot before the closing time, the same exclusive bound
      FullCalendar's slat loop uses (slatTime < slotMaxTime). Breaks the clock rows; midnight is a separate path.
  M2  the old «24:00» reinstated: the end of the day is written with the hour 24 again. Breaks the midnight rows,
      plain and under the faked h24 engine; the clock rows stay.
  M2b midnight mapping dropped: the end of the day is written as the engine's own midnight. In this engine that is
      already '00:00', so the plain midnight rows STAY ok (equivalent there); only the faked h24 engine rows, whose
      midnight reads '24:00', go red. This is the mutant that shows the h24 rows can fail.
  M3  late-close threshold made exclusive: 23:45 no longer counts as the end of the day, so it reads as an off-slat
      time. Breaks 23:45 only; 24:00:00 stays.
  M4  the off-slat null dropped: 22:15 and 21:45 get a label that names a time the grid does not end on. Breaks the
      off-slat rows only.
  M5  the fallback «null at :30» (label on the hour only): the :30 rows go null, the hour rows stay. Breaks the :30
      rows only; this is the shape the harness must tell apart from the band shape.
  M6  the time-grid gate dropped in the view: the label would be drawn in the dayGrid and list views too. Breaks the
      gate row only (the helper cannot see the view, so the harness holds the gate by pattern).
  M7  the wrapper loses grid-area: calendar-body (the 14px-narrower regression of 85a34807f). Breaks that row only.
  M8  the label is positioned absolutely again (an overlay on the grid, not a band). Breaks the in-flow row only.
  M9  the grey background dropped. Breaks the background row only.
  M10 the border colour hard-coded as '#ddd' instead of FullCalendar's var(--fc-border-color). Breaks the border row and
      the no-colour-literal row.
  M11 an undefined token: the brief's example --ds-color-neutral-background-subtle for the background. Breaks the
      background row and the every-token-is-defined row; the token controls stay ok.
  M12 the card keeps its rounded bottom-left corner where the band hangs. Breaks the card-corner row only.
  M13 the band loses the card's radius at its bottom left. Breaks the band-radius row only.
  M14 the wrapper loses the withClosingLabel modifier in the view. Breaks the wiring row only.
  M15 the band back at the old 61px width. Breaks the size row only.
  M16 the helper imports something (a shared formatter). Breaks the helper-imports-nothing row only.
  M17 business-hours.ts's end-of-day boundary changed to '00:00:00'. Breaks that scope row only.

Usage:  python3 tests/closing-axis-label/mutate_closing_axis_label.py
Exit:   0 when the original is green and every mutant is killed on its own rows, 1 otherwise.
"""
import os
import shutil
import subprocess
import sys
import tempfile

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.abspath(os.path.join(HERE, "..", ".."))
CLIENT_SRC = os.path.join(ROOT, "src", "modules", "bookingfrontend", "client", "src")
HARNESS = os.path.join(HERE, "run.mts")
NODE = os.environ.get("NODE_BIN", "node")

HELPER = "components/building-calendar/util/closing-axis-label.ts"
VIEW = "components/building-calendar/views/calendar/full-calendar-view.tsx"
STYLES = "components/building-calendar/building-calender.module.scss"
BUSINESS_HOURS = "service/utils/business-hours.ts"
FILES = [HELPER, VIEW, STYLES, BUSINESS_HOURS]

LOCALES = ["nb-NO", "en-GB", "en-US"]
CLOCK_ROWS = ["22:00:00", "21:30:00", "14:30:00", "09:30:00", "23:30:00"]
HALF_HOUR_ROWS = ["21:30:00", "14:30:00", "09:30:00", "23:30:00"]
ON_THE_HOUR_ROWS = ["22:00:00"]
OFF_SLAT = ["22:15:00", "21:45:00", "09:10:00", "23:15:00", "23:44:00"]
MIDNIGHT_ROWS = ["23:45:00", "24:00:00"]
JUNK = ["undefined", "null", '""', '"22"', '"banana"', '"25:00:00"', '"24:30:00"', '"22:75:00"']


def clock_row(time, locale):
    return f"closingAxisLabel('{time}', '{locale}')"


def junk_row(value):
    return f"closingAxisLabel({value}, 'nb-NO')"


def rows(times):
    return [clock_row(t, loc) for t in times for loc in LOCALES]


def h24_rows(times):
    return [f"h24 engine: {clock_row(t, loc)}" for t in times for loc in LOCALES]


H24_CONTROL_ROWS = ["control [h24 engine] the faked engine prints midnight", "control [h24 engine] and a clock time unchanged"]
JUNK_ROWS = [junk_row(v) for v in JUNK]
OFF_SLAT_ROWS = rows(OFF_SLAT)

# wiring rows of the harness (the start of each check name)
GATE_ROW = "the label is drawn only in the time-grid views"
SLOT_ROW = "SLOT_MINUTES is the view's slotDuration"
FLOW_ROW = "the label is a div in flow right after the calendar"
AREA_ROW = ".calendarBody takes grid-area: calendar-body"
AREAS_ROW = ".calendar still names the calendar-body area"
BAND_ROW = ".closingAxisLabel is in flow"
BG_ROW = ".closingAxisLabel background is the grey token"
BORDER_ROW = ".closingAxisLabel borders are the grid's"
SIZE_ROW = ".closingAxisLabel is 63px wide"
NOLIT_ROW = ".closingAxisLabel declares no colour literal"
RADIUS_ROW = ".closingAxisLabel carries the card's 20px radius"
CARD_ROW = ".withClosingLabel squares the card's bottom-left corner"
TOKEN_ROW = "every var(--…) in .closingAxisLabel is defined in node_modules"
TOKEN_FOUND_ROW = "token source found under"
TOKEN_CONTROL_ROWS = [
    "control: the token check finds a token that exists",
    "control: the token check rejects a misspelt token",
    "control: the token check rejects the brief's example",
]
SCOPE_IMPORTS_ROW = "scope: the helper imports nothing"
SCOPE_CONTROL_ROW = "control: the same import pattern does find the imports of the view"
SCOPE_IMPORTER_ROW = "scope: the one importer of closing-axis-label is the view"
SCOPE_BUSINESS_ROW = "scope: business-hours.ts, the other end-of-day carrier"
STYLE_ROWS = [BG_ROW, BORDER_ROW, SIZE_ROW, NOLIT_ROW, RADIUS_ROW, CARD_ROW, TOKEN_ROW, TOKEN_FOUND_ROW] + TOKEN_CONTROL_ROWS
SCOPE_ROWS = [SCOPE_IMPORTS_ROW, SCOPE_CONTROL_ROW, SCOPE_IMPORTER_ROW, SCOPE_BUSINESS_ROW]
WIRING_OK = ["view renders the label from closingAxisLabel(slotMaxTime"]

# (id, what the defect is, the file it is applied to, the text to replace, its replacement, rows that must FAIL, rows
# that must stay ok). Row prefixes are the start of the harness's check names.
MUTANTS = [
    (
        "M1",
        "exclusive bound reinstated: the slot before the closing time",
        HELPER,
        "new Date(2000, 0, 3, hours, minutes)",
        "new Date(2000, 0, 3, hours, minutes - 30)",
        rows(CLOCK_ROWS) + h24_rows(["22:00:00"]),
        rows(MIDNIGHT_ROWS) + h24_rows(MIDNIGHT_ROWS) + OFF_SLAT_ROWS + JUNK_ROWS,
    ),
    (
        "M2",
        "the old «24:00» reinstated: the end of the day is written with the hour 24",
        HELPER,
        "endOfDay && part.type === 'hour' ? '00' : part.value",
        "endOfDay && part.type === 'hour' ? '24' : part.value",
        rows(MIDNIGHT_ROWS) + h24_rows(MIDNIGHT_ROWS),
        rows(CLOCK_ROWS) + h24_rows(["22:00:00"]) + H24_CONTROL_ROWS + OFF_SLAT_ROWS + JUNK_ROWS,
    ),
    (
        "M2b",
        "midnight mapping dropped: the engine's own midnight (equivalent in this engine, red only under the faked h24 one)",
        HELPER,
        "endOfDay && part.type === 'hour' ? '00' : part.value",
        "part.value",
        h24_rows(MIDNIGHT_ROWS),
        rows(CLOCK_ROWS + MIDNIGHT_ROWS) + h24_rows(["22:00:00"]) + H24_CONTROL_ROWS + OFF_SLAT_ROWS + JUNK_ROWS,
    ),
    (
        "M3",
        "late-close threshold made exclusive: 23:45 is not the end of the day",
        HELPER,
        "hours * 60 + minutes >= END_OF_DAY_FROM_MINUTES",
        "hours * 60 + minutes > END_OF_DAY_FROM_MINUTES",
        rows(["23:45:00"]) + h24_rows(["23:45:00"]),
        rows(CLOCK_ROWS + ["24:00:00"]) + h24_rows(["24:00:00", "22:00:00"]) + OFF_SLAT_ROWS + JUNK_ROWS,
    ),
    (
        "M4",
        "off-slat null dropped: 22:15 and 21:45 get a label the grid does not end on",
        HELPER,
        "if (!endOfDay && minutes % SLOT_MINUTES !== 0) return null;",
        "",
        OFF_SLAT_ROWS,
        rows(CLOCK_ROWS + MIDNIGHT_ROWS) + h24_rows(MIDNIGHT_ROWS + ["22:00:00"]) + JUNK_ROWS,
    ),
    (
        "M5",
        "fallback «null at :30»: a label on the hour only",
        HELPER,
        "minutes % SLOT_MINUTES !== 0",
        "minutes !== 0",
        rows(HALF_HOUR_ROWS),
        rows(ON_THE_HOUR_ROWS + MIDNIGHT_ROWS) + h24_rows(MIDNIGHT_ROWS + ["22:00:00"]) + OFF_SLAT_ROWS + JUNK_ROWS,
    ),
    (
        "M6",
        "time-grid gate dropped in the view: the label would also be drawn in dayGrid and list",
        VIEW,
        "viewMode.startsWith('timeGrid') ? closingAxisLabel(",
        "true ? closingAxisLabel(",
        [GATE_ROW],
        rows(CLOCK_ROWS + MIDNIGHT_ROWS) + WIRING_OK + [SLOT_ROW, FLOW_ROW, AREA_ROW, AREAS_ROW, BAND_ROW],
    ),
    (
        "M7",
        "wrapper without grid-area: calendar-body (every building calendar 14px narrower at desktop width)",
        STYLES,
        ".calendarBody {\n    grid-area: calendar-body;\n}",
        ".calendarBody {\n}",
        [AREA_ROW],
        [GATE_ROW, SLOT_ROW, FLOW_ROW, AREAS_ROW, BAND_ROW] + WIRING_OK + STYLE_ROWS,
    ),
    (
        "M8",
        "label positioned absolutely again: an overlay on the grid, not a band under it",
        STYLES,
        "    border-top: 0;\n",
        "    border-top: 0;\n    position: absolute;\n    bottom: 0;\n",
        [BAND_ROW],
        [GATE_ROW, SLOT_ROW, FLOW_ROW, AREA_ROW, AREAS_ROW] + WIRING_OK + STYLE_ROWS,
    ),
    (
        "M9",
        "the grey background dropped",
        STYLES,
        "    background-color: var(--ds-color-neutral-background-tinted);\n",
        "",
        [BG_ROW],
        [BORDER_ROW, SIZE_ROW, NOLIT_ROW, RADIUS_ROW, CARD_ROW, TOKEN_ROW, TOKEN_FOUND_ROW, BAND_ROW, AREA_ROW] + TOKEN_CONTROL_ROWS,
    ),
    (
        "M10",
        "the border colour hard-coded as #ddd instead of FullCalendar's var(--fc-border-color)",
        STYLES,
        "    border: 1px solid var(--fc-border-color);\n",
        "    border: 1px solid #ddd;\n",
        [BORDER_ROW, NOLIT_ROW],
        [BG_ROW, SIZE_ROW, RADIUS_ROW, CARD_ROW, TOKEN_ROW, TOKEN_FOUND_ROW, BAND_ROW, AREA_ROW] + TOKEN_CONTROL_ROWS,
    ),
    (
        "M11",
        "an undefined token for the background: the brief's example --ds-color-neutral-background-subtle",
        STYLES,
        "    background-color: var(--ds-color-neutral-background-tinted);\n",
        "    background-color: var(--ds-color-neutral-background-subtle);\n",
        [BG_ROW, TOKEN_ROW],
        [BORDER_ROW, SIZE_ROW, NOLIT_ROW, RADIUS_ROW, CARD_ROW, TOKEN_FOUND_ROW, BAND_ROW, AREA_ROW] + TOKEN_CONTROL_ROWS,
    ),
    (
        "M12",
        "the card keeps its rounded bottom-left corner where the band hangs",
        STYLES,
        "    border-bottom-left-radius: 0;\n",
        "",
        [CARD_ROW],
        [BG_ROW, BORDER_ROW, SIZE_ROW, NOLIT_ROW, RADIUS_ROW, TOKEN_ROW, BAND_ROW, AREA_ROW],
    ),
    (
        "M13",
        "the band loses the card's radius at its bottom left",
        STYLES,
        "    border-bottom-left-radius: $closing-label-radius;\n",
        "",
        [RADIUS_ROW],
        [BG_ROW, BORDER_ROW, SIZE_ROW, NOLIT_ROW, CARD_ROW, TOKEN_ROW, BAND_ROW, AREA_ROW],
    ),
    (
        "M14",
        "the wrapper loses the withClosingLabel modifier in the view",
        VIEW,
        "closingLabel ? `${styles.calendarBody} ${styles.withClosingLabel}` : styles.calendarBody",
        "styles.calendarBody",
        [FLOW_ROW],
        rows(CLOCK_ROWS + MIDNIGHT_ROWS) + WIRING_OK + [GATE_ROW, SLOT_ROW, AREA_ROW, AREAS_ROW, BAND_ROW] + STYLE_ROWS,
    ),
    (
        "M15",
        "the band back at the old 61px width",
        STYLES,
        "    width: 63px;\n",
        "    width: 61px;\n",
        [SIZE_ROW],
        [BG_ROW, BORDER_ROW, NOLIT_ROW, RADIUS_ROW, CARD_ROW, TOKEN_ROW, BAND_ROW, AREA_ROW],
    ),
    (
        "M16",
        "the helper imports something (a shared formatter)",
        HELPER,
        "const CLOCK_TIME =",
        "import type {} from './elsewhere';\nconst CLOCK_TIME =",
        [SCOPE_IMPORTS_ROW],
        [SCOPE_CONTROL_ROW, SCOPE_IMPORTER_ROW, SCOPE_BUSINESS_ROW] + rows(CLOCK_ROWS + MIDNIGHT_ROWS) + h24_rows(MIDNIGHT_ROWS),
    ),
    (
        "M17",
        "business-hours.ts's end-of-day boundary changed to '00:00:00'",
        BUSINESS_HOURS,
        "boundary.to_ >= '23:45:00' ? '24:00:00' : boundary.to_;",
        "boundary.to_ >= '23:45:00' ? '00:00:00' : boundary.to_;",
        [SCOPE_BUSINESS_ROW],
        [SCOPE_IMPORTS_ROW, SCOPE_CONTROL_ROW, SCOPE_IMPORTER_ROW] + rows(CLOCK_ROWS + MIDNIGHT_ROWS) + STYLE_ROWS,
    ),
]


def read(rel):
    with open(os.path.join(CLIENT_SRC, rel), encoding="utf8") as handle:
        return handle.read()


def build_copy(name, overrides):
    """A temp tree holding the files the harness reads: the tree's own, except the text given for the files named."""
    tmp = tempfile.mkdtemp(prefix=f"closing-axis-{name}-")
    for rel in FILES:
        dst = os.path.join(tmp, rel)
        os.makedirs(os.path.dirname(dst), exist_ok=True)
        text = overrides[rel] if rel in overrides else read(rel)
        with open(dst, "w", encoding="utf8") as handle:
            handle.write(text)
    return tmp


def run_harness(src_dir):
    proc = subprocess.run(
        [NODE, HARNESS],
        env={**os.environ, "CLIENT_SRC": src_dir},
        capture_output=True,
        text=True,
    )
    return proc.returncode, proc.stdout + proc.stderr


def check_rows(output, must_fail, must_ok):
    lines = output.splitlines()
    missing_fail = [r for r in must_fail if not any(line.startswith(f"FAIL {r}") for line in lines)]
    missing_ok = [r for r in must_ok if not any(line.startswith(f"ok   {r}") for line in lines)]
    return missing_fail, missing_ok


def main():
    texts = {rel: read(rel) for rel in FILES}
    tmp = build_copy("original", {})
    try:
        code, out = run_harness(tmp)
    finally:
        shutil.rmtree(tmp, ignore_errors=True)
    if code != 0 or "PASS closing-axis-label" not in out or "CRASH" in out:
        print("FAIL the unmutated copy is not green")
        print(out)
        return 1
    print("ok   original: green (harness exit 0)")

    survivors = 0
    for mutant_id, what, rel, old, new, must_fail, must_ok in MUTANTS:
        if texts[rel].count(old) != 1:
            print(f"FAIL {mutant_id}: the text to mutate is not in {rel} exactly once")
            survivors += 1
            continue
        tmp = build_copy(mutant_id, {rel: texts[rel].replace(old, new)})
        try:
            code, out = run_harness(tmp)
        finally:
            shutil.rmtree(tmp, ignore_errors=True)

        missing_fail, missing_ok = check_rows(out, must_fail, must_ok)
        crashed = "CRASH" in out or code == 2
        killed = code == 1 and not crashed and not missing_fail and not missing_ok
        verdict = "killed" if killed else "SURVIVED"
        print(f"{verdict:<9} {mutant_id}: {what} (harness exit {code}; "
              f"{len(must_fail)} rows must FAIL, {len(must_ok)} rows must stay ok)")
        for row in missing_fail:
            print(f"          not red where it must be: {row}")
        for row in missing_ok:
            print(f"          not ok where it must be: {row}")
        if crashed:
            print("          the harness crashed on this copy: a crash kills nothing")
        if not killed:
            survivors += 1

    if survivors:
        print(f"FAIL {survivors} mutant(s) not killed on their own rows")
        return 1
    print(f"PASS all {len(MUTANTS)} mutants killed on their own rows")
    return 0


if __name__ == "__main__":
    sys.exit(main())
