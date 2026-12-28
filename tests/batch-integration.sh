#!/bin/bash
set -euo pipefail
if [[ $# != 2 || "${RPL_DISPOSABLE_FIXTURE:-}" != 1 ]]; then
  echo "Disposable fixture only: RPL_DISPOSABLE_FIXTURE=1 bash tests/batch-integration.sh /path/to/mediawiki /path/to/LocalSettings.php" >&2
  exit 1
fi
R="$(cd "$(dirname "$0")/.." && pwd)"
MW="$1"
CONF="$2"
LOG="$(mktemp -d)"
trap 'echo "Test logs: $LOG"' EXIT
export RPL_BATCH_PREFIX=RPL-batch-$(date +%s)$RANDOM
run=(php "$MW/maintenance/run.php" "$R/maintenance/refreshPageLinks.php" --conf "$CONF")
check() { RPL_BATCH_STAGE="$1" php "$MW/maintenance/run.php" eval --conf "$CONF" <<EOF
require '$R/tests/batch-integration.php';
EOF
}
check setup | tee "$LOG/setup.log"
first=$(awk '/^STATE Category:.*-A / {print $(NF-1)}' "$LOG/setup.log")
second=$(awk '/^STATE Category:.*-B / {print $(NF-1)}' "$LOG/setup.log")
test -n "$first" -a -n "$second"
"${run[@]}" --namespace 14 --start "$first" --limit 1 --dry-run --verbose | tee "$LOG/dry.log"
grep -q 'Selected pages: 1' "$LOG/dry.log"
"${run[@]}" --namespace 14 --category "$RPL_BATCH_PREFIX-root" --recursive --dry-run --verbose | tee "$LOG/cat-dry.log"
grep -q 'Selected pages: 2' "$LOG/cat-dry.log"
"${run[@]}" --category "$RPL_BATCH_PREFIX-root" --recursive --dry-run --verbose | tee "$LOG/all-dry.log"
grep -q 'Selected pages: 3' "$LOG/all-dry.log"
check dry
"${run[@]}" --namespace 14 --start "$first" --limit 2 --verbose | tee "$LOG/actual.log"
grep -q '"confirmed":2' "$LOG/actual.log"
check verify | tee "$LOG/verify.log"
diff <(grep '^STATE ' "$LOG/setup.log") <(grep '^STATE ' "$LOG/verify.log")
"${run[@]}" --namespace 14 --category "$RPL_BATCH_PREFIX-root" --recursive --verbose | tee "$LOG/actual-category.log"
grep -q '"confirmed":2' "$LOG/actual-category.log"
if "${run[@]}" --namespace 999999 --dry-run; then exit 1; fi
if "${run[@]}" --recursive --dry-run; then exit 1; fi
if "${run[@]}" --dry-run; then exit 1; fi
echo 'ALL BATCH TESTS PASS'
