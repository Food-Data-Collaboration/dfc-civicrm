#!/usr/bin/env bash
#
# verify-install.sh - prove CiviCRM ACCEPTS this extension.
#
# This is the half of CP-2 that cannot be done without a CiviCRM instance. It is
# written now, while the box does not exist, so that the first thing we do when a
# box arrives is run it rather than write it.
#
# It asserts CP-2's actual claim (PRD-002.md:98) - "clean install, upgrade,
# disable/re-enable, uninstall on a supported CiviCRM version; managed entities
# created deterministically" - plus the API permission-denial test CP-2 names,
# and it records the version actually installed so the previously-unverified
# info.xml <compatibility> floor gets proven.
#
# REQUIREMENTS on the box:
#   - CiviCRM installed, site reachable
#   - the `cv` CLI (https://docs.civicrm.org/dev/en/latest/tools/) reachable
#     from where this script runs. --cv accepts ANY command that runs cv
#     against the site, including a wrapper script (e.g. one that does
#     `docker exec ... cv "$@"` for a containerised site).
#   - shell + base64 + tar
#
# WHY php:eval AND NOT `cv sql:query`: cv 0.3.72 (the build on the CP-2 box)
# has no `sql:query`, no `ext:status` and no `ext:dir`, and its `sql` command
# shells out to a mysql binary the box may not ship. Every query here is a
# base64-encoded PHP snippet run through `cv php:eval`, which that build does
# have. Base64 because inline quotes died in the shell (through docker exec)
# repeatedly before this - the snippet never touches a shell on the far side.
#
# JUDGING SUCCESS: this cv build exits 0 even on some failures, so assertions
# read OUTPUT TEXT and, above all, DATABASE STATE - never the exit code alone.
#
# USAGE
#   ./tools/verify-install.sh --path <path/to/civicrm/ext-dir>
#   ./tools/verify-install.sh --cv <path/to/cv-or-wrapper>
#   ./tools/verify-install.sh --path ... --cv ... --base-url http://local
#
# The install path used here is the documented one for a local checkout: place
# the built extension into the CMS extension directory and register it. The
# Extensions Directory route (admin UI / git tag) cannot be exercised from a box
# and is out of scope here.
#
# EXIT: 0 everything verified, 1 a check failed, 2 wrong invocation.

set -o errexit
set -o nounset
set -o pipefail

# Declared and assigned separately: `readonly X="$(...)"` masks the substitution's
# exit status, so a failing `cd` would leave X empty and every path built from it
# would silently be wrong.
SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)"
readonly SCRIPT_DIR
REPO_ROOT="$(cd -- "${SCRIPT_DIR}/.." && pwd -P)"
readonly REPO_ROOT

EXT_DIR=""
CV_BIN=""
BASE_URL=""

FAILURES=0

ok() { printf 'ok   %s\n' "$*"; }
info() { printf '  %s\n' "$*"; }
fail() {
    printf 'FAIL %s\n' "$*"
    FAILURES=$((FAILURES + 1))
}
die() {
    printf 'error: %s\n' "$*" >&2
    exit 2
}

usage() {
    sed -n '2,44p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
}

while [ $# -gt 0 ]; do
    case "$1" in
        --path) EXT_DIR="${2:-}"; shift 2 ;;
        --cv) CV_BIN="${2:-}"; shift 2 ;;
        --base-url) BASE_URL="${2:-}"; shift 2 ;;
        -h | --help) usage; exit 0 ;;
        *) die "unknown argument: $1" ;;
    esac
done

if [ -z "${EXT_DIR}" ] && [ -z "${CV_BIN}" ]; then
    usage >&2
    die "need --path <ext-dir> or --cv <cv-binary>"
fi

# ---------------------------------------------------------------------------
# cv helpers. See the header for why these exist in this shape.
# ---------------------------------------------------------------------------

