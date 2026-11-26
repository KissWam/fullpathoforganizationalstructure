#!/usr/bin/env bash
#
# verify-on-149.sh — GLPI-TEST (149) verification helper
# Plugin: fullpathoforganizationalstructure v0.1.1
#
# DESIGN: read-only by default. The only write operation (full backfill) is
# gated behind the explicit `--apply` flag AND an interactive confirmation.
# SQL truth checks are kept in 149-sql-checks.sql and are READ-ONLY.
#
# USAGE (on 149, as a shell user that can sudo -u www-data):
#   GLPI_ROOT=/var/www/glpi bash verify/verify-on-149.sh
#   GLPI_ROOT=/var/www/glpi bash verify/verify-on-149.sh --apply
#
# The script NEVER touches production 45. It does not know that host.

set -uo pipefail

GLPI_ROOT="${GLPI_ROOT:-/var/www/glpi}"
WEB_USER="${WEB_USER:-www-data}"
PLUGIN_KEY="fullpathoforganizationalstructure"
CONSOLE="$GLPI_ROOT/bin/console"
APPLY=0

for arg in "$@"; do
  case "$arg" in
    --apply) APPLY=1 ;;
    -h|--help)
      echo "Usage: GLPI_ROOT=<path> bash $0 [--apply]"
      echo "  (no flag)  read-only checks: php -l, plugin status, config, dry-run"
      echo "  --apply    additionally run the real hierarchy backfill (asks confirmation)"
      exit 0 ;;
    *) echo "Unknown argument: $arg" >&2; exit 2 ;;
  esac
done

run_as_web() {
  if [ "$(id -un)" = "$WEB_USER" ]; then
    "$@"
  else
    runuser -u "$WEB_USER" -- "$@"
  fi
}

hr() { printf '\n===== %s =====\n' "$1"; }

# ---------------------------------------------------------------------------
# Preflight
# ---------------------------------------------------------------------------
hr "PREFLIGHT"
if [ ! -f "$CONSOLE" ]; then
  echo "ERROR: console not found at $CONSOLE — set GLPI_ROOT correctly." >&2
  exit 1
fi
echo "GLPI_ROOT = $GLPI_ROOT"
echo "WEB_USER  = $WEB_USER"
echo "Hostname  = $(hostname)"
echo "Date      = $(date '+%F %T %Z')"
echo ">>> CONFIRM this host is GLPI-TEST 149 before continuing."
echo "    This script has no guard against being run on production 45."

PLUGIN_DIR="$GLPI_ROOT/plugins/$PLUGIN_KEY"
if [ ! -d "$PLUGIN_DIR" ]; then
  echo "ERROR: plugin directory not found: $PLUGIN_DIR" >&2
  exit 1
fi

# ---------------------------------------------------------------------------
# Phase 1 — PHP syntax check (READ-ONLY)
# ---------------------------------------------------------------------------
hr "PHASE 1/5  php -l syntax check"
SYNTAX_FAIL=0
while IFS= read -r -d '' f; do
  if php -l "$f"; then
    :
  else
    SYNTAX_FAIL=1
  fi
done < <(find "$PLUGIN_DIR" -type f -name '*.php' -print0)
if [ "$SYNTAX_FAIL" -ne 0 ]; then
  echo "ERROR: syntax errors detected. STOP — do not install." >&2
  exit 1
fi
echo "OK: all plugin PHP files passed php -l."

# ---------------------------------------------------------------------------
# Phase 2 — plugin state + config (READ-ONLY)
# ---------------------------------------------------------------------------
hr "PHASE 2/5  plugin state"
run_as_web php "$CONSOLE" plugin:list | grep -i "$PLUGIN_KEY" || echo "(plugin not listed)"

echo
echo "Config check — run this SQL on the 149 database (READ-ONLY):"
echo "  SELECT name, value FROM glpi_configs"
echo "  WHERE context='plugin:$PLUGIN_KEY';"
echo "Expected: root_search_base = 'SHPannatek'."
echo "If it is empty (upgraded from 0.1.0), set it in the plugin config page FIRST."

# ---------------------------------------------------------------------------
# Phase 3 — dry-run backfill (READ-ONLY, no DB writes)
# ---------------------------------------------------------------------------
hr "PHASE 3/5  dry-run backfill (no writes)"
run_as_web php "$CONSOLE" "plugins:$PLUGIN_KEY:rebuild" --dry-run --limit=20
echo
echo "PASS criteria: 'path =' lines look like 'G-合规管理部 > xxx',"
echo "and contain NO 'SHPannatek' and NO 'dc='."

# ---------------------------------------------------------------------------
# Phase 4 — SQL truth checks (READ-ONLY, manual)
# ---------------------------------------------------------------------------
hr "PHASE 4/5  SQL truth checks"
SQL_FILE="$(cd "$(dirname "$0")" && pwd)/149-sql-checks.sql"
echo "Run the READ-ONLY queries in: $SQL_FILE"
echo "  mysql -u <user> -p <dbname> < \"$SQL_FILE\""
echo "PASS criteria:"
echo "  - (2) anomaly rows = 0"
echo "  - (1) attached > 0 and grows after backfill"
echo "  - (3) auto-created parents are non-assignable (is_assign=0)"

# ---------------------------------------------------------------------------
# Phase 5 — backfill (WRITE, gated)
# ---------------------------------------------------------------------------
hr "PHASE 5/5  backfill"
if [ "$APPLY" -ne 1 ]; then
  echo "SKIPPED (read-only mode). Re-run with --apply to perform the real backfill."
  echo "Then do the hook live test: import ONE new LDAP group and check its completename."
  exit 0
fi

echo "WARNING: about to WRITE hierarchy to the 149 database."
echo "Host: $(hostname)   GLPI_ROOT: $GLPI_ROOT"
printf 'Type YES to confirm this is GLPI-TEST 149: '
read -r answer
if [ "$answer" != "YES" ]; then
  echo "Aborted by user. No writes performed."
  exit 1
fi

run_as_web php "$CONSOLE" "plugins:$PLUGIN_KEY:rebuild"
echo
echo "Backfill done. NOW do the hook live test:"
echo "  1) Re-sync / import ONE new group from LDAP on 149."
echo "  2) Run query (4) in $SQL_FILE — its groups_id must be > 0"
echo "     and completename already a full path (proves pre_item_add hook fired)."
echo "  3) If parent = 0, inspect _log/fpos.log for 'pre_item_add failed'."

hr "DONE"
echo "Send the (1) total/flat/attached numbers back for review before any 45 discussion."
