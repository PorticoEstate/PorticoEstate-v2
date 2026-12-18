#!/usr/bin/env bash
# Mutation driver for tests/elock-instructions/run.php: each mutant carries ONE deliberate defect in
# EmailService::getELockInstructions() or its helper, and the harness must go red ON THE ROWS THAT DEFECT
# BREAKS, not on a crash and not on every row. The unmutated tree must be green first, or the run proves nothing.
#
#   bash tests/elock-instructions/mutate.sh
#
# A mutant counts as KILLED only when ALL hold:
#   - the harness exits 1 (0 = it stayed green; anything else = it crashed, and a crash kills nothing);
#   - every "must fail" line is in its output;
#   - no "must stay ok" line is.
# A mutant whose old text is not in its file exactly once is an error, never a pass.
# The files the harness reads are mirrored per mutant, so the real tree is never touched.
#
# Exit code: 0 when the original passes and every mutant is killed on its own rows, 1 otherwise.
set -u
export PYTHONDONTWRITEBYTECODE=1
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
run="$root/tests/elock-instructions/run.php"
service="src/modules/booking/services/EmailService.php"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
bad=0

php "$run" >/dev/null 2>&1 || { echo "FAIL the unmutated tree is not green"; exit 1; }
echo "ok   original: green"

# mutate NAME FROM TO "must fail A|must fail B" "must stay ok A|must stay ok B" [FILE, default EmailService.php]
mutate() {
    local name="$1" from="$2" to="$3" want_fail="$4" want_ok="$5" file="${6:-$service}"
    local mirror="$tmp/$name"
    mkdir -p "$mirror/src/modules/booking/services" "$mirror/src/modules/phpgwapi/helpers" \
        "$mirror/src/modules/booking/setup" "$mirror/src/modules/booking/html/base" "$mirror/src/Database"
    cp "$root/$service" "$mirror/$service"
    cp "$root/src/Database/Db.php" "$mirror/src/Database/"
    cp "$root/src/modules/phpgwapi/helpers/EmailTwigHelper.php" "$mirror/src/modules/phpgwapi/helpers/"
    cp "$root/src/modules/booking/setup/phpgw_no.lang" "$mirror/src/modules/booking/setup/"
    cp -R "$root/src/modules/booking/html/base/emails" "$mirror/src/modules/booking/html/base/"
    FROM="$from" TO="$to" python3 -I -B - "$mirror/$file" <<'PY' || { echo "FAIL $name: the text to mutate is not in $file exactly once"; bad=1; return; }
import os, sys
path = sys.argv[1]
text = open(path, encoding='utf8').read()
frm, to = os.environ['FROM'], os.environ['TO']
if text.count(frm) != 1:
    sys.exit(1)
open(path, 'w', encoding='utf8').write(text.replace(frm, to))
PY
    local out rc
    out="$(HD_ROOT="$mirror" VENDOR_AUTOLOAD="$root/vendor/autoload.php" php "$run" 2>&1)"
    rc=$?
    if [ "$rc" -ne 1 ]; then
        echo "FAIL $name: harness exit $rc (want 1)"; echo "$out" | head -5; bad=1; return
    fi
    local line missing=0 leaked=0
    IFS='|' read -ra fails <<<"$want_fail"
    for line in "${fails[@]}"; do
        grep -qF "✗ $line" <<<"$out" || { echo "FAIL $name: no red on «${line}»"; missing=1; }
    done
    IFS='|' read -ra oks <<<"$want_ok"
    for line in "${oks[@]}"; do
        grep -qF "✗ $line" <<<"$out" && { echo "FAIL $name: «${line}» went red too"; leaked=1; }
    done
    if [ "$missing" -eq 0 ] && [ "$leaked" -eq 0 ]; then
        echo "ok   $name: killed ($(grep -c '✗' <<<"$out") red)"
    else
        bad=1
    fi
}