# civi_eval <php-snippet> ... run a snippet inside the site, print its output.
# `|| true` at the end: with errexit+pipefail a filtered-to-nothing grep would
# otherwise kill the script, and cv's exit code is not trustworthy anyway.
civi_eval() {
    local code="$1" b64
    b64="$(printf '%s' "${code}" | base64 | tr -d '\n')"
    "${CV_BIN}" php:eval "eval(base64_decode('${b64}'));" 2>&1 \
        | grep -v '^\[PHP' || true
}

# civi_kv <snippet> <KEY> - value after "KEY=" (empty line if absent).
civi_kv() {
    civi_eval "$1" | sed -n "s/^$2=//p" | head -n 1
}

# Snippets. Heredocs with a quoted delimiter so nothing in PHP is touched by
# the shell. Each prints KEY=value lines; assertions below read those lines.

SNIP_CONTACTS=$(cat <<'PHP'
foreach (CRM_Core_DAO::executeQuery("SELECT COUNT(*) AS c FROM civicrm_contact")->fetchAll() as $r) {
  $r = (array) $r;
  echo "CONTACTS=", $r["c"], "\n";
}
PHP
)

SNIP_STATE=$(cat <<'PHP'
$rows = CRM_Core_DAO::executeQuery("SELECT is_active FROM civicrm_extension WHERE full_name = 'dfc_civicrm'")->fetchAll();
if (!$rows) { echo "EXT=absent\n"; }
else { $r = (array) $rows[0]; echo "EXT=", ((string) $r["is_active"] === "1" ? "active" : "inactive"), "\n"; }
foreach (["civicrm_dfc_identity", "civicrm_dfc_webid", "civicrm_dfc_resource"] as $t) {
  echo "TABLE_$t=", CRM_Core_DAO::checkTableExists($t) ? "yes" : "no", "\n";
}
PHP
)

SNIP_MANAGED=$(cat <<'PHP'
$n = 0;
foreach (CRM_Core_DAO::executeQuery("SELECT entity_type FROM civicrm_managed WHERE module = 'dfc_civicrm'")->fetchAll() as $r) {
  $r = (array) $r;
  echo "MGD_", $r["entity_type"], "\n";
  $n++;
}
echo "MGD_TOTAL=", $n, "\n";
PHP
)

SNIP_OBJECTS=$(cat <<'PHP'
$rows = CRM_Core_DAO::executeQuery("SELECT id FROM civicrm_custom_group WHERE name = 'dfc_identity'")->fetchAll();
echo "GROUP=", count($rows), "\n";
$rows = CRM_Core_DAO::executeQuery("SELECT id FROM civicrm_custom_field WHERE custom_group_id IN (SELECT id FROM civicrm_custom_group WHERE name = 'dfc_identity') AND LOWER(name) = 'webid'")->fetchAll();
echo "FIELD=", count($rows), "\n";
PHP
)

SNIP_PERMS=$(cat <<'PHP'
$perms = CRM_Core_Config::singleton()->userPermissionClass->getAllModulePermissions();
foreach (["access dfc api", "read dfc data", "write dfc data", "administer dfc"] as $p) {
  echo "PERM_", str_replace(" ", "_", $p), "=", isset($perms[$p]) ? "yes" : "no", "\n";
}
PHP
)

