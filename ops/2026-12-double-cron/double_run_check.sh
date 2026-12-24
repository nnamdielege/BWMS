#!/usr/bin/env bash
# Read-only: did the doubled cron (schedule:run twice a minute, until 24 Dec 2026) leave duplicates?
#
#   sudo -u apache bash double_run_check.sh
#
# Uses only the mysql client: Laravel is never started, so no API call, job, email or cache write is
# possible. Every connection is SET SESSION TRANSACTION READ ONLY, so the database refuses a write;
# the script stops if that isn't in force. Times are Brisbane (stored UTC + 10h).
APP_DIR="${APP_DIR:-/var/www/bwms}"
cd "$APP_DIR" || exit 1
[ -r .env ] || { echo "Can't read $APP_DIR/.env (run as: sudo -u apache bash $0)"; exit 1; }
MYSQL_BIN="${MYSQL_BIN:-mysql}"

env_val() { grep -E "^$1=" .env | tail -1 | cut -d= -f2- | tr -d '\r' | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'\$//"; }
DBH=$(env_val DB_HOST); DBP=$(env_val DB_PORT); DBN=$(env_val DB_DATABASE); DBU=$(env_val DB_USERNAME)
export MYSQL_PWD; MYSQL_PWD=$(env_val DB_PASSWORD)
READ_ONLY='SET SESSION TRANSACTION READ ONLY'
db() { "$MYSQL_BIN" -h"${DBH:-127.0.0.1}" -P"${DBP:-3306}" -u"$DBU" --init-command="$READ_ONLY" "$DBN" "$@"; }

RO=$(db -N -B -e 'SELECT @@session.tx_read_only' | tr -d '\r')
[ "$RO" = "1" ] || { echo "Stopped: could not get a read-only database session (got '${RO}')."; exit 1; }

FAILED=0
sql() {
  local out
  if out=$(db --table -e "SET SESSION max_statement_time=120; $1" 2>&1); then echo "${out:-(none)}"
  else FAILED=1; echo "$out"; echo "!! QUERY FAILED: this check has NO result."; fi
}
q() { echo; echo "--- $1"; sql "$2"; }

# check "title" "what 'extra' counts" "SELECT giving extra, f (first), l (last) and the example columns" "example columns"
check() {
  echo; echo "--- $1"
  sql "WITH d AS ($3) SELECT COUNT(*) AS found, COALESCE(SUM(extra),0) AS \`$2\`,
         MIN(f) + INTERVAL 10 HOUR AS first_seen, MAX(l) + INTERVAL 10 HOUR AS last_seen FROM d;
       WITH d AS ($3) SELECT $4, extra AS \`$2\`, f + INTERVAL 10 HOUR AS first_seen, l + INTERVAL 10 HOUR AS last_seen FROM d ORDER BY l DESC LIMIT 20;"
}

echo "=== 0. Setup ==="
echo "Database session read-only: yes"
echo "Cache store settings (locks live here; blank CACHE_STORE means database):"
grep -E '^(CACHE_STORE|CACHE_DRIVER|SCHEDULE_CACHE_DRIVER|SCHEDULE_CACHE_STORE|DB_CACHE_[A-Z_]+|QUEUE_CONNECTION|ORDERMENTUM_(INGEST|PUSH)_ENABLED)=' .env
q "Unique indexes that block duplicates (every row should say yes)" "
  SELECT e.tbl, e.cols, IF(COUNT(i.index_name) > 0, 'yes', 'NO - MISSING') AS present
  FROM (SELECT 'orders' AS tbl, 'channel,external_ref' AS cols
    UNION ALL SELECT 'order_lines', 'order_id,line_ref'
    UNION ALL SELECT 'reservations', 'order_line_id'
    UNION ALL SELECT 'stock_movements', 'idempotency_key'
    UNION ALL SELECT 'integration_inbox', 'dedupe_key'
    UNION ALL SELECT 'purchase_orders', 'number'
    UNION ALL SELECT 'purchasing_budgets', 'week_start') e
  LEFT JOIN (SELECT table_name, index_name, GROUP_CONCAT(column_name ORDER BY seq_in_index) AS cols
    FROM information_schema.statistics WHERE table_schema = DATABASE() AND non_unique = 0
    GROUP BY table_name, index_name) i ON i.table_name = e.tbl AND i.cols = e.cols
  GROUP BY e.tbl, e.cols;"

echo; echo "=== 1. Duplicate orders ==="
check "1a. Same Ordermentum order ID on more than one BWMS order (damage)" "extra orders" "
  SELECT external_ref, GROUP_CONCAT(number ORDER BY id SEPARATOR ', ') AS orders, GROUP_CONCAT(status ORDER BY id SEPARATOR ', ') AS statuses,
         COUNT(*) - 1 AS extra, MIN(created_at) AS f, MAX(created_at) AS l
  FROM orders WHERE channel = 'ordermentum' AND external_ref IS NOT NULL GROUP BY external_ref HAVING COUNT(*) > 1" \
  "external_ref, orders, statuses"
check "1b. Same Ordermentum order NUMBER under different order IDs (review: two orders in Ordermentum, not a double poll)" "extra orders" "
  SELECT channel_order_number, GROUP_CONCAT(number ORDER BY id SEPARATOR ', ') AS orders, GROUP_CONCAT(status ORDER BY id SEPARATOR ', ') AS statuses,
         COUNT(*) - 1 AS extra, MIN(created_at) AS f, MAX(created_at) AS l
  FROM orders WHERE channel = 'ordermentum' AND channel_order_number IS NOT NULL GROUP BY channel_order_number HAVING COUNT(*) > 1" \
  "channel_order_number, orders, statuses"

echo; echo "=== 2. Stock reserved or deducted twice (all channels) ==="
check "2a. More than one reservation for an order line (damage)" "extra reservations" "
  SELECT o.number, r.order_line_id, GROUP_CONCAT(r.qty_base ORDER BY r.id SEPARATOR ', ') AS held,
         COUNT(*) - 1 AS extra, MIN(r.created_at) AS f, MAX(r.created_at) AS l
  FROM reservations r JOIN order_lines ol ON ol.id = r.order_line_id JOIN orders o ON o.id = ol.order_id
  GROUP BY o.number, r.order_line_id HAVING COUNT(*) > 1" \
  "number, order_line_id, held"
check "2b. Lines holding more stock than they still need (damage: stock tied up)" "extra base units held" "
  SELECT * FROM (
    SELECT o.number, o.status, p.sku, r.order_line_id, CAST(SUM(r.qty_base) AS SIGNED) AS held,
           IF(o.status IN ('open','picking','partially_dispatched') AND p.is_stock_tracked = 1,
              GREATEST(0, CAST(ol.qty_base AS SIGNED) - CAST(ol.qty_dispatched_base AS SIGNED) - CAST(ol.qty_cancelled_base AS SIGNED)), 0) AS needed,
           CAST(SUM(r.qty_base) AS SIGNED) - IF(o.status IN ('open','picking','partially_dispatched') AND p.is_stock_tracked = 1,
              GREATEST(0, CAST(ol.qty_base AS SIGNED) - CAST(ol.qty_dispatched_base AS SIGNED) - CAST(ol.qty_cancelled_base AS SIGNED)), 0) AS extra,
           MIN(r.created_at) AS f, MAX(r.updated_at) AS l
    FROM reservations r JOIN order_lines ol ON ol.id = r.order_line_id JOIN orders o ON o.id = ol.order_id JOIN products p ON p.id = ol.product_id
    GROUP BY r.order_line_id) x
  WHERE extra > 0" \
  "number, status, sku, order_line_id, held, needed"
check "2c. Same channel line twice on one order (damage)" "extra lines" "
  SELECT o.number, ol.line_ref, COUNT(*) - 1 AS extra, MIN(ol.created_at) AS f, MAX(ol.created_at) AS l
  FROM order_lines ol JOIN orders o ON o.id = ol.order_id WHERE ol.line_ref IS NOT NULL
  GROUP BY o.number, ol.order_id, ol.line_ref HAVING COUNT(*) > 1" \
  "number, line_ref"
# A dispatch movement's idempotency key is disp:{pick_list_lines.id}, which leads back to the order line.
SALES="stock_movements m JOIN pick_list_lines pl ON pl.id = CAST(SUBSTRING(m.idempotency_key, 6) AS UNSIGNED)
  JOIN order_lines ol ON ol.id = pl.order_line_id JOIN orders o ON o.id = ol.order_id JOIN products p ON p.id = m.product_id
  WHERE m.type = 'sale' AND m.idempotency_key LIKE 'disp:%'"
check "2d. Same order line deducted twice from one bin and batch on one pick list (review)" "extra movements" "
  SELECT o.number, p.sku, pl.order_line_id, pl.pick_list_id, GROUP_CONCAT(m.qty ORDER BY m.id SEPARATOR ', ') AS qtys,
         COUNT(*) - 1 AS extra, MIN(m.created_at) AS f, MAX(m.created_at) AS l
  FROM $SALES GROUP BY o.number, p.sku, pl.order_line_id, pl.pick_list_id, m.location_id, m.batch_id HAVING COUNT(*) > 1" \
  "number, sku, order_line_id, pick_list_id, qtys"
check "2e. Ledger deducted more than the line says was dispatched (damage)" "extra base units deducted" "
  SELECT o.number, p.sku, pl.order_line_id, -SUM(m.qty) AS deducted, MAX(ol.qty_dispatched_base) AS dispatched,
         -SUM(m.qty) - CAST(MAX(ol.qty_dispatched_base) AS SIGNED) AS extra, MIN(m.created_at) AS f, MAX(m.created_at) AS l
  FROM $SALES GROUP BY o.number, p.sku, pl.order_line_id HAVING extra > 0" \
  "number, sku, order_line_id, deducted, dispatched"
check "2f. Lines dispatched for more than was ordered (damage)" "extra base units dispatched" "
  SELECT o.number, p.sku, ol.id AS order_line_id, ol.qty_base AS ordered, ol.qty_dispatched_base AS dispatched, ol.qty_cancelled_base AS cancelled,
         CAST(ol.qty_dispatched_base AS SIGNED) - CAST(ol.qty_base AS SIGNED) AS extra, ol.created_at AS f, ol.updated_at AS l
  FROM order_lines ol JOIN orders o ON o.id = ol.order_id JOIN products p ON p.id = ol.product_id
  WHERE ol.qty_dispatched_base > ol.qty_base" \
  "number, sku, order_line_id, ordered, dispatched, cancelled"
check "2g. Dispatched + cancelled is more than ordered, though dispatched alone isn't (review: shipped although an order edit had removed it after picking, or a wrong cancelled count)" "base units counted twice" "
  SELECT o.number, p.sku, ol.id AS order_line_id, ol.qty_base AS ordered, ol.qty_dispatched_base AS dispatched, ol.qty_cancelled_base AS cancelled,
         CAST(ol.qty_dispatched_base AS SIGNED) + CAST(ol.qty_cancelled_base AS SIGNED) - CAST(ol.qty_base AS SIGNED) AS extra,
         ol.created_at AS f, ol.updated_at AS l
  FROM order_lines ol JOIN orders o ON o.id = ol.order_id JOIN products p ON p.id = ol.product_id
  WHERE ol.qty_dispatched_base > 0 AND ol.qty_dispatched_base <= ol.qty_base AND ol.qty_dispatched_base + ol.qty_cancelled_base > ol.qty_base" \
  "number, sku, order_line_id, ordered, dispatched, cancelled"

echo; echo "=== 3. Duplicate purchase suggestions ==="
check "3a. Suppliers with more than one suggested PO right now (damage: approve only one)" "extra POs" "
  SELECT s.name AS supplier, GROUP_CONCAT(po.number ORDER BY po.id SEPARATOR ', ') AS pos, GROUP_CONCAT(po.subtotal ORDER BY po.id SEPARATOR ', ') AS subtotals,
         COUNT(*) - 1 AS extra, MIN(po.created_at) AS f, MAX(po.created_at) AS l
  FROM purchase_orders po JOIN suppliers s ON s.id = po.supplier_id WHERE po.status = 'suggested' GROUP BY po.supplier_id, s.name HAVING COUNT(*) > 1" \
  "supplier, pos, subtotals"
check "3b. More than one scheduler-made PO for a supplier on one day, whatever became of them (review)" "extra POs" "
  SELECT s.name AS supplier, GROUP_CONCAT(po.number ORDER BY po.id SEPARATOR ', ') AS pos, GROUP_CONCAT(po.status ORDER BY po.id SEPARATOR ', ') AS statuses,
         COUNT(*) - 1 AS extra, MIN(po.created_at) AS f, MAX(po.created_at) AS l
  FROM purchase_orders po JOIN suppliers s ON s.id = po.supplier_id WHERE po.created_by IS NULL AND po.legacy_id IS NULL
  GROUP BY po.supplier_id, s.name, DATE(po.created_at + INTERVAL 10 HOUR) HAVING COUNT(*) > 1" \
  "supplier, pos, statuses"
check "3c. POs a later run already cancelled as duplicates (repaired)" "cancelled duplicates" "
  SELECT s.name AS supplier, po.number, 1 AS extra, po.created_at AS f, COALESCE(po.closed_at, po.created_at) AS l
  FROM purchase_orders po JOIN suppliers s ON s.id = po.supplier_id WHERE po.close_reason LIKE 'Duplicate suggested PO%'" \
  "supplier, number"
check "3d. Days purchasing:suggest finished more than once (evidence of double running, not damage; includes runs by hand)" "extra runs" "
  SELECT DATE(created_at + INTERVAL 10 HOUR) AS day, TIMESTAMPDIFF(SECOND, MIN(created_at), MAX(created_at)) AS seconds_apart,
         COUNT(*) - 1 AS extra, MIN(created_at) AS f, MAX(created_at) AS l
  FROM audit_logs WHERE event = 'purchase_orders_suggested' AND JSON_UNQUOTE(JSON_EXTRACT(meta, '\$.source')) = 'command'
  GROUP BY DATE(created_at + INTERVAL 10 HOUR) HAVING COUNT(*) > 1" \
  "day, seconds_apart"

echo; echo "=== 4. Sync attempts (kept 90 days; evidence of double running, not damage) ==="
# created_at is when the call ENDED, to the second; start = created_at - duration_ms. Polls store no duration, so theirs is the end time.
PAIRS="WITH s AS (SELECT id, channel, operation, external_id, success,
    created_at - INTERVAL (CAST(COALESCE(duration_ms, 0) AS SIGNED) * 1000) MICROSECOND AS started FROM sync_attempts),
  w AS (SELECT s.*, LAG(id) OVER (PARTITION BY channel, operation, external_id ORDER BY started, id) AS prev_id,
    LAG(started) OVER (PARTITION BY channel, operation, external_id ORDER BY started, id) AS prev_started FROM s),
  p AS (SELECT w.*, TIMESTAMPDIFF(MICROSECOND, prev_started, started) / 1000000 AS gap FROM w
    WHERE prev_id IS NOT NULL AND TIMESTAMPDIFF(MICROSECOND, prev_started, started) <= 5000000)"
q "4a. Pairs for the same channel, operation and item starting within 5 seconds" "
  $PAIRS SELECT channel, operation, COUNT(*) AS pairs, MIN(prev_started) + INTERVAL 10 HOUR AS first_seen, MAX(started) + INTERVAL 10 HOUR AS last_seen
  FROM p GROUP BY channel, operation ORDER BY pairs DESC;"
q "4a examples: latest 20 per operation" "
  $PAIRS SELECT channel, operation, external_id, prev_id AS first_id, id AS second_id, prev_started + INTERVAL 10 HOUR AS first_start,
    started + INTERVAL 10 HOUR AS second_start, ROUND(gap, 1) AS seconds_apart
  FROM (SELECT p.*, ROW_NUMBER() OVER (PARTITION BY channel, operation ORDER BY started DESC, id DESC) AS rn FROM p) r
  WHERE rn <= 20 ORDER BY channel, operation, started DESC;"
q "4b. Polls per 10-minute slot (1 = normal; 2+ = polled twice, a poll by hand, or more than 100 changed orders)" "
  SELECT polls AS polls_in_slot, COUNT(*) AS slots, MIN(f) + INTERVAL 10 HOUR AS first_seen, MAX(l) + INTERVAL 10 HOUR AS last_seen
  FROM (SELECT COUNT(*) AS polls, MIN(created_at) AS f, MAX(created_at) AS l FROM sync_attempts
        WHERE channel = 'ordermentum' AND operation = 'poll' GROUP BY FLOOR(UNIX_TIMESTAMP(created_at) / 600)) t
  GROUP BY polls ORDER BY polls;"
check "4c. Nights the reconcile checked listings more than once (rate-limited, so the repeats are often minutes apart)" "extra checks" "
  SELECT day, COUNT(*) AS listings, SUM(n - 1) AS extra, MIN(f) AS f, MAX(l) AS l FROM (
    SELECT DATE(created_at + INTERVAL 10 HOUR) AS day, external_id, COUNT(*) AS n, MIN(created_at) AS f, MAX(created_at) AS l
    FROM sync_attempts WHERE channel = 'ordermentum' AND operation = 'check'
    GROUP BY DATE(created_at + INTERVAL 10 HOUR), external_id HAVING COUNT(*) > 1) t GROUP BY day" \
  "day, listings"

echo
if [ "$FAILED" = "1" ]; then echo "=== Finished WITH FAILED QUERIES (search for '!!'). Nothing was written. ==="; exit 1; fi
echo "=== Finished: every query ran. Nothing was written. ==="