# M1 the base condition: every instruction that is set is kept, an empty one included
mutate isset-back \
    'if (is_string($instruction) && self::htmlShowsSomething($instruction)) {' \
    'if (isset($lock_system['"'"'instruction'"'"'])) {' \
    "getter: NULL column|getter: empty string|getter: <p></p>|getter: <p>&nbsp;</p>|getter: mixed, one resource on a blank lock system|application_accepted.twig: NULL column gives no e-lock box|application_group_status.twig: <p>&nbsp;</p> gives no e-lock box|application_group_status.twig: mixed blank and real" \
    "getter: a paragraph of text|getter: image only|getter: link with text|getter: two resources on the same lock system|application_accepted.twig: a real instruction"

# M2 no de-duplication
mutate no-dedupe \
    '$instructions[$instruction] = $instruction;' \
    '$instructions[] = $instruction;' \
    "getter: two resources on the same lock system give its instruction once|getter: two lock systems with the same instruction give it once|application_accepted.twig: two resources on the same lock system show its text once" \
    "getter: a paragraph of text|getter: <p></p>|getter: two different instructions|application_group_status.twig: two resources on the same lock system"

# M3 text only: an image-only instruction is dropped
mutate text-only \
    "if (preg_match('/<(img|svg|picture|video|iframe|object|embed)\\b/i', \$html)) {" \
    'if (false) {' \
    "getter: image only|getter: mixed, one resource with a NULL instruction and one with an image|application_accepted.twig: an image-only instruction" \
    "getter: a paragraph of text|getter: link with text|getter: <p></p>"

# M4 no /u: \s is then ASCII only, so the no-break space (and its two UTF-8 bytes) count as text
mutate no-unicode \
    "'/[^\\s\\p{Cf}]/u'" \
    "'/[^\\s\\p{Cf}]/'" \
    "getter: <p>&nbsp;</p>|getter: raw no-break space|getter: several empty blocks|application_accepted.twig: <p>&nbsp;</p> gives no e-lock box|application_group_status.twig: <p>&nbsp;</p> gives no e-lock box" \
    "getter: empty string|getter: whitespace only|getter: <p></p>|getter: a paragraph of text"

# M5 zero-width characters count as text
mutate no-zero-width \
    "'/[^\\s\\p{Cf}]/u'" \
    "'/[^\\s]/u'" \
    "getter: zero-width space" \
    "getter: <p>&nbsp;</p>|getter: raw no-break space|getter: <p></p>|getter: a paragraph of text"

# M6 entities are not decoded: «&nbsp;» counts as text
mutate no-entity-decode \
    "html_entity_decode(strip_tags(\$html), ENT_QUOTES | ENT_HTML5, 'UTF-8')" \
    'strip_tags($html)' \
    "getter: <p>&nbsp;</p>|getter: zero-width space|getter: several empty blocks" \
    "getter: raw no-break space|getter: <p></p>|getter: a paragraph of text"

# M7 text that is not valid UTF-8 is dropped instead of kept
mutate drop-invalid-utf8 \
    "return preg_match('/[^\\s\\p{Cf}]/u', \$text) !== 0;" \
    "return preg_match('/[^\\s\\p{Cf}]/u', \$text) === 1;" \
    "getter: text not valid UTF-8" \
    "getter: a paragraph of text|getter: <p></p>"

# M8 not in the fix but under it: Db::f() reads a NULL column back as NULL instead of ''. The read rows must
# see it (the harness's lock-system read really goes through Db::f()); the getter rows must not, as isset()
# is no longer what decides.
mutate db-f-null \
    'if (isset($this->Record[$name]))' \
    'if (array_key_exists($name, $this->Record ?? []))' \
    "read: a NULL instruction column is read back as ''" \
    "read: an instruction is read back as stored|getter: NULL column|getter: a paragraph of text|application_accepted.twig: NULL column gives no e-lock box" \
    "src/Database/Db.php"

if [ "$bad" -ne 0 ]; then
    echo "MUTATION RUN: FAIL"
    exit 1
fi
echo "MUTATION RUN: PASS — 8 of 8 mutants killed on their own rows"