# ALLOW and DENY are both real WordPress principals, because on WordPress the
# permission class (CRM_Core_Permission_WordPress::check) IGNORES the
# $permissions property entirely and asks current_user_can() instead. An earlier
# version of this probe set $pc->permissions = array_keys(...) and then failed
# ALLOW even "with full permissions" - granted, because cv runs with no logged-in
# user, so every check() was FALSE regardless of the array. Two lessons baked in:
# the DENY we used to see was vacuous (anonymous always fails here), and the
# ALLOW must be a user who actually holds the munged capability names
# ("read dfc data" -> read_dfc_data) to prove OUR permission names are the ones
# that gate - a bare administrator would pass any name via the has_cap
# ('administrator') shortcut.
#
# ALLOW: a non-administrator user whose in-memory allcaps are set to exactly the
# capabilities DfcIdentity::get() requires. If the registered permission names
# in hook_civicrm_permission ever drift from what Api4 checks, this fails.
# DENY:  unauthenticated (wp_set_current_user(0)) - the real-world attack shape.
# allcaps is edited in memory only, and the original is restored; nothing
# persists to usermeta.
SNIP_DENIAL=$(cat <<'PHP'
$subjects = get_users(['role__not_in' => ['administrator'], 'fields' => 'ID', 'number' => 1]);
$uid = $subjects ? (int) $subjects[0] : 0;
if (!$uid) {
  echo "ALLOW=no(no non-admin user exists to act as)\n";
}
else {
  wp_set_current_user($uid);
  $u = wp_get_current_user();
  $orig = $u->allcaps;
  $u->allcaps = ['access_dfc_api' => TRUE, 'read_dfc_data' => TRUE, 'access_civicrm' => TRUE];
  try {
    \Civi\Api4\DfcIdentity::get()->setCheckPermissions(TRUE)->execute();
    echo "ALLOW=yes\n";
  } catch (\Throwable $e) {
    echo "ALLOW=no(", get_class($e), ")\n";
  }
  $u->allcaps = $orig;
}
wp_set_current_user(0);
try {
  \Civi\Api4\DfcIdentity::get()->setCheckPermissions(TRUE)->execute();
  echo "DENY=no(FAIL-open)\n";
} catch (\Civi\API\Exception\UnauthorizedException $e) {
  echo "DENY=yes\n";
} catch (\Throwable $e) {
  echo "DENY=error(", get_class($e), ")\n";
}
PHP
)

SNIP_VERSION=$(cat <<'PHP'
echo "CIVICRM_VERSION=", CRM_Utils_System::version(), "\n";
PHP
)

# ---------------------------------------------------------------------------
printf 'dfc_civicrm install verification\n\n'

# Build the archive first. Everything under test is what would actually ship.
printf 'Building the package under test\n'
rm -rf "${REPO_ROOT}/build"
if ! "${SCRIPT_DIR}/build-release.sh" --force >/dev/null 2>&1; then
    die "build-release.sh failed - fix the package before testing it"
fi
archive="$(find "${REPO_ROOT}/build" -name '*.tar.gz' -print -quit)"
[ -n "${archive}" ] || die "no archive produced"
ok "built $(basename -- "${archive}") ($(wc -c <"${archive}" | tr -d ' ') bytes)"

# A scratch copy so a failed run cannot leave a half-installed extension behind.
STAGE="$(mktemp -d)"
cleanup() { rm -rf -- "${STAGE}"; }
trap cleanup EXIT

# --- 1. place the extension ------------------------------------------------
printf '\nPlacing the extension\n'
installed_dir=""
if [ -n "${CV_BIN}" ] && [ -x "${CV_BIN}" ]; then
    info "using cv at ${CV_BIN}"
    # cv ext:dir would tell us the site's own ext dir, but cv 0.3.72 has no
    # such command - and on a failing command this build may still exit 0 while
    # printing an error box to stdout, which `tr -d '[:space:]'` would then
    # mangle into a bogus path. Only accept output that looks like a path.
    site_ext_dir="$("${CV_BIN}" ext:dir 2>/dev/null | tr -d '[:space:]' || true)"
    case "${site_ext_dir}" in
        /*) ok "site ext dir: ${site_ext_dir}" ;;
        *)
            site_ext_dir=""
            info "cv could not report 'ext:dir' (absent in cv 0.3.72); using --path"
            ;;
    esac
    if [ -n "${site_ext_dir}" ]; then
        mkdir -p -- "${site_ext_dir}/dfc_civicrm"
        mkdir -p -- "${STAGE}/unpack"
        tar xzf "${archive}" -C "${STAGE}/unpack"
        cp -a -- "${STAGE}/unpack/dfc_civicrm/." "${site_ext_dir}/dfc_civicrm/"
        installed_dir="${site_ext_dir}/dfc_civicrm"
        ok "placed at ${installed_dir}"
    fi
fi

if [ -z "${installed_dir}" ]; then
    [ -n "${EXT_DIR}" ] || die "no destination: give --path, or a --cv that can report 'cv ext:dir'"
    mkdir -p -- "${EXT_DIR}/dfc_civicrm"
    mkdir -p -- "${STAGE}/unpack"
    tar xzf "${archive}" -C "${STAGE}/unpack"
    cp -a -- "${STAGE}/unpack/dfc_civicrm/." "${EXT_DIR}/dfc_civicrm/"
    installed_dir="${EXT_DIR}/dfc_civicrm"
    ok "placed at ${installed_dir}"
fi

# --- 2. static agreement with what we ship ---------------------------------
printf '\nPackage agrees with source\n'
for f in info.xml composer.json dfc_civicrm.php; do
    if [ -f "${installed_dir}/${f}" ]; then
        ok "${f} present"
    else
        fail "${f} missing from the installed extension"
    fi
done
if diff -r --brief "${REPO_ROOT}/Civi" "${installed_dir}/Civi" >/dev/null 2>&1; then
    ok "installed Civi/ matches the working tree"
else
    fail "installed Civi/ differs from the working tree - the archive is not what we think"
fi

# --- 3. runtime autoloading ------------------------------------------------
printf '\nClass loading inside CiviCRM\n'
# The real risk: PSR-4 declared in composer.json must ALSO be declared in
# info.xml <classloader>, because the site does not run Composer. If they drift,
# every Civi\Dfc class fatals only when a route is hit - i.e. in production,
# after install. Compare them here instead.
# -F, because the backslashes are literal text in the XML, not regex escapes.
# An earlier version used a quoted-regex pattern with four backslashes and
# reported a FAIL on a correct file - a false alarm is worse than no alarm.
if grep -qF '<psr4 prefix="Civi\Dfc\"' "${installed_dir}/info.xml"; then
    ok "info.xml <classloader> declares Civi\\Dfc\\ (site runtime autoloading)"
else
    fail "info.xml <classloader> does NOT declare Civi\\Dfc\\ - the site cannot autoload our classes without Composer"
fi
if [ -d "${installed_dir}/vendor/siol-data/dfc-connector/php-connector/src" ]; then
    ok "vendored connector present under the site's own vendor/ path"
else
    fail "vendored connector missing - export would fail at runtime with 'file not found'"
fi

# --- 4. lifecycle via cv ---------------------------------------------------
if [ -n "${CV_BIN}" ] && [ -x "${CV_BIN}" ]; then

    # Helper: assert a KEY=value line from a snippet.
    expect_kv() { # <snippet> <key> <expected> <why>
        local got
        got="$(civi_kv "$1" "$2")"
        if [ "${got}" = "$3" ]; then
            ok "$4"
        else
            fail "$4 (expected $2=$3, got '${got:-<nothing>}')"
        fi
    }

    # Helper: contact count, the data-safety canary. PRD-002 makes contact
    # survival across disable/uninstall an explicit requirement, and it is the
    # one failure mode that cannot be undone.
    contacts() { civi_kv "${SNIP_CONTACTS}" CONTACTS; }

    printf '\nInstall (ext:enable)\n'
    "${CV_BIN}" ext:enable dfc_civicrm >"${STAGE}/enable.log" 2>&1 || true
    sed 's/^/    | /' "${STAGE}/enable.log" | grep -v '^\s*$' | head -20 || true
    if grep -qi 'enabling extension "dfc_civicrm"' "${STAGE}/enable.log"; then
        ok "ext:enable reported success"
    else
        fail "ext:enable did not report enabling the extension - output above"
    fi

    printf '\nExtension state after install\n'
    expect_kv "${SNIP_STATE}" EXT active "extension row present and active"
    expect_kv "${SNIP_STATE}" TABLE_civicrm_dfc_identity yes \
        "table civicrm_dfc_identity created by the entityType upgrader"
    expect_kv "${SNIP_STATE}" TABLE_civicrm_dfc_webid yes \
        "table civicrm_dfc_webid created by the entityType upgrader"
    expect_kv "${SNIP_STATE}" TABLE_civicrm_dfc_resource yes \
        "table civicrm_dfc_resource created by the entityType upgrader"

    # Managed entities: sa-007 declared these deterministically in managed/*.mgd.php.
    # CP-2's test name is "managed custom-data creation", so assert both the
    # managed rows AND the objects they should have created.
    printf '\nManaged entities created deterministically\n'
    mgd="$(civi_eval "${SNIP_MANAGED}")"
    mgd_count() { printf '%s\n' "${mgd}" | grep -c "^MGD_$1\$" || true; }
    if [ "$(mgd_count CustomGroup)" -eq 1 ]; then
        ok "1 CustomGroup managed row"
    else
        fail "expected exactly 1 CustomGroup managed row, got $(mgd_count CustomGroup)"
    fi
    if [ "$(mgd_count CustomField)" -eq 1 ]; then
        ok "1 CustomField managed row"
    else
        fail "expected exactly 1 CustomField managed row, got $(mgd_count CustomField) - the webId cache field did not deploy"
    fi
    if [ "$(mgd_count RelationshipType)" -eq 3 ]; then
        ok "3 RelationshipType managed rows"
    else
        fail "expected exactly 3 RelationshipType managed rows, got $(mgd_count RelationshipType)"
    fi
    expect_kv "${SNIP_OBJECTS}" GROUP 1 "custom group dfc_identity exists"
    expect_kv "${SNIP_OBJECTS}" FIELD 1 "custom field webId exists in the group"

    # The four permissions sa-007 registered via hook_civicrm_permission. They
    # are CODE-registered (getAllModulePermissions), not rows - there is no
    # civicrm_permission table in CiviCRM, which an earlier version of this
    # script wrongly assumed.
    printf '\nPermissions registered\n'
    for p in access_dfc_api read_dfc_data write_dfc_data administer_dfc; do
        expect_kv "${SNIP_PERMS}" "PERM_${p}" yes "permission '${p//_/ }'"
    done

    # Upgrade. On a fresh install there is nothing to migrate, but CP-2 names
    # "upgrade" - the path must exist and must not break the schema.
    printf '\nUpgrade (ext:upgrade-db)\n'
    "${CV_BIN}" ext:upgrade-db >"${STAGE}/upgrade.log" 2>&1 || true
    sed 's/^/    | /' "${STAGE}/upgrade.log" | grep -v '^\s*$' | head -10 || true
    # CiviCRM/CMS plugins can emit `[PHP Deprecation]`, `[PHP User Notice]`,
    # etc. on an otherwise successful upgrade. Words such as `$preview_errors`
    # in those runtime notices are not extension failures. Scan only non-[PHP]
    # output for actual errors; schema checks below remain independently strict.
    if grep -v '^\[PHP' "${STAGE}/upgrade.log" | grep -qiE 'error|exception|fatal'; then
        fail "ext:upgrade-db reported an error - output above"
    else
        ok "ext:upgrade-db completed without error"
    fi
    expect_kv "${SNIP_STATE}" TABLE_civicrm_dfc_identity yes "schema intact after upgrade"
    expect_kv "${SNIP_STATE}" TABLE_civicrm_dfc_webid yes "schema intact after upgrade"
    expect_kv "${SNIP_STATE}" TABLE_civicrm_dfc_resource yes "DfcResource schema intact after upgrade"

    # Disable. Tables must SURVIVE a disable (only uninstall drops them) and
    # contacts must not move.
    printf '\nDisable (ext:disable)\n'
    before="$(contacts)"
    info "contacts before disable: ${before:-unknown}"
    "${CV_BIN}" ext:disable dfc_civicrm >"${STAGE}/disable.log" 2>&1 || true
    sed 's/^/    | /' "${STAGE}/disable.log" | grep -v '^\s*$' | head -10 || true
    expect_kv "${SNIP_STATE}" EXT inactive "extension deactivated by ext:disable"
    expect_kv "${SNIP_STATE}" TABLE_civicrm_dfc_identity yes "schema survives disable"
    expect_kv "${SNIP_STATE}" TABLE_civicrm_dfc_webid yes "schema survives disable"
    expect_kv "${SNIP_STATE}" TABLE_civicrm_dfc_resource yes "DfcResource schema survives disable"
    after="$(contacts)"
    info "contacts after disable:  ${after:-unknown}"
    if [ -n "${before}" ] && [ "${before}" = "${after}" ]; then
        ok "contact count unchanged across disable"
    else
        fail "contact count changed across disable (${before:-?} -> ${after:-?}) - irreversible failure mode"
    fi

    # Re-enable: install must be repeatable.
    printf '\nRe-enable (idempotence of install)\n'
    "${CV_BIN}" ext:enable dfc_civicrm >"${STAGE}/reenable.log" 2>&1 || true
    expect_kv "${SNIP_STATE}" EXT active "extension active again after re-enable"
    expect_kv "${SNIP_STATE}" TABLE_civicrm_dfc_identity yes "schema present after re-enable"

    # API permission denial - CP-2's named test. ALLOW must succeed with
    # permissions granted, DENY must throw UnauthorizedException with none.
    printf '\nAPI permission denial\n'
    denial="$(civi_eval "${SNIP_DENIAL}")"
    printf '%s\n' "${denial}" | sed 's/^/    | /'
    case "$(printf '%s\n' "${denial}" | sed -n 's/^ALLOW=//p' | head -n1)" in
        yes) ok "Api4 DfcIdentity::get() SUCCEEDS when permitted (positive control)" ;;
        *) fail "Api4 DfcIdentity::get() failed even with full permissions: $(printf '%s\n' "${denial}" | sed -n 's/^ALLOW=//p')" ;;
    esac
    case "$(printf '%s\n' "${denial}" | sed -n 's/^DENY=//p' | head -n1)" in
        yes) ok "Api4 DfcIdentity::get() DENIED for an unauthenticated caller (the gate works)" ;;
        *) fail "Api4 DfcIdentity::get() was not denied for an unauthenticated caller: $(printf '%s\n' "${denial}" | sed -n 's/^DENY=//p')" ;;
    esac

    # Uninstall - the irreversible claim. Contacts must not move; our own two
    # tables and the managed entities are DOCUMENTED as dropped (see the
    # DATA SAFETY block in dfc_civicrm_civicrm_uninstall), so their removal is
    # asserted as the specified behaviour, not as a failure.
    printf '\nUninstall (ext:uninstall)\n'
    before="$(contacts)"
    info "contacts before uninstall: ${before:-unknown}"
    "${CV_BIN}" ext:uninstall dfc_civicrm >"${STAGE}/uninstall.log" 2>&1 || true
    sed 's/^/    | /' "${STAGE}/uninstall.log" | grep -v '^\s*$' | head -10 || true
    expect_kv "${SNIP_STATE}" EXT absent "extension row removed by ext:uninstall"
    expect_kv "${SNIP_STATE}" TABLE_civicrm_dfc_identity no \
        "civicrm_dfc_identity dropped (documented: extension-owned, regenerable)"
    expect_kv "${SNIP_STATE}" TABLE_civicrm_dfc_webid no \
        "civicrm_dfc_webid dropped (documented: extension-owned, regenerable)"
    expect_kv "${SNIP_STATE}" TABLE_civicrm_dfc_resource no \
        "civicrm_dfc_resource dropped (documented: extension-owned DFC/GeoJSON resources)"
    expect_kv "${SNIP_MANAGED}" MGD_TOTAL 0 "managed entities cleaned up (cleanup: always)"
    expect_kv "${SNIP_OBJECTS}" GROUP 0 "custom group removed with cleanup: always"
    after="$(contacts)"
    info "contacts after uninstall:  ${after:-unknown}"
    if [ -n "${before}" ] && [ "${before}" = "${after}" ]; then
        ok "contact count unchanged across uninstall - CiviCRM data is safe"
    else
        fail "contact count changed across uninstall (${before:-?} -> ${after:-?}) - THE irreversible failure mode"
    fi

    # Reinstall: the strongest form of "clean install" - from a fully
    # uninstalled state, everything must come back.
    printf '\nReinstall after uninstall (clean install from scratch)\n'
    "${CV_BIN}" ext:enable dfc_civicrm >"${STAGE}/reinstall.log" 2>&1 || true
    expect_kv "${SNIP_STATE}" EXT active "extension installs again after uninstall"
    expect_kv "${SNIP_STATE}" TABLE_civicrm_dfc_identity yes "schema recreated"
    expect_kv "${SNIP_STATE}" TABLE_civicrm_dfc_webid yes "schema recreated"
    expect_kv "${SNIP_STATE}" TABLE_civicrm_dfc_resource yes "DfcResource schema recreated"
    expect_kv "${SNIP_OBJECTS}" GROUP 1 "custom group recreated"
    expect_kv "${SNIP_OBJECTS}" FIELD 1 "custom field recreated"
    mgd="$(civi_eval "${SNIP_MANAGED}")"
    expect_kv "${SNIP_MANAGED}" MGD_TOTAL 5 "all 5 managed entities recreated"
    final="$(contacts)"
    if [ -n "${before}" ] && [ "${before}" = "${final}" ]; then
        ok "contact count still ${final} after the full lifecycle"
    else
        fail "contact count drifted over the lifecycle (${before:-?} -> ${final:-?})"
    fi

    # The compatibility floor. Before this, no CiviCRM had ever loaded this
    # extension, so info.xml's 5.74 was reasoning, not evidence.
    printf '\nCompatibility claim\n'
    ver="$(civi_kv "${SNIP_VERSION}" CIVICRM_VERSION)"
    floor="$(sed -n '/<compatibility>/,/<\/compatibility>/p' "${REPO_ROOT}/info.xml" \
        | sed -n -E 's/.*<ver>([^<]+)<\/ver>.*/\1/p' | head -n 1)"
    if [ -z "${ver}" ] && [ -n "${BASE_URL}" ]; then
        # Fallback only: curl from the host may be unavailable in some sandboxes.
        ver="$(curl -sS -H 'Accept: application/json' \
            "${BASE_URL}/civicrm/ajax/rest/v1/system/version" 2>/dev/null \
            | sed -n -E 's/.*"version"[[:space:]]*:[[:space:]]*"([^"]+)".*/\1/p' | head -1)"
    fi
    if [ -z "${ver}" ]; then
        fail "could not read the running CiviCRM version"
    elif [ -z "${floor}" ]; then
        fail "could not read the <compatibility> floor from info.xml"
    else
        ver_major="${ver%%.*}"; ver_rest="${ver#*.}"; ver_minor="${ver_rest%%.*}"
        floor_major="${floor%%.*}"; floor_rest="${floor#*.}"; floor_minor="${floor_rest%%.*}"
        info "running CiviCRM ${ver} against a declared floor of ${floor}"
        if [ "${ver_major}" -gt "${floor_major}" ] || {
            [ "${ver_major}" -eq "${floor_major}" ] && [ "${ver_minor}" -ge "${floor_minor}" ]
        }; then
            ok "floor is now evidence, not reasoning"
        else
            fail "running CiviCRM ${ver} is BELOW the declared floor ${floor}"
        fi
    fi
else
    printf '\n(cv CLI not available)\n'
    info "Without the cv CLI we can only prove the package is PLACED correctly."
    info "Install, schema creation, managed entities, permissions, lifecycle and"
    info "permission denial all need: --cv $(command -v cv || echo /path/to/cv)"
fi

printf '\n----------------------------------------\n'
if [ "${FAILURES}" -gt 0 ]; then
    printf 'CP-2 NOT MET: %d check(s) failed\n' "${FAILURES}"
    exit 1
fi
printf 'CP-2 install checks passed.\n'
printf 'Still unproven: black-box HTTP/LDP/WebID conformance (lane-5), and the\n'
printf 'Extensions Directory git-tag route, which cannot be exercised from a box.\n'
exit 0
