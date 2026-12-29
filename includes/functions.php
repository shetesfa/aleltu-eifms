<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/pos.php';
require_once __DIR__ . '/ethiopian_calendar.php';

// Server timezone: Addis Ababa. The app had no timezone set anywhere,
// so every date/time ran on the host's UTC clock (audit 2026-11-15).
date_default_timezone_set('Africa/Addis_Ababa');

function h(?string $s): string { return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
function e(?string $s): string { return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
// Prefix spreadsheet-formula cells so CSV exports cannot execute as formulas.
function csv_safe_cell(mixed $v): mixed
{
    if (is_string($v) && $v !== '' && preg_match('/^[\s]*[=+\-@\t\r]/', $v)) {
        return "'" . $v;
    }
    return $v;
}
function flash(string $msg, string $type = 'success'): void { $_SESSION['flash'][] = ['msg' => $msg, 'type' => $type]; }
function get_flashes(): array { $f = $_SESSION['flash'] ?? []; unset($_SESSION['flash']); return $f; }

/* ===================== DAIRY (SAD section 5.1) ===================== */

const COW_TERMINAL_STATUSES = ['sold', 'deceased'];

// BR-D01: a cow in a terminal state cannot receive new operational entries.
function cow_is_active(array $cow): bool
{
    return !in_array($cow['lifecycle_status'], COW_TERMINAL_STATUSES, true);
}

function cow_register(array $data): int
{
    // Backend enforcement of §23's cow-source rule — the form in
    // cow_add.php already does this via JS (toggling the `required`
    // attribute based on the source dropdown), but that is trivially
    // bypassed (disabled JS, direct POST) and the brief is explicit
    // elsewhere that frontend-only enforcement of a business rule is not
    // sufficient. Re-validated here so the rule holds regardless of how
    // the request was made:
    //   - born_on_farm -> date_of_birth is required
    //   - purchased    -> acquired_date is required; date_of_birth stays
    //     optional/estimated, never forced (brief: "Do not force unknown
    //     birth dates.")
    if (empty(trim($data['tag_number'] ?? ''))) {
        throw new InvalidArgumentException('Tag number is required.');
    }
    if (empty($data['sex']) || !in_array($data['sex'], ['female', 'male'], true)) {
        throw new InvalidArgumentException('Sex is required.');
    }
    $source = $data['source'] ?? null;
    if ($source === 'born_on_farm' && empty($data['date_of_birth'])) {
        throw new InvalidArgumentException('Date of birth is required for a cow born on the farm.');
    }
    if ($source === 'purchased' && empty($data['acquired_date'])) {
        throw new InvalidArgumentException('Purchase/acquired date is required for a purchased cow.');
    }

    $purchasePrice = isset($data['purchase_price']) ? (float)$data['purchase_price'] : 0.0;
    $stmt = db()->prepare(
        "INSERT INTO dairy_cows (tag_number, name, photo_path, sex, date_of_birth, breed, dam_id, sire_id, cow_group_id, lifecycle_status, acquired_date, source, purchase_price)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'registered', ?, ?, ?)"
    );
    $stmt->execute([
        $data['tag_number'], $data['name'] ?? null ?: null, $data['photo_path'] ?? null ?: null, $data['sex'], $data['date_of_birth'] ?? null ?: null,
        $data['breed'] ?? null ?: null, $data['dam_id'] ?? null ?: null, $data['sire_id'] ?? null ?: null,
        $data['cow_group_id'] ?? null ?: null, $data['acquired_date'] ?? null ?: null, $data['source'] ?? null ?: null,
        $purchasePrice
    ]);
    $id = (int) db()->lastInsertId();

    // If purchased with price > 0 and paid from bank/cash account, record capital purchase expense
    if (($data['source'] ?? '') === 'purchased' && $purchasePrice > 0 && !empty($data['bank_account_id'])) {
        $method = $data['payment_method'] ?? 'bank';
        finance_record_transaction(
            'outflow',
            $purchasePrice,
            'dairy',
            'capital_purchase',
            $data['acquired_date'] ?: date('Y-m-d'),
            "የላም ግዢ ወጪ (Purchase of cow tag #{$data['tag_number']})",
            'dairy_cows',
            $id,
            $id,
            $method,
            (int)$data['bank_account_id']
        );
    }

    log_activity('dairy', 'create', 'dairy_cows', $id, "Registered cow {$data['tag_number']}");
    return $id;
}

// FR-D11 / BR-D01: closes the cow's lifecycle permanently. History preserved, never deleted.
function cow_record_exit(int $cowId, array $data): void
{
    db()->beginTransaction();
    try {
        $stmtCow = db()->prepare("SELECT * FROM dairy_cows WHERE id = ? FOR UPDATE");
        $stmtCow->execute([$cowId]); $cow = $stmtCow->fetch();
        if (!$cow) throw new RuntimeException('Cow not found.');
        if (!cow_is_active($cow)) throw new RuntimeException("Cow is already {$cow['lifecycle_status']} and cannot be exited again (BR-D01).");
        if (!in_array($data['exit_type'] ?? '', ['sale','death'], true)) throw new InvalidArgumentException('Invalid exit type.');
        $stmt = db()->prepare(
            "INSERT INTO dairy_cow_exit_records (cow_id, exit_type, exit_date, cause_of_death, buyer_name, sale_price, notes, recorded_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $cowId, $data['exit_type'], $data['exit_date'], $data['cause_of_death'] ?: null,
            $data['buyer_name'] ?: null, $data['sale_price'] ?: null, $data['notes'] ?: null,
            (function_exists('current_user') && current_user() ? (int)current_user()['id'] : 1),
        ]);

        $newStatus = $data['exit_type'] === 'death' ? 'deceased' : 'sold';
        db()->prepare("UPDATE dairy_cows SET lifecycle_status = ? WHERE id = ?")->execute([$newStatus, $cowId]);

        // Auto-book sale revenue to Finance treasury
        if ($data['exit_type'] === 'sale' && !empty($data['sale_price']) && (float)$data['sale_price'] > 0) {
            $salePrice = round((float)$data['sale_price'], 2);
            $method = $data['payment_method'] ?? 'bank';
            $buyer = $data['buyer_name'] ?: 'Buyer';
            $desc = "የከብት ሽያጭ ገቢ: ላም ታግ #{$cow['tag_number']} ለ {$buyer}";

            if ($method === 'split') {
                $cashPart = round((float)($data['split_cash_amount'] ?? ($salePrice / 2)), 2);
                if (!is_finite($cashPart) || $cashPart < 0 || $cashPart > $salePrice) throw new InvalidArgumentException('Split cash amount must be between 0 and sale price.');
                $bankPart = round($salePrice - $cashPart, 2);
                if ($cashPart > 0) {
                    finance_record_transaction('inflow', $cashPart, 'dairy', 'livestock_sale', date('Y-m-d'), $desc . ' (በጥሬ ገንዘብ)', 'dairy_cow_exit_records', $cowId, null, 'cash', null);
                }
                if ($bankPart > 0) {
                    finance_record_transaction('inflow', $bankPart, 'dairy', 'livestock_sale', date('Y-m-d'), $desc . ' (በኦሮሚያ ባንክ)', 'dairy_cow_exit_records', $cowId, null, 'bank', null);
                }
            } else {
                finance_record_transaction('inflow', $salePrice, 'dairy', 'livestock_sale', date('Y-m-d'), $desc, 'dairy_cow_exit_records', $cowId, null, $method, null);
            }
        }

        db()->commit();
        log_activity('dairy', 'update', 'dairy_cows', $cowId, "Exit recorded ({$data['exit_type']})");
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
}

// FR-D02/FR-D03: opens (or reuses) today's session and rolls up totals automatically.
function milking_open_session(string $date, string $type): int
{
    $stmt = db()->prepare("SELECT id FROM dairy_milking_sessions WHERE session_date = ? AND session_type = ?");
    $stmt->execute([$date, $type]);
    $row = $stmt->fetch();
    if ($row) {
        return (int) $row['id'];
    }
    // Race-safe: concurrent first views must not fatal on the unique
    // (session_date, session_type) key.
    $stmt = db()->prepare("INSERT INTO dairy_milking_sessions (session_date, session_type, recorded_by) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)");
    $stmt->execute([$date, $type, (function_exists('current_user') && current_user() ? (int)current_user()['id'] : 1)]);
    return (int) db()->lastInsertId();
}

function cow_record_breeding(int $cowId, string $method, ?string $sireReference, string $breedingDate, ?string $expectedCalvingDate = null): int
{
    $cow = db()->query("SELECT * FROM dairy_cows WHERE id = " . (int) $cowId)->fetch();
    if (!$cow || !cow_is_active($cow)) {
        throw new RuntimeException("Cow is not active and cannot be bred (BR-D01).");
    }

    if (!$expectedCalvingDate) {
        // Average gestation period for cows is 283 days
        $expectedCalvingDate = date('Y-m-d', strtotime($breedingDate . ' + 283 days'));
    }

    db()->beginTransaction();
    try {
        $stmt = db()->prepare(
            "INSERT INTO dairy_breeding_records (cow_id, method, sire_reference, breeding_date, expected_calving_date, recorded_by)
             VALUES (?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([$cowId, $method, $sireReference, $breedingDate, $expectedCalvingDate, (function_exists('current_user') && current_user() ? (int)current_user()['id'] : 1)]);
        $id = (int) db()->lastInsertId();

        // Update mother's status to 'pregnant'
        db()->prepare("UPDATE dairy_cows SET lifecycle_status = 'pregnant' WHERE id = ?")->execute([$cowId]);

        db()->commit();
        log_activity('dairy', 'create', 'dairy_breeding_records', $id, "Recorded breeding for cow ID {$cowId}");
        return $id;
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
}

function cow_record_calving(?int $breedingRecordId, int $damId, string $calvingDate, string $outcome, ?string $notes = null, ?array $calfData = null): int
{
    $cow = db()->query("SELECT * FROM dairy_cows WHERE id = " . (int) $damId)->fetch();
    if (!$cow || !cow_is_active($cow)) {
        throw new RuntimeException("Dam is not active and cannot record calving (BR-D01).");
    }

    $bId = ($breedingRecordId && $breedingRecordId > 0) ? $breedingRecordId : null;

    db()->beginTransaction();
    try {
        $calfId = null;
        if (in_array($outcome, ['live_birth', 'single_live', 'twins_live'], true) && !empty($calfData['tag_number'])) {
            // Register the calf automatically
            $stmt = db()->prepare(
                "INSERT INTO dairy_cows (tag_number, name, sex, date_of_birth, breed, dam_id, lifecycle_status, source)
                 VALUES (?, ?, ?, ?, ?, ?, 'calf', 'born_on_farm')"
            );
            $stmt->execute([
                $calfData['tag_number'],
                $calfData['name'] ?? null ?: null,
                $calfData['sex'] ?? 'female',
                $calvingDate,
                $calfData['breed'] ?? $cow['breed'] ?? null ?: null,
                $damId
            ]);
            $calfId = (int) db()->lastInsertId();
            log_activity('dairy', 'create', 'dairy_cows', $calfId, "Registered calf {$calfData['tag_number']} from cow ID {$damId}");
        }

        $stmt = db()->prepare(
            "INSERT INTO dairy_calving_records (breeding_record_id, dam_id, calf_id, calving_date, outcome, notes)
             VALUES (?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([$bId, $damId, $calfId, $calvingDate, $outcome, $notes]);
        $calvingId = (int) db()->lastInsertId();

        // Reset mother's status back to milking
        db()->prepare("UPDATE dairy_cows SET lifecycle_status = 'milking' WHERE id = ?")->execute([$damId]);

        db()->commit();
        log_activity('dairy', 'create', 'dairy_calving_records', $calvingId, "Recorded calving for dam ID {$damId}");
        return $calvingId;
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
}


function milking_record_yield(int $sessionId, int $cowId, float $liters, string $observation = ''): void
{
    if ($liters <= 0) {
        throw new InvalidArgumentException('Milk yield must be greater than zero.');
    }
    $ownsTx = false;
    if (!db()->inTransaction()) { db()->beginTransaction(); $ownsTx = true; }
    try {
        $sess = db()->prepare("SELECT id, closed_at FROM dairy_milking_sessions WHERE id = ? FOR UPDATE");
        $sess->execute([$sessionId]);
        $session = $sess->fetch();
        if (!$session) throw new RuntimeException('Milking session not found.');
        if (!empty($session['closed_at'])) {
            throw new RuntimeException('This milking session is already closed; yields can no longer be recorded or changed.');
        }
        $cow = db()->query("SELECT * FROM dairy_cows WHERE id = " . (int) $cowId)->fetch();
        if (!$cow || !cow_is_active($cow)) {
            throw new RuntimeException("Cow " . ($cow['tag_number'] ?? $cowId) . " is " . ($cow['lifecycle_status'] ?? 'unknown') . " and cannot be milked (BR-D01).");
        }
        $userId = (function_exists('current_user') && current_user()) ? (int)current_user()['id'] : 1;
        $stmt = db()->prepare(
            "INSERT INTO dairy_milk_yield_entries (milking_session_id, cow_id, yield_liters, observation, flagged_abnormal, recorded_by)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE yield_liters = VALUES(yield_liters), observation = VALUES(observation), flagged_abnormal = VALUES(flagged_abnormal)"
        );
        $stmt->execute([$sessionId, $cowId, $liters, $observation ?: null, $observation ? 1 : 0, $userId]);
        if ($ownsTx && db()->inTransaction()) db()->commit();
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) db()->rollBack();
        throw $e;
    }
    log_activity('dairy', 'create', 'dairy_milk_yield_entries', $cowId, "Milk yield {$liters}L recorded");
}

function milking_session_total(int $sessionId): float
{
    return (float) db()->query("SELECT COALESCE(SUM(yield_liters),0) FROM dairy_milk_yield_entries WHERE milking_session_id = " . (int) $sessionId)->fetchColumn();
}

/**
 * Closes the session and pushes the aggregated total into the Milk
 * warehouse as one Receiving transaction (SAD section 2.1 step 3).
 * Dairy never touches wh_stock_batches directly — only through stock_receive().
 */
function milking_close_and_transfer(int $sessionId, int $warehouseId, int $milkItemId, float $calfLiters = 0.0, float $otherLiters = 0.0, string $notes = ''): void
{
    if ($calfLiters < 0 || $otherLiters < 0) {
        throw new InvalidArgumentException('Milk allocations cannot be negative.');
    }
    // Raw milk is always the MILK-RAW catalog item in its resolved (milk) store;
    // never a guessed item id / warehouse passed by the caller.
    $rawMilkItemId = (int)(db()->query("SELECT id FROM wh_stock_items WHERE sku = 'MILK-RAW' LIMIT 1")->fetchColumn() ?: 0);
    if (!$rawMilkItemId) {
        throw new RuntimeException('Raw milk stock item (MILK-RAW) is not configured.');
    }
    $warehouseId = resolve_warehouse_for_item($rawMilkItemId);
    db()->beginTransaction();
    try {
    $sessionStmt = db()->prepare("SELECT * FROM dairy_milking_sessions WHERE id = ? FOR UPDATE");
    $sessionStmt->execute([$sessionId]);
    $session = $sessionStmt->fetch();
    if (!$session) throw new RuntimeException('Milking session not found.');
    // No FOR UPDATE here: locking a not-yet-existing transfer row takes a
    // gap lock that stalls concurrent closes (Dec 28 timeout). The session
    // row lock above + unique key on milking_session_id already serialize.
    $existing = db()->prepare("SELECT id FROM dairy_milk_transfers WHERE milking_session_id = ?");
    $existing->execute([$sessionId]);
    if ($existing->fetchColumn()) {
        db()->commit();
        return; // idempotent re-close (including net-zero closes)
    }
    if (!empty($session['closed_at'])) {
        throw new RuntimeException('This historic session is already closed without a linked transfer. Use the approved reconciliation process; do not repost stock.');
    }
    $grossTotal = milking_session_total($sessionId);
    $sessionType = $session['session_type'] ?? 'milking';
    $sessionDate = $session['session_date'] ?? date('Y-m-d');
    if (($calfLiters + $otherLiters) > $grossTotal + 0.0001) {
        throw new InvalidArgumentException('Calf and other allocations cannot exceed gross milk yield.');
    }
    $netTransfer = max(0.0, $grossTotal - $calfLiters - $otherLiters);
    $userId = (function_exists('current_user') && current_user()) ? (int) current_user()['id'] : (int)$session['recorded_by'];

    db()->prepare("UPDATE dairy_milking_sessions SET closed_at = NOW(), calf_liters = ?, other_liters = ?, notes = ? WHERE id = ?")
        ->execute([$calfLiters, $otherLiters, $notes ?: null, $sessionId]);

    if ($netTransfer > 0) {
        $stockBatchId = stock_receive($warehouseId, $rawMilkItemId, $netTransfer, 'dairy', null, 'milking_session_' . $sessionId, 0.0);
        db()->prepare("INSERT INTO dairy_milk_transfers (milking_session_id, warehouse_id, stock_item_id, quantity_liters, stock_batch_id, transferred_by) VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([$sessionId, $warehouseId, $rawMilkItemId, $netTransfer, $stockBatchId, $userId]);
        $dispatchCode = 'MILK-' . $sessionId . '-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $desc = "Daily Milking ({$sessionType} session, {$sessionDate}): Gross {$grossTotal}L, Calf Consumed {$calfLiters}L, Net to Store {$netTransfer}L";
        db()->prepare(
            "INSERT INTO wh_store_receiving
             (dispatch_code, source_type, source_reference, warehouse_id, stock_item_id, sent_quantity, received_quantity, status, sent_by, received_by, received_at)
             VALUES (?, 'dairy', ?, ?, ?, ?, ?, 'stored', ?, ?, NOW())"
        )->execute([$dispatchCode, $desc, $warehouseId, $rawMilkItemId, $netTransfer, $netTransfer, $userId, $userId]);
    } else {
        // Net-zero close still records the transfer row (qty 0, no batch) so a
        // second close is a harmless no-op instead of an error / repost risk.
        db()->prepare("INSERT INTO dairy_milk_transfers (milking_session_id, warehouse_id, stock_item_id, quantity_liters, stock_batch_id, transferred_by) VALUES (?, ?, ?, 0, NULL, ?)")
            ->execute([$sessionId, $warehouseId, $rawMilkItemId, $userId]);
    }

    db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        throw $e;
    }
    // Notify after commit: never hold the session-row lock across it.
    if ($netTransfer > 0) {
        notify_targeted(
            'warehouse',
            "Daily milk yield from Dairy ({$netTransfer} Liters net of {$grossTotal}L gross, {$sessionType} session) added to Warehouse inventory.",
            'high', null, 8, null, BASE_URL . '/modules/warehouse/stock.php'
        );
    }
}

function milking_day_totals(string $date): array
{
    $rows = db()->prepare(
        "SELECT s.session_type, s.id AS session_id, s.closed_at,
                COALESCE(SUM(e.yield_liters), 0) AS total
         FROM dairy_milking_sessions s
         LEFT JOIN dairy_milk_yield_entries e ON e.milking_session_id = s.id
         WHERE s.session_date = ?
         GROUP BY s.id, s.session_type, s.closed_at"
    );
    $rows->execute([$date]);
    $rows = $rows->fetchAll();

    $result = [
        'morning' => ['session_id' => null, 'total' => 0.0, 'closed' => false],
        'evening' => ['session_id' => null, 'total' => 0.0, 'closed' => false],
    ];
    foreach ($rows as $r) {
        $result[$r['session_type']] = [
            'session_id' => (int) $r['session_id'],
            'total' => (float) $r['total'],
            'closed' => (bool) $r['closed_at'],
        ];
    }
    $result['combined'] = $result['morning']['total'] + $result['evening']['total'];
    return $result;
}

// One row per day with a recorded session, for the history list under the calendar.
function milking_recent_days(int $limit = 30): array
{
    $stmt = db()->prepare(
        "SELECT session_date,
                SUM(CASE WHEN session_type = 'morning' THEN daily_total ELSE 0 END) AS morning_total,
                SUM(CASE WHEN session_type = 'evening' THEN daily_total ELSE 0 END) AS evening_total
         FROM (
            SELECT s.session_date, s.session_type, COALESCE(SUM(e.yield_liters), 0) AS daily_total
            FROM dairy_milking_sessions s
            LEFT JOIN dairy_milk_yield_entries e ON e.milking_session_id = s.id
            GROUP BY s.id
         ) x
         GROUP BY session_date
         ORDER BY session_date DESC
         LIMIT ?"
    );
    $stmt->bindValue(1, $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

// Which days in a given month have at least one milking entry — used to mark
// the calendar grid so the user can see productive days at a glance.
function milking_month_marked_days(int $year, int $month): array
{
    $stmt = db()->prepare(
        "SELECT DISTINCT DAY(s.session_date) AS d
         FROM dairy_milking_sessions s
         JOIN dairy_milk_yield_entries e ON e.milking_session_id = s.id
         WHERE YEAR(s.session_date) = ? AND MONTH(s.session_date) = ?"
    );
    $stmt->execute([$year, $month]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/* ===================== WAREHOUSE (SAD section 5.5) =====================
 * Warehouse is the single choke point for everything physical (SAD 10.1) —
 * every module calls stock_receive()/stock_issue(), never writes to
 * wh_stock_batches directly. This is what makes Current Stock trustworthy. */

function warehouse_sync_item_total(int $stockItemId): void
{
    // No quantity_on_hand > 0 filter: negative/zero batches must net into the
    // item total, otherwise the catalog total overstates physical stock.
    db()->prepare("
        UPDATE wh_stock_items
        SET quantity_on_hand = COALESCE((
            SELECT SUM(quantity_on_hand) FROM wh_stock_batches WHERE stock_item_id = ?
        ), 0)
        WHERE id = ?
    ")->execute([$stockItemId, $stockItemId]);
}

function stock_current(int $warehouseId, int $stockItemId): float
{
    $stmt = db()->prepare("SELECT COALESCE(SUM(quantity_on_hand), 0) FROM wh_stock_batches WHERE warehouse_id = ? AND stock_item_id = ?");
    $stmt->execute([$warehouseId, $stockItemId]);
    return (float) $stmt->fetchColumn();
}

// Quantity that a normal FIFO issue may actually take: positive batches only,
// expired batches excluded unless $allowExpired (adjustment write-off).
function stock_available_for_issue(int $warehouseId, int $stockItemId, bool $allowExpired = false): float
{
    $sql = "SELECT COALESCE(SUM(quantity_on_hand), 0) FROM wh_stock_batches
            WHERE warehouse_id = ? AND stock_item_id = ? AND quantity_on_hand > 0";
    if (!$allowExpired) {
        $sql .= " AND (expiry_date IS NULL OR expiry_date >= CURDATE())";
    }
    $stmt = db()->prepare($sql);
    $stmt->execute([$warehouseId, $stockItemId]);
    return (float) $stmt->fetchColumn();
}

function stock_receive(int $warehouseId, int $stockItemId, float $quantity, string $sourceType, ?string $expiryDate = null, string $batchSource = 'internal', float $unitCost = 0.0, ?string $movementType = null, ?string $referenceType = null, ?int $referenceId = null, ?string $notes = null): int
{
    if ($quantity < 0.01) {
        throw new InvalidArgumentException('Receipt quantity must be at least 0.01.');
    }
    if ($unitCost < 0) {
        throw new InvalidArgumentException('Unit cost cannot be negative.');
    }
    $ownsTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $ownsTx = true;
    }
    try {
        $partitionCode = db()->query("SELECT partition_code FROM wh_stock_items WHERE id = " . (int)$stockItemId)->fetchColumn() ?: 'finished_products';
        $batchNo = 'BAT-' . strtoupper(substr($partitionCode, 0, 3)) . '-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));

        $stmt = db()->prepare(
            "INSERT INTO wh_stock_batches (warehouse_id, partition_code, stock_item_id, batch_number, quantity_on_hand, unit_cost, received_date, expiry_date, source)
             VALUES (?, ?, ?, ?, ?, ?, CURDATE(), ?, ?)"
        );
        $stmt->execute([$warehouseId, $partitionCode, $stockItemId, $batchNo, $quantity, (float)$unitCost, $expiryDate, $batchSource]);
        $batchId = (int) db()->lastInsertId();

        $userId = (function_exists('current_user') && current_user()) ? (int)current_user()['id'] : 1;
        $stmt = db()->prepare(
            "INSERT INTO wh_stock_receipts (warehouse_id, stock_item_id, stock_batch_id, quantity, source_type, received_by, received_at)
             VALUES (?, ?, ?, ?, ?, ?, NOW())"
        );
        $stmt->execute([$warehouseId, $stockItemId, $batchId, $quantity, $sourceType, $userId]);
        $receiptId = (int) db()->lastInsertId();

        $movStmt = db()->prepare(
            "INSERT INTO wh_stock_movements (stock_item_id, warehouse_id, stock_batch_id, movement_type, quantity, unit_cost, reference_type, reference_id, notes, created_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())"
        );
        $movStmt->execute([
            $stockItemId, $warehouseId, $batchId, $movementType ?: 'receive', $quantity, $unitCost,
            $referenceType ?: 'wh_stock_receipts', $referenceId ?: $receiptId,
            $notes ?: "Received {$quantity} from {$sourceType}", $userId
        ]);

        warehouse_sync_item_total($stockItemId);

        if ($ownsTx && db()->inTransaction()) {
            db()->commit();
        }
        if ($ownsTx) {
            // Replenishment resets the low-stock latch (best effort). Only
            // when we own the tx: nested callers (milk/egg/fish transfer)
            // must not hold their row locks across notify/audit writes.
            try { check_minimum_stock($warehouseId, $stockItemId); } catch (Throwable) {}
            log_activity('warehouse', 'create', 'wh_stock_receipts', $batchId, "Received {$quantity} @ unit_cost {$unitCost} ETB into warehouse {$warehouseId} partition {$partitionCode}");
        }
        return $batchId;
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

function store_issue_stock(int $warehouseId, int $stockItemId, float $quantity, string $destinationType, ?string $referenceType = null, ?int $referenceId = null, bool $allowExpired = false, ?string $movementType = null, ?string $notes = null): array
{
    $quantity = round($quantity,2);
    if ($quantity < 0.01) {
        throw new InvalidArgumentException('Issue quantity must be at least 0.01.');
    }

    $ownsTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $ownsTx = true;
    }
    try {
        // Lock candidate FIFO batches (FEFO). Expired batches are not issuable
        // in normal flow; only an approved adjustment write-off may take them.
        $expiryClause = $allowExpired ? '' : 'AND (expiry_date IS NULL OR expiry_date >= CURDATE())';
        $stmt = db()->prepare(
            "SELECT id, quantity_on_hand, COALESCE(unit_cost, 0.0) AS unit_cost
             FROM wh_stock_batches
             WHERE stock_item_id = ? AND warehouse_id = ? AND quantity_on_hand > 0 {$expiryClause}
             ORDER BY (expiry_date IS NULL), expiry_date ASC, received_date ASC, id ASC
             FOR UPDATE"
        );
        $stmt->execute([$stockItemId, $warehouseId]);
        $batches = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $available = 0.0;
        foreach ($batches as $b) {
            $available += (float) $b['quantity_on_hand'];
        }

        if ($available < $quantity - 0.0001) {
            throw new RuntimeException("Cannot issue {$quantity}; only {$available} available in warehouse {$warehouseId} (BR-W02).");
        }

        $remaining = $quantity;
        $totalCostConsumed = 0.0;
        $takes = []; // [batch_id, qty, unit_cost] per batch touched
        foreach ($batches as $b) {
            if ($remaining <= 0.00001) break;
            $batchQty = (float) $b['quantity_on_hand'];
            $take = min($remaining, $batchQty);
            $batchCost = (float) $b['unit_cost'];

            db()->prepare("UPDATE wh_stock_batches SET quantity_on_hand = quantity_on_hand - ? WHERE id = ?")
                ->execute([$take, $b['id']]);

            $takes[] = [(int)$b['id'], $take, $batchCost];
            $totalCostConsumed += ($take * $batchCost);
            $remaining -= $take;
        }

        $weightedUnitCost = $quantity > 0 ? round($totalCostConsumed / $quantity, 4) : 0.0;
        $userId = (function_exists('current_user') && current_user()) ? (int)current_user()['id'] : 1;
        $lastBatchId = $takes ? $takes[count($takes) - 1][0] : null;

        // Issue log carries the true weighted cost so department costing never
        // has to guess from whichever batch happened to be touched last.
        $issueStmt = db()->prepare(
            "INSERT INTO wh_stock_issues (warehouse_id, stock_item_id, stock_batch_id, quantity, destination_type, issued_by, issued_at, unit_cost, total_cost)
             VALUES (?, ?, ?, ?, ?, ?, NOW(), ?, ?)"
        );
        $issueStmt->execute([$warehouseId, $stockItemId, $lastBatchId, $quantity, $destinationType, $userId, $weightedUnitCost, round($totalCostConsumed, 2)]);
        $issueId = (int) db()->lastInsertId();

        // One movement per batch touched, each at that batch's own cost.
        $movementIds = [];
        $movStmt = db()->prepare(
            "INSERT INTO wh_stock_movements (stock_item_id, warehouse_id, stock_batch_id, movement_type, quantity, unit_cost, reference_type, reference_id, notes, created_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())"
        );
        foreach ($takes as [$batchId, $take, $batchCost]) {
            $movStmt->execute([
                $stockItemId, $warehouseId, $batchId, $movementType ?: 'issue', -$take, $batchCost,
                $referenceType ?: 'store_issue', $referenceId ?: $issueId,
                $notes ?: "Issued {$quantity} to {$destinationType}", $userId
            ]);
            $movementIds[] = (int) db()->lastInsertId();
        }

        warehouse_sync_item_total($stockItemId);

        if ($ownsTx && db()->inTransaction()) {
            db()->commit();
        }

        try { check_minimum_stock($warehouseId, $stockItemId); } catch (Throwable) {}
        log_activity('warehouse', 'create', 'wh_stock_issues', $issueId, "Issued {$quantity} from warehouse {$warehouseId} (@ {$weightedUnitCost} ETB)");

        return [
            'issue_id' => $issueId,
            'movement_id' => $movementIds ? $movementIds[0] : null,
            'movement_ids' => $movementIds,
            'batch_ids' => array_column($takes, 0),
            'weighted_unit_cost' => $weightedUnitCost,
            'total_cost' => round($totalCostConsumed, 2),
            'quantity' => $quantity,
        ];
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

function stock_issue(int $warehouseId, int $stockItemId, float $quantity, string $destinationType): void
{
    store_issue_stock($warehouseId, $stockItemId, $quantity, $destinationType);
}

// BR-W03: fires once per breach, resets once replenished.
function check_minimum_stock(int $warehouseId, int $stockItemId): void
{
    $stmt = db()->prepare("SELECT * FROM wh_minimum_stock_rules WHERE warehouse_id = ? AND stock_item_id = ?");
    $stmt->execute([$warehouseId, $stockItemId]);
    $rule = $stmt->fetch();
    if (!$rule) return;

    $current = stock_current($warehouseId, $stockItemId);
    $breached = $current < (float) $rule['minimum_threshold'];

    if ($breached && !$rule['last_alert_sent_at']) {
        db()->prepare("UPDATE wh_minimum_stock_rules SET last_alert_sent_at = NOW() WHERE id = ?")->execute([$rule['id']]);
        $itemName = db()->query("SELECT name FROM wh_stock_items WHERE id = " . (int) $stockItemId)->fetchColumn();
        db()->prepare("INSERT INTO notifications (module, priority, message) VALUES ('warehouse', 'medium', ?)")
            ->execute(["Low stock: {$itemName} below minimum threshold."]);
    } elseif (!$breached && $rule['last_alert_sent_at']) {
        db()->prepare("UPDATE wh_minimum_stock_rules SET last_alert_sent_at = NULL WHERE id = ?")->execute([$rule['id']]);
    }
}

/* ===================== POULTRY (SAD section 5.2) ===================== */

// BR-P01: live population, recalculated from cumulative counters.
function flock_live_population(int $flockId): int
{
    $flock = db()->query("SELECT * FROM poultry_flocks WHERE id = " . (int)$flockId)->fetch();
    return (int) $flock['initial_population'] - (int) $flock['cumulative_mortality']
        - (int) $flock['cumulative_culled_sold'] + (int) $flock['cumulative_transfers_in'];
}

function poultry_record_mortality(int $flockId, string $date, int $count, string $cause): void
{
    if ($count <= 0) {
        throw new InvalidArgumentException('Mortality count must be positive.');
    }

    db()->beginTransaction();
    try {
        // Lock the flock row before computing live population (same
        // rationale as the other fixes in this pass): reading live
        // population outside a lock lets two concurrent mortality entries
        // both pass the "count <= live population" check against the same
        // stale figure and together record more deaths than birds that
        // existed — the exact outcome §25 says must never happen.
        $flock = db()->prepare("SELECT * FROM poultry_flocks WHERE id = ? FOR UPDATE");
        $flock->execute([$flockId]);
        $flock = $flock->fetch();
        if (!$flock) {
            throw new RuntimeException('Flock not found.');
        }
        $live = (int) $flock['initial_population'] - (int) $flock['cumulative_mortality']
            - (int) $flock['cumulative_culled_sold'] + (int) $flock['cumulative_transfers_in'];
        if ($count > $live) {
            throw new RuntimeException("Cannot record {$count} mortality — only {$live} live birds in this flock.");
        }

        db()->prepare("INSERT INTO poultry_mortality_logs (flock_id, log_date, count, cause_code, recorded_by) VALUES (?, ?, ?, ?, ?)")
            ->execute([$flockId, $date, $count, $cause, (function_exists('current_user') && current_user() ? (int)current_user()['id'] : 1)]);
        db()->prepare("UPDATE poultry_flocks SET cumulative_mortality = cumulative_mortality + ?, current_count = GREATEST(0, initial_population - (cumulative_mortality + ?) - cumulative_culled_sold + cumulative_transfers_in) WHERE id = ?")
            ->execute([$count, $count, $flockId]);
        db()->commit();
        log_activity('poultry', 'create', 'poultry_mortality_logs', $flockId, "{$count} mortality logged ({$cause})");
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
}

// Creates a physical house/coop that flocks are later stocked into.
function poultry_house_create(string $name, int $capacity): int
{
    if ($capacity <= 0) {
        throw new InvalidArgumentException('Capacity must be greater than zero.');
    }
    $stmt = db()->prepare("INSERT INTO poultry_houses (name, capacity, quarantined) VALUES (?, ?, 0)");
    $stmt->execute([$name, $capacity]);
    $id = (int) db()->lastInsertId();
    log_activity('poultry', 'create', 'poultry_houses', $id, "House '{$name}' created (capacity {$capacity})");
    return $id;
}

// Stocks a new flock into a house. Refuses to overfill the house (BR-P style guard).
function poultry_flock_create(int $houseId, string $breed, string $stockingDate, int $initialPopulation): int
{
    if ($initialPopulation <= 0) {
        throw new InvalidArgumentException('Initial population must be greater than zero.');
    }
    $house = db()->query("SELECT * FROM poultry_houses WHERE id = " . (int) $houseId)->fetch();
    if (!$house) {
        throw new RuntimeException('House not found.');
    }

    $existing = db()->prepare(
        "SELECT COALESCE(SUM(initial_population - cumulative_mortality - cumulative_culled_sold + cumulative_transfers_in), 0)
         FROM poultry_flocks WHERE poultry_house_id = ? AND status = 'active'"
    );
    $existing->execute([$houseId]);
    $currentBirds = (int) $existing->fetchColumn();

    if ($currentBirds + $initialPopulation > (int) $house['capacity']) {
        throw new RuntimeException("House capacity is {$house['capacity']}; it already holds {$currentBirds} birds.");
    }

    $stmt = db()->prepare(
        "INSERT INTO poultry_flocks (poultry_house_id, breed, stocking_date, initial_population, current_count, status)
         VALUES (?, ?, ?, ?, ?, 'active')"
    );
    $stmt->execute([$houseId, $breed, $stockingDate, $initialPopulation, $initialPopulation]);
    $id = (int) db()->lastInsertId();
    log_activity('poultry', 'create', 'poultry_flocks', $id, "Flock stocked: {$breed}, {$initialPopulation} birds into house #{$houseId}");
    return $id;
}

// Records one egg-collection round for a flock (BR-P02 style: whole/cracked/broken).
function poultry_egg_collection_record(int $flockId, string $date, int $round, int $whole, int $cracked, int $broken): int
{
    if ($whole < 0 || $cracked < 0 || $broken < 0) {
        throw new InvalidArgumentException('Egg counts cannot be negative.');
    }
    if ($round < 1 || $round > 10 || $date > date('Y-m-d')) throw new InvalidArgumentException('Invalid egg round or future date.');
    $dup = db()->prepare("SELECT id FROM poultry_egg_collections WHERE flock_id=? AND collection_date=? AND round_no=?");
    $dup->execute([$flockId,$date,$round]);
    if ($dup->fetch()) throw new RuntimeException('Egg collection already recorded for this flock, date and round.');
    $userId = (function_exists('current_user') && current_user()) ? (int)(function_exists('current_user') && current_user() ? (int)current_user()['id'] : 1) : 1;
    $stmt = db()->prepare(
        "INSERT INTO poultry_egg_collections (flock_id, collection_date, round_no, whole_count, cracked_count, broken_count, recorded_by)
         VALUES (?, ?, ?, ?, ?, ?, ?)"
    );
    $stmt->execute([$flockId, $date, $round, $whole, $cracked, $broken, $userId]);
    $id = (int) db()->lastInsertId();
    log_activity('poultry', 'create', 'poultry_egg_collections', $id, "Egg round #{$round} logged: {$whole} whole, {$cracked} cracked, {$broken} broken");

    // Note: Daily aggregated transfer to warehouse is handled via poultry_daily_egg_transfer() (Option B, matching Dairy flow)

    return $id;
}


/**
 * BR-P02 (Option B): Daily aggregated egg transfer to warehouse.
 * Collects eggs during the day, then transfers total good/whole eggs to Warehouse in one batch.
 */
function poultry_daily_egg_status(string $date): array
{
    $row = db()->prepare(
        "SELECT 
            COALESCE(SUM(whole_count), 0) AS total_whole,
            COALESCE(SUM(CASE WHEN transferred_at IS NULL THEN whole_count ELSE 0 END), 0) AS pending_whole,
            COALESCE(SUM(CASE WHEN transferred_at IS NOT NULL THEN whole_count ELSE 0 END), 0) AS transferred_whole,
            COALESCE(SUM(cracked_count), 0) AS total_cracked,
            COALESCE(SUM(broken_count), 0) AS total_broken,
            COUNT(id) AS rounds_count
         FROM poultry_egg_collections 
         WHERE collection_date = ?"
    );
    $row->execute([$date]);
    $res = $row->fetch(PDO::FETCH_ASSOC);

    $totalWhole = (int)($res['total_whole'] ?? 0);
    $pendingWhole = (int)($res['pending_whole'] ?? 0);
    $transferredWhole = (int)($res['transferred_whole'] ?? 0);

    return [
        'total_whole'          => $totalWhole,
        'pending_whole'        => $pendingWhole,
        'transferred_whole'    => $transferredWhole,
        'total_cracked'        => (int)($res['total_cracked'] ?? 0),
        'total_broken'         => (int)($res['total_broken'] ?? 0),
        'rounds_count'         => (int)($res['rounds_count'] ?? 0),
        'is_fully_transferred' => ($totalWhole > 0 && $pendingWhole === 0)
    ];
}

function poultry_daily_egg_transfer(string $date, int $warehouseId = 1, string $notes = ''): array
{
    $eggItem = db()->query("SELECT id FROM wh_stock_items WHERE sku = 'EGG-TABLE-01' LIMIT 1")->fetch();
    if (!$eggItem) {
        // Never guess (old fallback credited eggs to item id 2 = Layer Mash).
        throw new RuntimeException('Egg stock item (EGG-TABLE-01) is not configured. Run sql/020_fix_dec28_flow_bugs.sql first.');
    }
    $eggItemId = (int)$eggItem['id'];
    // Server-resolved Egg Store; any warehouse posted by the caller is ignored.
    $warehouseId = resolve_warehouse_for_item($eggItemId);
    $userId = (function_exists('current_user') && current_user()) ? (int)current_user()['id'] : 1;

    $ownsTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $ownsTx = true;
    }
    try {
        // Lock pending egg rows for this date inside the transaction to prevent double-click double-counting
        $lockStmt = db()->prepare(
            "SELECT id, whole_count FROM poultry_egg_collections
             WHERE collection_date = ? AND transferred_at IS NULL FOR UPDATE"
        );
        $lockStmt->execute([$date]);
        $pendingRows = $lockStmt->fetchAll();

        $pendingWhole = 0;
        foreach ($pendingRows as $pr) {
            $pendingWhole += (int)$pr['whole_count'];
        }
        $roundsCount = count($pendingRows);

        if ($pendingWhole <= 0) {
            throw new RuntimeException(
                current_locale() === 'am'
                    ? 'ወደ መጋዘን የሚላክ ያልተላለፈ ጤናማ ዕንቁላል የለም (ወይም አስቀድሞ ተላልፏል)።'
                    : 'No pending whole eggs found to transfer for this date (or already transferred).'
            );
        }

        // 1. Receive into warehouse stock batch and sync total
        stock_receive($warehouseId, $eggItemId, (float)$pendingWhole, 'poultry', null, 'egg_daily_transfer_' . str_replace('-', '', $date), 0.0);

        // 2. Insert store receiving tracking entry
        $dispatchCode = 'EGG-DAY-' . date('Ymd', strtotime($date)) . '-' . strtoupper(bin2hex(random_bytes(3)));
        $desc = "Daily Eggs Transfer ({$date}): {$pendingWhole} whole eggs across {$roundsCount} rounds" . ($notes ? " - {$notes}" : "");
        $stmt = db()->prepare(
            "INSERT INTO wh_store_receiving
             (dispatch_code, source_type, source_reference, warehouse_id, stock_item_id, sent_quantity, received_quantity, status, sent_by, received_by, received_at)
             VALUES (?, 'poultry', ?, ?, ?, ?, ?, 'stored', ?, ?, NOW())"
        );
        $stmt->execute([
            $dispatchCode,
            $desc,
            $warehouseId,
            $eggItemId,
            $pendingWhole,
            $pendingWhole,
            $userId,
            $userId
        ]);

        // 3. Mark ONLY the locked collection rows as transferred (a round
        // recorded concurrently after the lock must stay pending).
        $lockedIds = array_map(fn($r) => (int)$r['id'], $pendingRows);
        $in = implode(',', array_fill(0, count($lockedIds), '?'));
        db()->prepare("UPDATE poultry_egg_collections SET transferred_at = NOW() WHERE id IN ({$in}) AND transferred_at IS NULL")
            ->execute($lockedIds);

        if ($ownsTx && db()->inTransaction()) {
            db()->commit();
        }

        notify_targeted(
            'warehouse',
            "Daily egg yield from Poultry ({$pendingWhole} whole eggs for {$date}) added to Warehouse inventory.",
            'high', null, 8, null, BASE_URL . '/modules/warehouse/stock.php'
        );

        log_activity('poultry', 'transfer_to_store', 'poultry_egg_collections', 0, "Transferred {$pendingWhole} eggs to Warehouse #{$warehouseId} ({$dispatchCode})");

        return [
            'total_whole'   => $pendingWhole,
            'rounds_count'  => $roundsCount,
            'dispatch_code' => $dispatchCode
        ];
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

/* ===================== EMPLOYEE MANAGEMENT (SAD section 5.8) ===================== */

// Strict Y-m-d date check (rejects 2026-02-31, 28/12/2026, etc.).
function hr_valid_date(string $date): bool
{
    $dt = DateTimeImmutable::createFromFormat('Y-m-d', $date);
    return $dt !== false && $dt->format('Y-m-d') === $date;
}

function employee_register(array $data): int
{
    $am = current_locale() === 'am';
    $fullName = trim((string)($data['full_name'] ?? ''));
    if ($fullName === '') {
        throw new InvalidArgumentException($am ? 'የሰራተኛው ሙሉ ስም የግዴታ ነው።' : 'Employee full name is required.');
    }

    $salary = null;
    if (isset($data['base_salary']) && $data['base_salary'] !== '' && $data['base_salary'] !== null) {
        if (!is_numeric($data['base_salary']) || (float)$data['base_salary'] < 0) {
            throw new InvalidArgumentException($am ? 'መሰረታዊ ደመወዝ ከዜሮ ያነሰ ሊሆን አይችልም።' : 'Base salary cannot be negative.');
        }
        $salary = (float)$data['base_salary'];
    }

    $hireDate = !empty($data['hire_date']) ? trim((string)$data['hire_date']) : null;
    if ($hireDate !== null && (!hr_valid_date($hireDate) || $hireDate > date('Y-m-d'))) {
        throw new InvalidArgumentException($am ? 'የቅጥር ቀን ትክክለኛ እና ወደፊት ያልሆነ መሆን አለበት።' : 'Hire date must be a valid date and not in the future.');
    }

    // Employment types offered by modules/employees/add.php; the Amharic
    // permanent labels are normalised so pension checks stay consistent.
    $empType = trim((string)($data['employment_type'] ?? 'permanent')) ?: 'permanent';
    if (in_array($empType, ['ቋሚ', 'ቋሚ ሰራተኛ'], true)) {
        $empType = 'permanent';
    }
    if (!in_array($empType, ['permanent', 'contract', 'daily', 'temporary'], true)) {
        throw new InvalidArgumentException($am ? 'የቅጥር አይነት ትክክል አይደለም።' : 'Invalid employment type.');
    }

    $deptId = !empty($data['department_id']) ? (int)$data['department_id'] : null;
    if ($deptId === null) {
        throw new InvalidArgumentException($am ? 'የሰራተኛው መምሪያ (ዲፓርትመንት) የግዴታ ነው።' : 'Employee department is required.');
    }
    if ($deptId !== null) {
        $deptChk = db()->prepare("SELECT id FROM departments WHERE id = ? LIMIT 1");
        $deptChk->execute([$deptId]);
        if (!$deptChk->fetchColumn()) {
            throw new InvalidArgumentException($am ? 'የተመረጠው መምሪያ አልተገኘም።' : 'Selected department does not exist.');
        }
    }

    $userId = !empty($data['user_id']) ? (int)$data['user_id'] : null;
    if ($userId !== null) {
        $userChk = db()->prepare(
            "SELECT r.name AS role_name FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ? LIMIT 1"
        );
        $userChk->execute([$userId]);
        $linkedRole = $userChk->fetchColumn();
        if ($linkedRole === false) {
            throw new InvalidArgumentException($am ? 'የተመረጠው የተጠቃሚ አካውንት አልተገኘም።' : 'Selected user account does not exist.');
        }
        // A super_admin account must never double as an employee record:
        // it would put the owner account on payroll/attendance and let a
        // terminated employee row lock the admin out.
        if ($linkedRole === 'super_admin') {
            throw new InvalidArgumentException($am ? 'የበላይ ኃላፊ (super_admin) አካውንት ከሰራተኛ መዝገብ ጋር ሊያያዝ አይችልም።' : 'A super_admin account cannot be linked to an employee record.');
        }
        $dupChk = db()->prepare("SELECT id FROM employees WHERE user_id = ? LIMIT 1");
        $dupChk->execute([$userId]);
        if ($dupChk->fetchColumn()) {
            throw new InvalidArgumentException(
                $am
                    ? 'ይህ የተጠቃሚ አካውንት ቀድሞ ከሌላ ሰራተኛ ጋር ተያይዟል።'
                    : 'This user account is already linked to an existing employee record.'
            );
        }
    }

    $nationalId = !empty($data['national_id']) ? trim((string)$data['national_id']) : null;
    if ($nationalId !== null) {
        $natChk = db()->prepare("SELECT id FROM employees WHERE national_id = ? LIMIT 1");
        $natChk->execute([$nationalId]);
        if ($natChk->fetchColumn()) {
            throw new InvalidArgumentException($am ? 'ይህ የብሔራዊ መታወቂያ ቁጥር ቀድሞ ተመዝግቧል።' : 'This national ID is already registered to another employee.');
        }
    }

    $phone = !empty($data['phone']) ? trim((string)$data['phone']) : null;
    if ($phone !== null) {
        $phoneChk = db()->prepare(
            "SELECT id FROM employees WHERE REPLACE(phone, ' ', '') = REPLACE(?, ' ', '') LIMIT 1"
        );
        $phoneChk->execute([$phone]);
        if ($phoneChk->fetchColumn()) {
            throw new InvalidArgumentException($am ? 'ይህ የስልክ ቁጥር ቀድሞ ለሌላ ሰራተኛ ተመዝግቧል።' : 'This phone number is already registered to another employee.');
        }
    }

    // Employee number is always generated server-side (any client-sent
    // number is ignored); retry on a duplicate-key race.
    $lastErr = null;
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $empNumber = employee_generate_number();
        try {
            $stmt = db()->prepare(
                "INSERT INTO employees (
                    user_id, department_id, employee_number, full_name, amharic_name, job_title,
                    employment_type, national_id, blood_group, emergency_contact, emergency_contact_phone,
                    phone, hire_date, base_salary, is_driver, status
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active')"
            );
            $stmt->execute([
                $userId,
                $deptId,
                $empNumber,
                $fullName,
                !empty($data['amharic_name']) ? $data['amharic_name'] : null,
                !empty($data['job_title']) ? $data['job_title'] : null,
                $empType,
                $nationalId,
                $data['blood_group'] ?? null,
                !empty($data['emergency_contact']) ? $data['emergency_contact'] : null,
                !empty($data['emergency_contact_phone']) ? $data['emergency_contact_phone'] : null,
                $phone,
                $hireDate,
                $salary,
                !empty($data['is_driver']) ? 1 : 0,
            ]);
            $id = (int) db()->lastInsertId();
            log_activity('employee', 'create', 'employees', $id, "Registered employee {$empNumber} ({$fullName})");
            return $id;
        } catch (PDOException $e) {
            $lastErr = $e;
            $isDup = (string)$e->getCode() === '23000' || (int)($e->errorInfo[1] ?? 0) === 1062;
            if (!$isDup || !str_contains($e->getMessage(), 'employee_number')) {
                throw $e;
            }
            // Duplicate employee_number: loop regenerates from the new MAX.
        }
    }
    throw $lastErr ?? new RuntimeException('Could not generate a unique employee number.');
}

// FR-EM02: daily attendance capture. One row per employee per day (UNIQUE key
// in schema.sql enforces this — re-marking the same day updates it instead).
// Manual marking is present/absent/half_day ONLY: on_leave rows are written
// exclusively by leave_decide() when leave is approved, so nobody can fake
// paid leave from the attendance screen or the API.
function attendance_mark(int $employeeId, string $date, string $status): void
{
    $am = current_locale() === 'am';
    if (!in_array($status, ['present', 'absent', 'half_day', 'late'], true)) {
        throw new InvalidArgumentException($am
            ? 'የመገኘት ሁኔታ present / absent / half_day ብቻ መሆን አለበት፤ የፈቃድ (on_leave) ቀን የሚመዘገበው የፈቃድ ጥያቄ ሲጸድቅ ብቻ ነው።'
            : 'Attendance status must be present, absent, half_day or late; on_leave is recorded only when a leave request is approved.');
    }
    if (!hr_valid_date($date) || $date > date('Y-m-d')) {
        throw new InvalidArgumentException($am ? 'የመገኘት ቀን ትክክለኛ እና ወደፊት ያልሆነ መሆን አለበት።' : 'Attendance date must be a valid date and not in the future.');
    }
    $empChk = db()->prepare("SELECT status FROM employees WHERE id = ? LIMIT 1");
    $empChk->execute([$employeeId]);
    $empStatus = $empChk->fetchColumn();
    if ($empStatus === false) {
        throw new InvalidArgumentException($am ? 'ሰራተኛው አልተገኘም።' : 'Employee not found.');
    }
    if ($empStatus === 'terminated') {
        throw new InvalidArgumentException($am ? 'የተሰናበተ ሰራተኛ መገኘት ሊመዘገብ አይችልም።' : 'Cannot mark attendance for a terminated employee.');
    }

    $leaveChk = db()->prepare("SELECT id FROM leave_requests WHERE employee_id = ? AND status = 'approved' AND ? BETWEEN start_date AND end_date LIMIT 1");
    $leaveChk->execute([$employeeId, $date]);
    if ($leaveChk->fetch()) {
        throw new RuntimeException($am ? 'ሰራተኛው በዚህ ቀን የጸደቀ ፈቃድ ላይ ስለሆነ መገኘቱን መቀየር አይቻልም።' : 'Cannot overwrite attendance on an approved leave date.');
    }

    // check_in_at only for days actually worked; cleared on re-mark to absent.
    $checkIn = null;
    if ($status === 'present' || $status === 'half_day' || $status === 'late') {
        $checkIn = ($date === date('Y-m-d')) ? date('Y-m-d H:i:s') : $date . ' 08:00:00';
    }
    $stmt = db()->prepare(
        "INSERT INTO attendance (employee_id, attendance_date, check_in_at, status, recorded_by)
         VALUES (?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE status = VALUES(status), check_in_at = VALUES(check_in_at), recorded_by = VALUES(recorded_by)"
    );
    $uid = (function_exists('current_user') && current_user()) ? (int)current_user()['id'] : 1;
    $stmt->execute([$employeeId, $date, $checkIn, $status, $uid]);
    log_activity('employee', 'create', 'attendance', $employeeId, "Attendance marked {$status} for {$date}");
}

// Per-day present/absent/on_leave/half_day counts for a month, so the
// attendance calendar can shade each day (all present = green, any
// absence = amber) instead of a plain filtered list.
function attendance_month_summary(int $year, int $month): array
{
    $stmt = db()->prepare(
        "SELECT DAY(attendance_date) AS d,
                SUM(status = 'present') AS present,
                SUM(status = 'absent') AS absent,
                SUM(status = 'half_day') AS half_day,
                SUM(status = 'late') AS late,
                SUM(status = 'on_leave') AS on_leave
         FROM attendance
         WHERE YEAR(attendance_date) = ? AND MONTH(attendance_date) = ?
         GROUP BY DAY(attendance_date)"
    );
    $stmt->execute([$year, $month]);
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $out[(int) $r['d']] = $r;
    }
    return $out;
}

// BR-E01: a leave request overlapping approved or pending leave for the same
// employee is blocked.
function leave_has_overlap(int $employeeId, string $start, string $end, ?int $excludeLeaveId = null): bool
{
    $sql = "SELECT COUNT(*) FROM leave_requests
            WHERE employee_id = ? AND status IN ('pending', 'manager_approved', 'approved')
            AND start_date <= ? AND end_date >= ?";
    $params = [$employeeId, $end, $start];
    if ($excludeLeaveId !== null && $excludeLeaveId > 0) {
        $sql .= " AND id != ?";
        $params[] = $excludeLeaveId;
    }
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return (int) $stmt->fetchColumn() > 0;
}

function leave_request_create(int $employeeId, string $start, string $end, string $reason, string $leaveType = 'annual'): int
{
    $am = current_locale() === 'am';
    if (!hr_valid_date($start) || !hr_valid_date($end)) {
        throw new InvalidArgumentException($am ? 'የፈቃድ ቀናት ትክክለኛ መሆን አለባቸው።' : 'Leave dates must be valid dates.');
    }
    if ($end < $start) {
        throw new InvalidArgumentException($am ? 'የማብቂያ ቀን ከመጀመሪያ ቀን ቀደም ብሎ ሊሆን አይችልም።' : 'End date cannot be earlier than start date.');
    }
    $empChk = db()->prepare("SELECT status FROM employees WHERE id = ? LIMIT 1");
    $empChk->execute([$employeeId]);
    $empStatus = $empChk->fetchColumn();
    if ($empStatus === false || !in_array($empStatus, ['active', 'on_leave'], true)) {
        throw new InvalidArgumentException($am ? 'ፈቃድ ሊጠየቅ የሚችለው ለንቁ ሰራተኛ ብቻ ነው።' : 'Leave can only be requested for an active employee.');
    }
    if ($start < date('Y-m-d', strtotime('-30 days'))) {
        throw new InvalidArgumentException($am ? 'የፈቃድ መጀመሪያ ቀን ከ30 ቀናት በፊት ሊሆን አይችልም።' : 'Leave cannot start more than 30 days in the past.');
    }
    $durationDays = (int)(new DateTimeImmutable($start))->diff(new DateTimeImmutable($end))->days + 1;
    if ($durationDays > 60) {
        throw new InvalidArgumentException($am ? 'አንድ የፈቃድ ጥያቄ ከ60 ቀናት መብለጥ አይችልም።' : 'A single leave request cannot exceed 60 days.');
    }
    if (leave_has_overlap($employeeId, $start, $end)) {
        throw new RuntimeException($am ? 'ይህ ሰራተኛ በነዚህ ቀናት የተደራረበ የጸደቀ ወይም በመጠባበቅ ላይ ያለ የፈቃድ ጥያቄ አለው (BR-E01)።' : 'This employee already has an overlapping approved or pending leave request (BR-E01).');
    }
    if (!in_array($leaveType, ['annual', 'medical', 'other'], true)) $leaveType = 'annual';
    try {
        $stmt = db()->prepare("INSERT INTO leave_requests (employee_id, start_date, end_date, reason, status, leave_type) VALUES (?, ?, ?, ?, 'pending', ?)");
        $stmt->execute([$employeeId, $start, $end, $reason ?: null, $leaveType]);
    } catch (Throwable) { // leave_type arrives with sql/024
        $stmt = db()->prepare("INSERT INTO leave_requests (employee_id, start_date, end_date, reason, status) VALUES (?, ?, ?, ?, 'pending')");
        $stmt->execute([$employeeId, $start, $end, $reason ?: null]);
    }
    $id = (int) db()->lastInsertId();
    log_activity('employee', 'create', 'leave_requests', $id, "Leave requested {$start} to {$end}");
    return $id;
}

function leave_request(int $employeeId, string $start, string $end, string $reason): int
{
    return leave_request_create($employeeId, $start, $end, $reason);
}

// Reverts employees stuck on status='on_leave' after their approved leave
// has ended (leave_decide only ever sets it). Returns rows reverted.
function employee_leave_status_sync(): int
{
    $stmt = db()->prepare(
        "UPDATE employees e SET e.status = 'active'
         WHERE e.status = 'on_leave'
           AND NOT EXISTS (
               SELECT 1 FROM leave_requests lr
               WHERE lr.employee_id = e.id AND lr.status = 'approved'
                 AND CURDATE() BETWEEN lr.start_date AND lr.end_date
           )"
    );
    $stmt->execute();
    return $stmt->rowCount();
}

// SAD section 7: Manager -> HR approval chain, simplified here to a
// single-step approve/reject (any super_admin/hr_officer can approve).
// Only a still-pending request can be decided, exactly once.
function leave_decide(int $leaveId, string $decision): void
{
    $am = current_locale() === 'am';
    if (!in_array($decision, ['approve', 'reject'], true)) {
        throw new InvalidArgumentException($am ? 'ውሳኔው approve ወይም reject መሆን አለበት።' : 'Decision must be approve or reject.');
    }
    $status = $decision === 'approve' ? 'approved' : 'rejected';

    $ownsTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $ownsTx = true;
    }
    try {
        $upd = db()->prepare("UPDATE leave_requests SET status = ? WHERE id = ? AND status = 'pending'");
        $upd->execute([$status, $leaveId]);
        if ($upd->rowCount() !== 1) {
            throw new RuntimeException($am
                ? 'የፈቃድ ጥያቄው አልተገኘም ወይም ቀድሞ ውሳኔ ተሰጥቶበታል።'
                : 'Leave request not found or already decided.');
        }

        if ($status === 'approved') {
            $lrStmt = db()->prepare("SELECT employee_id, start_date, end_date, reason FROM leave_requests WHERE id = ?");
            $lrStmt->execute([$leaveId]);
            $lr = $lrStmt->fetch();
            if ($lr) {
                $empId = (int)$lr['employee_id'];
                $userId = (function_exists('current_user') && current_user()) ? (int)current_user()['id'] : 1;
                $notes = $lr['reason'] ?: 'Approved Leave';

                $start = new DateTimeImmutable($lr['start_date']);
                $end   = (new DateTimeImmutable($lr['end_date']))->modify('+1 day'); // inclusive

                $upsert = db()->prepare("
                    INSERT INTO attendance (employee_id, attendance_date, check_in_at, status, notes, recorded_by)
                    VALUES (?, ?, NULL, 'on_leave', ?, ?)
                    ON DUPLICATE KEY UPDATE status = 'on_leave', check_in_at = NULL, notes = VALUES(notes), recorded_by = VALUES(recorded_by)
                ");
                foreach (new DatePeriod($start, new DateInterval('P1D'), $end) as $dt) {
                    $upsert->execute([$empId, $dt->format('Y-m-d'), $notes, $userId]);
                }

                $today = date('Y-m-d');
                if ($today >= $lr['start_date'] && $today <= $lr['end_date']) {
                    // Only an active employee flips to on_leave; never
                    // resurrect a terminated/inactive record.
                    db()->prepare("UPDATE employees SET status = 'on_leave' WHERE id = ? AND status = 'active'")
                        ->execute([$empId]);
                }
            }
        }

        if ($ownsTx && db()->inTransaction()) {
            db()->commit();
        }
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
    log_activity('employee', 'update', 'leave_requests', $leaveId, "Leave {$status}");
}

function task_assign(int $employeeId, string $title, string $description, ?string $module, ?string $dueDate, int $assignedBy): int
{
    $stmt = db()->prepare(
        "INSERT INTO tasks (title, description, assigned_to, assigned_by, module, due_date, status)
         VALUES (?, ?, ?, ?, ?, ?, 'pending')"
    );
    $stmt->execute([$title, $description ?: null, $employeeId, $assignedBy, $module ?: null, $dueDate ?: null]);
    $id = (int) db()->lastInsertId();
    log_activity('employee', 'create', 'tasks', $id, "Task '{$title}' assigned");
    return $id;
}

function task_complete(int $taskId): void
{
    db()->prepare("UPDATE tasks SET status = 'completed', completed_at = NOW() WHERE id = ?")->execute([$taskId]);
    log_activity('employee', 'update', 'tasks', $taskId, 'Task marked complete');
}

// FR-EM05: attendance rate + task completion rate for a period.
function employee_performance(int $employeeId, string $start, string $end): array
{
    $stmt = db()->prepare(
        "SELECT COUNT(*) AS total, SUM(status='present') AS present FROM attendance WHERE employee_id = ? AND attendance_date BETWEEN ? AND ?"
    );
    $stmt->execute([$employeeId, $start, $end]);
    $att = $stmt->fetch();
    $attendanceRate = $att['total'] > 0 ? round(($att['present'] / $att['total']) * 100, 1) : null;

    $stmt = db()->prepare(
        "SELECT COUNT(*) AS total, SUM(status='completed') AS completed FROM tasks WHERE assigned_to = ? AND due_date BETWEEN ? AND ?"
    );
    $stmt->execute([$employeeId, $start, $end]);
    $task = $stmt->fetch();
    $taskRate = $task['total'] > 0 ? round(($task['completed'] / $task['total']) * 100, 1) : null;

    return ['attendance_rate' => $attendanceRate, 'task_completion_rate' => $taskRate];
}

/* ===================== FINANCE (SAD section 5.7) ===================== */

const FINANCE_UNIT_TAGS = ['dairy', 'poultry', 'fish', 'feed_production', 'warehouse', 'distribution', 'general_overhead', 'veterinary'];


// Live balance of one account (opening + inflows - outflows), matching
// finance_balance_by_method incl. unlinked rows on first account of type.
function finance_account_balance(int $accountId): float
{
    foreach (finance_balance_by_method()['_accounts'] as $acc) {
        if ((int)($acc['id'] ?? 0) === $accountId) return (float)$acc['balance'];
    }
    throw new RuntimeException('Bank account not found.');
}
function finance_assert_sufficient_balance(?int $accountId, float $amount): void
{
    if (!$accountId) return; // no account row at all: nothing to check against
    $available = finance_account_balance($accountId);
    if ($amount > $available + 0.01) {
        throw new RuntimeException(
            'በቂ ቀሪ ሂሳብ የለም፦ ያለው ' . number_format($available, 2) . ' ብር ብቻ ነው፣ ክፍያው ' . number_format($amount, 2) .
            ' ብር ነው። መጀመሪያ መነሻ ቀሪ ሂሳብ (opening balance) ወይም ገቢ አስገባ። ' .
            "(Insufficient balance: available " . number_format($available, 2) . " ETB, payment " . number_format($amount, 2) .
            " ETB. Enter the opening balance or income first.)"
        );
    }
}
// Self-approval guard: requester != approver. Super_admin may override
// only with a reason, which is audit-logged.
function finance_assert_not_self_approve(int $requesterId, string $what, ?string $overrideReason = null): void
{
    $me = (function_exists('current_user') && current_user()) ? current_user() : null;
    if (!$me || (int)$me['id'] !== $requesterId) return;
    $role = $me['role'] ?? $me['role_name'] ?? '';
    if ($role === 'super_admin' && trim((string)$overrideReason) !== '') {
        log_activity('finance', 'self_approve_override', 'fin_expenses', $requesterId,
            "Super-admin self-approval override for {$what}: " . trim((string)$overrideReason));
        return;
    }
    throw new RuntimeException('ራስህ የጠየቅኸውን ራስህ ማጽደቅ አትችልም፤ ሌላ አጽዳቂ ያስፈልጋል። (You cannot approve your own request; another approver is required. Super-admin override needs a reason.)');
}

// FR-FN01: every transaction carries a unit tag (BR-FN01).
// Standardized signature with automatic bank balance synchronization.
function finance_record_transaction(
    string $direction,
    float $amount,
    string $unitTag,
    string $category,
    string $transactionDate,
    string $description,
    ?string $sourceTable = null,
    ?int $sourceId = null,
    ?int $relatedEntityId = null,
    string $paymentMethod = 'cash',
    ?int $bankAccountId = null
): int {
    $dir = strtolower(trim($direction));
    if (in_array($dir, ['in', 'inflow', 'deposit', 'income'], true)) {
        $normDirection = 'inflow';
    } elseif (in_array($dir, ['out', 'outflow', 'withdrawal', 'expense'], true)) {
        $normDirection = 'outflow';
    } else {
        throw new InvalidArgumentException('Invalid transaction direction.');
    }
    $amount = round($amount, 2);
    if (!is_finite($amount) || $amount <= 0) {
        throw new InvalidArgumentException('Transaction amount must be greater than zero.');
    }
    if (in_array(strtolower(trim($category)), ['opening_balance','internal_transfer'], true) && $sourceTable === 'fin_expenses') {
        throw new InvalidArgumentException('Reserved transaction category.');
    }

    if ($bankAccountId === null || $bankAccountId <= 0) {
        $accType = match($paymentMethod) {
            'cash' => 'cash',
            'telebirr', 'mobile' => 'mobile',
            default => 'bank'
        };
        $accId = (int)(db()->query("SELECT id FROM fin_bank_accounts WHERE account_type='{$accType}' ORDER BY id ASC LIMIT 1")->fetchColumn());
        if ($accId > 0) {
            $bankAccountId = $accId;
        } else {
            $bankAccountId = null;
        }
    }

    if ($bankAccountId) {
        $tStmt = db()->prepare("SELECT account_type FROM fin_bank_accounts WHERE id = ?");
        $tStmt->execute([$bankAccountId]);
        $aType = $tStmt->fetchColumn();
        // Cheque stays 'check' (single booking: money moves once here, the
        // linked cheque clearing later is memo-only). Cash/Telebirr cannot
        // issue/receive a cheque.
        if ($paymentMethod === 'check') {
            if ($aType !== 'bank') throw new InvalidArgumentException('ቼክ ከባንክ አካውንት ብቻ ይወጣል/ይገባል፤ ካዝና ወይም Telebirr አይቻልም። (Cheque payments need a bank account, not cash/Telebirr.)');
        } elseif ($aType) $paymentMethod = ($aType === 'cash') ? 'cash' : (($aType === 'mobile' || $aType === 'telebirr') ? 'telebirr' : 'bank');
    }
    if ($normDirection === 'outflow' && strtolower(trim($category)) !== 'opening_balance') {
        finance_assert_sufficient_balance($bankAccountId, $amount);
    }
    $stmt = db()->prepare(
        "INSERT INTO fin_transactions (bank_account_id, direction, amount, payment_method, unit_tag, category, source_table, source_id, transaction_date, description, recorded_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $userId = (function_exists('current_user') && current_user()) ? (int)(function_exists('current_user') && current_user() ? (int)current_user()['id'] : 1) : 1;
    $stmt->execute([$bankAccountId, $normDirection, $amount, $paymentMethod, $unitTag, $category, $sourceTable, $sourceId, $transactionDate, $description, $userId]);
    $txId = (int) db()->lastInsertId();

    // Whenever bank account is linked and it is not an opening balance entry, update current_balance atomically
    if ($bankAccountId && $category !== 'opening_balance') {
        $delta = ($normDirection === 'inflow') ? $amount : -$amount;
        $upd = db()->prepare("UPDATE fin_bank_accounts SET current_balance = current_balance + ? WHERE id = ?");
        $upd->execute([$delta, $bankAccountId]);
    }

    return $txId;
}

// Balance broken down by Bank / Cash / Mobile, supporting telebirr mapping
function finance_balance_by_method(): array
{
    $accounts = db()->query(
        "SELECT id, account_type, opening_balance, current_balance, account_name, bank_name FROM fin_bank_accounts ORDER BY id"
    )->fetchAll();

    $result = ['bank' => 0.0, 'cash' => 0.0, 'mobile' => 0.0, '_accounts' => []];

    foreach ($accounts as $acc) {
        $type = $acc['account_type'] ?: 'bank';
        if ($type === 'telebirr') {
            $type = 'mobile';
        }

        $opening = (float) $acc['opening_balance'];
        $stmt = db()->prepare(
            "SELECT direction, COALESCE(SUM(amount),0) AS total
             FROM fin_transactions WHERE bank_account_id = ? AND category != 'opening_balance' GROUP BY direction"
        );
        $stmt->execute([$acc['id']]);
        $flows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

        $balance = $opening + (float)($flows['inflow'] ?? 0) - (float)($flows['outflow'] ?? 0);

        // Add unlinked transactions matching account type
        if ($type === 'bank' && $acc['id'] === (int)(db()->query("SELECT MIN(id) FROM fin_bank_accounts WHERE account_type='bank'")->fetchColumn())) {
            $unlinked = db()->query(
                "SELECT direction, COALESCE(SUM(amount),0) AS total
                 FROM fin_transactions WHERE bank_account_id IS NULL AND category != 'opening_balance' AND payment_method NOT IN ('cash', 'telebirr', 'mobile') GROUP BY direction"
            )->fetchAll(PDO::FETCH_KEY_PAIR);
            $balance += (float)($unlinked['inflow'] ?? 0) - (float)($unlinked['outflow'] ?? 0);
        } elseif ($type === 'mobile' && $acc['id'] === (int)(db()->query("SELECT MIN(id) FROM fin_bank_accounts WHERE account_type='mobile'")->fetchColumn())) {
            $unlinked = db()->query(
                "SELECT direction, COALESCE(SUM(amount),0) AS total
                 FROM fin_transactions WHERE bank_account_id IS NULL AND category != 'opening_balance' AND payment_method IN ('telebirr', 'mobile') GROUP BY direction"
            )->fetchAll(PDO::FETCH_KEY_PAIR);
            $balance += (float)($unlinked['inflow'] ?? 0) - (float)($unlinked['outflow'] ?? 0);
        } elseif ($type === 'cash' && $acc['id'] === (int)(db()->query("SELECT MIN(id) FROM fin_bank_accounts WHERE account_type='cash'")->fetchColumn())) {
            $unlinked = db()->query(
                "SELECT direction, COALESCE(SUM(amount),0) AS total
                 FROM fin_transactions WHERE bank_account_id IS NULL AND category != 'opening_balance' AND payment_method = 'cash' GROUP BY direction"
            )->fetchAll(PDO::FETCH_KEY_PAIR);
            $balance += (float)($unlinked['inflow'] ?? 0) - (float)($unlinked['outflow'] ?? 0);
        }

        $result[$type] = ($result[$type] ?? 0.0) + $balance;
        $result['_accounts'][] = [
            'id'      => $acc['id'],
            'name'    => $acc['bank_name'] ?: $acc['account_name'],
            'type'    => $type,
            'balance' => $balance,
        ];
    }

    // Unlinked transactions of a type with NO account row must still count
    // once in Total Money (Dec 28: 300 ETB cash expense vanished because no
    // cash account existed). Types WITH an account already include their
    // unlinked rows above (first account of the type), so no double-count.
    $typesPresent = array_unique(array_column($result['_accounts'], 'type'));
    $unlinkedByType = [
        'bank'   => "payment_method NOT IN ('cash', 'telebirr', 'mobile')",
        'mobile' => "payment_method IN ('telebirr', 'mobile')",
        'cash'   => "payment_method = 'cash'",
    ];
    foreach ($unlinkedByType as $type => $methodFilter) {
        if (in_array($type, $typesPresent, true)) {
            continue;
        }
        $unlinked = db()->query(
            "SELECT direction, COALESCE(SUM(amount),0) AS total
             FROM fin_transactions WHERE bank_account_id IS NULL AND {$methodFilter}
               AND category != 'opening_balance' GROUP BY direction"
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        $net = (float)($unlinked['inflow'] ?? 0) - (float)($unlinked['outflow'] ?? 0);
        if ($net !== 0.0) {
            $result[$type] += $net;
            $result['_accounts'][] = [
                'id' => null, 'name' => ucfirst($type) . ' (unlinked)',
                'type' => $type, 'balance' => $net,
            ];
        }
    }
    return $result;
}

// Full transaction ledger, newest first, with optional filters — powers
// the drill-down when someone clicks the balance card on the dashboard.
function finance_transactions_list(?string $unitTag = null, ?string $paymentMethod = null, int $limit = 100, ?int $bankAccountId = null): array
{
    $where = ['1=1'];
    $params = [];
    if ($unitTag) { $where[] = 't.unit_tag = ?'; $params[] = $unitTag; }
    if ($paymentMethod) { $where[] = 't.payment_method = ?'; $params[] = $paymentMethod; }
    if ($bankAccountId) { $where[] = 't.bank_account_id = ?'; $params[] = $bankAccountId; }
    $sql = "SELECT t.*, u.name AS recorded_by_name FROM fin_transactions t
            LEFT JOIN users u ON u.id = t.recorded_by
            WHERE " . implode(' AND ', $where) . "
            ORDER BY t.transaction_date DESC, t.id DESC LIMIT " . (int) $limit;
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function db_column_exists(string $table, string $column): bool
{
    static $cache = [];
    $key = $table . '.' . $column;
    if (!isset($cache[$key])) {
        try {
            $q = db()->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
            $q->execute([$table, $column]);
            $cache[$key] = (int)$q->fetchColumn() > 0;
        } catch (Throwable $e) { $cache[$key] = false; }
    }
    return $cache[$key];
}
// Value of goods physically received so far: payment/payable cap for a
// partially received PO (received 40 of 100 @10 = pay at most 400).
function po_received_value_cap(array $po): float
{
    $qty = (float)($po['quantity'] ?? 0);
    $unit = (float)($po['unit_price'] ?? 0);
    if ($unit <= 0 && $qty > 0) $unit = (float)($po['total_amount'] ?? 0) / $qty;
    $receivedQty = isset($po['received_quantity']) && $po['received_quantity'] !== null
        ? (float)$po['received_quantity']
        : (($po['status'] ?? '') === 'received' ? $qty : 0.0); // pre-sql/032 rows
    $receivedQty = max(0.0, min($qty, $receivedQty));
    return round(min((float)($po['total_amount'] ?? 0), $receivedQty * $unit), 2);
}
function po_payable_remaining(array $po): float
{
    return round(max(0.0, po_received_value_cap($po) - (float)($po['amount_paid'] ?? 0)), 2);
}

// Records a payment (full or partial) against a Purchase Order. Goods can
// be received from Store before the supplier is fully paid — this lets
// Finance pay in installments until amount_paid reaches total_amount.
function po_record_payment(int $poId, float $amount, string $paymentMethod, ?string $notes, ?int $bankAccountId = null, ?string $chequeNumber = null): void
{
    if ($amount <= 0) {
        throw new InvalidArgumentException('Payment amount must be greater than zero.');
    }

    $ownsTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $ownsTx = true;
    }

    try {
        $poStmt = db()->prepare("SELECT * FROM fin_purchase_orders WHERE id = ? FOR UPDATE");
        $poStmt->execute([$poId]);
        $po = $poStmt->fetch();
        if (!$po) {
            throw new RuntimeException('Purchase order not found.');
        }
        if ($po['status'] !== 'received') {
            throw new RuntimeException('ክፍያ ከመፈጸሙ በፊት እቃው በመጋዘን ኃላፊው በአካል መረከቡ መረጋገጥ አለበት (Goods must be physically received and verified by Storekeeper before payment can be issued).');
        }
        $paymentMethod = strtolower(trim($paymentMethod));
        if (!in_array($paymentMethod, ['bank', 'cash', 'telebirr', 'check'], true)) throw new InvalidArgumentException('Invalid payment method.');
        if ($paymentMethod === 'check' && (trim((string)$chequeNumber) === '' || !$bankAccountId)) {
            throw new InvalidArgumentException('በቼክ ሲከፈል የቼክ ቁጥርና የባንክ አካውንት ያስፈልጋል። (Cheque payment needs cheque number and bank account.)');
        }
        // Partial receipt caps payment at received qty x unit price.
        $remaining = po_payable_remaining($po);
        if ($amount > $remaining + 0.01) {
            throw new RuntimeException("ክፍያው ከተረከበው እቃ ዋጋ ሊበልጥ አይችልም፦ የተረከበ ዋጋ " . number_format(po_received_value_cap($po), 2) . " ብር፣ ቀሪ የሚከፈል {$remaining} ብር ነው። (Payment exceeds received-goods value; payable remaining is {$remaining} ETB.)");
        }

        $newPaid = (float) $po['amount_paid'] + $amount;
        $status = $newPaid >= (float) $po['total_amount'] - 0.01 ? 'paid' : 'partial';
        db()->prepare("UPDATE fin_purchase_orders SET amount_paid = ?, payment_status = ? WHERE id = ?")
            ->execute([$newPaid, $status, $poId]);

        $desc = "Payment to {$po['supplier_name']} for PO#{$poId}" . ($paymentMethod === 'check' ? " [Cheque #{$chequeNumber}]" : '') . ($notes ? " — {$notes}" : '');
        $txId = finance_record_transaction(
            'outflow',
            $amount,
            'warehouse',
            'purchase',
            date('Y-m-d'),
            $desc,
            'fin_purchase_orders',
            $poId,
            null,
            $paymentMethod,
            $bankAccountId
        );
        if ($paymentMethod === 'check') {
            // Linked cheque: money already deducted once above; clearing
            // this cheque later must NOT deduct again (memo-only).
            cheque_create_linked('issued', trim((string)$chequeNumber), $bankAccountId, $po['supplier_name'], $amount,
                'fin_purchase_orders', $poId, $txId, 'warehouse', "PO #{$poId} supplier payment");
        }

        if ($ownsTx && db()->inTransaction()) {
            db()->commit();
        }
        log_activity('finance', 'update', 'fin_purchase_orders', $poId, "Payment of {$amount} ETB recorded ({$paymentMethod})");
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

function finance_cash_position(): array
{
    $opening = (float) db()->query("SELECT COALESCE(SUM(opening_balance),0) FROM fin_bank_accounts")->fetchColumn();
    $inflow = (float) db()->query("SELECT COALESCE(SUM(amount),0) FROM fin_transactions WHERE direction='inflow' AND category NOT IN ('internal_transfer', 'opening_balance')")->fetchColumn();
    $outflow = (float) db()->query("SELECT COALESCE(SUM(amount),0) FROM fin_transactions WHERE direction='outflow' AND category NOT IN ('internal_transfer', 'opening_balance')")->fetchColumn();
    return ['opening' => $opening, 'inflow' => $inflow, 'outflow' => $outflow, 'balance' => $opening + $inflow - $outflow];
}

/**
 * Master Prompt 6.1: Atomic internal transfer between financial accounts.
 * E.g., Telebirr -> Oromia International Bank.
 * Debits source, credits destination under one shared transfer reference.
 * Not counted as new corporate revenue or operational expense.
 */
function finance_internal_transfer(int $fromAccountId, int $toAccountId, float $amount, ?string $notes, int $userId): string
{
    if ($fromAccountId <= 0 || $toAccountId <= 0) {
        throw new InvalidArgumentException("ምንጭ እና መዳረሻ የሂሳብ አካውንቶች መመረጥ አለባቸው (Both source and destination accounts are required).");
    }
    if ($fromAccountId === $toAccountId) {
        throw new InvalidArgumentException("ገንዘብ ወደ ራሱ አካውንት ማስተላለፍ አይቻልም (Source and destination accounts must be different).");
    }
    if ($amount <= 0) {
        throw new InvalidArgumentException("የዝውውሩ መጠን ከ 0 በላይ መሆን አለበት (Transfer amount must be greater than zero).");
    }

    $pdo = db();
    $stmtFrom = $pdo->prepare("SELECT * FROM fin_bank_accounts WHERE id = ?");
    $stmtFrom->execute([$fromAccountId]);
    $fromAcc = $stmtFrom->fetch();

    $stmtTo = $pdo->prepare("SELECT * FROM fin_bank_accounts WHERE id = ?");
    $stmtTo->execute([$toAccountId]);
    $toAcc = $stmtTo->fetch();

    if (!$fromAcc || !$toAcc) {
        throw new RuntimeException("የተመረጡት የሂሳብ አካውንቶች አልተገኙም (One or both bank accounts not found).");
    }

    // Verify sufficient balance in source account
    $balances = finance_balance_by_method();
    $sourceBalance = 0.0;
    foreach ($balances['_accounts'] as $acc) {
        if ((int)$acc['id'] === $fromAccountId) {
            $sourceBalance = (float)$acc['balance'];
            break;
        }
    }
    if ($amount > $sourceBalance + 0.01) {
        throw new RuntimeException("በቂ ቀሪ ሂሳብ የለም (Insufficient balance in {$fromAcc['bank_name']}: available " . number_format($sourceBalance, 2) . " ETB).");
    }

    $transferRef = 'TRF-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));

    $pdo->beginTransaction();
    try {
        $fromMethod = match($fromAcc['account_type']) { 'bank' => 'bank', 'mobile' => 'telebirr', default => 'cash' };
        $toMethod = match($toAcc['account_type']) { 'bank' => 'bank', 'mobile' => 'telebirr', default => 'cash' };

        $fromName = $fromAcc['bank_name'] ?: $fromAcc['account_name'];
        $toName   = $toAcc['bank_name'] ?: $toAcc['account_name'];
        $transferDesc = "ከ {$fromName} ➜ ወደ {$toName}" . ($notes ? " ({$notes})" : "");
        $descOut = "ወጪ፦ " . $transferDesc;
        $descIn  = "ገቢ፦ " . $transferDesc;

        // 1. Debit (outflow) from source account
        $stmtOut = $pdo->prepare(
            "INSERT INTO fin_transactions (direction, amount, unit_tag, category, source_table, source_id, transaction_date, description, recorded_by, payment_method, bank_account_id, reference_number)
             VALUES ('outflow', ?, 'general_overhead', 'internal_transfer', 'fin_bank_accounts', ?, CURDATE(), ?, ?, ?, ?, ?)"
        );
        $stmtOut->execute([$amount, $fromAccountId, $descOut, $userId, $fromMethod, $fromAccountId, $transferRef]);

        // 2. Credit (inflow) to destination account
        $stmtIn = $pdo->prepare(
            "INSERT INTO fin_transactions (direction, amount, unit_tag, category, source_table, source_id, transaction_date, description, recorded_by, payment_method, bank_account_id, reference_number)
             VALUES ('inflow', ?, 'general_overhead', 'internal_transfer', 'fin_bank_accounts', ?, CURDATE(), ?, ?, ?, ?, ?)"
        );
        $stmtIn->execute([$amount, $toAccountId, $descIn, $userId, $toMethod, $toAccountId, $transferRef]);
        $pdo->prepare("UPDATE fin_bank_accounts SET current_balance = current_balance - ? WHERE id = ?")->execute([$amount, $fromAccountId]);
        $pdo->prepare("UPDATE fin_bank_accounts SET current_balance = current_balance + ? WHERE id = ?")->execute([$amount, $toAccountId]);

        $pdo->commit();
        log_activity('finance', 'create', 'fin_transactions', $fromAccountId, "Internal transfer {$transferRef}: {$amount} ETB from {$fromAcc['bank_name']} to {$toAcc['bank_name']}");
        return $transferRef;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * Returns total outstanding receivables = unpaid amounts on dispatches.
 * Groups by driver/destination for drill-down. Revenue ≠ Cash received.
 */
function finance_receivables_summary(): array
{
    $total = (float) db()->query(
        "SELECT COALESCE(SUM(GREATEST(total_price - amount_paid, 0)), 0) FROM dist_dispatches WHERE payment_status != 'paid' AND status NOT IN ('failed', 'cancelled')"
    )->fetchColumn();

    $byDriver = db()->query(
        "SELECT d.driver_name, v.plate_number,
                COUNT(*) AS dispatch_count,
                COALESCE(SUM(d.total_price),0) AS total_value,
                COALESCE(SUM(d.amount_paid),0) AS paid,
                COALESCE(SUM(GREATEST(d.total_price - d.amount_paid, 0)),0) AS outstanding,
                d.payment_status
         FROM dist_dispatches d
         LEFT JOIN dist_vehicles v ON v.id = d.vehicle_id
         WHERE d.payment_status != 'paid' AND d.status NOT IN ('failed', 'cancelled')
         GROUP BY d.driver_name, v.plate_number, d.payment_status
         ORDER BY outstanding DESC"
    )->fetchAll();

    $staffLoan = 0.0;
    try {
        $staffLoan = (float) db()->query(
            "SELECT COALESCE(SUM(remaining_amount),0) FROM fin_staff_loans WHERE status = 'active'"
        )->fetchColumn();
    } catch (Throwable $e) { /* loans not migrated yet */ }
    return ['total_receivable' => $total + $staffLoan, 'customer_receivable' => $total,
            'staff_loan_receivable' => $staffLoan, 'by_driver' => $byDriver];
}

/**
 * Returns total supplier payables = unpaid amounts on purchase orders.
 */
function finance_payables_summary(): array
{
    // Payable = received-goods value minus paid (partial receipt cap).
    $hasRecv = db_column_exists('fin_purchase_orders', 'received_quantity');
    $capExpr = $hasRecv
        ? "LEAST(total_amount, LEAST(quantity, GREATEST(COALESCE(received_quantity,0),0)) * CASE WHEN unit_price > 0 THEN unit_price ELSE total_amount / NULLIF(quantity,0) END)"
        : "total_amount";
    $capExprPo = $hasRecv
        ? "LEAST(po.total_amount, LEAST(po.quantity, GREATEST(COALESCE(po.received_quantity,0),0)) * CASE WHEN po.unit_price > 0 THEN po.unit_price ELSE po.total_amount / NULLIF(po.quantity,0) END)"
        : "po.total_amount";
    $total = (float) db()->query(
        "SELECT COALESCE(SUM(GREATEST({$capExpr} - amount_paid, 0)), 0)
         FROM fin_purchase_orders
         WHERE payment_status != 'paid' AND status = 'received'"
    )->fetchColumn();

    $bySupplier = db()->query(
        "SELECT po.supplier_name,
                COUNT(*) AS po_count,
                COALESCE(SUM(po.total_amount),0) AS total_ordered,
                COALESCE(SUM(po.amount_paid),0) AS paid,
                COALESCE(SUM(GREATEST({$capExprPo} - po.amount_paid, 0)),0) AS outstanding
         FROM fin_purchase_orders po
         WHERE po.payment_status != 'paid' AND po.status = 'received'
         GROUP BY po.supplier_name
         ORDER BY outstanding DESC"
    )->fetchAll();

    // Draft payroll is money already owed: net pay still unpaid +
    // employer pension on those slips (memo until finalized/paid).
    $payrollDue = 0.0; $payrollNet = 0.0; $payrollPension = 0.0; $payrollStatutory = 0.0;
    try {
        $row = db()->query(
            "SELECT COALESCE(SUM(GREATEST(ps.net_pay - COALESCE(ps.total_paid,0), 0)),0) AS net_due,
                    COALESCE(SUM(COALESCE(ps.pension_employer, ps.base_salary * 0.11)),0) AS pension_due,
                    COALESCE(SUM(COALESCE(ps.pension_employee,0) + COALESCE(ps.tax_amount,0)),0) AS statutory_due
             FROM fin_payslips ps JOIN fin_payroll_runs pr ON pr.id = ps.payroll_run_id
             WHERE pr.status IN ('draft','finalized')"
        )->fetch();
        $payrollNet = (float)($row['net_due'] ?? 0);
        $payrollPension = (float)($row['pension_due'] ?? 0);
        $payrollStatutory = (float)($row['statutory_due'] ?? 0);
        // Remitted pension (employee+employer) / tax is no longer owed.
        try {
            $rem = db()->query("SELECT remittance_type, COALESCE(SUM(amount),0) t FROM fin_payroll_remittances GROUP BY remittance_type")->fetchAll();
            foreach ($rem as $r) {
                if ($r['remittance_type'] === 'pension') {
                    // pension_due holds employer part; statutory holds employee pension+tax.
                    // Remittance covers both parts: reduce statutory first up to employee share is
                    // unknown here, so reduce combined pension liability proportionally via total.
                    $payrollPension = max(0.0, $payrollPension - (float)$r['t']);
                    // any excess over employer part was employee pension inside statutory
                    $excess = max(0.0, (float)$r['t'] - (float)($row['pension_due'] ?? 0));
                    $payrollStatutory = max(0.0, $payrollStatutory - $excess);
                } else {
                    $payrollStatutory = max(0.0, $payrollStatutory - (float)$r['t']);
                }
            }
        } catch (Throwable $e) { /* sql/028 not run yet */ }
        $payrollDue = $payrollNet + $payrollPension + $payrollStatutory;
    } catch (Throwable $e) { /* payroll tables not migrated yet */ }
    $bankDebtDue = 0.0;
    try { $bankDebtDue = (float)db()->query("SELECT COALESCE(SUM(remaining_amount + unpaid_interest + remaining_amount * interest_rate/100 * GREATEST(DATEDIFF(CURDATE(), COALESCE(last_interest_date, disbursement_date, CURDATE())),0)/365),0) FROM fin_bank_debts WHERE status='active'")->fetchColumn(); }
    catch (Throwable $e) { try { $bankDebtDue = (float)db()->query("SELECT COALESCE(SUM(remaining_amount),0) FROM fin_bank_debts WHERE status='active'")->fetchColumn(); } catch (Throwable $e2) {} }
    return ['total_payable' => $total + $payrollDue + $bankDebtDue, 'supplier_payable' => $total,
            'payroll_net_due' => $payrollNet, 'payroll_employer_pension_due' => $payrollPension, 'payroll_statutory_due' => $payrollStatutory,
            'bank_debt_due' => $bankDebtDue, 'by_supplier' => $bySupplier];
}

/**
 * Returns total inventory value = SUM(quantity_on_hand × unit_cost) across all batches.
 * Requires unit_cost to be populated in wh_stock_batches (migration_v6).
 */
function finance_inventory_value(): array
{
    $total = (float) db()->query(
        "SELECT COALESCE(SUM(b.quantity_on_hand * COALESCE(b.unit_cost, 0)), 0)
         FROM wh_stock_batches b"
    )->fetchColumn();

    // avg_cost is the true weighted average (total value / qty), and
    // unpriced_qty flags stock carried at zero cost so valuation gaps show.
    $byItem = db()->query(
        "SELECT i.name, i.unit, i.partition_code,
                COALESCE(SUM(b.quantity_on_hand),0) AS qty,
                COALESCE(SUM(b.quantity_on_hand * COALESCE(b.unit_cost,0)),0) AS total_value,
                CASE WHEN COALESCE(SUM(b.quantity_on_hand),0) > 0
                     THEN COALESCE(SUM(b.quantity_on_hand * COALESCE(b.unit_cost,0)),0) / SUM(b.quantity_on_hand)
                     ELSE 0 END AS avg_cost,
                COALESCE(SUM(CASE WHEN COALESCE(b.unit_cost,0) = 0 AND b.quantity_on_hand > 0 THEN b.quantity_on_hand ELSE 0 END),0) AS unpriced_qty
         FROM wh_stock_items i
         LEFT JOIN wh_stock_batches b ON b.stock_item_id = i.id
         GROUP BY i.id, i.name, i.unit, i.partition_code
         HAVING qty > 0
         ORDER BY total_value DESC"
    )->fetchAll();

    return ['total_inventory_value' => $total, 'by_item' => $byItem];
}

function finance_dept_costs(string $unitTag, string $dateFrom, string $dateTo): array
{
    // 1. Approved expenses for this unit
    $expenseStmt = db()->prepare(
        "SELECT category, COALESCE(SUM(amount),0) AS total
         FROM fin_expenses
         WHERE unit_tag = ? AND status = 'approved'
           AND category NOT LIKE '%(Salary Advance)%' AND category NOT LIKE '%(Staff Loan)%'
           AND expense_date BETWEEN ? AND ?
         GROUP BY category ORDER BY total DESC"
    );
    $expenseStmt->execute([$unitTag, $dateFrom, $dateTo]);
    $expenses = $expenseStmt->fetchAll();
    $expenseTotal = array_sum(array_column($expenses, 'total'));

    // 2. Finance transactions (outflow) tagged to this unit.
    //    'expense' rows are excluded: they are the exact same money already
    //    counted above via fin_expenses (expense_approve() writes both a
    //    fin_expenses.status='approved' row AND a mirroring fin_transactions
    //    row so the cash balance reflects the outflow — counting both here
    //    would double the department's cost). 'purchase' rows are excluded
    //    too: paying a supplier increases inventory value, it is not itself
    //    an operational cost — only the later consumption (step 3) is.
    $txStmt = db()->prepare(
        "SELECT category, COALESCE(SUM(amount),0) AS total
         FROM fin_transactions
         WHERE unit_tag = ? AND direction = 'outflow'
           AND category NOT IN ('expense', 'purchase', 'bank_loan_principal', 'internal_transfer', 'opening_balance', 'payroll_expense', 'pension_remittance', 'tax_remittance')
           AND (source_table IS NULL OR source_table NOT IN ('fin_expenses','fin_contract_payments','fin_staff_loans'))
           AND transaction_date BETWEEN ? AND ?
         GROUP BY category ORDER BY total DESC"
    );
    $txStmt->execute([$unitTag, $dateFrom, $dateTo]);
    $transactions = $txStmt->fetchAll();
    $txTotal = array_sum(array_column($transactions, 'total'));

    // 3. Stock issues (material consumption) valued at unit_cost.
    //    destination_type is written as the requesting department's own
    //    business_unit / unit_tag (see dept_material_request_fulfill() and
    //    feed_distribution_request_fulfill()), so it matches $unitTag
    //    directly — no remapping needed.
    // Valued at the weighted FIFO cost recorded on the issue itself
    // (store_issue_stock writes unit_cost/total_cost from the per-batch
    // movements); legacy rows without it fall back to their batch cost.
    $issueStmt = db()->prepare(
        "SELECT i.name AS item_name, i.unit,
                COALESCE(SUM(iss.quantity),0) AS qty_issued,
                CASE WHEN COALESCE(SUM(iss.quantity),0) > 0
                     THEN COALESCE(SUM(COALESCE(iss.total_cost, iss.quantity * COALESCE(b.unit_cost,0))),0) / SUM(iss.quantity)
                     ELSE 0 END AS unit_cost,
                COALESCE(SUM(COALESCE(iss.total_cost, iss.quantity * COALESCE(b.unit_cost,0))),0) AS consumption_value
         FROM wh_stock_issues iss
         JOIN wh_stock_items i ON i.id = iss.stock_item_id
         LEFT JOIN wh_stock_batches b ON b.id = iss.stock_batch_id
         WHERE iss.destination_type = ?
           AND DATE(iss.issued_at) BETWEEN ? AND ?
         GROUP BY i.id, i.name, i.unit
         ORDER BY consumption_value DESC"
    );
    $issueStmt->execute([$unitTag, $dateFrom, $dateTo]);
    $stockIssues = $issueStmt->fetchAll();
    $issueTotal = array_sum(array_column($stockIssues, 'consumption_value'));

    return [
        'unit_tag'       => $unitTag,
        'date_from'      => $dateFrom,
        'date_to'        => $dateTo,
        'expense_total'  => (float)$expenseTotal,
        'tx_total'       => (float)$txTotal,
        'issue_total'    => (float)$issueTotal,
        'grand_total'    => (float)$expenseTotal + (float)$txTotal + (float)$issueTotal,
        'expenses'       => $expenses,
        'transactions'   => $transactions,
        'stock_issues'   => $stockIssues,
    ];
}

/**
 * Returns total dispatched value (revenue) vs cash actually collected.
 * Revenue ≠ Cash — this distinction must be shown clearly on Finance dashboard.
 */
function finance_revenue_vs_collected(?string $dateFrom = null, ?string $dateTo = null): array
{
    $where = "status NOT IN ('failed', 'cancelled')";
    $params = [];
    if ($dateFrom) { $where .= ' AND COALESCE(DATE(dispatched_at), DATE(created_at)) >= ?'; $params[] = $dateFrom; }
    if ($dateTo)   { $where .= ' AND COALESCE(DATE(dispatched_at), DATE(created_at)) <= ?'; $params[] = $dateTo; }

    $stmt = db()->prepare(
        "SELECT COALESCE(SUM(total_price),0) AS total_revenue,
                COALESCE(SUM(amount_paid),0) AS cash_collected,
                COALESCE(SUM(GREATEST(total_price - amount_paid, 0)),0) AS outstanding
         FROM dist_dispatches WHERE {$where}"
    );
    $stmt->execute($params);
    return $stmt->fetch();
}



function expense_create(array $data): int
{
    $bankAccountId = !empty($data['bank_account_id']) ? (int)$data['bank_account_id'] : null;
    $withdrawalType = !empty($data['withdrawal_type']) ? trim($data['withdrawal_type']) : 'operating_expense';
    $recipientName = !empty($data['recipient_name']) ? trim($data['recipient_name']) : null;
    $payMethod = strtolower(trim($data['payment_method'] ?? 'bank'));
    if (!in_array($payMethod, ['bank', 'cash', 'telebirr', 'check'], true)) $payMethod = 'bank';
    $chequeNumber = trim($data['cheque_number'] ?? '') ?: null;
    if ($payMethod === 'check' && (!$chequeNumber || !$bankAccountId)) {
        throw new InvalidArgumentException('በቼክ ሲከፈል የቼክ ቁጥርና የባንክ አካውንት ያስፈልጋል። (Cheque expense needs cheque number and bank account.)');
    }
    if ($bankAccountId) finance_assert_sufficient_balance($bankAccountId, (float)$data['amount']);

    $cols = "unit_tag, category, amount, bank_account_id, withdrawal_type, expense_date, description, recipient_name, requested_by, status";
    $vals = [$data['unit_tag'], $data['category'], (float)$data['amount'], $bankAccountId, $withdrawalType,
             $data['expense_date'], $data['description'] ?: null, $recipientName,
             (function_exists('current_user') && current_user() ? (int)current_user()['id'] : 1)];
    $marks = "?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending'";
    if (db_column_exists('fin_expenses', 'payment_method')) {
        $cols .= ", payment_method, cheque_number"; $marks .= ", ?, ?";
        $vals[] = $payMethod; $vals[] = $chequeNumber;
    }
    db()->prepare("INSERT INTO fin_expenses ({$cols}) VALUES ({$marks})")->execute($vals);
    $id = (int) db()->lastInsertId();
    log_activity('finance', 'create', 'fin_expenses', $id, "Expense/Withdrawal requested: {$withdrawalType} / {$data['category']} {$data['amount']} ETB");
    return $id;
}

// §7 approval workflow: approving an expense also books it as a cash outflow.
function expense_approve(int $expenseId, ?string $overrideReason = null): void
{
    db()->beginTransaction();
    try {
        $expense = db()->prepare("SELECT * FROM fin_expenses WHERE id = ? FOR UPDATE");
        $expense->execute([$expenseId]);
        $expense = $expense->fetch();
        if (!$expense || $expense['status'] !== 'pending') {
            throw new RuntimeException(current_locale() === 'am' ? 'በመጠባበቅ ላይ ያሉ ወጪዎች ብቻ ሊጸድቁ ይችላሉ።' : 'Only pending expenses can be approved.');
        }
        finance_assert_not_self_approve((int)$expense['requested_by'], "expense #{$expenseId}", $overrideReason);
        if (!empty($expense['bank_account_id'])) finance_assert_sufficient_balance((int)$expense['bank_account_id'], (float)$expense['amount']);

        $updated = db()->prepare("UPDATE fin_expenses SET status = 'approved', approved_by = ? WHERE id = ? AND status = 'pending'");
        $updated->execute([(function_exists('current_user') && current_user() ? (int)current_user()['id'] : 1), $expenseId]);
        if ($updated->rowCount() === 0) {
            throw new RuntimeException(current_locale() === 'am' ? 'በመጠባበቅ ላይ ያሉ ወጪዎች ብቻ ሊጸድቁ ይችላሉ።' : 'Only pending expenses can be approved.');
        }

        $bankAccountId = $expense['bank_account_id'] ? (int)$expense['bank_account_id'] : null;
        $category = !empty($expense['withdrawal_type']) && $expense['withdrawal_type'] !== 'operating_expense'
            ? 'withdrawal_' . $expense['withdrawal_type']
            : 'expense';

        $desc = ($expense['description'] ?: $expense['category']);
        if (!empty($expense['recipient_name'])) {
            $desc .= " (ተቀባይ/አላማ: {$expense['recipient_name']})";
        }

        $paymentMethod = 'cash'; // no account chosen = petty cash, not first bank account
        $isCheque = (($expense['payment_method'] ?? '') === 'check');
        if ($isCheque) {
            if (!$bankAccountId || empty($expense['cheque_number'])) {
                throw new RuntimeException('በቼክ ወጪ የቼክ ቁጥርና የባንክ አካውንት ያስፈልጋል። (Cheque expense needs cheque number and bank account.)');
            }
            $paymentMethod = 'check';
        } elseif ($bankAccountId) {
            $accType = db()->query("SELECT account_type FROM fin_bank_accounts WHERE id = {$bankAccountId}")->fetchColumn();
            if ($accType === 'cash') $paymentMethod = 'cash';
            // 2026-11-28: 'mobile' is NOT a valid fin_transactions.payment_method
            // (enum is bank/cash/telebirr/check) — approving an expense paid from
            // a Telebirr account used to fail/roll back here. Telebirr it is.
            elseif ($accType === 'mobile') $paymentMethod = 'telebirr';
        }

        $txId = finance_record_transaction(
            'outflow', (float) $expense['amount'], $expense['unit_tag'], $category,
            $expense['expense_date'], $desc . ($isCheque ? " [Cheque #{$expense['cheque_number']}]" : ''),
            'fin_expenses', $expenseId, null, $paymentMethod, $bankAccountId
        );
        if ($isCheque) {
            // Deducted once above; linked cheque clearing is memo-only.
            cheque_create_linked('issued', $expense['cheque_number'], $bankAccountId,
                $expense['recipient_name'] ?: $expense['category'], (float)$expense['amount'],
                'fin_expenses', $expenseId, $txId, $expense['unit_tag'], "Expense #{$expenseId}: {$expense['category']}");
        }
        db()->commit();
        log_activity('finance', 'update', 'fin_expenses', $expenseId, 'Expense/Withdrawal approved and booked to cash flow');
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
}

function expense_reject(int $expenseId): void
{
    db()->prepare("UPDATE fin_expenses SET status = 'rejected', approved_by = ? WHERE id = ? AND status = 'pending'")
        ->execute([(function_exists('current_user') && current_user() ? (int)current_user()['id'] : 1), $expenseId]);
    log_activity('finance', 'update', 'fin_expenses', $expenseId, 'Expense rejected');
}

/**
 * FR-FN05: Purchase Request -> Purchase Order -> Goods Receipt -> stock.
 * Goods receipt is implemented by simply calling stock_receive() (the same
 * Warehouse function Dairy/Poultry/Fish use) — Finance never writes to
 * warehouse tables directly, same "single choke point" rule as everywhere else.
 */
function purchase_request_create(array $data): int
{
    if ((int)($data['stock_item_id'] ?? 0) <= 0 || (float)($data['quantity'] ?? 0) < 0.01) throw new InvalidArgumentException('Purchase request needs an item and quantity at least 0.01.');
    $stmt = db()->prepare(
        "INSERT INTO fin_purchase_requests (stock_item_id, quantity, justification, requested_by, status)
         VALUES (?, ?, ?, ?, 'pending')"
    );
    $stmt->execute([$data['stock_item_id'], $data['quantity'], $data['justification'] ?: null, (function_exists('current_user') && current_user() ? (int)current_user()['id'] : 1)]);
    $id = (int) db()->lastInsertId();
    log_activity('finance', 'create', 'fin_purchase_requests', $id, 'Purchase request raised');
    return $id;
}

// BR-FN02: above threshold requires approval before it can be "sent" — this
// simplified flow creates the PO directly in 'pending_approval' or 'approved'
// depending on the configurable threshold in `settings`.
function purchase_order_create_from_request(int $requestId, string $supplierName, float $unitPrice): int
{
    if ($unitPrice <= 0 || trim($supplierName) === '') throw new InvalidArgumentException('Supplier and unit price above zero are required.');

    db()->beginTransaction();
    try {
        $prStmt = db()->prepare("SELECT * FROM fin_purchase_requests WHERE id=? FOR UPDATE");
        $prStmt->execute([$requestId]); $pr = $prStmt->fetch();
        if (!$pr || $pr['status'] !== 'pending') throw new RuntimeException('Purchase request is not pending.');
        $threshold = (float) (setting_get('po_approval_threshold') ?? 10000);
        $total = round($unitPrice * (float) $pr['quantity'], 2);
        $status = $total > $threshold ? 'pending_approval' : 'approved';
        $matReqId = !empty($pr['material_request_id']) ? (int)$pr['material_request_id'] : null;
        $stmt = db()->prepare(
            "INSERT INTO fin_purchase_orders (purchase_request_id, material_request_id, supplier_name, stock_item_id, quantity, unit_price, total_amount, status, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([$requestId, $matReqId, $supplierName, $pr['stock_item_id'], $pr['quantity'], $unitPrice, $total, $status, (function_exists('current_user') && current_user() ? (int)current_user()['id'] : 1)]);
        $poId = (int) db()->lastInsertId();

        $claim = db()->prepare("UPDATE fin_purchase_requests SET status = 'converted_to_po' WHERE id = ? AND status='pending'");
        $claim->execute([$requestId]);
        if ($claim->rowCount() !== 1) throw new RuntimeException('Purchase request already converted.');
        db()->commit();
        log_activity('finance', 'create', 'fin_purchase_orders', $poId, "PO created for {$supplierName}, total {$total} ETB (Status: {$status})");
        return $poId;
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
}

function purchase_order_approve(int $poId): void
{
    if (!function_exists('has_role') || !has_role(['super_admin', 'general_manager'])) {
        throw new RuntimeException(current_locale() === 'am' ? 'የግዢ ትዕዛዝ (PO) ማጽደቅ የሚችለው ዋና ስራ አስኪያጅ (GM) ወይም Super Admin ብቻ ነው።' : 'Only General Manager or Super Admin can approve Purchase Orders.');
    }
    $approverId = (function_exists('current_user') && current_user()) ? (int)current_user()['id'] : 1;
    $chk = db()->prepare("SELECT created_by FROM fin_purchase_orders WHERE id=?"); $chk->execute([$poId]);
    if ((int)$chk->fetchColumn() === $approverId) throw new RuntimeException('You cannot approve your own purchase order.');
    $stmt = db()->prepare("UPDATE fin_purchase_orders SET status = 'approved', approved_by = ? WHERE id = ? AND status = 'pending_approval'");
    $stmt->execute([$approverId, $poId]);
    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException(current_locale() === 'am' ? 'የግዢ ትዕዛዙ በመጠባበቅ ላይ (pending approval) አይደለም።' : 'Purchase order is not pending approval.');
    }
    log_activity('finance', 'update', 'fin_purchase_orders', $poId, 'PO approved (BR-FN02)');
}

// Goods receipt: receives PO goods physically into warehouse, creates batch, movement & syncs total
function purchase_order_receive(int $poId, int $warehouseId, ?float $receiveQty = null): void
{
    $ownsTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $ownsTx = true;
    }
    try {
        // Claim first inside the transaction: lock the PO, re-check status,
        // then a guarded status update. A double-click / second receiver can
        // never receive the same PO twice.
        $poStmt = db()->prepare("SELECT * FROM fin_purchase_orders WHERE id = ? FOR UPDATE");
        $poStmt->execute([$poId]);
        $po = $poStmt->fetch();
        if (!$po || !in_array($po['status'], ['approved', 'sent', 'pending_receipt', 'received'], true)) {
            throw new RuntimeException('Purchase order must be approved before receiving goods.');
        }
        $stockItemId = (int) $po['stock_item_id'];
        $alreadyReceived = isset($po['received_quantity']) && $po['received_quantity'] !== null
            ? (float)$po['received_quantity']
            : (($po['status'] === 'received') ? (float)$po['quantity'] : 0.0);
        $remainingQty = round((float)$po['quantity'] - $alreadyReceived, 2);
        if ($remainingQty <= 0) throw new RuntimeException('Purchase order was already fully received.');
        $qty = $receiveQty === null ? $remainingQty : round($receiveQty, 2);
        if ($qty <= 0 || $qty > $remainingQty + 0.0001) {
            throw new InvalidArgumentException("የተረከበ መጠን ከቀረው {$remainingQty} ሊበልጥ አይችልም። (Received qty cannot exceed remaining {$remainingQty}.)");
        }
        $newReceivedQty = round($alreadyReceived + $qty, 2);
        if (db_column_exists('fin_purchase_orders', 'received_quantity')) {
            db()->prepare("UPDATE fin_purchase_orders SET status = 'received', received_quantity = ? WHERE id = ?")
                ->execute([$newReceivedQty, $poId]);
        } else {
            if ($qty < $remainingQty - 0.0001) throw new RuntimeException('Run sql/032 before partial PO receipt.');
            db()->prepare("UPDATE fin_purchase_orders SET status = 'received' WHERE id = ?")->execute([$poId]);
        }
        $unitCost = (float) $po['unit_price'];
        if ($unitCost <= 0 && $qty > 0 && !empty($po['total_amount'])) {
            $unitCost = round((float)$po['total_amount'] / $qty, 4);
        }
        $userId = (function_exists('current_user') && current_user()) ? (int)current_user()['id'] : 1;
        $warehouseId = resolve_warehouse_for_item($stockItemId);

        stock_receive($warehouseId, $stockItemId, $qty, 'purchase', null, 'po_receipt', $unitCost,
            'receive', 'fin_purchase_orders', $poId, "PO #{$poId} goods receipt");

        // Close only the exact PO receiving row(s) — never a LIKE match that
        // could also hit PO#12 when receiving PO#1.
        $fullyReceived = $newReceivedQty >= (float)$po['quantity'] - 0.0001;
        db()->prepare("UPDATE wh_store_receiving SET status = ?, received_quantity = ?, received_by = ?, received_at = NOW() WHERE source_reference IN (?, ?) AND status = 'pending_receipt'")
            ->execute([$fullyReceived ? 'stored' : 'pending_receipt', $newReceivedQty, $userId, "PO#{$poId}", "PO #{$poId}"]);

        // Department-linked PO: physically issue to the department, capped at
        // what the department still needs (mirror of store_confirm_receipt
        // send_to_dept). Any excess stays in the store.
        if (!empty($po['material_request_id'])) {
            $matReqId = (int)$po['material_request_id'];
            $mrStmt = db()->prepare(
                "SELECT mr.*, d.name AS dept_name, d.business_unit AS dept_unit_tag, i.name AS item_name
                 FROM dept_material_requests mr
                 JOIN departments d ON d.id = mr.department_id
                 JOIN wh_stock_items i ON i.id = mr.stock_item_id
                 WHERE mr.id = ? FOR UPDATE"
            );
            $mrStmt->execute([$matReqId]);
            $matReq = $mrStmt->fetch();
            if ($matReq) {
                $remaining = max(0.0, (float)$matReq['requested_quantity'] - (float)$matReq['issued_quantity']);
                $sendQty = min($qty, $remaining);
                if ($sendQty > 0) {
                    $deptUnitTag = $matReq['dept_unit_tag'] ?: 'general_overhead';
                    $issueRes = store_issue_stock($warehouseId, $stockItemId, $sendQty, $deptUnitTag, 'dept_material_requests', $matReqId);
                    $newIssued = (float)$matReq['issued_quantity'] + $sendQty;
                    $newTotal = (float)($matReq['total_cost'] ?? 0) + (float)$issueRes['total_cost'];
                    $newShortage = max(0.0, (float)$matReq['requested_quantity'] - $newIssued);
                    $newStatus = $newShortage <= 0.0001 ? 'sent_to_department' : 'partially_issued';
                    db()->prepare("UPDATE dept_material_requests SET issued_quantity = ?, shortage_quantity = ?, status = ?, unit_cost = ?, total_cost = ? WHERE id = ?")
                        ->execute([$newIssued, $newShortage, $newStatus, $newIssued > 0 ? round($newTotal / $newIssued, 4) : 0, $newTotal, $matReqId]);
                    $deptUrl = in_array($deptUnitTag, ['dairy', 'poultry', 'fish'], true)
                        ? BASE_URL . "/modules/{$deptUnitTag}/material_request.php"
                        : BASE_URL . '/modules/warehouse/requisitions.php';
                    notify_targeted($deptUnitTag, "መጋዘን {$sendQty} {$matReq['item_name']} ለክፍልዎ ልኳል። እባክዎ ርክክቡን ያረጋግጡ።", 'high', null, null, (int)$matReq['department_id'], $deptUrl);
                }
            }
        }

        if ($ownsTx && db()->inTransaction()) {
            db()->commit();
        }
        log_activity('warehouse', 'update', 'fin_purchase_orders', $poId, "PO #{$poId} received ({$qty} units @ {$unitCost} ETB) into warehouse {$warehouseId}");
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

function budget_variance(array $budget): array
{
    $stmt = db()->prepare(
        "SELECT COALESCE(SUM(amount),0) FROM fin_transactions WHERE unit_tag = ? AND direction = 'outflow' AND transaction_date BETWEEN ? AND ?"
    );
    $stmt->execute([$budget['unit_tag'], $budget['period_start'], $budget['period_end']]);
    $actual = (float) $stmt->fetchColumn();
    $planned = (float) $budget['planned_amount'];
    return ['actual' => $actual, 'variance' => $planned - $actual, 'percent_used' => $planned > 0 ? round(($actual / $planned) * 100, 1) : 0];
}

// employees.termination_date is added by sql/023; until that migration has
// run the column may not exist, so payroll queries adapt (cached per request).
function payroll_has_termination_date(): bool
{
    static $has = null;
    if ($has === null) {
        try {
            $stmt = db()->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'employees'
                   AND COLUMN_NAME = 'termination_date'"
            );
            $has = (int)$stmt->fetchColumn() > 0;
        } catch (Throwable) {
            $has = false;
        }
    }
    return $has;
}

// Days of [start, end] the employee was actually employed: from hire_date,
// to termination_date when recorded. A terminated/inactive employee with no
// termination_date (legacy rows) counts as employed up to their last
// attendance day in the period — that is the only evidence they worked then.
function payroll_employed_overlap_days(array $emp, string $start, string $end, ?string $lastAttendance = null): int
{
    $from = $start;
    $hire = (string)($emp['hire_date'] ?? '');
    if ($hire !== '' && hr_valid_date($hire) && $hire > $from) {
        $from = $hire;
    }
    $to = $end;
    $term = (string)($emp['termination_date'] ?? '');
    if ($term !== '' && hr_valid_date($term)) {
        if ($term < $to) {
            $to = $term;
        }
    } elseif (in_array((string)($emp['status'] ?? ''), ['terminated', 'inactive'], true)) {
        if ($lastAttendance === null || !hr_valid_date($lastAttendance)) {
            return 0;
        }
        if ($lastAttendance < $to) {
            $to = $lastAttendance;
        }
    }
    if ($to < $from) {
        return 0;
    }
    return (int)(new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days + 1;
}

// Salary factor for the period itself: a full calendar month pays the full
// monthly salary; any other period pays period_days/30 of it.
function payroll_period_factor(string $start, string $end): float
{
    $s = new DateTimeImmutable($start);
    $e = new DateTimeImmutable($end);
    $isFullMonth = $s->format('d') === '01'
        && $s->format('Y-m') === $e->format('Y-m')
        && $e->format('d') === $e->format('t');
    if ($isFullMonth) {
        return 1.0;
    }
    $days = (int)$s->diff($e)->days + 1;
    return $days / 30.0;
}

// Employees payable for a period: base_salary > 0 and employed during the
// period — including people terminated after (or during) it, who still earn
// their final pay. Legacy terminated/inactive rows without a
// termination_date are included only when attendance proves they worked in
// the period. Each row carries att_count / last_att for coverage checks.
function payroll_eligible_employees(string $start, string $end): array
{
    $termCond = payroll_has_termination_date()
        ? "((e.termination_date IS NOT NULL AND e.termination_date >= ?)
            OR (e.termination_date IS NULL AND (e.status IN ('active', 'on_leave') OR COALESCE(a.cnt, 0) > 0)))"
        : "(e.status IN ('active', 'on_leave') OR COALESCE(a.cnt, 0) > 0)";
    $params = [$start, $end, $end];
    if (payroll_has_termination_date()) {
        $params[] = $start;
    }
    $stmt = db()->prepare(
        "SELECT e.*, COALESCE(a.cnt, 0) AS att_count, a.last_att AS last_att
         FROM employees e
         LEFT JOIN (
             SELECT employee_id, COUNT(*) AS cnt, MAX(attendance_date) AS last_att
             FROM attendance
             WHERE attendance_date BETWEEN ? AND ?
             GROUP BY employee_id
         ) a ON a.employee_id = e.id
         WHERE e.base_salary > 0
           AND (e.hire_date IS NULL OR e.hire_date <= ?)
           AND {$termCond}
         ORDER BY e.id"
    );
    $stmt->execute($params);
    return $stmt->fetchAll();
}

// BR-FN03: payroll cannot be finalized until attendance for the period is
// complete: every payable employee must have an attendance row for every
// day they were employed inside the period.
function payroll_can_finalize(string $start, string $end): bool
{
    employee_leave_status_sync();

    // International HR Rule: Cannot finalize payroll for future or ongoing uncompleted periods
    $today = date('Y-m-d');
    if (!hr_valid_date($start) || !hr_valid_date($end) || $end < $start || $end > $today) {
        return false;
    }

    foreach (payroll_eligible_employees($start, $end) as $emp) {
        $overlapDays = payroll_employed_overlap_days($emp, $start, $end, $emp['last_att'] ?? null);
        if ((int)$emp['att_count'] < $overlapDays) {
            return false;
        }
    }
    return true;
}

function payroll_run_create(string $start, string $end): int
{
    $today = date('Y-m-d');
    if ($start > $today) {
        throw new InvalidArgumentException(
            current_locale() === 'am'
                ? 'ደመወዝ የሚሰላው ለተሰራ ያለፈ ወር ብቻ ነው። ወደፊት ላልተሰራበት ወር ደመወዝ መፍጠር አይቻልም።'
                : 'Payroll can only be created for past worked periods in arrears, not in advance.'
        );
    }

    // Check for overlapping run
    $overlap = db()->prepare("SELECT id FROM fin_payroll_runs WHERE (period_start <= ? AND period_end >= ?)");
    $overlap->execute([$end, $start]);
    if ($overlap->fetch()) {
        throw new InvalidArgumentException(
            current_locale() === 'am'
                ? 'ለዚህ ወቅት አስቀድሞ የተፈጠረ የደመወዝ ዙር አለ። የተደራረበ የደመወዝ ክፍያ መፍጠር አይቻልም።'
                : 'An existing payroll run overlaps with this date range.'
        );
    }

    $userId = (function_exists('current_user') && current_user()) ? (int)(function_exists('current_user') && current_user() ? (int)current_user()['id'] : 1) : 1;
    $stmt = db()->prepare("INSERT INTO fin_payroll_runs (period_start, period_end, status, processed_by) VALUES (?, ?, 'draft', ?)");
    $stmt->execute([$start, $end, $userId]);
    $id = (int) db()->lastInsertId();
    log_activity('finance', 'create', 'fin_payroll_runs', $id, "Payroll run created {$start} to {$end}");
    // Provisional slips so the draft shows totals + the employee table
    // (and bonuses can be added) instead of an empty page. Finalize
    // recomputes every value, so these are a preview only.
    payroll_generate_draft_slips($id);
    return $id;
}

/**
 * Ethiopian Employment Income Tax brackets, Proclamation No. 979/2016.
 * The settings form (modules/finance/payroll.php) may override them via the
 * 'payroll_tax_brackets' setting; anything malformed falls back to these.
 *
 * Taxable Income Bracket (ETB)  | Tax Rate | Deduction (ETB)
 * 0 - 600                       | 0%       | 0
 * 601 - 1,650                   | 10%      | 60.00
 * 1,651 - 3,200                 | 15%      | 142.50
 * 3,201 - 5,250                 | 20%      | 302.50
 * 5,251 - 7,800                 | 25%      | 565.00
 * 7,801 - 10,900                | 30%      | 955.00
 * Over 10,900                   | 35%      | 1,500.00
 */
function payroll_default_tax_brackets(): array
{
    return [
        ['min' => 0.0,       'max' => 600.0,    'rate' => 0.0,  'deduction' => 0.0,     'label' => '0 – 600 (0%)'],
        ['min' => 600.0,     'max' => 1650.0,   'rate' => 10.0, 'deduction' => 60.00,   'label' => '601 – 1,650 (10%)'],
        ['min' => 1650.0,    'max' => 3200.0,   'rate' => 15.0, 'deduction' => 142.50,  'label' => '1,651 – 3,200 (15%)'],
        ['min' => 3200.0,    'max' => 5250.0,   'rate' => 20.0, 'deduction' => 302.50,  'label' => '3,201 – 5,250 (20%)'],
        ['min' => 5250.0,    'max' => 7800.0,   'rate' => 25.0, 'deduction' => 565.00,  'label' => '5,251 – 7,800 (25%)'],
        ['min' => 7800.0,    'max' => 10900.0,  'rate' => 30.0, 'deduction' => 955.00,  'label' => '7,801 – 10,900 (30%)'],
        ['min' => 10900.0,   'max' => null,     'rate' => 35.0, 'deduction' => 1500.00, 'label' => 'ከ 10,900 በላይ (35%)'],
    ];
}

function payroll_get_tax_brackets(): array
{
    try {
        $raw = setting_get('payroll_tax_brackets');
    } catch (Throwable) {
        $raw = null;
    }
    if ($raw !== null && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded) && $decoded !== []) {
            $brackets = [];
            $valid = true;
            foreach ($decoded as $b) {
                if (!is_array($b)
                    || !isset($b['min'], $b['rate'], $b['deduction'])
                    || !is_numeric($b['min']) || !is_numeric($b['rate']) || !is_numeric($b['deduction'])
                    || (float)$b['min'] < 0
                    || (float)$b['rate'] < 0 || (float)$b['rate'] > 100
                    || (float)$b['deduction'] < 0
                ) {
                    $valid = false;
                    break;
                }
                $max = $b['max'] ?? null;
                if ($max === '' || $max === null) {
                    $max = null;
                } elseif (!is_numeric($max) || (float)$max <= (float)$b['min']) {
                    $valid = false;
                    break;
                } else {
                    $max = (float)$max;
                }
                $brackets[] = [
                    'min' => (float)$b['min'],
                    'max' => $max,
                    'rate' => (float)$b['rate'],
                    'deduction' => (float)$b['deduction'],
                    'label' => isset($b['label']) && trim((string)$b['label']) !== ''
                        ? (string)$b['label']
                        : ((float)$b['min'] . ' – ' . ($max === null ? '∞' : (string)$max) . ' (' . (float)$b['rate'] . '%)'),
                ];
            }
            if ($valid && $brackets !== []) {
                usort($brackets, fn($a, $b) => $a['min'] <=> $b['min']);
                return $brackets;
            }
        }
    }
    return payroll_default_tax_brackets();
}

function payroll_save_tax_brackets(array $brackets): void
{
    setting_set('payroll_tax_brackets', json_encode($brackets, JSON_UNESCAPED_UNICODE));
}

function payroll_calculate_tax(float $taxableGross): float
{
    if ($taxableGross <= 0.0) {
        return 0.0;
    }
    $brackets = payroll_get_tax_brackets();
    // First bracket whose ceiling covers the income; the open-ended top
    // bracket (max = null) catches everything above it.
    $selected = $brackets[count($brackets) - 1];
    foreach ($brackets as $b) {
        if ($b['max'] === null || $taxableGross <= $b['max']) {
            $selected = $b;
            break;
        }
    }
    return max(0.0, round($taxableGross * ($selected['rate'] / 100.0) - $selected['deduction'], 2));
}

/**
 * Calculates Pension strictly on base salary (or earned basic), NEVER on bonuses or allowances.
 * Rates come from the payroll settings form keys pension_employee_rate /
 * pension_employer_rate (percent); defaults 7% / 11% (Proclamation 715/2011).
 */
function payroll_calculate_pension(float $baseSalary, string $employmentType = 'permanent'): array
{
    if (!in_array(strtolower(trim($employmentType)), ['permanent', 'ቋሚ', 'ቋሚ ሰራተኛ'], true)) {
        return ['employee' => 0.0, 'employer' => 0.0];
    }
    $empRate = 7.0;
    $orgRate = 11.0;
    try {
        $savedEmp = setting_get('pension_employee_rate');
        if ($savedEmp !== null && is_numeric($savedEmp) && (float)$savedEmp >= 0 && (float)$savedEmp <= 100) {
            $empRate = (float)$savedEmp;
        }
        $savedOrg = setting_get('pension_employer_rate');
        if ($savedOrg !== null && is_numeric($savedOrg) && (float)$savedOrg >= 0 && (float)$savedOrg <= 100) {
            $orgRate = (float)$savedOrg;
        }
    } catch (Throwable) {
        // Settings unavailable: statutory defaults above.
    }
    return [
        'employee' => round($baseSalary * $empRate / 100.0, 2),
        'employer' => round($baseSalary * $orgRate / 100.0, 2),
    ];
}

/**
 * Computes one employee's payslip values for a payroll run: period +
 * hire/termination proration of the basic salary, absence deduction,
 * pension (on earned basic only, NEVER on bonuses), taxable gross (earned
 * basic + preserved allowances, less the tax-exempt employee pension),
 * income tax, and the staff-loan salary deduction (preview only here —
 * repayments are written by payroll_finalize()). Pure computation + reads;
 * it never writes. Shared by payroll_finalize() and
 * payroll_generate_draft_slips() so a draft preview shows exactly the
 * numbers Finalize will produce.
 */
function payroll_build_slip_values(array $run, array $emp, int $runId): array
{
    $baseSalary = (float) ($emp['base_salary'] ?? 0);
    $dailyRate = round($baseSalary / 30.0, 2);
    $empType = $emp['employment_type'] ?? 'permanent';
    $periodStart = (string)$run['period_start'];
    $periodEnd = (string)$run['period_end'];
    $periodDays = (int)(new DateTimeImmutable($periodStart))->diff(new DateTimeImmutable($periodEnd))->days + 1;

    // Detailed attendance summary for the period
    $stmtAtt = db()->prepare(
        "SELECT
            SUM(status = 'present') AS present_cnt,
            SUM(status = 'late') AS late_cnt,
            SUM(status = 'half_day') AS half_cnt,
            SUM(status IN ('on_leave', 'leave')) AS leave_cnt,
            SUM(status = 'absent') AS absent_cnt,
            MAX(attendance_date) AS last_att
         FROM attendance
         WHERE employee_id = ? AND attendance_date BETWEEN ? AND ?"
    );
    $stmtAtt->execute([$emp['id'], $periodStart, $periodEnd]);
    $att = $stmtAtt->fetch();

    $presentCnt = (int)($att['present_cnt'] ?? 0);
    $lateCnt    = (int)($att['late_cnt'] ?? 0);
    $halfCnt    = (int)($att['half_cnt'] ?? 0);
    $leaveCnt   = (int)($att['leave_cnt'] ?? 0);
    $absentCnt  = (int)($att['absent_cnt'] ?? 0);

    // a) Prorated basic: full calendar month = full salary, shorter period
    //    = period_days/30; hired/terminated mid-period scales by the
    //    employed overlap. Unpaid absence then deducts at the daily rate.
    $overlapDays = payroll_employed_overlap_days($emp, $periodStart, $periodEnd, $att['last_att'] ?? null);
    $overlapFactor = $periodDays > 0 ? $overlapDays / $periodDays : 0.0;
    $proratedBasic = round($baseSalary * payroll_period_factor($periodStart, $periodEnd) * $overlapFactor, 2);
    $unpaidAbsentDays = (float)$absentCnt + ((float)$halfCnt * 0.5);
    $absenceDeduction = round(($baseSalary / 30.0) * $unpaidAbsentDays, 2);
    $earnedBasic = max(0.0, round($proratedBasic - $absenceDeduction, 2));

    // b) Pension strictly on earnedBasic, NEVER on bonuses
    $pension = payroll_calculate_pension($earnedBasic, $empType);
    $pensionEmp = $pension['employee'];
    $pensionOrg = $pension['employer'];

    // c) Taxable Gross Income = earnedBasic + preserved allowances,
    //    less the employee pension (tax-exempt under Proclamation
    //    979/2016). Allowances added via the add-bonus flow survive
    //    Finalize (audit 2026-11-15: they were wiped).
    $chkSlipEarly = db()->prepare("SELECT id, allowances, total_paid FROM fin_payslips WHERE payroll_run_id = ? AND employee_id = ?");
    $chkSlipEarly->execute([$runId, $emp['id']]);
    $existingSlip = $chkSlipEarly->fetch();
    $existingAllowances = $existingSlip ? (float)($existingSlip['allowances'] ?? 0) : 0.0;
    $existingTotalPaid = $existingSlip ? (float)($existingSlip['total_paid'] ?? 0) : 0.0;
    $taxableGross = max(0.0, round($earnedBasic + $existingAllowances - $pensionEmp, 2));

    // d) Ethiopian Income Tax Brackets (Proclamation 979/2016 / settings)
    $taxAmount = payroll_calculate_tax($taxableGross);

    // e) Staff-loan salary deduction: sum of min(monthly_deduction,
    //    remaining) over active loans, capped at net pay before the loan
    //    deduction so a slip can never go negative. Allocations are in
    //    loan-id order for payroll_finalize() to book as repayments.
    $grossPay = round($earnedBasic + $existingAllowances, 2);
    $netBeforeLoan = max(0.0, round($grossPay - $taxAmount - $pensionEmp, 2));
    $loanDeduction = 0.0;
    $loanAllocations = [];
    try {
        $loanStmt = db()->prepare(
            "SELECT id, monthly_deduction, remaining_amount FROM fin_staff_loans
             WHERE employee_id = ? AND status = 'active'
               AND remaining_amount > 0 AND monthly_deduction > 0
             ORDER BY id"
        );
        $loanStmt->execute([$emp['id']]);
        $capLeft = $netBeforeLoan;
        foreach ($loanStmt->fetchAll() as $loan) {
            if ($capLeft <= 0) {
                break;
            }
            $amount = round(min((float)$loan['monthly_deduction'], (float)$loan['remaining_amount'], $capLeft), 2);
            if ($amount > 0) {
                $loanAllocations[] = ['loan_id' => (int)$loan['id'], 'amount' => $amount];
                $loanDeduction = round($loanDeduction + $amount, 2);
                $capLeft = round($capLeft - $amount, 2);
            }
        }
    } catch (Throwable) {
        // fin_staff_loans not migrated yet: no deduction, never crash payroll.
        $loanDeduction = 0.0;
        $loanAllocations = [];
    }

    // f) Net Pay
    $totalDeductions = round($taxAmount + $pensionEmp + $loanDeduction, 2);
    $netPay = max(0.0, round($grossPay - $totalDeductions, 2));
    $daysWorked = $presentCnt + $lateCnt + $leaveCnt + ($halfCnt * 0.5);

    return [
        'base_salary' => $baseSalary,
        'daily_rate' => $dailyRate,
        'days_present' => $daysWorked,
        'gross_pay' => $grossPay,
        'allowances' => $existingAllowances,
        'tax_amount' => $taxAmount,
        'pension_employee' => $pensionEmp,
        'pension_employer' => $pensionOrg,
        'loan_deduction' => $loanDeduction,
        'earned_basic' => $earnedBasic,
        'prorated_basic' => $proratedBasic,
        'absence_deduction' => $absenceDeduction,
        'overlap_days' => $overlapDays,
        'period_days' => $periodDays,
        'late_days' => $lateCnt,
        'loan_allocations' => $loanAllocations,
        'deductions' => $totalDeductions,
        'net_pay' => $netPay,
        'total_paid' => $existingTotalPaid,
        'existing_slip_id' => $existingSlip ? (int)$existingSlip['id'] : null,
    ];
}

/**
 * Creates provisional payslip rows when a draft run is created, so the
 * draft shows totals + the employee table (and bonuses can be added)
 * instead of an empty page. Finalize recomputes every value through the
 * same helper, so these rows are always a preview, never final. Loan
 * deductions show in the preview but no repayment is written here.
 */
function payroll_has_loan_deduction_column(): bool
{
    static $has = null;
    if ($has === null) {
        try {
            $has = (bool) db()->query(
                "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fin_payslips'
                   AND COLUMN_NAME = 'loan_deduction'"
            )->fetchColumn();
        } catch (Throwable) { $has = false; }
    }
    return $has;
}

/** Leave balance (computed, never stored): entitlement - approved annual days in year. */
function leave_balance(int $employeeId, ?int $year = null): array
{
    $year = $year ?? (int) date('Y');
    $entitlement = 16.0;
    try {
        $st = db()->prepare("SELECT annual_leave_days FROM employees WHERE id = ?");
        $st->execute([$employeeId]);
        $v = $st->fetchColumn();
        if ($v !== false && $v !== null) $entitlement = (float) $v;
    } catch (Throwable) { /* column arrives with sql/024 */ }
    $used = 0.0; $pending = 0.0;
    try {
        $hasType = (bool) db()->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='leave_requests' AND COLUMN_NAME='leave_type'")->fetchColumn();
        $typeCond = $hasType ? "AND COALESCE(leave_type,'annual') = 'annual'" : '';
        foreach (['approved' => 'used', 'pending' => 'pending'] as $status => $key) {
            $st = db()->prepare(
                "SELECT COALESCE(SUM(DATEDIFF(LEAST(end_date, ?), GREATEST(start_date, ?)) + 1),0)
                 FROM leave_requests WHERE employee_id = ? AND status = ? {$typeCond}
                   AND end_date >= ? AND start_date <= ?"
            );
            $st->execute(["{$year}-12-31", "{$year}-01-01", $employeeId, $status, "{$year}-01-01", "{$year}-12-31"]);
            $$key = (float) $st->fetchColumn();
        }
    } catch (Throwable $e) { error_log('leave_balance failed: ' . $e->getMessage()); }
    return ['entitlement' => $entitlement, 'used' => $used, 'pending' => $pending,
            'remaining' => $entitlement - $used, 'year' => $year];
}

function payroll_generate_draft_slips(int $runId): void
{
    $run = db()->query("SELECT * FROM fin_payroll_runs WHERE id = " . (int) $runId)->fetch();
    if (!$run) return;
    $eligible = payroll_eligible_employees($run['period_start'], $run['period_end']);
    // Remove provisional slips of employees no longer payable (e.g.
    // terminated before this period) so a recalculated draft never keeps
    // paying a terminated employee in full. Finalized runs untouched.
    if (($run['status'] ?? 'draft') === 'draft') {
        $ids = array_map(fn($e) => (int)$e['id'], $eligible);
        if ($ids === []) {
            db()->prepare("DELETE FROM fin_payslips WHERE payroll_run_id = ?")->execute([$runId]);
        } else {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            db()->prepare("DELETE FROM fin_payslips WHERE payroll_run_id = ? AND employee_id NOT IN ({$ph})")
                ->execute(array_merge([$runId], $ids));
        }
    }
    foreach ($eligible as $emp) {
        $v = payroll_build_slip_values($run, $emp, $runId);
        if ($v['existing_slip_id']) continue; // slip already exists (e.g. bonus added)
        $loanCol = payroll_has_loan_deduction_column() ? ', loan_deduction' : '';
        $loanPh  = payroll_has_loan_deduction_column() ? ', ?' : '';
        $params = [
            $runId, $emp['id'], $v['base_salary'], $v['daily_rate'], $v['days_present'],
            $v['gross_pay'], $v['allowances'], $v['tax_amount'], $v['pension_employee'], $v['pension_employer'],
            $v['deductions'], $v['net_pay'], $v['net_pay']
        ];
        if (payroll_has_loan_deduction_column()) $params[] = $v['loan_deduction'];
        db()->prepare(
            "INSERT INTO fin_payslips (
                payroll_run_id, employee_id, base_salary, daily_rate, days_present,
                gross_pay, allowances, tax_amount, pension_employee, pension_employer,
                deductions, net_pay, total_paid, remaining_balance{$loanCol}
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0.00, ?{$loanPh})"
        )->execute($params);
    }
}

function payroll_finalize(int $runId): void
{
    $run = db()->query("SELECT * FROM fin_payroll_runs WHERE id = " . (int) $runId)->fetch();
    if (!$run) throw new RuntimeException('Payroll run not found.');

    $today = date('Y-m-d');
    if ($run['period_end'] > $today) {
        throw new RuntimeException(
            current_locale() === 'am'
                ? 'የደመወዝ ክፍያ ወቅቱ ገና አልተጠናቀቀም። ደመወዝ የሚሰላውና የሚከፈለው የወሩ የስራ ቀናት ሲጠናቀቁ ብቻ ነው።'
                : 'Cannot finalize payroll for an ongoing or future pay period. Payroll is processed in arrears after the period ends.'
        );
    }

    if (!payroll_can_finalize($run['period_start'], $run['period_end'])) {
        throw new RuntimeException(
            current_locale() === 'am'
                ? 'የሁሉም ሰራተኞች የስራ መገኘት (attendance) ገና አልተጠናቀቀም።'
                : 'Attendance is not complete for every payable employee in this period yet.'
        );
    }

    $ownsTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $ownsTx = true;
    }
    try {
        // Claim the run first: only a draft can finalize, exactly once.
        // This is also what makes the loan repayments below idempotent —
        // a second finalize (double click / retry) throws here before
        // writing anything.
        $claim = db()->prepare(
            "UPDATE fin_payroll_runs SET status = 'finalized', finalized_at = NOW()
             WHERE id = ? AND status = 'draft'"
        );
        $claim->execute([$runId]);
        if ($claim->rowCount() !== 1) {
            throw new RuntimeException(
                current_locale() === 'am'
                    ? 'ይህ የደመወዝ ዙር ቀድሞ ተጠናቋል ወይም ረቂቅ (draft) አይደለም።'
                    : 'This payroll run is already finalized or is not a draft.'
            );
        }

        $employees = payroll_eligible_employees($run['period_start'], $run['period_end']);
        $eligibleIds = array_map(fn($e) => (int)$e['id'], $employees);

        // Drop provisional slips of employees no longer payable for the
        // period (terminated before it, salary removed, ...). Draft slips
        // cannot have payments (payroll_record_payment requires a
        // finalized run), so no money record is lost.
        if ($eligibleIds === []) {
            db()->prepare("DELETE FROM fin_payslips WHERE payroll_run_id = ?")->execute([$runId]);
        } else {
            $placeholders = implode(',', array_fill(0, count($eligibleIds), '?'));
            db()->prepare(
                "DELETE FROM fin_payslips WHERE payroll_run_id = ? AND employee_id NOT IN ({$placeholders})"
            )->execute(array_merge([$runId], $eligibleIds));
        }

        $createdBy = (function_exists('current_user') && current_user())
            ? (int)current_user()['id']
            : (int)($run['processed_by'] ?? 1);

        foreach ($employees as $emp) {
            // Shared computation (proration, tax, pension, absence, loan
            // deduction, preserved allowances) — the same values a draft
            // preview shows, so Finalize never surprises the reviewer.
            $v = payroll_build_slip_values($run, $emp, $runId);
            $remaining = max(0.0, round($v['net_pay'] - $v['total_paid'], 2));

            if ($v['existing_slip_id']) {
                $loanSet = payroll_has_loan_deduction_column() ? ', loan_deduction = ?' : '';
                $updParams = [
                    $v['base_salary'], $v['daily_rate'], $v['days_present'],
                    $v['gross_pay'], $v['allowances'], $v['tax_amount'],
                    $v['pension_employee'], $v['pension_employer'], $v['deductions'],
                    $v['net_pay'], $remaining,
                ];
                if (payroll_has_loan_deduction_column()) $updParams[] = $v['loan_deduction'];
                $updParams[] = $v['existing_slip_id'];
                db()->prepare("
                    UPDATE fin_payslips SET
                        base_salary = ?, daily_rate = ?, days_present = ?,
                        gross_pay = ?, allowances = ?, tax_amount = ?,
                        pension_employee = ?, pension_employer = ?, deductions = ?,
                        net_pay = ?, remaining_balance = ?{$loanSet}
                    WHERE id = ?
                ")->execute($updParams);
            } else {
                $loanCol = payroll_has_loan_deduction_column() ? ', loan_deduction' : '';
                $loanPh  = payroll_has_loan_deduction_column() ? ', ?' : '';
                $insParams = [
                    $runId, $emp['id'], $v['base_salary'], $v['daily_rate'], $v['days_present'],
                    $v['gross_pay'], $v['allowances'], $v['tax_amount'], $v['pension_employee'], $v['pension_employer'],
                    $v['deductions'], $v['net_pay'], $remaining
                ];
                if (payroll_has_loan_deduction_column()) $insParams[] = $v['loan_deduction'];
                db()->prepare(
                    "INSERT INTO fin_payslips (
                        payroll_run_id, employee_id, base_salary, daily_rate, days_present,
                        gross_pay, allowances, tax_amount, pension_employee, pension_employer,
                        deductions, net_pay, total_paid, remaining_balance{$loanCol}
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0.00, ?{$loanPh})"
                )->execute($insParams);
            }

            // Book the loan deduction as repayments (finalize only).
            foreach ($v['loan_allocations'] as $alloc) {
                $amount = (float)$alloc['amount'];
                if ($amount <= 0) {
                    continue;
                }
                $dec = db()->prepare(
                    "UPDATE fin_staff_loans
                     SET remaining_amount = remaining_amount - ?
                     WHERE id = ? AND status = 'active' AND remaining_amount >= ?"
                );
                $dec->execute([$amount, $alloc['loan_id'], $amount]);
                if ($dec->rowCount() !== 1) {
                    throw new RuntimeException('Staff loan changed during payroll finalize; nothing was saved, please retry.');
                }
                db()->prepare(
                    "INSERT INTO fin_staff_loan_repayments
                        (loan_id, employee_id, amount, payment_date, repayment_source, notes, created_by, created_at)
                     VALUES (?, ?, ?, ?, 'salary_deduction', ?, ?, NOW())"
                )->execute([
                    $alloc['loan_id'], $emp['id'], $amount, $run['period_end'],
                    "Salary deduction, payroll run #{$runId}", $createdBy,
                ]);
                db()->prepare(
                    "UPDATE fin_staff_loans SET status = 'fully_paid'
                     WHERE id = ? AND remaining_amount <= 0.01"
                )->execute([$alloc['loan_id']]);
            }
        }

        if ($ownsTx && db()->inTransaction()) {
            db()->commit();
        }
        log_activity('finance', 'update', 'fin_payroll_runs', $runId, "Payroll finalized for period {$run['period_start']} to {$run['period_end']}");
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

function setting_get(string $key): ?string
{
    $stmt = db()->prepare("SELECT setting_value FROM settings WHERE setting_key = ?");
    $stmt->execute([$key]);
    $val = $stmt->fetchColumn();
    return $val === false ? null : $val;
}

function setting_set(string $key, string $value): void
{
    db()->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
        ->execute([$key, $value]);
}

/**
 * Reads a site setting for code that runs before a full page context
 * exists (locale/theme). Returns null when the settings table or the key
 * is missing instead of throwing, so a fresh/migrating install never
 * breaks. Result is cached per request.
 */
function site_setting(string $key): ?string
{
    static $cache = [];
    if (array_key_exists($key, $cache)) return $cache[$key];
    try {
        $cache[$key] = setting_get($key);
    } catch (Throwable) {
        $cache[$key] = null;
    }
    return $cache[$key];
}

/* ===================== FISH FARM (SAD section 5.3) ===================== */

function pond_register(string $name, ?float $areaSqM): int
{
    $stmt = db()->prepare("INSERT INTO fish_ponds (name, area_sq_m, status) VALUES (?, ?, 'empty')");
    $stmt->execute([$name, $areaSqM ?: null]);
    $id = (int) db()->lastInsertId();
    log_activity('fish', 'create', 'fish_ponds', $id, "Pond '{$name}' registered");
    return $id;
}

function fish_stock_pond(int $pondId, string $species, string $date, int $quantity, ?float $density): int
{
    db()->beginTransaction();
    try {
        $stmt = db()->prepare(
            "INSERT INTO fish_stocks (pond_id, species, stocking_date, stocking_quantity, stocking_density_per_sq_m, status)
             VALUES (?, ?, ?, ?, ?, 'active')"
        );
        $stmt->execute([$pondId, $species, $date, $quantity, $density ?: null]);
        $id = (int) db()->lastInsertId();
        db()->prepare("UPDATE fish_ponds SET status = 'stocked' WHERE id = ?")->execute([$pondId]);
        db()->commit();
        log_activity('fish', 'create', 'fish_stocks', $id, "Stocked {$quantity} {$species}");
        return $id;
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
}

// BR-F01: a reading outside the safe range for the species auto-flags —
// this is the one domain where a passive log isn't good enough; it raises
// a High-priority notification, not just a record.
function fish_water_quality_thresholds(): array
{
    // [min, max] safe ranges — tilapia-typical defaults, adjustable later via `settings`.
    return [
        'ph' => [6.5, 9.0],
        'dissolved_oxygen_mg_l' => [4.0, 100],
        'temperature_celsius' => [20.0, 32.0],
    ];
}

function fish_record_water_quality(int $pondId, array $data): void
{
    $t = fish_water_quality_thresholds();
    $ph = $data['ph'] !== '' ? (float) $data['ph'] : null;
    $do = $data['dissolved_oxygen_mg_l'] !== '' ? (float) $data['dissolved_oxygen_mg_l'] : null;
    $temp = $data['temperature_celsius'] !== '' ? (float) $data['temperature_celsius'] : null;

    $withinRange = true;
    if ($ph !== null && ($ph < $t['ph'][0] || $ph > $t['ph'][1])) $withinRange = false;
    if ($do !== null && $do < $t['dissolved_oxygen_mg_l'][0]) $withinRange = false;
    if ($temp !== null && ($temp < $t['temperature_celsius'][0] || $temp > $t['temperature_celsius'][1])) $withinRange = false;

    $stmt = db()->prepare(
        "INSERT INTO fish_water_quality_readings (pond_id, reading_at, ph, dissolved_oxygen_mg_l, temperature_celsius, within_safe_range, recorded_by)
         VALUES (?, NOW(), ?, ?, ?, ?, ?)"
    );
    $stmt->execute([$pondId, $ph, $do, $temp, $withinRange ? 1 : 0, (function_exists('current_user') && current_user() ? (int)current_user()['id'] : 1)]);
    log_activity('fish', 'create', 'fish_water_quality_readings', $pondId, $withinRange ? 'Water quality reading recorded (within range)' : 'Water quality OUT OF RANGE');

    if (!$withinRange) {
        $pondName = db()->query("SELECT name FROM fish_ponds WHERE id = " . (int) $pondId)->fetchColumn();
        db()->prepare("INSERT INTO notifications (module, priority, message) VALUES ('fish', 'high', ?)")
            ->execute(["Water quality out of safe range in pond: {$pondName}"]);
    }
}

function fish_log_feeding(int $fishStockId, float $quantityKg, string $feedType, ?string $feedDate = null): bool
{
    if ($quantityKg <= 0) {
        throw new InvalidArgumentException('Feed quantity must be greater than zero.');
    }
    $stockStmt = db()->prepare("SELECT * FROM fish_stocks WHERE id = ?");
    $stockStmt->execute([$fishStockId]);
    $stock = $stockStmt->fetch();
    if (!$stock) throw new RuntimeException("Fish stock not found.");

    $feedTimestamp = ($feedDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $feedDate))
        ? ($feedDate . ' ' . date('H:i:s'))
        : date('Y-m-d H:i:s');

    // Strict item: never guess an id. Missing config or insufficient stock
    // fails the whole entry — no phantom feeding log without a deduction.
    $feedItem = db()->query("SELECT id FROM wh_stock_items WHERE sku = 'FEED-FISH-01' LIMIT 1")->fetch();
    if (!$feedItem) {
        throw new RuntimeException('Fish feed stock item (FEED-FISH-01) is not configured.');
    }
    $feedItemId = (int)$feedItem['id'];
    $warehouseId = resolve_warehouse_for_item($feedItemId);

    $ownsTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $ownsTx = true;
    }
    try {
        store_issue_stock($warehouseId, $feedItemId, $quantityKg, 'fish', 'fish_feeding', $fishStockId);
        $stmt = db()->prepare(
            "INSERT INTO fish_feeding_logs (fish_stock_id, scheduled_at, completed_at, quantity_kg, feed_type, status)
             VALUES (?, ?, ?, ?, ?, 'completed')"
        );
        $stmt->execute([$fishStockId, $feedTimestamp, $feedTimestamp, $quantityKg, $feedType ?: null]);
        if ($ownsTx && db()->inTransaction()) {
            db()->commit();
        }
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
    log_activity('fish', 'create', 'fish_feeding_logs', $fishStockId, "Fed {$quantityKg}kg {$feedType}");
    return true;
}

function fish_calculate_fcr(int $fishStockId): float
{
    $stock = db()->query("SELECT * FROM fish_stocks WHERE id = " . (int)$fishStockId)->fetch();
    if (!$stock) return 0.0;
    
    $totalFeed = (float)db()->query("SELECT COALESCE(SUM(quantity_kg),0) FROM fish_feeding_logs WHERE fish_stock_id = {$fishStockId}")->fetchColumn();
    $liveCount = (int)$stock['stocking_quantity'] - (int)$stock['cumulative_mortality'];
    
    $latestSample = (float)db()->query("SELECT average_weight_g FROM fish_growth_samples WHERE fish_stock_id = {$fishStockId} ORDER BY sample_date DESC LIMIT 1")->fetchColumn() ?: 0.0;
    $initialSample = (float)db()->query("SELECT average_weight_g FROM fish_growth_samples WHERE fish_stock_id = {$fishStockId} ORDER BY sample_date ASC LIMIT 1")->fetchColumn() ?: 15.0; // default fingerling 15g
    
    $currentBiomass = ($liveCount * $latestSample) / 1000.0;
    $initialBiomass = ((int)$stock['stocking_quantity'] * $initialSample) / 1000.0;
    $harvestedKg = (float)$stock['cumulative_harvested_kg'];
    
    $netGainKg = ($currentBiomass + $harvestedKg) - $initialBiomass;
    return ($netGainKg > 0.01 && $totalFeed > 0) ? round($totalFeed / $netGainKg, 2) : 0.0;
}

function fish_record_growth_sample(int $fishStockId, string $date, int $sampleSize, float $avgWeightG): void
{
    $stmt = db()->prepare("INSERT INTO fish_growth_samples (fish_stock_id, sample_date, sample_size, average_weight_g) VALUES (?, ?, ?, ?)");
    $stmt->execute([$fishStockId, $date, $sampleSize, $avgWeightG]);
    log_activity('fish', 'create', 'fish_growth_samples', $fishStockId, "Growth sample: {$avgWeightG}g avg over {$sampleSize} fish");
}

function fish_record_mortality(int $fishStockId, string $date, int $count, string $cause): void
{
    if ($count <= 0) throw new InvalidArgumentException('Mortality count must be greater than zero.');

    db()->beginTransaction();
    try {
        // Lock the stock row before validating against live count (same
        // rationale as poultry_record_mortality() and the payment/expense
        // fixes elsewhere in this pass): checking outside a lock lets two
        // concurrent mortality entries both pass validation against the
        // same stale live count and together exceed it.
        $stock = db()->prepare("SELECT stocking_quantity, cumulative_mortality FROM fish_stocks WHERE id = ? FOR UPDATE");
        $stock->execute([$fishStockId]);
        $s = $stock->fetch();
        if ($s) {
            $live = (int)$s['stocking_quantity'] - (int)$s['cumulative_mortality'];
            if ($count > $live) {
                throw new RuntimeException(
                    current_locale() === 'am'
                        ? "ሊመዘገብ የሚፈለገው ሞት ({$count}) ካሉት ህያው ዓሳዎች ({$live}) በዛ። እባክዎ ቁጥሩን ያረጋግጡ።"
                        : "Cannot record {$count} fish mortality — only {$live} live fish in this stock."
                );
            }
        }

        db()->prepare("INSERT INTO fish_mortality_logs (fish_stock_id, log_date, count, suspected_cause, recorded_by) VALUES (?, ?, ?, ?, ?)")
            ->execute([$fishStockId, $date, $count, $cause ?: null, (function_exists('current_user') && current_user() ? (int)current_user()['id'] : 1)]);
        db()->prepare("UPDATE fish_stocks SET cumulative_mortality = cumulative_mortality + ? WHERE id = ?")
            ->execute([$count, $fishStockId]);
        db()->commit();
        log_activity('fish', 'create', 'fish_mortality_logs', $fishStockId, "{$count} mortality logged ({$cause})");
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
}


// Estimated live biomass = live count x latest average sample weight —
// used to sanity-check a harvest doesn't exceed what's actually in the pond.
function fish_estimated_biomass_kg(array $stock): float
{
    // id DESC tiebreak: two samples on the same date must resolve
    // deterministically to the most recently recorded one.
    $stmt = db()->prepare("SELECT average_weight_g FROM fish_growth_samples WHERE fish_stock_id = ? ORDER BY sample_date DESC, id DESC LIMIT 1");
    $stmt->execute([$stock['id']]);
    $avgWeightG = (float) ($stmt->fetchColumn() ?: 0);
    $liveCount = (int) $stock['stocking_quantity'] - (int) $stock['cumulative_mortality'];
    return round(($avgWeightG / 1000) * max(0, $liveCount), 2);
}

// FR-FS06: harvest event moves stock into Warehouse as sellable stock, via
// the same stock_receive() every other module uses — Fish never writes to
// warehouse tables directly. BR-F02: quantity can't exceed estimated biomass.
// Records a harvest. "Warehouse" is resolved automatically from the item's
// product class (single-store setup) — the caller no longer picks it.
// "Full harvest" (closing the pond) is a checkbox on the form, not a
// grade/type dropdown; grade is not tracked anymore per client request.
function fish_harvest(int $fishStockId, string $date, float $quantityKg, bool $isFinalHarvest, int $stockItemId): void
{
    if ($quantityKg <= 0) {
        throw new InvalidArgumentException(current_locale() === 'am' ? 'የምርት መጠን ከ 0 በላይ መሆን አለበት።' : 'Harvest quantity must be greater than zero.');
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date > date('Y-m-d')) {
        throw new InvalidArgumentException(current_locale() === 'am' ? 'የምርት ቀን ዛሬ ወይም ከዛሬ በፊት መሆን አለበት።' : 'Harvest date must be today or earlier.');
    }
    $itemChk = db()->prepare("SELECT id, name, sku, product_class, department_scope FROM wh_stock_items WHERE id = ? LIMIT 1");
    $itemChk->execute([$stockItemId]);
    $stockItem = $itemChk->fetch();
    $isFishItem = $stockItem && (
        $stockItem['sku'] === 'FISH-TILAPIA'
        || $stockItem['product_class'] === 'fish'
        || ($stockItem['product_class'] === 'general' && ($stockItem['department_scope'] ?? '') === 'fish')
    );
    if (!$isFishItem) {
        throw new InvalidArgumentException(current_locale() === 'am' ? 'ትክክለኛ የዓሣ ክምችት ዕቃ አልተመረጠም።' : 'Valid fish stock item (FISH-TILAPIA) is required.');
    }

    $userId = (function_exists('current_user') && current_user()) ? (int)current_user()['id'] : 1;
    $warehouseId = resolve_warehouse_for_item($stockItemId);

    db()->beginTransaction();
    try {
        // Lock the stock row before checking against estimated biomass
        $stock = db()->prepare("SELECT * FROM fish_stocks WHERE id = ? FOR UPDATE");
        $stock->execute([$fishStockId]);
        $stock = $stock->fetch();
        if (!$stock) throw new RuntimeException('Fish stock not found.');
        if (($stock['status'] ?? '') !== 'active') {
            throw new RuntimeException(current_locale() === 'am' ? 'ይህ የዓሣ ክምችት ንቁ አይደለም፤ ምርት መሰብሰብ አይቻልም።' : 'This fish stock is not active; harvest is not allowed.');
        }
        $sampleStmt = db()->prepare("SELECT COUNT(*) FROM fish_growth_samples WHERE fish_stock_id = ?");
        $sampleStmt->execute([$fishStockId]);
        if ((int)$sampleStmt->fetchColumn() === 0) {
            throw new RuntimeException(current_locale() === 'am'
                ? 'ከምርት በፊት የእድገት ናሙና (growth sample) መመዝገብ አለበት።'
                : 'Record a growth sample first: harvest cannot be checked without an estimated biomass.');
        }
        $biomass = fish_estimated_biomass_kg($stock);
        // Cap: estimated biomass minus what was already harvested. No
        // tolerance above the estimate — a harvest larger than the fish
        // actually in the pond is a data-entry error, and crediting it
        // would create warehouse stock that does not exist.
        $alreadyHarvested = round((float)($stock['cumulative_harvested_kg'] ?? 0), 2);
        $maxAllowed = max(0.0, round($biomass - $alreadyHarvested, 2));
        if ($quantityKg > $maxAllowed) {
            $errAm = "የተሰበሰበው ምርት ({$quantityKg} ኪ.ግ) ከቀረው የተፈቀደ መጠን ({$maxAllowed} ኪ.ግ) በላይ ነው። የተገመተው የዓሣ ክብደት {$biomass} ኪ.ግ ሲሆን ቀድሞ {$alreadyHarvested} ኪ.ግ ተሰብስቧል። እባክዎ መጠኑን ያስተካክሉ ወይም አዲስ የእድገት ናሙና ይመዝግቡ።";
            $errEn = "Harvest of {$quantityKg}kg exceeds the remaining allowed quantity of {$maxAllowed}kg (estimated biomass {$biomass}kg minus {$alreadyHarvested}kg already harvested). Correct the quantity or record a new growth sample.";
            throw new RuntimeException(current_locale() === 'am' ? $errAm : $errEn);
        }

        $type = $isFinalHarvest ? 'full' : 'partial';

        db()->prepare(
            "INSERT INTO fish_harvest_records (fish_stock_id, harvest_date, quantity_kg, grade, type, recorded_by) VALUES (?, ?, ?, NULL, ?, ?)"
        )->execute([$fishStockId, $date, $quantityKg, $type, $userId]);

        db()->prepare("UPDATE fish_stocks SET cumulative_harvested_kg = cumulative_harvested_kg + ? WHERE id = ?")
            ->execute([$quantityKg, $fishStockId]);

        if ($type === 'full') {
            db()->prepare("UPDATE fish_stocks SET status = 'closed' WHERE id = ?")->execute([$fishStockId]);
            db()->prepare("UPDATE fish_ponds SET status = 'empty' WHERE id = ?")->execute([$stock['pond_id']]);
        } else {
            db()->prepare("UPDATE fish_ponds SET status = 'partially_harvested' WHERE id = ?")->execute([$stock['pond_id']]);
        }

        // Atomically credit warehouse stock inside the same transaction (stock_receive participates in active tx)
        stock_receive($warehouseId, $stockItemId, $quantityKg, 'fish', null, 'fish_harvest_' . $fishStockId, 0.0);

        // Record tracking entry in wh_store_receiving as 'stored' (matching dairy & poultry)
        $dispatchCode = 'FISH-' . $fishStockId . '-' . date('Ymd', strtotime($date)) . '-' . strtoupper(bin2hex(random_bytes(3)));
        $desc = "Fish Harvest ({$type}, {$date}): {$quantityKg}kg {$stock['species']}";
        db()->prepare(
            "INSERT INTO wh_store_receiving
             (dispatch_code, source_type, source_reference, warehouse_id, stock_item_id, sent_quantity, received_quantity, status, sent_by, received_by, received_at)
             VALUES (?, 'fish', ?, ?, ?, ?, ?, 'stored', ?, ?, NOW())"
        )->execute([$dispatchCode, $desc, $warehouseId, $stockItemId, $quantityKg, $quantityKg, $userId, $userId]);

        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        throw $e;
    }

    notify_targeted(
        'warehouse',
        "Fish harvest ({$quantityKg}kg {$stockItem['name']}) received into Warehouse inventory ({$dispatchCode}).",
        'high', null, 8, null, BASE_URL . '/modules/warehouse/stock.php'
    );
    log_activity('fish', 'create', 'fish_harvest_records', $fishStockId, "Harvested {$quantityKg}kg, moved to warehouse ({$dispatchCode})");
}

/* ===================== FEED PRODUCTION (SAD section 5.4) ===================== */

function feed_plot_register(string $name, ?float $areaHectares): int
{
    $stmt = db()->prepare("INSERT INTO feed_plots (name, area_hectares) VALUES (?, ?)");
    $stmt->execute([$name, $areaHectares ?: null]);
    $id = (int) db()->lastInsertId();
    log_activity('feed_production', 'create', 'feed_plots', $id, "Plot '{$name}' registered");
    return $id;
}

function feed_plant(int $plotId, string $cropType, string $plantingDate, ?string $expectedHarvest): int
{
    $stmt = db()->prepare(
        "INSERT INTO feed_planting_records (plot_id, crop_type, planting_date, expected_harvest_date, recorded_by, status)
         VALUES (?, ?, ?, ?, ?, 'growing')"
    );
    $stmt->execute([$plotId, $cropType, $plantingDate, $expectedHarvest ?: null, (function_exists('current_user') && current_user() ? (int)current_user()['id'] : 1)]);
    $id = (int) db()->lastInsertId();
    log_activity('feed_production', 'create', 'feed_planting_records', $id, "Planted {$cropType}");
    return $id;
}

// §27: resolves the correct wh_stock_items row for a harvested crop by its
// crop_type name, so modules/feed_production/distribution.php no longer
// needs a user-facing "As Stock Item" dropdown asking the Feed Production
// Manager to manually pick which catalog entry their own harvest
// corresponds to. Reuses the same case-insensitive-name-match-or-auto-register
// pattern already established in dept_material_request_create() for custom
// item names, rather than introducing a second, different mechanism.
function feed_resolve_stock_item_for_crop(string $cropType): int
{
    $cropType = trim($cropType);
    $existing = db()->prepare("SELECT id FROM wh_stock_items WHERE LOWER(name) = LOWER(?) LIMIT 1");
    $existing->execute([$cropType]);
    $id = $existing->fetchColumn();
    if ($id) {
        return (int) $id;
    }

    $sku = 'CROP-' . strtoupper(substr(preg_replace('/[^a-zA-Z0-9]/', '', $cropType), 0, 5)) . '-' . strtoupper(bin2hex(random_bytes(3)));
    db()->prepare("INSERT INTO wh_stock_items (sku, name, product_class, unit, is_perishable) VALUES (?, ?, 'feed', 'KG', 0)")
        ->execute([$sku, $cropType]);
    return (int) db()->lastInsertId();
}

// FR-FP02: harvest yield creates a Feed Warehouse receipt tagged
// "internal_grown" (BR-FP01) — via the same stock_receive() every other
// module uses, never a direct warehouse table write.
// Records a harvest. Per BR-FP02, this does NOT touch warehouse stock —
// harvested crop only becomes real inventory once it's actually sent to
// Store (see distribution.php / store_send_to_warehouse). Previously this
// function credited stock immediately AND distribution.php let you send
// the same batch again, silently double-counting feed stock.
function feed_harvest(int $plantingRecordId, string $harvestDate, float $yieldKg): void
{
    if ($yieldKg <= 0) {
        throw new InvalidArgumentException('Harvest yield must be greater than zero.');
    }
    db()->beginTransaction();
    try {
        $claim = db()->prepare("UPDATE feed_planting_records SET status = 'harvested' WHERE id = ? AND status = 'growing'");
        $claim->execute([$plantingRecordId]);
        if ($claim->rowCount() !== 1) {
            throw new RuntimeException('Planting record not found or already harvested.');
        }
        db()->prepare(
            "INSERT INTO feed_harvest_records (planting_record_id, harvest_date, yield_kg, recorded_by) VALUES (?, ?, ?, ?)"
        )->execute([$plantingRecordId, $harvestDate, $yieldKg, (function_exists('current_user') && current_user() ? (int)current_user()['id'] : 1)]);
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        throw $e;
    }
    log_activity('feed_production', 'create', 'feed_harvest_records', $plantingRecordId, "Harvested {$yieldKg}kg — awaiting transfer to Store");
}

function feed_distribution_request_create(string $unit, float $quantityKg): int
{
    $stmt = db()->prepare(
        "INSERT INTO feed_distribution_requests (requesting_unit, quantity_requested_kg, requested_by, status) VALUES (?, ?, ?, 'pending')"
    );
    $stmt->execute([$unit, $quantityKg, (function_exists('current_user') && current_user() ? (int)current_user()['id'] : 1)]);
    $id = (int) db()->lastInsertId();
    log_activity('feed_production', 'create', 'feed_distribution_requests', $id, "{$unit} requested {$quantityKg}kg feed");
    return $id;
}

function feed_distribution_request_fulfill(int $requestId, int $warehouseId, int $stockItemId): void
{
    $ownsTx = false;
    if (!db()->inTransaction()) { db()->beginTransaction(); $ownsTx = true; }
    try {
        $reqStmt = db()->prepare("SELECT * FROM feed_distribution_requests WHERE id = ? FOR UPDATE");
        $reqStmt->execute([$requestId]);
        $request = $reqStmt->fetch();
        if (!$request || $request['status'] !== 'pending') {
            throw new RuntimeException('This request is not pending.');
        }
        $warehouseId = resolve_warehouse_for_item($stockItemId);
        $available = stock_available_for_issue($warehouseId, $stockItemId);
        $needed = (float) $request['quantity_requested_kg'];
        $toIssue = min($available, $needed);
        $shortfall = $needed - $toIssue;

        if ($toIssue > 0) {
            store_issue_stock($warehouseId, $stockItemId, $toIssue, $request['requesting_unit'], 'feed_distribution_requests', $requestId);
        }

        if ($shortfall <= 0.0001) {
            $upd = db()->prepare("UPDATE feed_distribution_requests SET quantity_fulfilled_kg = ?, status = 'fulfilled' WHERE id = ? AND status = 'pending'");
            $upd->execute([$toIssue, $requestId]);
            if ($upd->rowCount() !== 1) throw new RuntimeException('This request is not pending.');
            if ($ownsTx && db()->inTransaction()) db()->commit();
            log_activity('feed_production', 'update', 'feed_distribution_requests', $requestId, "Fully fulfilled: {$toIssue}kg issued to {$request['requesting_unit']}");
            return;
        }

        // BR-FP02: shortfall never silently dropped — raise a Finance
        // Purchase Request for the gap; degrade gracefully if Finance isn't installed.
        $purchaseRequestId = null;
        try {
            $stmt = db()->prepare(
                "INSERT INTO fin_purchase_requests (stock_item_id, quantity, justification, requested_by, status) VALUES (?, ?, ?, ?, 'pending')"
            );
            $stmt->execute([$stockItemId, $shortfall, "Feed shortfall for {$request['requesting_unit']} distribution request #{$requestId}", (function_exists('current_user') && current_user() ? (int)current_user()['id'] : 1)]);
            $purchaseRequestId = (int) db()->lastInsertId();
        } catch (Throwable $e) {
            // Finance tables not installed — shortfall stays explicit on the request.
        }

        $status = $purchaseRequestId ? 'triggered_purchase' : 'partially_fulfilled_backordered';
        $upd = db()->prepare("UPDATE feed_distribution_requests SET quantity_fulfilled_kg = ?, status = ?, purchase_request_id = ? WHERE id = ? AND status = 'pending'");
        $upd->execute([$toIssue, $status, $purchaseRequestId, $requestId]);
        if ($upd->rowCount() !== 1) throw new RuntimeException('This request is not pending.');
        if ($ownsTx && db()->inTransaction()) db()->commit();
        log_activity('feed_production', 'update', 'feed_distribution_requests', $requestId, "Partial: {$toIssue}kg issued, {$shortfall}kg shortfall ({$status})");
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) db()->rollBack();
        throw $e;
    }
}

function vet_subject_label(string $type, int $id): string
{
    switch ($type) {
        case 'dairy_cow':
            $tag = db()->query("SELECT tag_number FROM dairy_cows WHERE id = {$id}")->fetchColumn();
            return $tag ? "Cow {$tag}" : "Cow #{$id} (not found)";
        case 'poultry_flock':
            $row = db()->query("SELECT h.name FROM poultry_flocks f JOIN poultry_houses h ON h.id = f.poultry_house_id WHERE f.id = {$id}")->fetch();
            return $row ? "Flock in {$row['name']}" : "Flock #{$id} (not found)";
        case 'fish_stock':
            $row = db()->query("SELECT p.name, s.species FROM fish_stocks s JOIN fish_ponds p ON p.id = s.pond_id WHERE s.id = {$id}")->fetch();
            return $row ? "{$row['species']} in {$row['name']}" : "Fish stock #{$id} (not found)";
        default:
            return "Unknown subject";
    }
}

if (!defined('VET_SUBJECT_TYPES')) { define('VET_SUBJECT_TYPES', ['dairy_cow'=>'Dairy Cow','poultry_flock'=>'Poultry Flock','fish_stock'=>'Fish Stock']); }
function vet_subject_options(string $type): array
{
    switch ($type) {
        case 'dairy_cow':
            return db()->query("SELECT id, tag_number AS label FROM dairy_cows WHERE lifecycle_status NOT IN ('sold','deceased') ORDER BY tag_number")->fetchAll();
        case 'poultry_flock':
            return db()->query(
                "SELECT f.id, CONCAT(h.name, ' - ', f.breed) AS label FROM poultry_flocks f JOIN poultry_houses h ON h.id = f.poultry_house_id WHERE f.status = 'active' ORDER BY h.name"
            )->fetchAll();
        case 'fish_stock':
            return db()->query(
                "SELECT s.id, CONCAT(p.name, ' - ', s.species) AS label FROM fish_stocks s JOIN fish_ponds p ON p.id = s.pond_id WHERE s.status = 'active' ORDER BY p.name"
            )->fetchAll();
        default:
            return [];
    }
}

function vet_record_health(string $subjectType, int $subjectId, string $date, string $condition, string $treatment, ?string $photoPath = null): int
{
    $stmt = db()->prepare(
        "INSERT INTO vet_health_records (subject_type, subject_id, record_date, condition_name, treatment, photo_path, vet_id) VALUES (?, ?, ?, ?, ?, ?, ?)"
    );
    $stmt->execute([$subjectType, $subjectId, $date, $condition ?: null, $treatment ?: null, $photoPath ?: null, (function_exists('current_user') && current_user() ? (int)current_user()['id'] : 1)]);
    $id = (int) db()->lastInsertId();
    log_activity('veterinary', 'create', 'vet_health_records', $id, 'Health record: ' . vet_subject_label($subjectType, $subjectId));

    // Cross-unit side effect: mark the cow as "sick" so Dairy's own views
    // reflect it too (BR: overlay flag, any stage — SAD section 6.1).
    if ($subjectType === 'dairy_cow') {
        db()->prepare("UPDATE dairy_cows SET is_sick = 1 WHERE id = ?")->execute([$subjectId]);
    }
    return $id;
}

function vet_schedule_vaccination(string $subjectType, int $subjectId, string $vaccineName, string $scheduledDate, ?string $scheduledTime = '09:00:00', ?string $photoPath = null): int
{
    $stmt = db()->prepare(
        "INSERT INTO vet_vaccination_records (subject_type, subject_id, vaccine_name, scheduled_date, scheduled_time, photo_path, status) VALUES (?, ?, ?, ?, ?, ?, 'scheduled')"
    );
    $stmt->execute([$subjectType, $subjectId, $vaccineName, $scheduledDate, $scheduledTime ?: '09:00:00', $photoPath ?: null]);
    $id = (int) db()->lastInsertId();
    log_activity('veterinary', 'create', 'vet_vaccination_records', $id, "Vaccination scheduled: {$vaccineName} for " . vet_subject_label($subjectType, $subjectId));
    return $id;
}

function vet_administer_vaccination(int $recordId): void
{
    db()->prepare("UPDATE vet_vaccination_records SET status = 'administered', administered_date = CURDATE(), vet_id = ? WHERE id = ?")
        ->execute([(function_exists('current_user') && current_user() ? (int)current_user()['id'] : 1), $recordId]);
    log_activity('veterinary', 'update', 'vet_vaccination_records', $recordId, 'Vaccination administered');
}

// SAD section 9: "vaccination due within N days" notification trigger,
// runnable on demand from the Veterinary dashboard (a real cron/scheduled
// task is a Settings/ops concern outside this file's scope).
function vet_vaccinations_due(int $withinDays = 7): array
{
    $stmt = db()->prepare(
        "SELECT * FROM vet_vaccination_records WHERE status = 'scheduled' AND scheduled_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL ? DAY) ORDER BY scheduled_date, scheduled_time"
    );
    $stmt->execute([$withinDays]);
    return $stmt->fetchAll();
}

// BR-P02: a disease incident on a poultry flock can quarantine the whole
// house, which then blocks bird transfers out of it (enforced here, and
// checked again wherever a transfer would happen).
function vet_record_disease_incident(string $subjectType, int $subjectId, string $diseaseName, string $date, bool $quarantine, string $notes, ?string $photoPath = null): int
{
    db()->beginTransaction();
    try {
        $stmt = db()->prepare(
            "INSERT INTO vet_disease_incidents (subject_type, subject_id, disease_name, detected_date, quarantine_flag, notes, photo_path, vet_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([$subjectType, $subjectId, $diseaseName, $date, $quarantine ? 1 : 0, $notes ?: null, $photoPath ?: null, (function_exists('current_user') && current_user() ? (int)current_user()['id'] : 1)]);
        $id = (int) db()->lastInsertId();

        if ($quarantine && $subjectType === 'poultry_flock') {
            $houseId = db()->query("SELECT poultry_house_id FROM poultry_flocks WHERE id = {$subjectId}")->fetchColumn();
            if ($houseId) {
                db()->prepare("UPDATE poultry_houses SET quarantined = 1 WHERE id = ?")->execute([$houseId]);
            }
        }
        db()->commit();
        log_activity('veterinary', 'create', 'vet_disease_incidents', $id, "Disease incident: {$diseaseName}" . ($quarantine ? ' (quarantine applied, BR-P02)' : ''));
        return $id;
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
}

function vet_clear_quarantine(int $incidentId): void
{
    $incident = db()->query("SELECT * FROM vet_disease_incidents WHERE id = " . (int) $incidentId)->fetch();
    if (!$incident) throw new RuntimeException('Incident not found.');

    db()->beginTransaction();
    try {
        db()->prepare("UPDATE vet_disease_incidents SET quarantine_cleared_date = CURDATE() WHERE id = ?")->execute([$incidentId]);

        if ($incident['subject_type'] === 'poultry_flock') {
            $hStmt = db()->prepare("SELECT poultry_house_id FROM poultry_flocks WHERE id = ?");
            $hStmt->execute([(int) $incident['subject_id']]);
            $houseId = $hStmt->fetchColumn();
            if ($houseId) {
                $remStmt = db()->prepare(
                    "SELECT COUNT(*) FROM vet_disease_incidents v
                     JOIN poultry_flocks f ON f.id = v.subject_id
                     WHERE v.subject_type = 'poultry_flock'
                       AND f.poultry_house_id = ?
                       AND v.quarantine_flag = 1
                       AND v.quarantine_cleared_date IS NULL"
                );
                $remStmt->execute([(int) $houseId]);
                if ((int) $remStmt->fetchColumn() === 0) {
                    db()->prepare("UPDATE poultry_houses SET quarantined = 0 WHERE id = ?")->execute([(int) $houseId]);
                }
            }
        }
        db()->commit();
        log_activity('veterinary', 'update', 'vet_disease_incidents', $incidentId, 'Quarantine cleared (BR-P02)');
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
}

/* ===================== DISTRIBUTION (SAD section 5.6) ===================== */

function vehicle_register(string $plate, ?string $type, ?float $capacityKg, ?string $driverName = null, ?string $driverPhone = null): int
{
    $plate = trim($plate);
    if (empty($plate)) {
        throw new InvalidArgumentException('Plate number is required.');
    }
    $userId = (function_exists('current_user') && current_user()) ? (int)(function_exists('current_user') && current_user() ? (int)current_user()['id'] : 1) : 1;
    $stmt = db()->prepare(
        "INSERT INTO dist_vehicles (plate_number, vehicle_type, driver_name, driver_phone, capacity_kg, status) 
         VALUES (?, ?, ?, ?, ?, 'available')"
    );
    $stmt->execute([$plate, $type ?: null, $driverName ?: null, $driverPhone ?: null, $capacityKg ?: null]);
    $id = (int) db()->lastInsertId();
    log_activity('distribution', 'create', 'dist_vehicles', $id, "Vehicle {$plate} registered (Driver: {$driverName})");
    return $id;
}

/**
 * Creates a vehicle dispatch for selling/delivering farm products.
 * Deducts stock from warehouse 1 and calculates total sales value.
 */
// Weighted original FIFO cost of a dispatch's issue movements (for returns).
function dispatch_original_unit_cost(int $dispatchId, int $stockItemId): float
{
    $stmt = db()->prepare(
        "SELECT SUM(ABS(quantity) * COALESCE(unit_cost, 0)) / NULLIF(SUM(ABS(quantity)), 0)
         FROM wh_stock_movements
         WHERE reference_type = 'dist_dispatches' AND reference_id = ? AND movement_type = 'issue'"
    );
    $stmt->execute([$dispatchId]);
    $cost = $stmt->fetchColumn();
    if ($cost === false || $cost === null) {
        $fb = db()->prepare("SELECT unit_cost FROM wh_stock_batches WHERE stock_item_id = ? ORDER BY received_date DESC, id DESC LIMIT 1");
        $fb->execute([$stockItemId]);
        $cost = $fb->fetchColumn();
    }
    return ($cost === false || $cost === null) ? 0.0 : (float)$cost;
}

function dispatch_create(?int $vehicleId, ?string $driverName, string $destination, int $warehouseId, int $stockItemId, float $quantity, float $unitPrice = 0.00, ?string $saleChannel = null, ?int $shopId = null, ?string $idempotencyKey = null): int
{
    if ($quantity <= 0) {
        throw new InvalidArgumentException('Dispatch quantity must be greater than zero.');
    }
    if ($unitPrice < 0) {
        throw new InvalidArgumentException('Unit price cannot be negative.');
    }
    $warehouseId = resolve_warehouse_for_item($stockItemId);
    $totalPrice = $quantity * $unitPrice;

    $ownsTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $ownsTx = true;
    }
    try {
        if ($idempotencyKey) {
            try { $ex=db()->prepare("SELECT id FROM dist_dispatches WHERE idempotency_key=?"); $ex->execute([$idempotencyKey]); $eid=$ex->fetchColumn(); if($eid){ if($ownsTx&&db()->inTransaction())db()->commit(); return (int)$eid; } } catch(Throwable) {}
        }
        if ($vehicleId) {
            $vStmt = db()->prepare("SELECT status FROM dist_vehicles WHERE id = ? FOR UPDATE");
            $vStmt->execute([$vehicleId]);
            $vStatus = $vStmt->fetchColumn();
            if ($vStatus === false) {
                throw new InvalidArgumentException('Selected vehicle not found.');
            }
            if (in_array($vStatus, ['in_use', 'maintenance'], true)) {
                throw new RuntimeException("Vehicle is {$vStatus} and cannot be dispatched.");
            }
        }
        $userId = (function_exists('current_user') && current_user()) ? (int)current_user()['id'] : 1;
        $stmt = db()->prepare(
            "INSERT INTO dist_dispatches 
             (vehicle_id, driver_name, destination_pos_location, shop_id, warehouse_id, stock_item_id, quantity_dispatched, unit_price, total_price, amount_paid, payment_status, planned_dispatch_at, dispatched_at, status, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0.00, 'unpaid', NOW(), NOW(), 'dispatched', ?)"
        );
        $stmt->execute([$vehicleId ?: null, $driverName ?: null, $destination, $shopId ?: null, $warehouseId, $stockItemId, $quantity, $unitPrice, $totalPrice, $userId]);
        $id = (int) db()->lastInsertId();

        // Issue stock via FIFO inside transaction with linked dispatch ID; if insufficient stock, rolls back!
        $issueResult = store_issue_stock($warehouseId, $stockItemId, $quantity, 'distribution', 'dist_dispatches', $id);
        
        if ($idempotencyKey) { try { db()->prepare("UPDATE dist_dispatches SET idempotency_key=? WHERE id=?")->execute([$idempotencyKey,$id]); } catch(Throwable) {} }
        if (in_array($saleChannel, ['direct_sale', 'shop_transfer', 'internal_use'], true)) {
            try {
                db()->prepare("UPDATE dist_dispatches SET sale_channel = ? WHERE id = ?")->execute([$saleChannel, $id]);
            } catch (Throwable) { /* column not created yet */ }
        }

        if ($vehicleId > 0) {
            try {
                db()->prepare("UPDATE dist_vehicles SET status = 'in_use' WHERE id = ?")->execute([$vehicleId]);
            } catch (Throwable) { }
        }

        if ($ownsTx && db()->inTransaction()) {
            db()->commit();
        }
        log_activity('distribution', 'create', 'dist_dispatches', $id, "Dispatched {$quantity} units to {$destination} (Total: {$totalPrice} ETB)");
        return $id;
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

/**
 * Cancels an active dispatch, restoring deducted stock back into warehouse batches
 * and logging a 'return' movement in wh_stock_movements.
 */
function dispatch_cancel(int $dispatchId, string $reason = 'Cancelled', ?int $cancelledBy = null): void
{
    $userId = $cancelledBy ?: ((function_exists('current_user') && current_user()) ? (int)(function_exists('current_user') && current_user() ? (int)current_user()['id'] : 1) : 1);

    $ownsTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $ownsTx = true;
    }
    try {
        $stmt = db()->prepare("SELECT * FROM dist_dispatches WHERE id = ? FOR UPDATE");
        $stmt->execute([$dispatchId]);
        $disp = $stmt->fetch();
        if (!$disp) {
            throw new RuntimeException("Dispatch not found.");
        }
        if ($disp['status'] !== 'dispatched') {
            throw new RuntimeException("Only a dispatched (not yet delivered) dispatch can be cancelled; this one is {$disp['status']}.");
        }
        if ((float)$disp['amount_paid'] > 0) {
            throw new RuntimeException("Cannot cancel dispatch with recorded payments. Refund or void payment first.");
        }

        $stockItemId = (int)$disp['stock_item_id'];
        $warehouseId = (int)$disp['warehouse_id'];
        $qty = (float)$disp['quantity_dispatched'];

        $claim = db()->prepare("UPDATE dist_dispatches SET status = 'cancelled' WHERE id = ? AND status = 'dispatched'");
        $claim->execute([$dispatchId]);
        if ($claim->rowCount() !== 1) {
            throw new RuntimeException('Dispatch is no longer in dispatched status.');
        }

        // Restore stock: insert back as returned batch at original FIFO issue cost (not selling price)
        $pStmt = db()->prepare("SELECT partition_code FROM wh_stock_items WHERE id = ?");
        $pStmt->execute([$stockItemId]);
        $partitionCode = $pStmt->fetchColumn() ?: 'finished_products';
        $batchNo = 'RET-DISP-' . $dispatchId . '-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $costStmt = db()->prepare(
            "SELECT SUM(ABS(quantity) * COALESCE(unit_cost, 0)) / NULLIF(SUM(ABS(quantity)), 0)
             FROM wh_stock_movements
             WHERE reference_type = 'dist_dispatches' AND reference_id = ? AND movement_type = 'issue' AND unit_cost IS NOT NULL"
        );
        $costStmt->execute([$dispatchId]);
        $origCost = $costStmt->fetchColumn();
        if ($origCost === false || $origCost === null) {
            $fallbackCost = db()->prepare("SELECT unit_cost FROM wh_stock_batches WHERE stock_item_id = ? AND unit_cost IS NOT NULL ORDER BY received_date DESC, id DESC LIMIT 1");
            $fallbackCost->execute([$stockItemId]);
            $origCost = $fallbackCost->fetchColumn();
        }
        $unitCost = ($origCost !== false && $origCost !== null) ? (float)$origCost : 0.0;

        $batchStmt = db()->prepare(
            "INSERT INTO wh_stock_batches (warehouse_id, partition_code, stock_item_id, batch_number, quantity_on_hand, unit_cost, received_date, source)
             VALUES (?, ?, ?, ?, ?, ?, CURDATE(), 'return')"
        );
        $batchStmt->execute([$warehouseId, $partitionCode, $stockItemId, $batchNo, $qty, $unitCost]);
        $batchId = (int)db()->lastInsertId();

        // Log return movement in wh_stock_movements
        $movStmt = db()->prepare(
            "INSERT INTO wh_stock_movements (stock_item_id, warehouse_id, stock_batch_id, movement_type, quantity, unit_cost, reference_type, reference_id, notes, created_by, created_at)
             VALUES (?, ?, ?, 'return', ?, ?, 'dist_dispatches', ?, ?, ?, NOW())"
        );
        $movStmt->execute([$stockItemId, $warehouseId, $batchId, $qty, $unitCost, $dispatchId, "Restored stock from cancelled dispatch #{$dispatchId}: {$reason}", $userId]);

        // Sync item total quantity_on_hand
        warehouse_sync_item_total($stockItemId);

        // Free vehicle if assigned
        if (!empty($disp['vehicle_id'])) {
            try {
                db()->prepare("UPDATE dist_vehicles SET status = 'available' WHERE id = ?")->execute([$disp['vehicle_id']]);
            } catch (Throwable) { }
        }

        if ($ownsTx && db()->inTransaction()) {
            db()->commit();
        }
        log_activity('distribution', 'update', 'dist_dispatches', $dispatchId, "Cancelled dispatch #{$dispatchId}, restored {$qty} units back to stock.");
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

/**
 * Record a full or partial payment from driver / customer for dispatched goods.
 * Strictly locked FOR UPDATE, prevents payment on cancelled/failed dispatches,
 * and caps payment to remaining balance.
 */
function dispatch_record_payment(int $dispatchId, float $amount, string $paymentMethod = 'cash', ?string $refNo = null, ?string $notes = null, int $receivedBy = 1, ?int $bankAccountId = null, ?string $idempotencyKey = null): void
{
    if ($amount <= 0) {
        throw new InvalidArgumentException('Payment amount must be greater than zero.');
    }

    $ownsTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $ownsTx = true;
    }
    try {
        if ($idempotencyKey) {
            try { $ex=db()->prepare("SELECT id FROM dist_dispatch_payments WHERE idempotency_key=?"); $ex->execute([$idempotencyKey]); if($ex->fetchColumn()){ if($ownsTx&&db()->inTransaction())db()->commit(); return; } } catch(Throwable) {}
        }
        $disp = db()->prepare(
            "SELECT d.*, i.name AS item_name FROM dist_dispatches d
             JOIN wh_stock_items i ON i.id = d.stock_item_id
             WHERE d.id = ? FOR UPDATE"
        );
        $disp->execute([$dispatchId]);
        $disp = $disp->fetch();
        if (!$disp) {
            throw new RuntimeException('Dispatch record not found.');
        }

        if (in_array($disp['status'], ['failed', 'cancelled'], true)) {
            throw new RuntimeException("Cannot record payment on a {$disp['status']} dispatch.");
        }

        $currentPaid = (float) $disp['amount_paid'];
        $totalPrice  = (float) $disp['total_price'];
        $amount = round($amount, 2);
        $remaining   = round(max(0, $totalPrice - $currentPaid), 2);
        if ($remaining <= 0 || $amount > $remaining) {
            throw new RuntimeException("Payment of {$amount} ETB exceeds remaining balance of {$remaining} ETB.");
        }

        $newPaid = $currentPaid + $amount;
        $newStatus = ($newPaid >= $totalPrice - 0.01) ? 'paid' : 'partial';

        // Update dispatch payment state
        db()->prepare("UPDATE dist_dispatches SET amount_paid = ?, payment_status = ?, payment_notes = ? WHERE id = ?")
            ->execute([$newPaid, $newStatus, $notes ?: null, $dispatchId]);

        // Insert into dist_dispatch_payments audit log with real bank_account_id
        $stmt = db()->prepare(
            "INSERT INTO dist_dispatch_payments (dispatch_id, amount, payment_method, bank_account_id, reference_no, notes, received_by)
             VALUES (?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([$dispatchId, $amount, $paymentMethod, $bankAccountId ?: null, $refNo ?: null, $notes ?: null, $receivedBy]);
        if ($idempotencyKey) { try { db()->prepare("UPDATE dist_dispatch_payments SET idempotency_key=? WHERE id=?")->execute([$idempotencyKey,(int)db()->lastInsertId()]); } catch(Throwable) {} }

        $paymentMethod = strtolower(trim($paymentMethod));
        if (!in_array($paymentMethod, ['bank', 'cash', 'telebirr', 'check'], true)) throw new InvalidArgumentException('Invalid payment method.');
        if ($paymentMethod === 'check' && (trim((string)$refNo) === '' || !$bankAccountId)) {
            throw new InvalidArgumentException('በቼክ ሲከፈል የቼክ ቁጥር (reference) እና የባንክ አካውንት ያስፈልጋል። (Cheque sale payment needs cheque number as reference and bank account.)');
        }
        // Book cash/bank inflow ONCE (revenue). Linked cheque clearing
        // later is memo-only, never a second inflow/revenue.
        $txId = finance_record_transaction(
            'inflow',
            $amount,
            'distribution',
            (($disp['sale_channel'] ?? '') === 'shop_transfer' ? 'shop_remittance' : 'product_sales'),
            date('Y-m-d'),
            "Sales revenue for Dispatch #{$dispatchId} ({$disp['item_name']})",
            'dist_dispatches',
            $dispatchId,
            null,
            $paymentMethod,
            $bankAccountId
        );
        if ($paymentMethod === 'check') {
            cheque_create_linked('received', trim((string)$refNo), $bankAccountId,
                $disp['driver_name'] ?? $disp['item_name'], $amount,
                'dist_dispatches', $dispatchId, $txId, 'distribution', "Dispatch #{$dispatchId} sale payment");
        }

        if ($ownsTx && db()->inTransaction()) {
            db()->commit();
        }
        log_activity('finance', 'create', 'dist_dispatch_payments', $dispatchId, "Recorded {$amount} ETB payment for dispatch #{$dispatchId} into bank account #{$bankAccountId} (Status: {$newStatus})");
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

function dispatch_confirm_delivery(int $dispatchId, float $deliveredQuantity, string $shortfallDisposition = 'returned'): void
{
    if ($deliveredQuantity < 0) {
        throw new InvalidArgumentException('Delivered quantity cannot be negative.');
    }

    $ownsTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $ownsTx = true;
    }
    try {
        $dStmt = db()->prepare("SELECT * FROM dist_dispatches WHERE id = ? FOR UPDATE");
        $dStmt->execute([$dispatchId]);
        $dispatch = $dStmt->fetch();
        if (!$dispatch || $dispatch['status'] !== 'dispatched') {
            throw new RuntimeException('This dispatch is not awaiting delivery confirmation.');
        }
        $dispatchedQty = (float)$dispatch['quantity_dispatched'];
        if ($deliveredQuantity > $dispatchedQty + 0.0001) {
            throw new InvalidArgumentException("Delivered quantity ({$deliveredQuantity}) cannot exceed dispatched quantity ({$dispatchedQty}).");
        }

        $shortfall = round($dispatchedQty - $deliveredQuantity, 2);
        $variance = $shortfall > 0.01;
        $status = $variance ? 'partially_delivered' : 'delivered';
        // Sale value follows what was actually delivered.
        $newTotal = round((float)$dispatch['unit_price'] * $deliveredQuantity, 2);
        $amountPaid = (float)$dispatch['amount_paid'];
        $paymentStatus = $newTotal <= 0.01 ? ($amountPaid > 0 ? 'paid' : 'unpaid')
            : ($amountPaid >= $newTotal - 0.01 ? 'paid' : ($amountPaid > 0 ? 'partial' : 'unpaid'));

        $claim = db()->prepare(
            "UPDATE dist_dispatches SET quantity_delivered = ?, variance_flagged = ?, status = ?, total_price = ?, payment_status = ?, confirmed_at = NOW() WHERE id = ? AND status = 'dispatched'"
        );
        $claim->execute([$deliveredQuantity, $variance ? 1 : 0, $status, $newTotal, $paymentStatus, $dispatchId]);
        if ($claim->rowCount() !== 1) {
            throw new RuntimeException('This dispatch is not awaiting delivery confirmation.');
        }

        if ($shortfall > 0.01 && $shortfallDisposition === 'returned') {
            // Missing goods come back into stock at original FIFO cost.
            $origCost = dispatch_original_unit_cost($dispatchId, (int)$dispatch['stock_item_id']);
            stock_receive((int)$dispatch['warehouse_id'], (int)$dispatch['stock_item_id'], $shortfall,
                'distribution_return', null, 'dispatch_shortfall', $origCost,
                'return', 'dist_dispatches', $dispatchId,
                "Shortfall return from dispatch #{$dispatchId}: {$shortfall} not delivered");
        }

        if (!empty($dispatch['vehicle_id'])) {
            db()->prepare("UPDATE dist_vehicles SET status = 'available' WHERE id = ?")->execute([(int)$dispatch['vehicle_id']]);
        }

        if ($variance) {
            db()->prepare("INSERT INTO notifications (module, priority, message) VALUES ('distribution', 'high', ?)")
                ->execute(["Delivery variance on dispatch #{$dispatchId}: {$dispatchedQty} dispatched, {$deliveredQuantity} delivered, {$shortfall} " . ($shortfallDisposition === 'lost' ? 'lost/damaged (not restocked)' : 'returned to stock') . "."]);
        }
        if ($ownsTx && db()->inTransaction()) {
            db()->commit();
        }
        log_activity('distribution', 'update', 'dist_dispatches', $dispatchId, "Delivery confirmed: {$deliveredQuantity} (dispatched {$dispatchedQty}, shortfall {$shortfall} returned, total {$newTotal} ETB)");
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

function dispatch_refund_overpayment(int $dispatchId, float $amount, string $paymentMethod = 'cash', ?int $bankAccountId = null, int $refundedBy = 1): void
{
    $amount = round($amount, 2);
    if ($amount <= 0) throw new InvalidArgumentException('Refund amount must be greater than zero.');
    $ownsTx = false;
    if (!db()->inTransaction()) { db()->beginTransaction(); $ownsTx = true; }
    try {
        $stmt = db()->prepare("SELECT * FROM dist_dispatches WHERE id = ? FOR UPDATE");
        $stmt->execute([$dispatchId]); $d = $stmt->fetch();
        if (!$d) throw new RuntimeException('Dispatch not found.');
        $overpaid = round((float)$d['amount_paid'] - (float)$d['total_price'], 2);
        if ($overpaid <= 0 || $amount > $overpaid) throw new RuntimeException("Refund {$amount} exceeds overpayment {$overpaid} ETB.");
        $newPaid = round((float)$d['amount_paid'] - $amount, 2);
        $status = $newPaid >= (float)$d['total_price'] - 0.01 ? 'paid' : ($newPaid > 0 ? 'partial' : 'unpaid');
        db()->prepare("UPDATE dist_dispatches SET amount_paid=?, payment_status=? WHERE id=?")->execute([$newPaid,$status,$dispatchId]);
        db()->prepare("INSERT INTO dist_dispatch_payments (dispatch_id, amount, payment_method, bank_account_id, notes, received_by) VALUES (?, ?, ?, ?, 'Overpayment refund', ?)")
            ->execute([$dispatchId, -$amount, $paymentMethod, $bankAccountId ?: null, $refundedBy]);
        finance_record_transaction('outflow', $amount, 'distribution', 'sales_refund', date('Y-m-d'),
            "Overpayment refund for Dispatch #{$dispatchId}", 'dist_dispatches', $dispatchId, null, $paymentMethod, $bankAccountId);
        if ($ownsTx && db()->inTransaction()) db()->commit();
        log_activity('finance','create','dist_dispatch_payments',$dispatchId,"Refunded {$amount} ETB overpayment dispatch #{$dispatchId}");
    } catch (Throwable $e) { if ($ownsTx && db()->inTransaction()) db()->rollBack(); throw $e; }
}

function dispatch_mark_failed(int $dispatchId): void
{
    $ownsTx = false;
    if (!db()->inTransaction()) { db()->beginTransaction(); $ownsTx = true; }
    try {
        $stmt = db()->prepare("SELECT * FROM dist_dispatches WHERE id = ? FOR UPDATE");
        $stmt->execute([$dispatchId]);
        $dispatch = $stmt->fetch();
        if (!$dispatch || $dispatch['status'] !== 'dispatched') {
            throw new RuntimeException('This dispatch cannot be marked failed from its current status.');
        }
        if ((float)($dispatch['amount_paid'] ?? 0) > 0) {
            throw new RuntimeException('Paid dispatch cannot be marked failed; refund payment first.');
        }
        $claim = db()->prepare("UPDATE dist_dispatches SET status = 'failed', confirmed_at = NOW() WHERE id = ? AND status = 'dispatched'");
        $claim->execute([$dispatchId]);
        if ($claim->rowCount() !== 1) {
            throw new RuntimeException('This dispatch cannot be marked failed from its current status.');
        }
        if (!empty($dispatch['vehicle_id'])) {
            db()->prepare("UPDATE dist_vehicles SET status = 'available' WHERE id = ?")->execute([$dispatch['vehicle_id']]);
        }
        // Explicit stock-return entry at the original FIFO cost (BR-DI02).
        $origCost = dispatch_original_unit_cost($dispatchId, (int)$dispatch['stock_item_id']);
        stock_receive((int) $dispatch['warehouse_id'], (int) $dispatch['stock_item_id'],
            (float) $dispatch['quantity_dispatched'], 'distribution_return', null, 'dispatch_failed_return',
            $origCost, 'return', 'dist_dispatches', $dispatchId,
            "Failed delivery return from dispatch #{$dispatchId}");
        if ($ownsTx && db()->inTransaction()) db()->commit();
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) db()->rollBack();
        throw $e;
    }
    log_activity('distribution', 'update', 'dist_dispatches', $dispatchId, "Delivery failed — stock returned to warehouse (BR-DI02)");
}

function dispatch_push_to_pos(int $dispatchId, float $deliveredQuantity, string $destination): void
{
    $webhookUrl = defined('POS_WEBHOOK_URL') ? POS_WEBHOOK_URL : '';
    if ($webhookUrl === '') {
        return; // not configured — safe no-op, matches the SAD's documented boundary
    }
    // A real integration would POST here. Left unimplemented deliberately:
    // wiring this to a live POS endpoint is a one-time configuration step,
    // not a code change, once Aleltu's POS team confirms the endpoint.
}

/* ===================== NOTIFICATIONS ===================== */

function notifications_unread_count(): int
{
  try {
    $user   = current_user();
    if (!$user) return 0;
    $userId = (int) $user['id'];
    $roleId = (int) ($user['role_id'] ?? 0);
    $isBroadcastRole = in_array($user['role'] ?? '', ['super_admin', 'general_manager'], true);

    // Use notification_reads junction table for per-user tracking (migration_v6)
    // A notification is "unread for this user" if no row exists in notification_reads for this user
    if ($isBroadcastRole) {
        $stmt = db()->prepare(
            "SELECT COUNT(*) FROM notifications n
             WHERE NOT EXISTS (
                 SELECT 1 FROM notification_reads nr WHERE nr.notification_id = n.id AND nr.user_id = ?
             )"
        );
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn();
    }
    $stmt = db()->prepare(
        "SELECT COUNT(*) FROM notifications n
         WHERE (
             n.target_user_id = ?
             OR n.target_role_id = ?
             OR (n.target_user_id IS NULL AND n.target_role_id IS NULL AND n.target_department_id IS NULL)
         )
         AND NOT EXISTS (
             SELECT 1 FROM notification_reads nr WHERE nr.notification_id = n.id AND nr.user_id = ?
         )"
    );
    $stmt->execute([$userId, $roleId, $userId]);
    return (int) $stmt->fetchColumn();
  } catch (Throwable $e) {
    // Header badge must never 500 every page if notifications tables /
    // target_* columns are not migrated yet (Dec 28 dairy page 500).
    error_log('notifications_unread_count failed: ' . $e->getMessage());
    return 0;
  }
}

function notifications_recent(int $limit = 5): array
{
    $user   = current_user();
    if (!$user) return [];
    $userId = (int) $user['id'];
    $roleId = (int) ($user['role_id'] ?? 0);
    $isBroadcastRole = in_array($user['role'] ?? '', ['super_admin', 'general_manager'], true);

    if ($isBroadcastRole) {
        $stmt = db()->prepare("SELECT * FROM notifications ORDER BY created_at DESC LIMIT ?");
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }
    $stmt = db()->prepare(
        "SELECT * FROM notifications
         WHERE target_user_id = ?
            OR target_role_id = ?
            OR (target_user_id IS NULL AND target_role_id IS NULL AND target_department_id IS NULL)
         ORDER BY created_at DESC LIMIT ?"
    );
    $stmt->bindValue(1, $userId, PDO::PARAM_INT);
    $stmt->bindValue(2, $roleId, PDO::PARAM_INT);
    $stmt->bindValue(3, $limit,  PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

function notification_mark_read(int $id): void
{
    // Route through the per-user notification_reads table, not the shared
    // notifications.is_read column. This function is not currently called
    // anywhere, but it is the obviously-named entry point a future
    // "mark this one notification read" button would reach for — leaving it
    // writing a shared column would silently reintroduce exactly the bug
    // the master prompt's §20/Test 7 warns against (one user's read state
    // marking a notification read for every other user targeted by it).
    $user = current_user();
    if (!$user) return;
    try {
        db()->prepare("INSERT IGNORE INTO notification_reads (notification_id, user_id) VALUES (?, ?)")
            ->execute([$id, (int)$user['id']]);
    } catch (Throwable) {}
}

function notifications_mark_all_read(): void
{
    // FIXED: scope to current user only — never mark other users' notifications
    $user = current_user();
    if (!$user) return;
    notifications_mark_all_read_for_user((int)$user['id'], (int)($user['role_id'] ?? 0));
}

function notifications_mark_all_read_for_user(int $userId, int $roleId): void
{
    // Mark all notifications targeted at this user as read in notification_reads
    try {
        db()->prepare(
            "INSERT IGNORE INTO notification_reads (notification_id, user_id)
             SELECT n.id, ?
             FROM notifications n
             WHERE (
                 n.target_user_id = ?
                 OR n.target_role_id = ?
                 OR (n.target_user_id IS NULL AND n.target_role_id IS NULL AND n.target_department_id IS NULL)
             )
             AND NOT EXISTS (
                 SELECT 1 FROM notification_reads nr WHERE nr.notification_id = n.id AND nr.user_id = ?
             )"
        )->execute([$userId, $userId, $roleId, $userId]);
    } catch (Throwable) {}
}

/* ===================== LOCALIZATION (Amharic / English) ===================== */

const SUPPORTED_LOCALES = ['en' => 'English', 'am' => 'አማርኛ (Amharic)'];

function current_locale(): string
{
    $user = current_user();
    // Precedence: explicit user preference -> guest choice (?lang=) ->
    // site default_locale setting -> English. (Audit 2026-11-15: the
    // setting was write-only; it is now the fallback for anyone without
    // an explicit preference.)
    $locale = $user['locale'] ?? ($_SESSION['guest_locale'] ?? site_setting('default_locale') ?? 'en');
    return array_key_exists($locale, SUPPORTED_LOCALES) ? $locale : 'en';
}

/**
 * Translates a key for the shared chrome (nav, common buttons/labels).
 * Falls back to English if the key is missing in the active locale, and
 * falls back to the raw key itself if it's missing everywhere — so a
 * partial translation file never breaks a page, it just shows English
 * (or the key name) for whatever hasn't been translated yet.
 */
function t(string $key, ?string $fallback = null): string
{
    static $cache = [];
    $locale = current_locale();

    if (!isset($cache[$locale])) {
        $path = __DIR__ . "/lang/{$locale}.php";
        $cache[$locale] = file_exists($path) ? require $path : [];
    }
    if (!isset($cache['en'])) {
        $pathEn = __DIR__ . '/lang/en.php';
        $cache['en'] = file_exists($pathEn) ? require $pathEn : [];
    }
    if (!isset($cache['am'])) {
        $pathAm = __DIR__ . '/lang/am.php';
        $cache['am'] = file_exists($pathAm) ? require $pathAm : [];
    }

    // Fallback chain: active locale -> English -> Amharic -> explicit
    // fallback -> raw key. 121 keys exist only in am.php, so a missing
    // English translation now shows the Amharic string instead of the
    // raw key (audit 2026-11-15).
    return $cache[$locale][$key] ?? $cache['en'][$key] ?? $cache['am'][$key] ?? $fallback ?? $key;
}

function set_user_locale(int $userId, string $locale): void
{
    if (!array_key_exists($locale, SUPPORTED_LOCALES)) {
        throw new InvalidArgumentException('Unsupported locale.');
    }
    db()->prepare("UPDATE users SET locale = ? WHERE id = ?")->execute([$locale, $userId]);
    // Keep the current session in sync immediately, without requiring re-login.
    if (isset($_SESSION['user']) && $_SESSION['user']['id'] === $userId) {
        $_SESSION['user']['locale'] = $locale;
    }
}

/* ===================== THEME (Light / Dark — FR-X05) ===================== */

function current_theme(): string
{
    $user = current_user();
    // Precedence: explicit user preference -> guest choice (?theme=) ->
    // site default_theme setting -> light. (Audit 2026-11-15: the setting
    // was write-only. Note: users.theme defaults to 'light' in the DB,
    // so for logged-in users the setting only governs rows without an
    // explicit theme; guests always follow it.)
    $theme = $user['theme'] ?? ($_SESSION['guest_theme'] ?? site_setting('default_theme') ?? 'light');
    return $theme === 'dark' ? 'dark' : 'light';
}

function set_user_theme(int $userId, string $theme): void
{
    $theme = $theme === 'dark' ? 'dark' : 'light';
    db()->prepare("UPDATE users SET theme = ? WHERE id = ?")->execute([$theme, $userId]);
    if (isset($_SESSION['user']) && $_SESSION['user']['id'] === $userId) {
        $_SESSION['user']['theme'] = $theme;
    }
}

/* ===================== DEMO DATA SEEDER (admin-only, idempotent) ===================== */

function seed_demo_data(): array
{
    // The whole seed runs in ONE transaction: a failure anywhere rolls
    // everything back instead of leaving a half-seeded database
    // (audit 2026-11-15: the old seeder died at the poultry-flock INSERT
    // and left 11 users + 5 cows + 10 sessions committed, nothing after).
    $ownsTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $ownsTx = true;
    }
    try {
        $log = seed_demo_data_run();
        if ($ownsTx && db()->inTransaction()) {
            db()->commit();
        }
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
    return $log;
}

/**
 * The actual demo seeding, called inside seed_demo_data()'s transaction.
 * Safe to run more than once — everything checks for existing records
 * first and skips what's already there, so re-running just fills in
 * whatever's still missing rather than creating duplicates.
 *
 * Returns a log of what it did, so the admin page can show a summary.
 */
function seed_demo_data_run(): array
{
    $log = [];

    // ---------- Demo user accounts, one per role ----------
    // Department codes match the 9 departments (MGMT, DAIRY, POULTRY,
    // FISH, FEED, VET, WH, FIN, HR). There is no separate distribution
    // department: the distribution officer belongs to WH (Warehouse &
    // Logistics). The old seeder assigned MGMT to six of these roles
    // (audit 2026-11-15).
    $demoUsers = [
        ['manager@aleltufarm.com', 'Almaz Girma', 'general_manager', 'MGMT'],
        ['dairy@aleltufarm.com', 'Tesfaye Bekele', 'dairy_manager', 'DAIRY'],
        ['poultry@aleltufarm.com', 'Hana Worku', 'poultry_manager', 'POULTRY'],
        ['fish@aleltufarm.com', 'Dawit Alemu', 'fish_manager', 'FISH'],
        ['feed@aleltufarm.com', 'Selamawit Tadesse', 'feed_production_manager', 'FEED'],
        ['vet@aleltufarm.com', 'Dr. Yonas Girma', 'veterinary_officer', 'VET'],
        ['warehouse@aleltufarm.com', 'Meron Assefa', 'warehouse_keeper', 'WH'],
        ['distribution@aleltufarm.com', 'Getachew Alemu', 'distribution_officer', 'WH'],
        ['finance@aleltufarm.com', 'Rahel Tesfaye', 'finance_officer', 'FIN'],
        ['hr@aleltufarm.com', 'Bethlehem Kebede', 'hr_officer', 'HR'],
        ['milker@aleltufarm.com', 'Abebe Chala', 'field_worker', 'DAIRY'],
    ];
    $demoPassword = password_hash('Demo@2026', PASSWORD_DEFAULT);
    $created = 0;
    foreach ($demoUsers as [$email, $name, $roleName, $deptCode]) {
        $exists = db()->query("SELECT id FROM users WHERE email = " . db()->quote($email))->fetchColumn();
        if ($exists) continue;
        $roleId = db()->query("SELECT id FROM roles WHERE name = " . db()->quote($roleName))->fetchColumn();
        $deptId = db()->query("SELECT id FROM departments WHERE code = " . db()->quote($deptCode))->fetchColumn();
        db()->prepare("INSERT INTO users (name, email, password, role_id, department_id) VALUES (?, ?, ?, ?, ?)")
            ->execute([$name, $email, $demoPassword, $roleId, $deptId ?: null]);
        $created++;
    }
    // The demo password value is deliberately NOT printed here (it used to
    // be). Ask the system administrator for it.
    $log[] = "Users: created {$created} demo accounts (password: ask the system administrator)";

    // ---------- Dairy: cow groups + cows ----------
    $groupId = db()->query("SELECT id FROM dairy_cow_groups WHERE name = 'Milking Herd A'")->fetchColumn();
    if (!$groupId) {
        db()->exec("INSERT INTO dairy_cow_groups (name, pen_location) VALUES ('Milking Herd A', 'North Pen')");
        $groupId = db()->lastInsertId();
    }
    $cowSeed = [
        ['AF-1001', 'Bella', 'Holstein'], ['AF-1002', 'Tigist', 'Jersey'], ['AF-1003', 'Zeritu', 'Holstein'],
        ['AF-1004', 'Almaz', 'Jersey'], ['AF-1005', 'Sara', 'Holstein'],
    ];
    $cowsCreated = 0;
    $cowIds = [];
    foreach ($cowSeed as [$tag, $name, $breed]) {
        $id = db()->query("SELECT id FROM dairy_cows WHERE tag_number = " . db()->quote($tag))->fetchColumn();
        if (!$id) {
            db()->prepare("INSERT INTO dairy_cows (tag_number, name, sex, breed, cow_group_id, lifecycle_status, source) VALUES (?, ?, 'female', ?, ?, 'milking', 'born_on_farm')")
                ->execute([$tag, $name, $breed, $groupId]);
            $id = db()->lastInsertId();
            $cowsCreated++;
        }
        $cowIds[] = $id;
    }
    $log[] = "Dairy: {$cowsCreated} cows registered (5 total, group 'Milking Herd A')";

    // Milking entries for the last 5 days, so charts/reports have something to show.
    $sessionsCreated = 0;
    for ($i = 4; $i >= 0; $i--) {
        $date = date('Y-m-d', strtotime("-{$i} days"));
        foreach (['morning', 'evening'] as $type) {
            $sessionId = db()->query("SELECT id FROM dairy_milking_sessions WHERE session_date = " . db()->quote($date) . " AND session_type = " . db()->quote($type))->fetchColumn();
            if (!$sessionId) {
                db()->prepare("INSERT INTO dairy_milking_sessions (session_date, session_type, recorded_by) VALUES (?, ?, 1)")->execute([$date, $type]);
                $sessionId = db()->lastInsertId();
                foreach ($cowIds as $cowId) {
                    $liters = round(mt_rand(80, 160) / 10, 1); // 8.0 - 16.0 L, realistic per-cow range
                    db()->prepare("INSERT INTO dairy_milk_yield_entries (milking_session_id, cow_id, yield_liters, recorded_by) VALUES (?, ?, ?, 1)")
                        ->execute([$sessionId, $cowId, $liters]);
                }
                $sessionsCreated++;
            }
        }
    }
    $log[] = "Dairy: {$sessionsCreated} milking sessions created across the last 5 days";

    // ---------- Poultry: houses + flock + egg collections + one mortality entry ----------
    $houseId = db()->query("SELECT id FROM poultry_houses WHERE name = 'House 1'")->fetchColumn();
    if (!$houseId) {
        db()->exec("INSERT INTO poultry_houses (name, capacity) VALUES ('House 1', 2000)");
        $houseId = db()->lastInsertId();
    }
    $flockId = db()->query("SELECT id FROM poultry_flocks WHERE poultry_house_id = {$houseId} AND status = 'active'")->fetchColumn();
    if (!$flockId) {
        // 6 columns, 6 values: initial_population AND current_count both
        // start at 1,800 (the old INSERT had 5 values and always fataled).
        db()->prepare("INSERT INTO poultry_flocks (poultry_house_id, breed, stocking_date, initial_population, current_count, status) VALUES (?, 'Layer Hybrid', DATE_SUB(CURDATE(), INTERVAL 90 DAY), 1800, 1800, 'active')")
            ->execute([$houseId]);
        $flockId = db()->lastInsertId();
    }
    $eggsCreated = 0;
    for ($i = 4; $i >= 0; $i--) {
        $date = date('Y-m-d', strtotime("-{$i} days"));
        $exists = db()->query("SELECT id FROM poultry_egg_collections WHERE flock_id = {$flockId} AND collection_date = " . db()->quote($date))->fetchColumn();
        if (!$exists) {
            db()->prepare("INSERT INTO poultry_egg_collections (flock_id, collection_date, whole_count, cracked_count, broken_count, recorded_by) VALUES (?, ?, ?, ?, ?, 1)")
                ->execute([$flockId, $date, mt_rand(1400, 1600), mt_rand(10, 30), mt_rand(5, 15)]);
            $eggsCreated++;
        }
    }
    $log[] = "Poultry: 1 house, 1 active flock (1,800 birds), {$eggsCreated} days of egg collection";

    // ---------- Fish: pond + stock ----------
    $pondId = db()->query("SELECT id FROM fish_ponds WHERE name = 'Pond A'")->fetchColumn();
    if (!$pondId) {
        db()->exec("INSERT INTO fish_ponds (name, area_sq_m, status) VALUES ('Pond A', 300, 'stocked')");
        $pondId = db()->lastInsertId();
        db()->prepare("INSERT INTO fish_stocks (pond_id, species, stocking_date, stocking_quantity, stocking_density_per_sq_m, status) VALUES (?, 'Nile Tilapia', DATE_SUB(CURDATE(), INTERVAL 60 DAY), 1500, 5, 'active')")
            ->execute([$pondId]);
        $log[] = "Fish: 1 pond stocked with 1,500 Nile Tilapia (60 days ago)";
    } else {
        $log[] = "Fish: Pond A already exists, skipped";
    }

    // ---------- Feed Production: a plot ----------
    $plotId = db()->query("SELECT id FROM feed_plots WHERE name = 'North Field'")->fetchColumn();
    if (!$plotId) {
        db()->exec("INSERT INTO feed_plots (name, area_hectares) VALUES ('North Field', 8)");
        $log[] = "Feed Production: 1 plot registered (North Field, 8 ha)";
    } else {
        $log[] = "Feed Production: North Field already exists, skipped";
    }

    // ---------- Warehouse: real stock so the dashboard/reports aren't empty ----------
    // Lookups are tolerant: the live DB uses SKUs like FEED-LAYER-01 and
    // an Amharic warehouse name, while a fresh install seeds FEED-LAYER /
    // 'Feed Store'. Try the exact value first, then a prefix match, then
    // any warehouse at all. If nothing matches, skip with a log line —
    // never call stock_receive(0, 0, ...) (audit 2026-11-15).
    $feedWh = db()->query("SELECT id FROM wh_warehouses WHERE name = 'Feed Store'")->fetchColumn()
        ?: db()->query("SELECT id FROM wh_warehouses ORDER BY id LIMIT 1")->fetchColumn();
    $feedItem = db()->query("SELECT id FROM wh_stock_items WHERE sku = 'FEED-LAYER'")->fetchColumn()
        ?: db()->query("SELECT id FROM wh_stock_items WHERE sku LIKE 'FEED-LAYER%' ORDER BY id LIMIT 1")->fetchColumn();

    if ($feedWh && $feedItem) {
        $existingFeedStock = stock_current((int) $feedWh, (int) $feedItem);
        if ($existingFeedStock < 100) {
            stock_receive((int) $feedWh, (int) $feedItem, 500, 'purchase_order', null, 'externally_purchased');
            $log[] = 'Warehouse: received 500kg Layer Mash into Feed Store';
        }
        // Deliberately set a minimum-stock rule the current level is BELOW, so the
        // notification bell has something real to show right after seeding.
        $ruleExists = db()->query("SELECT id FROM wh_minimum_stock_rules WHERE warehouse_id = {$feedWh} AND stock_item_id = {$feedItem}")->fetchColumn();
        if (!$ruleExists) {
            db()->prepare("INSERT INTO wh_minimum_stock_rules (warehouse_id, stock_item_id, minimum_threshold) VALUES (?, ?, 1000)")
                ->execute([$feedWh, $feedItem]);
            // Trigger the check now so the alert actually fires immediately, not on the next stock movement.
            check_minimum_stock((int) $feedWh, (int) $feedItem);
            $log[] = 'Warehouse: set a minimum-stock rule (1000kg) that current stock is below — triggered a real low-stock notification';
        }
    } else {
        $log[] = 'Warehouse: skipped stock seeding (no warehouse or FEED-LAYER item found)';
    }

    // ---------- Employees (linked to their demo users) ----------
    // The old seeder put every employee in MGMT with no user_id link,
    // which is why self-service showed the wrong employee (audit
    // 2026-11-15). Each seeded employee is now linked to its demo user
    // by email, in the correct department, with a fixed starting salary
    // (not a random one).
    $employeeSeed = [
        // [number, name, title, dept_code, demo_user_email, is_driver, base_salary]
        ['EMP-101', 'Abebe Chala', 'Milker', 'DAIRY', 'milker@aleltufarm.com', false, 6000],
        ['EMP-102', 'Getachew Alemu', 'Driver', 'WH', 'distribution@aleltufarm.com', true, 5500],
        ['EMP-103', 'Meron Assefa', 'Warehouse Assistant', 'WH', 'warehouse@aleltufarm.com', false, 5000],
    ];
    $empCreated = 0;
    foreach ($employeeSeed as [$num, $name, $title, $deptCode, $userEmail, $isDriver, $salary]) {
        $deptId = db()->query("SELECT id FROM departments WHERE code = " . db()->quote($deptCode))->fetchColumn();
        $userId = db()->query("SELECT id FROM users WHERE email = " . db()->quote($userEmail))->fetchColumn();
        $existing = db()->query("SELECT id, user_id FROM employees WHERE employee_number = " . db()->quote($num))->fetch();
        if (!$existing) {
            db()->prepare("INSERT INTO employees (user_id, department_id, employee_number, full_name, job_title, base_salary, is_driver, status) VALUES (?, ?, ?, ?, ?, ?, ?, 'active')")
                ->execute([$userId ?: null, $deptId ?: null, $num, $name, $title, $salary, $isDriver ? 1 : 0]);
            $empCreated++;
        } elseif (empty($existing['user_id']) && $userId) {
            // Repair rows planted by the old seeder without a link.
            db()->prepare("UPDATE employees SET user_id = ?, department_id = ? WHERE id = ?")
                ->execute([$userId, $deptId ?: null, $existing['id']]);
            $log[] = "Employees: linked {$num} to its demo user";
        }
    }
    $log[] = "Employees: {$empCreated} employees registered (including 1 driver for Distribution)";

    // ---------- Distribution: a vehicle ----------
    $vehicleExists = db()->query("SELECT id FROM dist_vehicles WHERE plate_number = 'AA-12345'")->fetchColumn();
    if (!$vehicleExists) {
        db()->exec("INSERT INTO dist_vehicles (plate_number, vehicle_type, capacity_kg, status) VALUES ('AA-12345', 'Refrigerated Truck', 2000, 'available')");
        $log[] = 'Distribution: 1 vehicle registered';
    }

    // ---------- Finance: deliberately NOT seeded ----------
    // The old seeder invented 6 months of random cash-flow entries and
    // 4 pre-approved sample expenses. Demo data must not invent finance
    // numbers (audit 2026-11-15): a finance ledger must only ever hold
    // real transactions, so this section creates nothing.
    $log[] = 'Finance: no sample ledger entries created (demo data must not invent finance numbers)';

    return $log;
}

/* ===================== ENTERPRISE CORE SERVICES ===================== */

// Auto-generated Employee Number (TG001, TG002, ...)
function employee_generate_number(): string
{
    // Check both old (EMP-) and new (TG) patterns
    $maxTG = db()->query("SELECT MAX(CAST(SUBSTRING(employee_number, 3) AS UNSIGNED)) FROM employees WHERE employee_number LIKE 'TG%'")->fetchColumn();
    $maxEMP = db()->query("SELECT MAX(CAST(REPLACE(SUBSTRING(employee_number, 5), '-', '') AS UNSIGNED)) FROM employees WHERE employee_number LIKE 'EMP-%'")->fetchColumn();
    $next = max(($maxTG ?: 0), ($maxEMP ?: 0)) + 1;
    return sprintf("TG%03d", $next);
}

// Scoped Targeted Notifications with real link_url
function notify_targeted(string $module, string $message, string $priority = 'medium', ?int $userId = null, ?int $roleId = null, ?int $deptId = null, string $linkUrl = ''): void
{
    try {
        $stmt = db()->prepare(
            "INSERT INTO notifications (module, priority, message, link_url, target_user_id, target_role_id, target_department_id)
             VALUES (?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([$module, $priority, $message, $linkUrl ?: null, $userId, $roleId, $deptId]);
    } catch (Throwable) {
        // Never crash the main action over a notification failure
    }
}

// Farm -> Store Receiving Workflow
function store_send_to_warehouse(string $sourceType, ?string $sourceRef, int $warehouseId, int $stockItemId, float $sentQty, int $sentBy, ?int $materialRequestId = null): string
{
    $prefix = match(strtolower($sourceType)) {
        'dairy' => 'RCV-ወተት',
        'poultry' => 'RCV-እንቁላል',
        'fish' => 'RCV-ዓሳ',
        'feed_production' => 'RCV-መኖ',
        'purchase', 'purchase_order' => 'RCV-ግዢ',
        default => 'RCV-' . strtoupper(substr(preg_replace('/[^a-zA-Z0-9]/', '', $sourceType), 0, 4))
    };
    if ($sentQty <= 0) {
        throw new InvalidArgumentException('Sent quantity must be greater than zero.');
    }
    $warehouseId = resolve_warehouse_for_item($stockItemId);
    $dispatchCode = $prefix . '-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
    $stmt = db()->prepare(
        "INSERT INTO wh_store_receiving (dispatch_code, source_type, source_reference, material_request_id, warehouse_id, stock_item_id, sent_quantity, sent_by, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending_receipt')"
    );
    $stmt->execute([$dispatchCode, $sourceType, $sourceRef, $materialRequestId, $warehouseId, $stockItemId, $sentQty, $sentBy]);
    
    // Notify Storekeeper role (role_id 8 = warehouse_keeper)
    notify_targeted('warehouse', "አዲስ ገቢ ምርት/ዕቃ ደርሷል፡ {$dispatchCode} ({$sentQty} መጠን) ማረጋገጫ ይጠብቃል።", 'high', null, 8, null, BASE_URL . '/modules/warehouse/receiving.php');
    
    return $dispatchCode;
}

function store_confirm_receipt(int $receivingId, float $receivedQty, ?string $varianceReason, int $receivedBy, string $postAction = 'store'): void
{
    if ($receivedQty <= 0) {
        throw new InvalidArgumentException("Received quantity must be greater than zero.");
    }

    $ownsTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $ownsTx = true;
    }
    try {
        // Lock the receiving row and re-check status inside the transaction
        // (same rationale as the other fixes in this pass): a double-click or
        // two staff confirming the same shipment concurrently could otherwise
        // both pass the pending_receipt check before either commits, and both
        // call stock_receive() — a duplicate stock movement for one physical
        // delivery.
        $row = db()->prepare(
            "SELECT r.*, i.name AS item_name FROM wh_store_receiving r
             JOIN wh_stock_items i ON i.id = r.stock_item_id
             WHERE r.id = ? FOR UPDATE"
        );
        $row->execute([$receivingId]);
        $row = $row->fetch();
        if (!$row || $row['status'] !== 'pending_receipt') {
            throw new RuntimeException("Receiving record not found or already processed.");
        }

        if ($receivedQty > (float)$row['sent_quantity'] + 0.0001) {
            throw new InvalidArgumentException("Received quantity ({$receivedQty}) cannot exceed sent quantity ({$row['sent_quantity']}).");
        }
        if (abs($receivedQty - (float)$row['sent_quantity']) > 0.0001 && empty(trim($varianceReason ?? ''))) {
            throw new InvalidArgumentException("A reason is mandatory when received quantity ({$receivedQty}) differs from sent quantity ({$row['sent_quantity']}).");
        }

        $status = ($postAction === 'send_to_dept' && !empty($row['material_request_id'])) ? 'sent_to_department' : 'stored';

        $stmt = db()->prepare(
            "UPDATE wh_store_receiving 
             SET received_quantity = ?, variance_reason = ?, status = ?, received_by = ?, received_at = NOW() 
             WHERE id = ? AND status = 'pending_receipt'"
        );
        $stmt->execute([$receivedQty, $varianceReason ?: null, $status, $receivedBy, $receivingId]);
        if ($stmt->rowCount() === 0) {
            throw new RuntimeException("Receiving record not found or already processed.");
        }
        
        // PO-linked receipt: PO must be approved, cumulative received qty
        // capped at ordered qty (partial receipt cannot unlock full pay).
        $unitCost = 0.0; $linkedPo = null;
        if (!empty($row['source_reference']) && preg_match('/^PO\s?#(\d+)$/', trim($row['source_reference']), $m)) {
            $poStmt = db()->prepare("SELECT * FROM fin_purchase_orders WHERE id = ? FOR UPDATE");
            $poStmt->execute([(int)$m[1]]);
            $linkedPo = $poStmt->fetch();
            if (!$linkedPo || !in_array($linkedPo['status'], ['approved', 'sent', 'pending_receipt', 'received'], true)) {
                throw new RuntimeException('ያልጸደቀ PO እቃ መረከብ አይቻልም። (Cannot receive goods for an unapproved purchase order.)');
            }
            $already = isset($linkedPo['received_quantity']) && $linkedPo['received_quantity'] !== null
                ? (float)$linkedPo['received_quantity']
                : (($linkedPo['status'] === 'received') ? (float)$linkedPo['quantity'] : 0.0);
            if ($already + $receivedQty > (float)$linkedPo['quantity'] + 0.0001) {
                throw new InvalidArgumentException('የተረከበ መጠን ከታዘዘው ሊበልጥ አይችልም። (Cumulative received qty cannot exceed ordered qty.)');
            }
            $linkedPo['_already_received'] = $already;
            $unitCost = (float)($linkedPo['unit_price'] ?? 0) > 0
                ? (float)$linkedPo['unit_price']
                : ((float)$linkedPo['quantity'] > 0 ? round((float)$linkedPo['total_amount'] / (float)$linkedPo['quantity'], 4) : 0.0);
        }

        // Add into warehouse stock ledger (item's resolved store) with exact
        // received quantity and unit cost.
        $row['warehouse_id'] = resolve_warehouse_for_item((int)$row['stock_item_id']);
        stock_receive($row['warehouse_id'], $row['stock_item_id'], $receivedQty, $row['source_type'] ?: 'purchase', null, 'receipt', $unitCost);

        // If this receipt came from a Finance Purchase Order, update the PO
        // status only if it is still awaiting receipt.
        if ($linkedPo) {
            $poId = (int)$linkedPo['id'];
            if (db_column_exists('fin_purchase_orders', 'received_quantity')) {
                db()->prepare("UPDATE fin_purchase_orders SET status = 'received', received_quantity = ? WHERE id = ?")
                    ->execute([round($linkedPo['_already_received'] + $receivedQty, 2), $poId]);
            } else {
                db()->prepare("UPDATE fin_purchase_orders SET status = 'received' WHERE id = ? AND status IN ('approved', 'sent', 'pending_receipt')")->execute([$poId]);
            }
        }

        // If linked to an original Department Material Request
        if (!empty($row['material_request_id'])) {
            $matReqId = (int) $row['material_request_id'];
            if ($postAction === 'send_to_dept') {
                // Fetch requesting department (business_unit + id) so we issue stock out of warehouse cleanly (no phantom stock)
                $mrStmt = db()->prepare("SELECT mr.*, d.name AS dept_name, d.id AS dept_id, d.business_unit AS dept_unit_tag FROM dept_material_requests mr JOIN departments d ON d.id = mr.department_id WHERE mr.id = ? FOR UPDATE");
                $mrStmt->execute([$matReqId]);
                $matReq = $mrStmt->fetch();
                $deptUnitTag = ($matReq && !empty($matReq['dept_unit_tag'])) ? $matReq['dept_unit_tag'] : 'general_overhead';

                // Issue only what the department still needs; excess stays stored.
                $remaining = $matReq ? max(0.0, (float)$matReq['requested_quantity'] - (float)$matReq['issued_quantity']) : 0.0;
                $sendQty = min($receivedQty, $remaining);
                if ($sendQty > 0) {
                    $issueRes = store_issue_stock((int)$row['warehouse_id'], (int)$row['stock_item_id'], $sendQty, $deptUnitTag, 'dept_material_requests', $matReqId);
                    $newIssued = (float)$matReq['issued_quantity'] + $sendQty;
                    $newTotal = (float)($matReq['total_cost'] ?? 0) + (float)$issueRes['total_cost'];
                    $newShortage = max(0.0, (float)$matReq['requested_quantity'] - $newIssued);
                    $newStatus = $newShortage <= 0.0001 ? 'sent_to_department' : 'partially_issued';
                    db()->prepare("UPDATE dept_material_requests SET issued_quantity = ?, shortage_quantity = ?, status = ?, unit_cost = ?, total_cost = ? WHERE id = ?")
                        ->execute([$newIssued, $newShortage, $newStatus, $newIssued > 0 ? round($newTotal / $newIssued, 4) : 0, $newTotal, $matReqId]);
                    if ($newStatus !== 'sent_to_department') {
                        db()->prepare("UPDATE wh_store_receiving SET status = 'stored' WHERE id = ?")->execute([$receivingId]);
                    }
                } else {
                    db()->prepare("UPDATE wh_store_receiving SET status = 'stored' WHERE id = ?")->execute([$receivingId]);
                }
                
                if ($matReq && $sendQty > 0) {
                    $deptUrl = in_array($deptUnitTag, ['dairy', 'poultry', 'fish'], true)
                        ? BASE_URL . "/modules/{$deptUnitTag}/material_request.php"
                        : BASE_URL . '/modules/warehouse/requisitions.php';
                    notify_targeted($deptUnitTag, "መጋዘን {$sendQty} {$row['item_name']} ለክፍልዎ ልኳል። እባክዎ ርክክቡን ያረጋግጡ።", 'high', null, null, (int)$matReq['dept_id'], $deptUrl);
                }
            }
        }
        
        if ($ownsTx && db()->inTransaction()) {
            db()->commit();
        }
        log_activity('warehouse', 'update', 'wh_store_receiving', $receivingId, "Confirmed receipt {$row['dispatch_code']}: sent {$row['sent_quantity']}, received {$receivedQty}, post-action: {$postAction}");
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

// Reject a pending shipment: no stock is posted, reason is mandatory.
function store_reject_receipt(int $receivingId, string $reason, int $rejectedBy): void
{
    if (trim($reason) === '') {
        throw new InvalidArgumentException('A rejection reason is required.');
    }
    $ownsTx = false;
    if (!db()->inTransaction()) { db()->beginTransaction(); $ownsTx = true; }
    try {
        $row = db()->prepare("SELECT id, dispatch_code, status FROM wh_store_receiving WHERE id = ? FOR UPDATE");
        $row->execute([$receivingId]);
        $row = $row->fetch();
        if (!$row || $row['status'] !== 'pending_receipt') {
            throw new RuntimeException('Receiving record not found or already processed.');
        }
        $claim = db()->prepare(
            "UPDATE wh_store_receiving SET status = 'rejected', received_quantity = 0, variance_reason = ?, received_by = ?, received_at = NOW()
             WHERE id = ? AND status = 'pending_receipt'"
        );
        $claim->execute([trim($reason), $rejectedBy, $receivingId]);
        if ($claim->rowCount() !== 1) {
            throw new RuntimeException('Receiving record not found or already processed.');
        }
        if ($ownsTx && db()->inTransaction()) db()->commit();
        log_activity('warehouse', 'reject', 'wh_store_receiving', $receivingId, "Rejected receipt {$row['dispatch_code']}: {$reason}");
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) db()->rollBack();
        throw $e;
    }
}

// Department Material Requisition Workflow
function dept_material_request_create(int $deptId, int $stockItemId, float $requestedQty, int $requestedBy, ?string $customItemName = null, ?string $note = null): int
{
    if ($requestedQty <= 0) {
        throw new InvalidArgumentException('Requested quantity must be greater than zero.');
    }

    // Handle custom item entry
    $customNameTrim = trim($customItemName ?? '');
    if ($stockItemId <= 0 && $customNameTrim !== '') {
        // Check if item with this name already exists in wh_stock_items
        $existing = db()->prepare("SELECT id FROM wh_stock_items WHERE LOWER(name) = LOWER(?) LIMIT 1");
        $existing->execute([$customNameTrim]);
        $existingId = $existing->fetchColumn();
        if ($existingId) {
            $stockItemId = (int) $existingId;
        } else {
            // Auto-register in stock catalog
            $cleanSku = 'REQ-' . strtoupper(substr(preg_replace('/[^a-zA-Z0-9]/', '', $customNameTrim), 0, 5)) . '-' . strtoupper(bin2hex(random_bytes(3)));
            $pClass = 'feed';
            $insItem = db()->prepare("INSERT INTO wh_stock_items (sku, name, product_class, unit, is_perishable) VALUES (?, ?, ?, 'KG', 0)");
            $insItem->execute([$cleanSku, $customNameTrim, $pClass]);
            $stockItemId = (int) db()->lastInsertId();
        }
    }

    if ($stockItemId <= 0) {
        throw new InvalidArgumentException('Please select an item or enter a custom item name.');
    }

    $stmt = db()->prepare(
        "INSERT INTO dept_material_requests (department_id, stock_item_id, custom_item_name, requested_quantity, note, requested_by, status)
         VALUES (?, ?, ?, ?, ?, ?, 'pending')"
    );
    $stmt->execute([$deptId, $stockItemId, $customNameTrim ?: null, $requestedQty, $note, $requestedBy]);
    $reqId = (int) db()->lastInsertId();
    
    // Look up item name for notification
    $itemName = db()->query("SELECT name FROM wh_stock_items WHERE id = {$stockItemId}")->fetchColumn() ?: "Item #{$stockItemId}";
    
    notify_targeted('warehouse', "New material requisition #{$reqId} for {$itemName} ({$requestedQty} units).", 'medium', null, 8, null, BASE_URL . '/modules/warehouse/requisitions.php');
    log_activity('warehouse', 'create', 'dept_material_requests', $reqId, "New material request #{$reqId} ({$requestedQty} units of {$itemName})");

    return $reqId;
}

function dept_material_request_fulfill(int $requestId, int $warehouseId, int $fulfilledBy): void
{
    $ownsTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $ownsTx = true;
    }
    try {
        // Lock the request row; only pending / partially_issued /
        // shortage_purchase_raised (once stock exists) may be fulfilled.
        $reqStmt = db()->prepare(
            "SELECT r.*, i.name AS item_name, d.name AS dept_name, d.business_unit AS dept_unit_tag
             FROM dept_material_requests r
             JOIN wh_stock_items i ON i.id = r.stock_item_id
             JOIN departments d ON d.id = r.department_id
             WHERE r.id = ? FOR UPDATE"
        );
        $reqStmt->execute([$requestId]);
        $req = $reqStmt->fetch();
        if (!$req || !in_array($req['status'], ['pending', 'partially_issued', 'shortage_purchase_raised'], true)) {
            throw new RuntimeException(
                current_locale() === 'am'
                    ? 'ይህ የዕቃ ጥያቄ አልተገኘም ወይም ቀድሞ ተስተናግዷል።'
                    : 'Request not found or already processed.'
            );
        }
        $originalStatus = $req['status'];
        $deptUnitTag = $req['dept_unit_tag'] ?: 'general_overhead';
        $deptRequestLink = in_array($deptUnitTag, ['dairy', 'poultry', 'fish'], true)
            ? BASE_URL . "/modules/{$deptUnitTag}/material_request.php"
            : BASE_URL . "/modules/warehouse/requisitions.php";

        // Partial remainder: only what is still owed can be issued, and
        // issued_quantity / total_cost accumulate across fulfillments.
        $remaining = max(0.0, (float)$req['requested_quantity'] - (float)$req['issued_quantity']);
        if ($remaining <= 0.0001) {
            throw new RuntimeException('This request has already been issued in full.');
        }
        $warehouseId = resolve_warehouse_for_item((int)$req['stock_item_id']);
        $availableStock = stock_available_for_issue($warehouseId, (int)$req['stock_item_id']);
        $issueQty = min($availableStock, $remaining);
        $shortage = round($remaining - $issueQty, 2);

        if ($originalStatus === 'shortage_purchase_raised' && $issueQty <= 0) {
            throw new RuntimeException(
                current_locale() === 'am'
                    ? 'ዕቃው አሁንም በመጋዘን የለም፤ የግዢ ሂደቱ እየተካሄደ ነው።'
                    : 'Still no stock available; the shortage purchase is already in progress.'
            );
        }

        $newIssued = (float)$req['issued_quantity'];
        $newTotal = (float)($req['total_cost'] ?? 0);
        if ($issueQty > 0) {
            $issueRes = store_issue_stock($warehouseId, (int)$req['stock_item_id'], $issueQty, $deptUnitTag, 'dept_material_requests', $requestId);
            $newIssued += $issueQty;
            $newTotal += (float)$issueRes['total_cost'];
        }

        // Raise a shortage purchase request only when none is already open
        // for this requisition (no duplicate PRs on re-fulfill).
        $poReqId = !empty($req['purchase_request_id']) ? (int)$req['purchase_request_id'] : null;
        if ($shortage > 0.0001) {
            $openPr = db()->prepare("SELECT id FROM fin_purchase_requests WHERE material_request_id = ? AND status IN ('pending', 'converted_to_po') ORDER BY id DESC LIMIT 1");
            $openPr->execute([$requestId]);
            $openPrId = $openPr->fetchColumn();
            if ($openPrId) {
                $poReqId = (int)$openPrId;
            } else {
                $poReqStmt = db()->prepare("INSERT INTO fin_purchase_requests (material_request_id, stock_item_id, quantity, justification, requested_by, status) VALUES (?, ?, ?, ?, ?, 'pending')");
                $poReqStmt->execute([$requestId, $req['stock_item_id'], $shortage, "Shortage from {$req['dept_name']} material requisition #{$requestId}", $fulfilledBy]);
                $poReqId = (int)db()->lastInsertId();
                notify_targeted('finance', "Shortage purchase required: {$shortage} units of {$req['item_name']} for {$req['dept_name']}.", 'high', null, 10, null, BASE_URL . '/modules/finance/purchasing.php');
            }
        }

        if ($shortage <= 0.0001) {
            $newStatus = 'sent_to_department';
        } elseif ($issueQty > 0) {
            $newStatus = 'partially_issued';
        } else {
            $newStatus = 'shortage_purchase_raised';
        }

        $upd = db()->prepare(
            "UPDATE dept_material_requests
             SET issued_quantity = ?, shortage_quantity = ?, status = ?, purchase_request_id = ?,
                 unit_cost = ?, total_cost = ?, fulfilled_by = ?
             WHERE id = ? AND status = ?"
        );
        $upd->execute([
            $newIssued, max(0.0, $shortage), $newStatus, $poReqId,
            $newIssued > 0 ? round($newTotal / $newIssued, 4) : 0, $newTotal,
            $fulfilledBy, $requestId, $originalStatus,
        ]);
        if ($upd->rowCount() !== 1) {
            throw new RuntimeException('Request was already processed.');
        }

        if ($issueQty > 0) {
            notify_targeted($deptUnitTag, "Store has issued {$issueQty} units of {$req['item_name']}. Please confirm physical receipt.", 'high', null, null, (int)$req['department_id'], $deptRequestLink);
        } else {
            notify_targeted($deptUnitTag, "Item is out of stock. Full request ({$shortage} units) forwarded to Finance for purchase.", 'medium', null, null, (int)$req['department_id'], $deptRequestLink);
        }
        log_activity('warehouse', 'update', 'dept_material_requests', $requestId,
            "Fulfill #{$requestId}: issued {$issueQty} (total issued {$newIssued}), shortage {$shortage}, status {$newStatus}");

        if ($ownsTx && db()->inTransaction()) {
            db()->commit();
        }
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

function dept_material_request_confirm_received(int $requestId, int $confirmedBy): void
{
    $ownsTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $ownsTx = true;
    }
    try {
        $req = db()->prepare("SELECT r.*, i.name AS item_name FROM dept_material_requests r JOIN wh_stock_items i ON i.id = r.stock_item_id WHERE r.id = ? FOR UPDATE");
        $req->execute([$requestId]);
        $req = $req->fetch();
        if (!$req) {
            throw new RuntimeException("Request not found.");
        }
        if (!in_array($req['status'], ['sent_to_department', 'fulfilled', 'partially_issued'], true)
            || (float)$req['issued_quantity'] <= 0 || $req['received_confirmed_at']) {
            throw new RuntimeException("Only an issued, unconfirmed dispatch can be confirmed received.");
        }

        $updated = db()->prepare("UPDATE dept_material_requests SET status = 'completed', received_confirmed_at = NOW(), received_confirmed_by = ? WHERE id = ? AND status IN ('sent_to_department', 'fulfilled', 'partially_issued') AND issued_quantity > 0 AND received_confirmed_at IS NULL");
        $updated->execute([$confirmedBy, $requestId]);
        if ($updated->rowCount() === 0) {
            throw new RuntimeException("Already confirmed received.");
        }

        notify_targeted('warehouse', "Department confirmed receipt of {$req['item_name']} (Request #{$requestId}).", 'medium', null, 8, null, BASE_URL . '/modules/warehouse/requisitions.php');
        log_activity('warehouse', 'update', 'dept_material_requests', $requestId, "Department confirmed physical receipt of request #{$requestId}. Marked as COMPLETED.");
        if ($ownsTx && db()->inTransaction()) {
            db()->commit();
        }
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

// Direct Warehouse Dispatch without prior department requisition
function warehouse_direct_issue_to_dept(int $warehouseId, int $stockItemId, float $quantity, int $departmentId, string $note, int $issuedBy): int
{
    if ($quantity <= 0) {
        throw new InvalidArgumentException("Quantity must be greater than zero.");
    }
    $warehouseId = resolve_warehouse_for_item($stockItemId);
    $current = stock_available_for_issue($warehouseId, $stockItemId);
    if ($quantity > $current + 0.0001) {
        throw new RuntimeException("Cannot issue {$quantity} units; only {$current} units currently available in warehouse.");
    }

    $dept = db()->prepare("SELECT id, name, code, business_unit FROM departments WHERE id = ?");
    $dept->execute([$departmentId]);
    $d = $dept->fetch();
    if (!$d) {
        throw new RuntimeException("Target department not found.");
    }

    $item = db()->prepare("SELECT id, name, unit FROM wh_stock_items WHERE id = ?");
    $item->execute([$stockItemId]);
    $it = $item->fetch();
    if (!$it) {
        throw new RuntimeException("Stock item not found.");
    }

    $deptUnitTag = $d['business_unit'] ?: 'general_overhead';
    $ownsTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $ownsTx = true;
    }
    try {
        // Insert the request FIRST so the stock movement references its real
        // id from the start (no after-the-fact movement rewrite that could
        // collide with another request's movement).
        $fullNote = '🚚 በቀጥታ ከመጋዘን የተላከ (Direct Issue - no prior requisition)' . ($note !== '' ? ' | ' . $note : '');
        $stmt = db()->prepare(
            "INSERT INTO dept_material_requests (department_id, stock_item_id, requested_quantity, issued_quantity, shortage_quantity, status, unit_cost, total_cost, requested_by, fulfilled_by, note, created_at)
             VALUES (?, ?, ?, ?, 0.00, 'sent_to_department', 0, 0, ?, ?, ?, NOW())"
        );
        $stmt->execute([$departmentId, $stockItemId, $quantity, $quantity, $issuedBy, $issuedBy, $fullNote]);
        $reqId = (int) db()->lastInsertId();

        $issueRes = store_issue_stock($warehouseId, $stockItemId, $quantity, $deptUnitTag, 'dept_material_requests', $reqId);
        db()->prepare("UPDATE dept_material_requests SET unit_cost = ?, total_cost = ? WHERE id = ?")
            ->execute([(float)$issueRes['weighted_unit_cost'], (float)$issueRes['total_cost'], $reqId]);

        $deptRequestLink = in_array($deptUnitTag, ['dairy', 'poultry', 'fish'], true)
            ? BASE_URL . "/modules/{$deptUnitTag}/material_request.php"
            : BASE_URL . '/modules/warehouse/requisitions.php';
        notify_targeted($deptUnitTag, "🚚 ማዕከላዊ መጋዘን {$quantity} {$it['unit']} {$it['name']} ልኮልዎታል። እባክዎ ርክክቡን ያረጋግጡ (Please confirm receipt).", 'high', null, null, $departmentId, $deptRequestLink);

        log_activity('warehouse', 'create', 'dept_material_requests', $reqId, "Direct warehouse issue of {$quantity} {$it['unit']} of {$it['name']} to department {$d['name']} (Req #{$reqId}). Pending confirmation.");

        if ($ownsTx && db()->inTransaction()) {
            db()->commit();
        }
        return $reqId;
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

// Cancel/return an unconfirmed department dispatch: restores the issued
// stock at its recorded unit cost with a return movement, exactly once,
// only before the department confirms receipt.
function dept_material_request_cancel_return(int $requestId, int $cancelledBy, string $reason = ''): void
{
    $ownsTx = false;
    if (!db()->inTransaction()) { db()->beginTransaction(); $ownsTx = true; }
    try {
        $stmt = db()->prepare("SELECT * FROM dept_material_requests WHERE id = ? FOR UPDATE");
        $stmt->execute([$requestId]);
        $req = $stmt->fetch();
        if (!$req
            || !in_array($req['status'], ['sent_to_department', 'fulfilled'], true)
            || $req['received_confirmed_at']
            || (float)$req['issued_quantity'] <= 0) {
            throw new RuntimeException('Only an unconfirmed sent/fulfilled dispatch can be cancelled and returned.');
        }
        $claim = db()->prepare(
            "UPDATE dept_material_requests SET status = 'cancelled'
             WHERE id = ? AND status IN ('sent_to_department', 'fulfilled') AND received_confirmed_at IS NULL"
        );
        $claim->execute([$requestId]);
        if ($claim->rowCount() !== 1) {
            throw new RuntimeException('Dispatch was already processed.');
        }
        $qty = (float)$req['issued_quantity'];
        $unitCost = $qty > 0 ? round((float)($req['total_cost'] ?? 0) / $qty, 4) : (float)($req['unit_cost'] ?? 0);
        $warehouseId = resolve_warehouse_for_item((int)$req['stock_item_id']);
        stock_receive($warehouseId, (int)$req['stock_item_id'], $qty, 'dept_return', null, 'dept_dispatch_return',
            $unitCost, 'return', 'dept_material_requests', $requestId,
            'Department dispatch cancelled/returned' . ($reason !== '' ? ": {$reason}" : ''));
        if ($ownsTx && db()->inTransaction()) db()->commit();
        log_activity('warehouse', 'cancel', 'dept_material_requests', $requestId, "Cancelled dept dispatch #{$requestId}; {$qty} units returned to stock @ {$unitCost} ETB. {$reason}");
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) db()->rollBack();
        throw $e;
    }
}

function stock_adjust_request(int $warehouseId, int $stockItemId, string $type, float $quantity, string $reason, int $userId): int
{
    if (!in_array($type, ['increase','decrease'], true)) throw new InvalidArgumentException('Invalid adjustment type.');
    if ($quantity < 0.01) {
        throw new InvalidArgumentException("Adjustment quantity must be at least 0.01.");
    }
    if (empty(trim($reason))) {
        throw new InvalidArgumentException("A valid reason is required for stock adjustments.");
    }
    $warehouseId = resolve_warehouse_for_item($stockItemId);
    if ($type === 'decrease') {
        $current = stock_available_for_issue($warehouseId, $stockItemId, true);
        if ($quantity > $current + 0.0001) {
            throw new RuntimeException("Cannot request adjustment of {$quantity} units; only {$current} units currently available in warehouse.");
        }
    }

    $stmt = db()->prepare(
        "INSERT INTO wh_stock_adjustments (warehouse_id, stock_item_id, adjustment_type, quantity, reason, adjusted_by, status, created_at) 
         VALUES (?, ?, ?, ?, ?, ?, 'pending', NOW())"
    );
    $stmt->execute([$warehouseId, $stockItemId, $type, $quantity, $reason, $userId]);
    $adjId = (int) db()->lastInsertId();

    log_activity('warehouse', 'create', 'wh_stock_adjustments', $adjId, "Stock adjustment requested ({$type} {$quantity}) for item #{$stockItemId} by User #{$userId}. Reason: {$reason}");
    return $adjId;
}

function stock_adjust_approve(int $adjustmentId, int $approverId): void
{
    $ownsTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $ownsTx = true;
    }
    try {
        $stmt = db()->prepare("SELECT * FROM wh_stock_adjustments WHERE id = ? FOR UPDATE");
        $stmt->execute([$adjustmentId]);
        $adj = $stmt->fetch();
        if (!$adj) {
            throw new RuntimeException("Stock adjustment record #{$adjustmentId} not found.");
        }
        // Claim first: guarded pending -> approved before any stock change.
        $claim = db()->prepare("UPDATE wh_stock_adjustments SET status = 'approved', approved_by = ?, approved_at = NOW() WHERE id = ? AND status = 'pending'");
        $claim->execute([$approverId, $adjustmentId]);
        if ($claim->rowCount() !== 1) {
            throw new RuntimeException("This stock adjustment is already {$adj['status']}.");
        }

        $warehouseId = (int) $adj['warehouse_id'];
        $stockItemId = (int) $adj['stock_item_id'];
        $type = $adj['adjustment_type'];
        $quantity = (float) $adj['quantity'];
        $reason = (string)$adj['reason'];

        if ($type === 'decrease') {
            $current = stock_available_for_issue($warehouseId, $stockItemId, true);
            if ($quantity > $current + 0.0001) {
                throw new RuntimeException("Cannot apply decrease of {$quantity} units; current available stock is only {$current}.");
            }
            // Write-off may take expired batches; movement is an adjustment
            // referencing this adjustment, reason in notes.
            $res = store_issue_stock($warehouseId, $stockItemId, $quantity, 'stock_adjustment',
                'wh_stock_adjustments', $adjustmentId, true, 'adjustment', $reason);
            if (!empty($res['batch_ids'])) {
                db()->prepare("UPDATE wh_stock_adjustments SET stock_batch_id = ? WHERE id = ?")
                    ->execute([$res['batch_ids'][0], $adjustmentId]);
            }
        } else {
            $batchId = stock_receive($warehouseId, $stockItemId, $quantity, 'stock_adjustment', null, 'adjustment', 0.0,
                'adjustment', 'wh_stock_adjustments', $adjustmentId, $reason);
            db()->prepare("UPDATE wh_stock_adjustments SET stock_batch_id = ? WHERE id = ?")
                ->execute([$batchId, $adjustmentId]);
        }

        if ($ownsTx && db()->inTransaction()) {
            db()->commit();
        }
        log_activity('warehouse', 'approve', 'wh_stock_adjustments', $adjustmentId, "Stock adjustment #{$adjustmentId} approved by User #{$approverId}. Stock updated ({$type} {$quantity}).");
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

function stock_adjust_reject(int $adjustmentId, int $approverId, string $rejectionReason = ''): void
{
    $ownsTx = false;
    if (!db()->inTransaction()) { db()->beginTransaction(); $ownsTx = true; }
    try {
        $stmt = db()->prepare("SELECT status FROM wh_stock_adjustments WHERE id = ? FOR UPDATE");
        $stmt->execute([$adjustmentId]);
        $adj = $stmt->fetch();
        if (!$adj) {
            throw new RuntimeException("Stock adjustment record #{$adjustmentId} not found.");
        }
        $claim = db()->prepare("UPDATE wh_stock_adjustments SET status = 'rejected', approved_by = ?, approved_at = NOW(), rejection_reason = ? WHERE id = ? AND status = 'pending'");
        $claim->execute([$approverId, trim($rejectionReason), $adjustmentId]);
        if ($claim->rowCount() !== 1) {
            throw new RuntimeException("This stock adjustment is already {$adj['status']}.");
        }
        if ($ownsTx && db()->inTransaction()) db()->commit();
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) db()->rollBack();
        throw $e;
    }
    log_activity('warehouse', 'reject', 'wh_stock_adjustments', $adjustmentId, "Stock adjustment #{$adjustmentId} rejected by User #{$approverId}. Reason: {$rejectionReason}");
}

function stock_adjust(int $warehouseId, int $stockItemId, string $type, float $quantity, string $reason, int $userId): void
{
    $adjId = stock_adjust_request($warehouseId, $stockItemId, $type, $quantity, $reason, $userId);
    stock_adjust_approve($adjId, $userId);
}

// Resolves which physical warehouse holds a given stock item's product class,
// so department/store screens never need a manual "choose warehouse" dropdown.
function resolve_warehouse_for_item(int $stockItemId = 0): int
{
    // Proper multi-store: each item lives in its own physical store.
    //   eggs  -> 'Egg Store' (by name)      fish -> 'Fish Cold Store' (by name)
    //   feed / milk / medicine -> first warehouse of that product_class
    //   anything else (or a missing store) -> warehouse 1
    if ($stockItemId <= 0) return 1;
    $stmt = db()->prepare("SELECT sku, product_class, department_scope FROM wh_stock_items WHERE id = ?");
    $stmt->execute([$stockItemId]);
    $item = $stmt->fetch();
    if (!$item) return 1;
    $sku = strtoupper((string)($item['sku'] ?? ''));
    $class = strtolower((string)($item['product_class'] ?? ''));
    $scope = strtolower((string)($item['department_scope'] ?? ''));

    $byName = function (string $name): int {
        $s = db()->prepare("SELECT id FROM wh_warehouses WHERE name = ? ORDER BY id ASC LIMIT 1");
        $s->execute([$name]);
        return (int)($s->fetchColumn() ?: 0);
    };
    $byClass = function (string $cls): int {
        $s = db()->prepare("SELECT id FROM wh_warehouses WHERE product_class = ? ORDER BY id ASC LIMIT 1");
        $s->execute([$cls]);
        return (int)($s->fetchColumn() ?: 0);
    };

    $id = 0;
    if ($sku === 'EGG-TABLE-01' || $class === 'eggs') {
        $id = $byName('Egg Store') ?: $byClass('eggs');
    } elseif ($class === 'feed' || str_starts_with($sku, 'FEED-') || str_starts_with($sku, 'RAW-')) {
        // Feed class wins over a fish department scope (FEED-FISH-01 is feed).
        $id = $byClass('feed');
    } elseif ($class === 'milk' || $sku === 'MILK-RAW') {
        $id = $byClass('milk');
    } elseif ($class === 'medicine') {
        $id = $byClass('medicine');
    } elseif (str_starts_with($sku, 'FISH-') || $class === 'fish' || $scope === 'fish') {
        $id = $byName('Fish Cold Store') ?: $byClass('fish');
    }
    return $id > 0 ? $id : 1;
}

function role_id_by_name(string $roleName): ?int
{
    static $cache = [];
    if (!array_key_exists($roleName, $cache)) {
        $stmt = db()->prepare("SELECT id FROM roles WHERE name = ?");
        $stmt->execute([$roleName]);
        $id = $stmt->fetchColumn();
        $cache[$roleName] = $id !== false ? (int) $id : null;
    }
    return $cache[$roleName];
}

// Saves a cropped ID photo (sent from the browser as a base64 PNG data URL)
// to disk and records the path on the employee. Old photo file is removed.
// Links (or unlinks) an existing login account to an employee record, so
// that employee can use the Self-Service portal. Without this, Self-Service
// had no way to ever work for anyone — "Contact HR" pointed nowhere.
function employee_link_user(int $employeeId, ?int $userId): void
{
    if ($userId) {
        $roleStmt = db()->prepare("SELECT r.name FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?");
        $roleStmt->execute([$userId]);
        if ($roleStmt->fetchColumn() === 'super_admin') {
            throw new RuntimeException('Super Admin accounts cannot be linked to an employee record.');
        }
        $alreadyLinked = db()->prepare("SELECT id, full_name FROM employees WHERE user_id = ? AND id != ?");
        $alreadyLinked->execute([$userId, $employeeId]);
        $conflict = $alreadyLinked->fetch();
        if ($conflict) {
            throw new RuntimeException("That login is already linked to {$conflict['full_name']}.");
        }
    }
    db()->prepare("UPDATE employees SET user_id = ? WHERE id = ?")->execute([$userId ?: null, $employeeId]);
    log_activity('employee', 'update', 'employees', $employeeId, $userId ? "Linked to login account #{$userId}" : 'Login account unlinked');
}

function employee_photo_exists(?string $photoPath): bool
{
    if (empty($photoPath)) {
        return false;
    }
    $cleanPath = preg_replace('#^/?aleltu-eifms/#', '', $photoPath);
    $diskPath = dirname(__DIR__) . '/' . ltrim($cleanPath, '/');
    return is_file($diskPath);
}

function employee_save_photo(int $employeeId, string $base64DataUrl): string
{
    if (!preg_match('/^data:image\/([a-zA-Z0-9]+);base64,(.+)$/', $base64DataUrl, $m)) {
        throw new InvalidArgumentException('Expected a valid image data URL.');
    }
    $bytes = base64_decode($m[2], true);
    if ($bytes === false || strlen($bytes) < 20) {
        throw new InvalidArgumentException('Could not decode image data.');
    }
    if (strlen($bytes) > 5 * 1024 * 1024) {
        throw new InvalidArgumentException('Image is too large (max 5MB).');
    }

    $old = db()->query("SELECT photo_path FROM employees WHERE id = " . (int) $employeeId)->fetchColumn();

    $dir = dirname(__DIR__) . '/assets/uploads/employee_photos';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $filename = 'emp_' . $employeeId . '_' . time() . '_' . bin2hex(random_bytes(3)) . '.png';
    file_put_contents($dir . '/' . $filename, $bytes);

    if ($old) {
        $cleanOld = preg_replace('#^/?aleltu-eifms/#', '', $old);
        $oldFile = dirname(__DIR__) . '/' . ltrim($cleanOld, '/');
        if (is_file($oldFile) && realpath($oldFile) !== realpath($dir . '/' . $filename)) {
            @unlink($oldFile);
        }
    }

    $relPath = BASE_URL . '/assets/uploads/employee_photos/' . $filename;
    db()->prepare("UPDATE employees SET photo_path = ? WHERE id = ?")->execute([$relPath, $employeeId]);
    log_activity('employee', 'update', 'employees', $employeeId, 'ID photo updated');
    return $relPath;
}

function employee_save_photo_file(int $employeeId, array $file): string
{
    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('File upload failed with error code: ' . $file['error']);
    }
    if ($file['size'] > 5 * 1024 * 1024) {
        throw new InvalidArgumentException('Image is too large (max 5MB).');
    }

    $imageInfo = @getimagesize($file['tmp_name']);
    if (!$imageInfo) {
        throw new InvalidArgumentException('Uploaded file is not a valid image.');
    }

    $mime = $imageInfo['mime'];
    $srcImg = null;
    switch ($mime) {
        case 'image/jpeg':
            $srcImg = @imagecreatefromjpeg($file['tmp_name']);
            break;
        case 'image/png':
            $srcImg = @imagecreatefrompng($file['tmp_name']);
            break;
        case 'image/webp':
            $srcImg = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($file['tmp_name']) : null;
            break;
        case 'image/gif':
            $srcImg = @imagecreatefromgif($file['tmp_name']);
            break;
        default:
            throw new InvalidArgumentException('Unsupported image format (' . $mime . '). Please upload JPG, PNG, or WEBP.');
    }

    if (!$srcImg) {
        throw new InvalidArgumentException('Could not process the uploaded image.');
    }

    $origW = imagesx($srcImg);
    $origH = imagesy($srcImg);
    $targetSize = 400;

    // Center crop to square
    $minDim = min($origW, $origH);
    $cropX = (int)(($origW - $minDim) / 2);
    $cropY = (int)(($origH - $minDim) / 2);

    $destImg = imagecreatetruecolor($targetSize, $targetSize);
    imagealphablending($destImg, false);
    imagesavealpha($destImg, true);

    imagecopyresampled($destImg, $srcImg, 0, 0, $cropX, $cropY, $targetSize, $targetSize, $minDim, $minDim);

    $old = db()->query("SELECT photo_path FROM employees WHERE id = " . (int) $employeeId)->fetchColumn();

    $dir = dirname(__DIR__) . '/assets/uploads/employee_photos';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $filename = 'emp_' . $employeeId . '_' . time() . '_' . bin2hex(random_bytes(3)) . '.png';
    $targetPath = $dir . '/' . $filename;

    imagepng($destImg, $targetPath, 8);
    imagedestroy($destImg);
    imagedestroy($srcImg);

    if ($old) {
        $cleanOld = preg_replace('#^/?aleltu-eifms/#', '', $old);
        $oldFile = dirname(__DIR__) . '/' . ltrim($cleanOld, '/');
        if (is_file($oldFile) && realpath($oldFile) !== realpath($targetPath)) {
            @unlink($oldFile);
        }
    }

    $relPath = BASE_URL . '/assets/uploads/employee_photos/' . $filename;
    db()->prepare("UPDATE employees SET photo_path = ? WHERE id = ?")->execute([$relPath, $employeeId]);
    log_activity('employee', 'update', 'employees', $employeeId, 'ID photo uploaded from file');
    return $relPath;
}

// Payroll Payment Recording with automatic bank account balance sync and department unit tagging
function payroll_record_payment(int $payslipId, float $amount, string $paymentMethod, ?string $notes, int $recordedBy, ?int $bankAccountId = null): void
{
    if ($amount <= 0) {
        throw new InvalidArgumentException('Payment amount must be greater than zero.');
    }

    $ownsTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $ownsTx = true;
    }
    try {
        $pStmt = db()->prepare("
            SELECT p.*, r.status AS run_status, e.full_name, e.employee_number, e.department_id 
            FROM fin_payslips p
            JOIN fin_payroll_runs r ON r.id = p.payroll_run_id
            JOIN employees e ON e.id = p.employee_id
            WHERE p.id = ? FOR UPDATE
        ");
        $pStmt->execute([$payslipId]);
        $payslip = $pStmt->fetch();
        if (!$payslip) {
            throw new RuntimeException("Payslip not found.");
        }
        if (($payslip['run_status'] ?? '') !== 'finalized') {
            throw new RuntimeException('Cannot record salary payment for an unfinalized draft payroll run.');
        }

        $remainingBefore = max(0.0, round((float)$payslip['net_pay'] - (float)$payslip['total_paid'], 2));
        if ($remainingBefore <= 0.01) {
            throw new RuntimeException('This payslip is already fully paid.');
        }
        if ($amount > ($remainingBefore + 0.01)) {
            throw new InvalidArgumentException("Payment amount ({$amount} ETB) exceeds remaining salary balance ({$remainingBefore} ETB).");
        }

        $methodTag = 'cash';
        if ($bankAccountId > 0) {
            $accStmt = db()->prepare("SELECT account_type FROM fin_bank_accounts WHERE id = ?");
            $accStmt->execute([(int)$bankAccountId]);
            $acc = $accStmt->fetch();
            if ($acc) {
                $methodTag = match($acc['account_type']) { 'bank' => 'bank', 'mobile' => 'telebirr', default => 'cash' };
            }
        } else {
            $methodTag = match(strtolower($paymentMethod)) {
                'bank transfer', 'bank', 'oromia bank', 'cbe' => 'bank',
                'telebirr' => 'telebirr',
                default => 'cash'
            };
            $accIdStmt = db()->prepare("SELECT id FROM fin_bank_accounts WHERE account_type = ? ORDER BY id ASC LIMIT 1");
            $accIdStmt->execute([$methodTag]);
            $accId = $accIdStmt->fetchColumn();
            if ($accId) $bankAccountId = (int)$accId;
        }

        $empName = "{$payslip['full_name']} ({$payslip['employee_number']})";
        $unitTag = match((int)($payslip['department_id'] ?? 0)) {
            1 => 'dairy',
            2 => 'poultry',
            3 => 'fish',
            4 => 'feed_production',
            default => 'general_overhead'
        };

        $stmt = db()->prepare("INSERT INTO fin_payroll_payments (payslip_id, amount_paid, payment_date, payment_method, notes, recorded_by) VALUES (?, ?, CURDATE(), ?, ?, ?)");
        $stmt->execute([$payslipId, $amount, $paymentMethod, $notes ?: null, $recordedBy]);

        // Update total paid and remaining balance on payslip
        $newTotalPaid = round((float)$payslip['total_paid'] + $amount, 2);
        $newRemaining = max(0.0, round((float)$payslip['net_pay'] - $newTotalPaid, 2));
        db()->prepare("UPDATE fin_payslips SET total_paid = ?, remaining_balance = ? WHERE id = ?")
            ->execute([$newTotalPaid, $newRemaining, $payslipId]);

        // Record outflow transaction and sync bank account current_balance
        $desc = "Salary payment for {$empName}" . ($notes ? " ({$notes})" : "");
        finance_record_transaction(
            'outflow',
            $amount,
            $unitTag,
            'payroll_expense',
            date('Y-m-d'),
            $desc,
            'fin_payslips',
            $payslipId,
            (int)$payslip['employee_id'],
            $methodTag,
            $bankAccountId
        );

        if ($ownsTx && db()->inTransaction()) {
            db()->commit();
        }
        log_activity('finance', 'create', 'fin_payroll_payments', $payslipId, "Recorded payroll payment of {$amount} ETB for {$empName}");
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

function payroll_remittance_due(int $runId): array
{
    $row = db()->prepare("SELECT COALESCE(SUM(pension_employee),0) pe, COALESCE(SUM(COALESCE(pension_employer, base_salary*0.11)),0) pr, COALESCE(SUM(tax_amount),0) tax FROM fin_payslips WHERE payroll_run_id=?");
    $row->execute([$runId]); $r = $row->fetch() ?: [];
    $paid = ['pension'=>0.0,'tax'=>0.0];
    try {
        $q = db()->prepare("SELECT remittance_type, COALESCE(SUM(amount),0) t FROM fin_payroll_remittances WHERE payroll_run_id=? GROUP BY remittance_type");
        $q->execute([$runId]);
        foreach ($q->fetchAll() as $x) $paid[$x['remittance_type']] = (float)$x['t'];
    } catch (Throwable $e) {}
    $pensionDue = round((float)($r['pe']??0) + (float)($r['pr']??0), 2);
    $taxDue = round((float)($r['tax']??0), 2);
    return ['pension_due'=>$pensionDue,'pension_paid'=>$paid['pension'],'pension_remaining'=>max(0.0,round($pensionDue-$paid['pension'],2)),
            'tax_due'=>$taxDue,'tax_paid'=>$paid['tax'],'tax_remaining'=>max(0.0,round($taxDue-$paid['tax'],2))];
}

function payroll_record_remittance(int $runId, string $type, float $amount, ?int $bankAccountId, ?string $notes, int $recordedBy): void
{
    if (!in_array($type, ['pension','tax'], true)) throw new InvalidArgumentException('Invalid remittance type.');
    $amount = round($amount, 2);
    if ($amount <= 0) throw new InvalidArgumentException('Amount must be greater than zero.');
    $ownsTx = false;
    if (!db()->inTransaction()) { db()->beginTransaction(); $ownsTx = true; }
    try {
        $run = db()->prepare("SELECT status FROM fin_payroll_runs WHERE id=? FOR UPDATE");
        $run->execute([$runId]); $run = $run->fetch();
        if (!$run) throw new RuntimeException('Payroll run not found.');
        if (($run['status'] ?? '') !== 'finalized') throw new RuntimeException('Finalize payroll before remitting pension/tax.');
        $due = payroll_remittance_due($runId);
        $remaining = $due[$type . '_remaining'];
        if ($amount > $remaining + 0.01) throw new InvalidArgumentException("Amount exceeds remaining {$type} due ({$remaining} ETB).");
        $method = 'cash';
        if ($bankAccountId) {
            $a = db()->prepare("SELECT account_type FROM fin_bank_accounts WHERE id=?");
            $a->execute([$bankAccountId]); $acc = $a->fetch();
            if (!$acc) throw new RuntimeException('Account not found.');
            $method = match($acc['account_type']) { 'bank'=>'bank','mobile'=>'telebirr',default=>'cash' };
        }
        db()->prepare("INSERT INTO fin_payroll_remittances (payroll_run_id, remittance_type, amount, bank_account_id, payment_date, notes, recorded_by) VALUES (?,?,?,?,CURDATE(),?,?)")
            ->execute([$runId,$type,$amount,$bankAccountId ?: null,$notes ?: null,$recordedBy]);
        // Cash out once. NOT a new P&L expense: gross+employer pension already expensed at finalize.
        finance_record_transaction('outflow',$amount,'general_overhead',$type.'_remittance',date('Y-m-d'),
            ucfirst($type)." remittance payroll run #{$runId}".($notes?" ({$notes})":''),'fin_payroll_runs',$runId,null,$method,$bankAccountId);
        if ($ownsTx && db()->inTransaction()) db()->commit();
        log_activity('finance','create','fin_payroll_remittances',$runId,"{$type} remittance {$amount} ETB run #{$runId}");
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) db()->rollBack();
        throw $e;
    }
}

/**
 * Cheque Management Functions (Issued & Received Cheques)
 */
function cheque_create(array $d): int
{
    $type = $d['cheque_type'] ?? 'issued';
    $num = trim($d['cheque_number'] ?? '');
    $bankName = trim($d['bank_name'] ?? '');
    $bankAccId = !empty($d['bank_account_id']) ? (int)$d['bank_account_id'] : null;
    $person = trim($d['payee_or_drawer'] ?? '');
    $amount = (float)($d['amount'] ?? 0);
    $issueDate = !empty($d['issue_date']) ? $d['issue_date'] : date('Y-m-d');
    $dueDate = !empty($d['due_date']) ? $d['due_date'] : date('Y-m-d');
    $notes = trim($d['notes'] ?? '');
    $module = trim($d['related_module'] ?? 'finance');
    $userId = (int)($d['recorded_by'] ?? ((function_exists('current_user') && current_user()) ? (function_exists('current_user') && current_user() ? (int)current_user()['id'] : 1) : 1));

    if (!in_array($type, ['issued', 'received'], true) || empty($num) || empty($bankName) || empty($person) || $amount <= 0) {
        throw new InvalidArgumentException(current_locale() === 'am' ? 'እባክዎ የቼክ ቁጥር፣ ባንክ፣ ስም እና ትክክለኛ የብር መጠን ያስገቡ።' : 'Please fill all required cheque fields correctly.');
    }
    $amount = round($amount, 2);
    // Same cheque recorded twice = double money on clear. Block an active
    // duplicate (same type/number/bank/amount still pending or cleared).
    $dup = db()->prepare("SELECT id FROM fin_cheques WHERE cheque_type = ? AND cheque_number = ? AND bank_name = ? AND amount = ? AND status IN ('pending','cleared') LIMIT 1");
    $dup->execute([$type, $num, $bankName, $amount]);
    if ($dup->fetchColumn()) {
        throw new RuntimeException("ቼክ #{$num} ቀድሞ ተመዝግቧል፤ ሁለት ጊዜ መዝገብ ገንዘብ ሁለት ጊዜ ይቆጥራል። (Cheque #{$num} already recorded; recording it again would double-count money.)");
    }
    $linkedTable = trim($d['linked_source_table'] ?? '') ?: null;
    $linkedId = !empty($d['linked_source_id']) ? (int)$d['linked_source_id'] : null;
    $linkedTxId = !empty($d['transaction_id']) ? (int)$d['transaction_id'] : null;
    if ($linkedTable && db_column_exists('fin_cheques', 'linked_source_table')) {
        db()->prepare(
            "INSERT INTO fin_cheques
             (cheque_type, cheque_number, bank_name, bank_account_id, payee_or_drawer, amount, issue_date, due_date, status, related_module, notes, recorded_by, linked_source_table, linked_source_id, transaction_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?, ?, ?, ?, ?)"
        )->execute([$type, $num, $bankName, $bankAccId, $person, $amount, $issueDate, $dueDate, $module, $notes ?: null, $userId, $linkedTable, $linkedId, $linkedTxId]);
    } else {
        if ($linkedTable) throw new RuntimeException('Run sql/032 before cheque-linked payments.');
        db()->prepare(
            "INSERT INTO fin_cheques
             (cheque_type, cheque_number, bank_name, bank_account_id, payee_or_drawer, amount, issue_date, due_date, status, related_module, notes, recorded_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?, ?)"
        )->execute([$type, $num, $bankName, $bankAccId, $person, $amount, $issueDate, $dueDate, $module, $notes ?: null, $userId]);
    }
    $chequeId = (int)db()->lastInsertId();

    log_activity('finance', 'create', 'fin_cheques', $chequeId, "Recorded {$type} cheque #{$num} of {$amount} ETB for {$person}");
    return $chequeId;
}

// A cheque is "linked" when its money was already booked once by the
// PO payment / expense approval / dispatch sale payment that created it.
// Clearing a linked cheque is memo-only: NO second deduct/inflow.
function cheque_is_linked(array $ch): bool
{
    return !empty($ch['linked_source_table']) && !empty($ch['linked_source_id']);
}
function cheque_create_linked(string $type, string $number, ?int $bankAccountId, string $person, float $amount,
                              string $sourceTable, int $sourceId, int $txId, string $module, string $notes): int
{
    $bankName = 'Bank';
    if ($bankAccountId) {
        $q = db()->prepare("SELECT bank_name, account_type FROM fin_bank_accounts WHERE id = ?");
        $q->execute([$bankAccountId]); $acc = $q->fetch();
        if (!$acc || $acc['account_type'] !== 'bank') {
            throw new InvalidArgumentException('ቼክ ከባንክ አካውንት ብቻ ይወጣል/ይገባል። (Cheque needs a bank account.)');
        }
        $bankName = $acc['bank_name'] ?: 'Bank';
    }
    return cheque_create([
        'cheque_type' => $type, 'cheque_number' => $number, 'bank_name' => $bankName,
        'bank_account_id' => $bankAccountId, 'payee_or_drawer' => $person, 'amount' => $amount,
        'related_module' => $module, 'notes' => $notes . ' (money booked once; clearing is memo-only)',
        'linked_source_table' => $sourceTable, 'linked_source_id' => $sourceId, 'transaction_id' => $txId,
    ]);
}
// Reverse the ONE booking behind a linked cheque (bounce/cancel) and
// reopen what it had paid. Called at most once: status guard in callers.
function cheque_reverse_linked_booking(array $ch, string $reason, string $category): void
{
    $isIncoming = (($ch['cheque_type'] ?? '') === 'received');
    $bankId = (int)($ch['cleared_bank_account_id'] ?: $ch['bank_account_id']);
    finance_record_transaction(
        $isIncoming ? 'outflow' : 'inflow', (float)$ch['amount'], 'general_overhead', $category,
        date('Y-m-d'), "Reversal cheque #{$ch['cheque_number']}: {$reason}",
        'fin_cheques', (int)$ch['id'], null, 'check', $bankId > 0 ? $bankId : null
    );
    $src = $ch['linked_source_table']; $srcId = (int)$ch['linked_source_id']; $amt = (float)$ch['amount'];
    if ($src === 'fin_purchase_orders') {
        $q = db()->prepare("SELECT total_amount, amount_paid FROM fin_purchase_orders WHERE id = ? FOR UPDATE");
        $q->execute([$srcId]); $po = $q->fetch();
        if ($po) {
            $newPaid = round(max(0.0, (float)$po['amount_paid'] - $amt), 2);
            $st = $newPaid <= 0.01 ? 'unpaid' : ($newPaid >= (float)$po['total_amount'] - 0.01 ? 'paid' : 'partial');
            db()->prepare("UPDATE fin_purchase_orders SET amount_paid = ?, payment_status = ? WHERE id = ?")->execute([$newPaid, $st, $srcId]);
        }
    } elseif ($src === 'fin_expenses') {
        // Cheque never paid the expense: back to pending for re-approval.
        db()->prepare("UPDATE fin_expenses SET status = 'pending', approved_by = NULL WHERE id = ? AND status = 'approved'")->execute([$srcId]);
    } elseif ($src === 'dist_dispatches') {
        $q = db()->prepare("SELECT total_price, amount_paid FROM dist_dispatches WHERE id = ? FOR UPDATE");
        $q->execute([$srcId]); $d = $q->fetch();
        if ($d) {
            $newPaid = round(max(0.0, (float)$d['amount_paid'] - $amt), 2);
            $st = $newPaid <= 0.01 ? 'unpaid' : ($newPaid >= (float)$d['total_price'] - 0.01 ? 'paid' : 'partial');
            db()->prepare("UPDATE dist_dispatches SET amount_paid = ?, payment_status = ? WHERE id = ?")->execute([$newPaid, $st, $srcId]);
        }
    } elseif ($src === 'fin_contract_payments') {
        try { db()->prepare("UPDATE fin_contract_payments SET status = 'reversed' WHERE id = ?")->execute([$srcId]); } catch (Throwable $e) {}
    }
}

function cheque_clear(int $chequeId, int $bankAccountId, string $clearDate, ?string $notes = null): void
{
    $ownsTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $ownsTx = true;
    }

    try {
        $stmt = db()->prepare("SELECT * FROM fin_cheques WHERE id = ? FOR UPDATE");
        $stmt->execute([$chequeId]);
        $ch = $stmt->fetch();
        if (!$ch) {
            throw new RuntimeException("Cheque not found.");
        }
        if (!in_array($ch['status'], ['pending', 'issued'], true)) {
            throw new RuntimeException("Cheque cannot be cleared: current status is '{$ch['status']}'.");
        }

        $bank = db()->prepare("SELECT * FROM fin_bank_accounts WHERE id = ?");
        $bank->execute([$bankAccountId]);
        $b = $bank->fetch();
        if (!$b) {
            throw new RuntimeException("Bank account not found.");
        }
        if (($b['account_type'] ?? '') !== 'bank') {
            throw new InvalidArgumentException('ቼክ ወደ ባንክ አካውንት ብቻ ይጸድቃል፤ ካዝና/Telebirr አይቻልም። (Cheque clears into a bank account only.)');
        }
        if (cheque_is_linked($ch)) {
            // SINGLE BOOKING: money already moved when the linked PO /
            // expense / sale payment was recorded. Clearing only marks
            // the cheque cleared -- no transaction, no balance change.
            db()->prepare(
                "UPDATE fin_cheques SET status = 'cleared', cleared_date = ?, cleared_bank_account_id = ?,
                 notes = CONCAT(IFNULL(notes,''), IF(notes IS NULL OR notes='', '', ' | '), ?)
                 WHERE id = ?"
            )->execute([$clearDate, $bankAccountId, 'Cleared (memo-only, money booked once at payment)' . ($notes ? ": {$notes}" : ''), $chequeId]);
            if ($ownsTx && db()->inTransaction()) db()->commit();
            log_activity('finance', 'update', 'fin_cheques', $chequeId, "Linked cheque #{$ch['cheque_number']} cleared memo-only (no second booking)");
            return;
        }

        $type = $ch['cheque_type'] ?? $ch['direction'] ?? $ch['type'] ?? 'issued';
        $isIncoming = in_array(strtolower($type), ['received', 'incoming', 'inflow'], true);
        $direction = $isIncoming ? 'inflow' : 'outflow';
        $category = $isIncoming ? 'cheque_deposit' : 'cheque_payment';
        $desc = $isIncoming
            ? "Cheque deposit #{$ch['cheque_number']} from {$ch['payee_or_drawer']}"
            : "Cheque disbursement #{$ch['cheque_number']} to {$ch['payee_or_drawer']}";
        if ($notes) {
            $desc .= " ({$notes})";
        }

        $txId = finance_record_transaction(
            $direction,
            (float)$ch['amount'],
            'general_overhead',
            $category,
            $clearDate,
            $desc,
            'fin_cheques',
            $chequeId,
            null,
            'check',
            $bankAccountId
        );

        db()->prepare(
            "UPDATE fin_cheques 
             SET status = 'cleared', cleared_date = ?, cleared_bank_account_id = ?, transaction_id = ?, notes = CONCAT(IFNULL(notes,''), IF(notes IS NULL OR notes='', '', ' | '), ?)
             WHERE id = ?"
        )->execute([$clearDate, $bankAccountId, $txId, $notes ? "Cleared: " . $notes : "Cleared", $chequeId]);

        if ($ownsTx && db()->inTransaction()) {
            db()->commit();
        }
        log_activity('finance', 'update', 'fin_cheques', $chequeId, "Cheque #{$ch['cheque_number']} marked as cleared in {$b['bank_name']}");
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

function cheque_bounce(int $chequeId, string $reason): void
{
    $ownsTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $ownsTx = true;
    }

    try {
        $stmt = db()->prepare("SELECT * FROM fin_cheques WHERE id = ? FOR UPDATE");
        $stmt->execute([$chequeId]);
        $ch = $stmt->fetch();
        if (!$ch) {
            throw new RuntimeException("Cheque not found.");
        }
        if (!in_array($ch['status'], ['pending', 'cleared'], true)) {
            throw new RuntimeException("Cheque cannot be bounced: current status is '{$ch['status']}'.");
        }
        if (cheque_is_linked($ch)) {
            // Money was booked at payment time, so bounce reverses it
            // (even if never cleared) and reopens PO/expense/dispatch.
            cheque_reverse_linked_booking($ch, $reason, 'cheque_bounce_reversal');
        } elseif ($ch['status'] === 'cleared') {
            $type = $ch['cheque_type'] ?? $ch['direction'] ?? $ch['type'] ?? 'issued';
            $isIncoming = in_array(strtolower($type), ['received', 'incoming', 'inflow'], true);
            $revDirection = $isIncoming ? 'outflow' : 'inflow';
            $revCategory = 'cheque_bounce_reversal';
            $revDesc = "Reversal for bounced cheque #{$ch['cheque_number']}: {$reason}";
            $bankId = (int)($ch['cleared_bank_account_id'] ?: $ch['bank_account_id']);

            finance_record_transaction(
                $revDirection,
                (float)$ch['amount'],
                'general_overhead',
                $revCategory,
                date('Y-m-d'),
                $revDesc,
                'fin_cheques',
                $chequeId,
                null,
                'check',
                $bankId > 0 ? $bankId : null
            );
        }

        db()->prepare("UPDATE fin_cheques SET status = 'bounced', notes = CONCAT(IFNULL(notes,''), IF(notes IS NULL OR notes='', '', ' | '), ?) WHERE id = ?")
            ->execute(["Bounced: " . $reason, $chequeId]);

        if ($ownsTx && db()->inTransaction()) {
            db()->commit();
        }
        log_activity('finance', 'update', 'fin_cheques', $chequeId, "Cheque #{$ch['cheque_number']} marked as bounced: {$reason}");
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

function cheque_cancel(int $chequeId, string $reason): void
{
    $ownsTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $ownsTx = true;
    }

    try {
        $stmt = db()->prepare("SELECT * FROM fin_cheques WHERE id = ? FOR UPDATE");
        $stmt->execute([$chequeId]);
        $ch = $stmt->fetch();
        if (!$ch) {
            throw new RuntimeException("Cheque not found.");
        }
        if (!in_array($ch['status'], ['pending', 'cleared'], true)) {
            throw new RuntimeException("Cheque cannot be cancelled: current status is '{$ch['status']}'.");
        }
        if (cheque_is_linked($ch)) {
            cheque_reverse_linked_booking($ch, $reason, 'cheque_cancellation_reversal');
        } elseif ($ch['status'] === 'cleared') {
            $type = $ch['cheque_type'] ?? $ch['direction'] ?? $ch['type'] ?? 'issued';
            $isIncoming = in_array(strtolower($type), ['received', 'incoming', 'inflow'], true);
            $revDirection = $isIncoming ? 'outflow' : 'inflow';
            $revCategory = 'cheque_cancellation_reversal';
            $revDesc = "Reversal for cancelled cheque #{$ch['cheque_number']}: {$reason}";
            $bankId = (int)($ch['cleared_bank_account_id'] ?: $ch['bank_account_id']);

            finance_record_transaction(
                $revDirection,
                (float)$ch['amount'],
                'general_overhead',
                $revCategory,
                date('Y-m-d'),
                $revDesc,
                'fin_cheques',
                $chequeId,
                null,
                'check',
                $bankId > 0 ? $bankId : null
            );
        }

        db()->prepare("UPDATE fin_cheques SET status = 'cancelled', notes = CONCAT(IFNULL(notes,''), IF(notes IS NULL OR notes='', '', ' | '), ?) WHERE id = ?")
            ->execute(["Cancelled: " . $reason, $chequeId]);

        if ($ownsTx && db()->inTransaction()) {
            db()->commit();
        }
        log_activity('finance', 'update', 'fin_cheques', $chequeId, "Cheque #{$ch['cheque_number']} marked as cancelled: {$reason}");
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}

// Granular RBAC Permissions Check
function has_permission(string $module, string $actionCode): bool
{
    $user = current_user();
    if (!$user) return false;

    // Super admin bypasses all permission checks
    $role = $user['role'] ?? $user['role_name'] ?? '';
    if ($role === 'super_admin') return true;

    // General manager gets all non-admin permissions
    if ($role === 'general_manager' && $module !== 'admin') return true;

    $roleId = (int)($user['role_id'] ?? 0);
    if ($roleId === 0) return false;

    $stmt = db()->prepare(
        "SELECT COUNT(*) FROM role_permissions rp
         JOIN permissions p ON p.id = rp.permission_id
         WHERE rp.role_id = ? AND p.module = ? AND p.action_code = ?"
    );
    $stmt->execute([$roleId, $module, $actionCode]);
    return ((int) $stmt->fetchColumn()) > 0;
}

function require_permission(string $module, string $actionCode): void
{
    if (!has_permission($module, $actionCode)) {
        // JSON response for API calls
        if (!empty($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json')) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Forbidden', 'detail' => "{$module}.{$actionCode} permission required"]);
            exit;
        }
        flash("Access denied: you need {$module}.{$actionCode} permission.", 'error');
        header('Location: ' . BASE_URL . '/index.php');
        exit;
    }
}

/* ===================== LOGIN LOCKOUT ===================== */
// Brute-force protection (audit 2026-11-15, Batch 2): 5 failed password
// attempts lock an account for 15 minutes, on the web login AND the API
// login. Columns live in users (migration 014 + schema.sql):
// failed_login_attempts, locked_until.

function login_is_locked(array $user): bool
{
    $lockedUntil = $user['locked_until'] ?? null;
    if (empty($lockedUntil)) return false;
    if (strtotime((string)$lockedUntil) > time()) return true;
    // Lock expired: clear it so the next attempt starts fresh.
    login_reset_failed_attempts((int)$user['id']);
    return false;
}

function login_record_failed_attempt(int $userId): void
{
    try {
        db()->prepare("UPDATE users SET failed_login_attempts = failed_login_attempts + 1 WHERE id = ?")->execute([$userId]);
        $attempts = (int)db()->query("SELECT failed_login_attempts FROM users WHERE id = " . $userId)->fetchColumn();
        if ($attempts >= 5) {
            db()->prepare("UPDATE users SET failed_login_attempts = 0, locked_until = DATE_ADD(NOW(), INTERVAL 15 MINUTE) WHERE id = ?")->execute([$userId]);
        }
    } catch (Throwable) {
        // Never block a login over lockout bookkeeping failing.
    }
}

function login_reset_failed_attempts(int $userId): void
{
    try {
        db()->prepare("UPDATE users SET failed_login_attempts = 0, locked_until = NULL WHERE id = ?")->execute([$userId]);
    } catch (Throwable) {
    }
}

/* ===================== API HELPERS ===================== */

/**
 * CORS for the API (audit 2026-11-15, Batch 2): the API used to answer
 * Access-Control-Allow-Origin: * on every response. It now echoes the
 * request Origin ONLY when it is listed in the `api_allowed_origins`
 * setting (comma-separated origins). Default (empty setting): same-origin
 * only — no ACAO header is sent, so browsers block cross-origin calls.
 * Safe for every caller that exists today: the web UI uses same-origin
 * session auth, the only documented future client is a native Flutter
 * app (CORS does not apply to native apps), and no in-repo code calls
 * the API cross-origin. A future Flutter-web deployment must add its
 * origin to the setting.
 */
function api_cors_headers(): void
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin === '') return;
    try {
        $allowed = array_filter(array_map('trim', explode(',', (string)(setting_get('api_allowed_origins') ?? ''))));
    } catch (Throwable) {
        $allowed = [];
    }
    if (in_array($origin, $allowed, true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
    }
}

function api_json(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    api_cors_headers();
    header('Access-Control-Allow-Headers: Authorization, Content-Type');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

function api_error(string $message, int $status = 400): never
{
    api_json(['error' => $message, 'status' => $status], $status);
}

function api_require_auth(): array
{
    // Bearer token auth: token stored in users.api_token
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+(\S+)$/i', $auth, $m)) {
        // Fallback: session auth (for same-origin requests)
        if (session_status() === PHP_SESSION_NONE) session_start();
        require_once __DIR__ . '/auth.php';
        $user = current_user();
        if (!$user) api_error('Unauthorized — provide Bearer token or session', 401);
        return $user;
    }
    $token = $m[1];
    $stmt = db()->prepare("SELECT u.*, r.name AS role, r.name AS role_name FROM users u JOIN roles r ON r.id = u.role_id WHERE u.api_token = ? AND u.is_active = 1 AND (u.api_token_expires_at IS NULL OR u.api_token_expires_at > NOW())");
    $stmt->execute([$token]);
    $user = $stmt->fetch();
    if (!$user) api_error('Invalid or expired token', 401);
    require_once __DIR__ . '/auth.php';
    if (function_exists('employee_login_blocked') && employee_login_blocked((int)$user['id'])) {
        api_error('Account is not permitted to access the API', 403);
    }
    // Make Bearer callers visible to has_permission(), which reads the
    // session user: store a sanitised copy of the token user in the
    // session (same fields attempt_login() stores). The token itself,
    // the password hash and the 2FA secret never enter the session.
    if (session_status() === PHP_SESSION_NONE) session_start();
    unset($user['password'], $user['api_token'], $user['api_token_expires_at'], $user['two_factor_secret']);
    $_SESSION['user'] = $user;
    return $user;
}

// ─── Notify a whole role group ─────────────────────────────────────────────
/**
 * Send a notification to every user with a given role slug.
 * Looks up role_id from the roles table, then inserts one targeted notification row.
 */
function notify_role(string $roleSlug, string $title, string $message, string $url = ''): void
{
    try {
        $role = db()->prepare("SELECT id FROM roles WHERE name = ?");
        $role->execute([$roleSlug]);
        $row = $role->fetch();
        if (!$row) return; // role doesn't exist, silently skip
        $roleId = (int)$row['id'];
        $stmt = db()->prepare(
            "INSERT INTO notifications (module, priority, message, link_url, target_role_id)
             VALUES ('system', 'medium', ?, ?, ?)"
        );
        $msg = trim("$title: $message");
        $stmt->execute([$msg, $url, $roleId]);
    } catch (Throwable) {
        // Never crash the main action over a notification failure
    }
}

// ─── Audit Log ─────────────────────────────────────────────────────────────
/**
 * Record an audit trail entry.
 * Table: audit_log (id, user_id, module, action, record_table, record_id, details, ip_address, created_at)
 * If the table doesn't exist yet, silently skips — never crashes the caller.
 */
function log_activity(string $module, string $action, string $tableName, int $recordId = 0, string $details = '', ?int $actorId = null): void
{
    try {
        $cu = (function_exists('current_user') ? current_user() : null);
        $userId = $actorId ?? (int)($cu['id'] ?? $_SESSION['user_id'] ?? 0);
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';
        $stmt = db()->prepare(
            "INSERT INTO audit_log (user_id, module, action, record_table, record_id, details, ip_address, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW())"
        );
        $stmt->execute([$userId ?: null, $module, $action, $tableName, $recordId, $details, $ip]);
    } catch (Throwable $e) {
        // Table may not exist or session may not be active — never crash the caller,
        // but do not swallow the failure silently either.
        error_log('log_activity failed (' . $module . '/' . $action . '): ' . $e->getMessage());
    }
}

/* ===================== PRODUCTION ROOM ===================== */
function production_location_warehouse(string $type = 'production'): int
{
    $stmt = db()->prepare("SELECT warehouse_id FROM pr_locations WHERE location_type = ? AND is_active = 1 LIMIT 1");
    $stmt->execute([$type]);
    $id = (int)$stmt->fetchColumn();
    if (!$id) throw new RuntimeException('Production Room locations have not been configured. Run migration 018_production_room.sql first.');
    return $id;
}

function production_audit(string $entityType, int $entityId, string $event, string $details = ''): void
{
    $uid = (int)(current_user()['id'] ?? 0);
    db()->prepare("INSERT INTO pr_audit_events (entity_type, entity_id, event_type, details, performed_by) VALUES (?, ?, ?, ?, ?)")
        ->execute([$entityType, $entityId, $event, $details ?: null, $uid]);
    log_activity('production', $event, $entityType, $entityId, $details);
}

function production_require_action(string $action): void
{
    $role = current_user()['role'] ?? '';
    $allowed = match ($action) {
        'create' => ['super_admin', 'general_manager', 'dairy_manager', 'production_operator'],
        'verify' => ['super_admin', 'general_manager', 'warehouse_keeper', 'production_verifier'],
        'approve' => ['super_admin', 'general_manager', 'production_manager'],
        default => ['super_admin', 'general_manager', 'dairy_manager', 'warehouse_keeper', 'production_operator', 'production_verifier', 'production_manager'],
    };
    if (!in_array($role, $allowed, true)) throw new RuntimeException("You are not authorized to {$action} Production Room records.");
}

function production_create_milk_receiving(array $d): int
{
    production_require_action('create');
    $physical = (float)($d['physical_quantity_liters'] ?? 0);
    if ($physical <= 0) throw new InvalidArgumentException('Physical quantity must be greater than zero.');
    $source = $d['source_type'] ?? '';
    if (!in_array($source, ['farm_transfer', 'external_supplier', 'shop_buyback'], true)) throw new InvalidArgumentException('Invalid milk source.');
    if ($source === 'shop_buyback' && empty($d['original_dispatch_reference'])) throw new InvalidArgumentException('Shop buyback requires the original dispatch reference.');
    if ($source === 'farm_transfer') {
        $ref = trim((string)($d['source_reference'] ?? ''));
        if ($ref === '') throw new InvalidArgumentException('Farm transfer requires the dairy milk transfer reference (source reference).');
        $dup = db()->prepare("SELECT id FROM pr_milk_receivings WHERE source_type = 'farm_transfer' AND source_reference = ? AND qc_status <> 'rejected' LIMIT 1");
        $dup->execute([$ref]);
        if ($dup->fetchColumn()) throw new RuntimeException('This dairy milk transfer reference was already received into Production; duplicate farm transfer is not allowed.');
    }
    $uid = (int)current_user()['id'];
    $number = 'MR-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(3)));
    $prod = production_location_warehouse('production'); $quarantine = production_location_warehouse('quarantine');
    $accounting = $source === 'shop_buyback' ? 'pending_decision' : 'not_required';
    $method = $d['settlement_method'] ?? null;
    if ($method !== null && $method !== '' && !in_array($method, ['receivable_offset','cash_bank'], true)) throw new InvalidArgumentException('Invalid shop settlement method.');
    $stmt = db()->prepare("INSERT INTO pr_milk_receivings (receiving_number, receiving_at, source_type, source_reference, supplier_name, shop_id, original_dispatch_id, original_dispatch_reference, claimed_quantity_liters, physical_quantity_liters, lot_number, expiry_date, unit_cost, purchase_order_id, settlement_reference, settlement_method, accounting_status, production_warehouse_id, quarantine_warehouse_id, received_by) VALUES (?, NOW(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([$number, $source, $d['source_reference'] ?? null, $d['supplier_name'] ?? null, $d['shop_id'] ?? null, $d['original_dispatch_id'] ?? null, $d['original_dispatch_reference'] ?? null, $d['claimed_quantity_liters'] ?? null, $physical, $d['lot_number'] ?? null, $d['expiry_date'] ?? null, (float)($d['unit_cost'] ?? 0), $d['purchase_order_id'] ?? null, $d['settlement_reference'] ?? null, $method ?: null, $accounting, $prod, $quarantine, $uid]);
    $id=(int)db()->lastInsertId(); production_audit('milk_receiving',$id,'created',"{$source}; {$physical} L"); return $id;
}

function production_approve_milk_receiving(int $id, float $accepted, float $rejected, float $quarantined, string $notes = '', string $rejectionReason = '', string $quarantineReason = ''): void
{
    production_require_action('verify');
    if ($accepted < 0 || $rejected < 0 || $quarantined < 0) throw new InvalidArgumentException('QC quantities cannot be negative.');
    db()->beginTransaction();
    try {
        $s = db()->prepare("SELECT * FROM pr_milk_receivings WHERE id = ? FOR UPDATE");
        $s->execute([$id]);
        $r = $s->fetch();
        if (!$r || $r['qc_status'] !== 'pending') throw new RuntimeException('Receiving is already processed or does not exist.');
        if ((int)$r['received_by'] === (int)current_user()['id']) throw new RuntimeException('The receiver cannot independently verify the same milk receiving.');
        if (abs(($accepted + $rejected + $quarantined) - (float)$r['physical_quantity_liters']) > .01) throw new InvalidArgumentException('Accepted, rejected and quarantined quantities must equal physical quantity.');

        // Raw milk is MILK-RAW by SKU; its unit is 'liters' (not only 'L').
        $rawStmt = db()->prepare("SELECT id, unit FROM wh_stock_items WHERE sku = 'MILK-RAW' LIMIT 1");
        $rawStmt->execute();
        $raw = $rawStmt->fetch();
        if (!$raw) throw new RuntimeException('Configure the raw milk stock item (MILK-RAW) first.');
        if (!in_array(strtolower(trim((string)$raw['unit'])), ['l', 'liter', 'liters', 'litre', 'litres'], true)) {
            throw new RuntimeException("MILK-RAW unit must be liters (found '{$raw['unit']}').");
        }
        $rawItem = (int)$raw['id'];
        $unitCost = (float)$r['unit_cost'];

        if ($r['source_type'] === 'farm_transfer') {
            // Farm milk already sits in the Milk Cold Store: deduct the
            // accepted + quarantined quantity from there (FIFO) so the same
            // milk is never counted in two stores. Rejected milk is not
            // transferred. Duplicate dairy-transfer references are refused.
            $ref = trim((string)($r['source_reference'] ?? ''));
            if ($ref === '') throw new InvalidArgumentException('Farm transfer requires the dairy milk transfer reference.');
            $dup = db()->prepare("SELECT id FROM pr_milk_receivings WHERE source_type = 'farm_transfer' AND source_reference = ? AND id <> ? AND qc_status IN ('approved', 'quarantined') LIMIT 1");
            $dup->execute([$ref, $id]);
            if ($dup->fetchColumn()) throw new RuntimeException('This dairy milk transfer reference was already received into Production.');
            $toMove = round($accepted + $quarantined, 2);
            if ($toMove > 0) {
                $milkStore = resolve_warehouse_for_item($rawItem);
                $issue = store_issue_stock($milkStore, $rawItem, $toMove, 'production', 'pr_milk_receivings', $id);
                if ((float)$issue['weighted_unit_cost'] > 0) $unitCost = (float)$issue['weighted_unit_cost'];
            }
        }

        $acceptedBatch = null;
        $quarantineBatch = null;
        if ($accepted > 0) $acceptedBatch = stock_receive((int)$r['production_warehouse_id'], $rawItem, $accepted, 'production_milk_receiving', $r['expiry_date'], 'mr_' . $id, $unitCost);
        if ($quarantined > 0) $quarantineBatch = stock_receive((int)$r['quarantine_warehouse_id'], $rawItem, $quarantined, 'production_milk_quarantine', $r['expiry_date'], 'mrq_' . $id, $unitCost);
        $status = $quarantined > 0 ? 'quarantined' : ($accepted > 0 ? 'approved' : 'rejected');
        $claim = db()->prepare("UPDATE pr_milk_receivings SET accepted_quantity_liters = ?, rejected_quantity_liters = ?, quarantined_quantity_liters = ?, qc_status = ?, quality_notes = ?, rejection_reason = ?, quarantine_reason = ?, verified_by = ?, approved_by = ?, approved_at = NOW(), accepted_stock_batch_id = ?, quarantine_stock_batch_id = ? WHERE id = ? AND qc_status = 'pending'");
        $claim->execute([$accepted, $rejected, $quarantined, $status, $notes ?: null, $rejectionReason ?: null, $quarantineReason ?: null, (int)current_user()['id'], (int)current_user()['id'], $acceptedBatch, $quarantineBatch, $id]);
        if ($claim->rowCount() !== 1) throw new RuntimeException('Receiving is already processed.');
        production_audit('milk_receiving', $id, 'qc_approved', "accepted {$accepted} L; rejected {$rejected} L; quarantine {$quarantined} L");
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        throw $e;
    }
}

function production_unit_matches(string $given, string $itemUnit): bool
{
    $norm = function (string $u): string {
        $u = strtolower(trim($u));
        return in_array($u, ['l', 'liter', 'liters', 'litre', 'litres'], true) ? 'liters'
            : (in_array($u, ['pc', 'pcs', 'piece', 'pieces'], true) ? 'pcs' : $u);
    };
    return $norm($given) === $norm($itemUnit);
}

function production_create_batch(array $data, array $inputs, array $outputs, array $counts = [], array $waste = []): int
{
    production_require_action('create');
    if (!$inputs || !$outputs) throw new InvalidArgumentException('A batch requires at least one input and one finished output.');
    $wh=production_location_warehouse(); $uid=(int)current_user()['id']; $code='PRB-'.date('YmdHis').'-'.strtoupper(bin2hex(random_bytes(3)));
    db()->beginTransaction();
    try {
      db()->prepare("INSERT INTO pr_batches (batch_number,production_warehouse_id,production_started_at,storage_notes,quality_notes,created_by,notes) VALUES (?, ?, ?, ?, ?, ?, ?)")
        ->execute([$code,$wh,$data['production_started_at'] ?? date('Y-m-d H:i:s'),$data['storage_notes'] ?? null,$data['quality_notes'] ?? null,$uid,$data['notes'] ?? null]);
      $id=(int)db()->lastInsertId();
      $unitLookup = db()->prepare("SELECT unit, name FROM wh_stock_items WHERE id = ?");
      $checkUnit = function (array $x) use ($unitLookup): void {
          $unitLookup->execute([(int)$x['stock_item_id']]);
          $row = $unitLookup->fetch();
          if (!$row) throw new InvalidArgumentException('Stock item not found for batch line.');
          if (!production_unit_matches((string)$x['unit'], (string)$row['unit'])) {
              throw new InvalidArgumentException("Unit mismatch for {$row['name']}: entered '{$x['unit']}' but the item unit is '{$row['unit']}'.");
          }
      };
      $i=db()->prepare("INSERT INTO pr_batch_inputs (batch_id,stock_item_id,quantity,unit,input_type) VALUES (?, ?, ?, ?, ?)");
      foreach($inputs as $x) { if((float)$x['quantity']<=0) throw new InvalidArgumentException('Input quantity must be positive.'); $checkUnit($x); $i->execute([$id,(int)$x['stock_item_id'],(float)$x['quantity'],$x['unit'],$x['input_type']]); }
      $allocationTotal = array_sum(array_map(fn($x) => (float)($x['allocation_percent'] ?? 0), $outputs));
      if (abs($allocationTotal - 100.0) > 0.01) throw new InvalidArgumentException('Output cost allocation percentages must total 100%.');
      $o=db()->prepare("INSERT INTO pr_batch_outputs (batch_id,stock_item_id,product_type,quantity,unit,expiry_date,storage_location,allocation_percent) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
      $outputIds=[];
      foreach($outputs as $index => $x) { if((float)$x['quantity']<=0) throw new InvalidArgumentException('Output quantity must be positive.'); $checkUnit($x); $o->execute([$id,(int)$x['stock_item_id'],$x['product_type'],(float)$x['quantity'],$x['unit'],$x['expiry_date'] ?? null,$x['storage_location'] ?? null,(float)$x['allocation_percent']]); $outputIds[$index]=(int)db()->lastInsertId(); }
      $w=db()->prepare("INSERT INTO pr_batch_waste_byproducts (batch_id,entry_type,description,stock_item_id,quantity,unit,notes) VALUES (?, ?, ?, ?, ?, ?, ?)");
      foreach($waste as $x) if((float)$x['quantity']>0) { if (!empty($x['stock_item_id'])) $checkUnit($x); $w->execute([$id,$x['entry_type'],$x['description'],$x['stock_item_id'] ?: null,(float)$x['quantity'],$x['unit'],$x['notes'] ?: null]); }
      $sizeLookup = db()->prepare("SELECT volume_ml FROM pr_container_sizes WHERE id = ?");
      foreach($counts as $x) { $out=$outputIds[(int)$x['output_index']] ?? 0; $size=(int)$x['container_size_id']; $cups=(int)$x['cup_count']; if(!$out || $size<=0 || $cups<1) continue; $sizeLookup->execute([$size]); $v=(float)($sizeLookup->fetchColumn() ?: 0); if($v<=0) continue; db()->prepare("INSERT INTO pr_batch_container_counts (batch_output_id,container_size_id,cup_count,total_volume_liters) VALUES (?, ?, ?, ?)")->execute([$out,$size,$cups,round($cups*$v/1000,3)]); }
      production_audit('production_batch',$id,'created',$code); db()->commit(); return $id;
    } catch(Throwable $e) { if(db()->inTransaction())db()->rollBack(); throw $e; }
}

function production_verify_batch(int $id): void
{
  production_require_action('verify');
  $s=db()->prepare("UPDATE pr_batches SET status='verified',verified_by=?,verified_at=NOW() WHERE id=? AND status='draft' AND created_by<>?");
  $uid=(int)current_user()['id']; $s->execute([$uid,$id,$uid]); if(!$s->rowCount()) throw new RuntimeException('Only a different authorized employee can verify a draft batch.'); production_audit('production_batch',$id,'verified');
}

function production_approve_batch(int $id): void
{
  production_require_action('approve');
  $uid=(int)current_user()['id']; db()->beginTransaction();
  try {
    $s=db()->prepare("SELECT * FROM pr_batches WHERE id=? FOR UPDATE");$s->execute([$id]);$b=$s->fetch();
    if(!$b || $b['status']!=='verified') throw new RuntimeException('Only a verified batch can be approved.');
    if((int)$b['created_by']===$uid || (int)$b['verified_by']===$uid) throw new RuntimeException('Approver must be independent from operator and verifier.');
    $total=0; $ins=db()->prepare("SELECT * FROM pr_batch_inputs WHERE batch_id=?");$ins->execute([$id]);
    foreach($ins as $x) { $issue=store_issue_stock((int)$b['production_warehouse_id'],(int)$x['stock_item_id'],(float)$x['quantity'],'production','pr_batch',$id); $cost=(float)$issue['total_cost']; db()->prepare("UPDATE pr_batch_inputs SET issued_cost=? WHERE id=?")->execute([$cost,$x['id']]); $total+=$cost; }
    $outs=db()->prepare("SELECT * FROM pr_batch_outputs WHERE batch_id=? FOR UPDATE");$outs->execute([$id]);$outs=$outs->fetchAll();
    foreach($outs as $x) { $cost=round($total*((float)$x['allocation_percent']/100),2); $unit=(float)$x['quantity']>0 ? $cost/(float)$x['quantity']:0; $batch=stock_receive(resolve_warehouse_for_item((int)$x['stock_item_id']),(int)$x['stock_item_id'],(float)$x['quantity'],'production_output',$x['expiry_date'],'pr_batch_'.$id,$unit); db()->prepare("UPDATE pr_batch_outputs SET output_cost=?,stock_batch_id=? WHERE id=?")->execute([$cost,$batch,$x['id']]); }
    $by=db()->prepare("SELECT * FROM pr_batch_waste_byproducts WHERE batch_id=? AND entry_type='byproduct' AND stock_item_id IS NOT NULL");$by->execute([$id]); foreach($by as $x) { $batch=stock_receive(resolve_warehouse_for_item((int)$x['stock_item_id']),(int)$x['stock_item_id'],(float)$x['quantity'],'production_byproduct',null,'pr_batch_'.$id,0); db()->prepare("UPDATE pr_batch_waste_byproducts SET stock_batch_id=? WHERE id=?")->execute([$batch,$x['id']]); }
    db()->prepare("UPDATE pr_batches SET status='approved',approved_by=?,approved_at=NOW(),locked_at=NOW(),production_completed_at=NOW(),total_input_cost=?,total_output_cost=? WHERE id=?")->execute([$uid,$total,$total,$id]); production_audit('production_batch',$id,'approved_and_posted',"input cost {$total}"); db()->commit();
  } catch(Throwable $e) { if(db()->inTransaction())db()->rollBack(); throw $e; }
}

// ─── Retrieve recent audit log entries ─────────────────────────────────────
function audit_log_get(int $limit = 50, string $module = ''): array
{
    try {
        if ($module) {
            $s = db()->prepare("SELECT a.*, u.name AS user_name FROM audit_log a LEFT JOIN users u ON u.id = a.user_id WHERE a.module = ? ORDER BY a.id DESC LIMIT ?");
            $s->bindValue(1, $module);
            $s->bindValue(2, $limit, PDO::PARAM_INT);
            $s->execute();
        } else {
            $s = db()->prepare("SELECT a.*, u.name AS user_name FROM audit_log a LEFT JOIN users u ON u.id = a.user_id ORDER BY a.id DESC LIMIT ?");
            $s->bindValue(1, $limit, PDO::PARAM_INT);
            $s->execute();
        }
        return $s->fetchAll();
    } catch (Throwable) {
        return [];
    }
}

// ─── Warehouse 3-Partition & Photo & Smart Farm Helpers ─────────────────────────

function stock_partition_label(string $code): string
{
    return match($code) {
        'finished_products'  => current_locale() === 'am' ? 'ክፍል 1፡ የተጠናቀቁ ምርቶች (Finished Products)' : 'Partition 1: Finished Products',
        'feed_nutrition'     => current_locale() === 'am' ? 'ክፍል 2፡ የእንስሳትና ዓሳ መኖዎች (Feeds & Nutrition)' : 'Partition 2: Feeds & Nutrition',
        'materials_supplies' => current_locale() === 'am' ? 'ክፍል 3፡ ዕቃዎችና የግንባታ ቁሳቁስ (Materials & Supplies)' : 'Partition 3: Materials & Supplies',
        default              => ucfirst(str_replace('_', ' ', $code))
    };
}

function save_uploaded_photo(string $inputName, string $subfolder = 'general'): ?string
{
    if (empty($_FILES[$inputName]) || $_FILES[$inputName]['error'] !== UPLOAD_ERR_OK) {
        return null;
    }
    $file = $_FILES[$inputName];
    $allowed = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);

    if (!in_array($mime, $allowed, true)) {
        throw new InvalidArgumentException(current_locale() === 'am' ? 'እባክዎ ትክክለኛ የምስል ፋይል ብቻ ይጫኑ (JPG, PNG, WebP)።' : 'Please upload a valid image file (JPG, PNG, WebP).');
    }

    $ext = match($mime) {
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif',
        default      => 'jpg'
    };

    $appDir = dirname(__DIR__);
    $targetDir = $appDir . '/uploads/' . trim($subfolder, '/');
    if (!is_dir($targetDir)) {
        mkdir($targetDir, 0777, true);
    }

    $fileName = uniqid('img_', true) . '.' . $ext;
    $targetPath = $targetDir . '/' . $fileName;

    if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
        throw new RuntimeException('Failed to save uploaded image file.');
    }

    return BASE_URL . '/uploads/' . trim($subfolder, '/') . '/' . $fileName;
}

function vet_process_scheduled_reminders(): array
{
    $now = time();
    $scheduled = db()->query(
        "SELECT v.*, 
                CONCAT(v.scheduled_date, ' ', COALESCE(v.scheduled_time, '09:00:00')) AS target_datetime
         FROM vet_vaccination_records v
         WHERE v.status = 'scheduled'
         ORDER BY v.scheduled_date ASC, v.scheduled_time ASC"
    )->fetchAll();

    $alerts = [];
    foreach ($scheduled as $v) {
        $targetTs = strtotime($v['target_datetime']);
        $diffSeconds = $targetTs - $now;
        $subjectLabel = vet_subject_label($v['subject_type'], (int)$v['subject_id']);

        // 1. Alert for 1 Day before (<= 24h & > 2h)
        if ($diffSeconds <= 86400 && $diffSeconds > 7200 && empty($v['reminder_1day_sent'])) {
            $msg = (current_locale() === 'am' ? "የነገ የክትባት አስታዋሽ፡ ለ{$subjectLabel} የሚሰጥ የ{$v['vaccine_name']} ክትባት በ{$v['scheduled_time']} ሰዓት ተይዟል።" : "Upcoming Vaccination Tomorrow: {$v['vaccine_name']} for {$subjectLabel} at {$v['scheduled_time']}.");
            notify_targeted('veterinary', $msg, 'high', null, 10, null, BASE_URL . '/modules/veterinary/dashboard.php');
            db()->prepare("UPDATE vet_vaccination_records SET reminder_1day_sent = 1 WHERE id = ?")->execute([$v['id']]);
        }

        // 2. Alert for 2 Hours before (<= 2h & > 1h)
        if ($diffSeconds <= 7200 && $diffSeconds > 3600 && empty($v['reminder_2hr_sent'])) {
            $msg = (current_locale() === 'am' ? "⏰ የ2 ሰዓት ቀሪ ማንቂያ፡ ለ{$subjectLabel} የሚሰጥ የ{$v['vaccine_name']} ክትባት ሊጀመር 2 ሰዓት ብቻ ቀርቷል። እባክዎ ይዘጋጁ!" : "⏰ 2-Hour Alert: Vaccination ({$v['vaccine_name']}) for {$subjectLabel} starts in 2 hours!");
            // Priority is 'high', not 'urgent': the notifications.priority
            // column is ENUM('low','medium','high') and no UI anywhere
            // renders an 'urgent' badge. Under strict SQL mode an invalid
            // ENUM value rejects the INSERT outright; notify_targeted()
            // swallows that failure silently (by design, so a notification
            // problem never blocks the main action) — so this 2-hour
            // pre-vaccination reminder was being silently dropped every
            // time, while reminder_2hr_sent was still marked sent
            // immediately after, permanently losing that specific alert.
            notify_targeted('veterinary', $msg, 'high', null, 10, null, BASE_URL . '/modules/veterinary/dashboard.php');
            db()->prepare("UPDATE vet_vaccination_records SET reminder_2hr_sent = 1 WHERE id = ?")->execute([$v['id']]);
        }

        // 3. Alert for 1 Hour before (<= 1h)
        if ($diffSeconds <= 3600 && $diffSeconds > 0 && empty($v['reminder_1hr_sent'])) {
            $msg = (current_locale() === 'am' ? "🚨 የ1 ሰዓት አስቸኳይ ማንቂያ፡ ለ{$subjectLabel} የሚሰጥ የ{$v['vaccine_name']} ክትባት አሁን 1 ሰዓት ብቻ ቀርቷል። ክትባቱን ለመጀመር እዚህ ይጫኑ!" : "🚨 1-Hour Urgent Reminder: Vaccination ({$v['vaccine_name']}) for {$subjectLabel} in 1 hour. Click to check-in!");
            // Same fix as the 2-hour reminder above — 'urgent' is not a
            // valid priority value; this was silently dropping the most
            // time-critical vaccination reminder of the three.
            notify_targeted('veterinary', $msg, 'high', null, 10, null, BASE_URL . '/modules/veterinary/dashboard.php');
            db()->prepare("UPDATE vet_vaccination_records SET reminder_1hr_sent = 1 WHERE id = ?")->execute([$v['id']]);
        }

        // Active upcoming within 24h or today
        if ($diffSeconds > -86400 && $diffSeconds <= 86400) {
            $alerts[] = [
                'id' => $v['id'],
                'subject_type' => $v['subject_type'],
                'subject_id' => $v['subject_id'],
                'subject_label' => $subjectLabel,
                'vaccine_name' => $v['vaccine_name'],
                'scheduled_date' => $v['scheduled_date'],
                'scheduled_time' => $v['scheduled_time'] ?: '09:00',
                'target_datetime' => $v['target_datetime'],
                'diff_seconds' => $diffSeconds,
                'diff_minutes' => round($diffSeconds / 60),
                'status' => $v['status'],
                'batch_number' => $v['batch_number'] ?? '',
                'dosage' => $v['dosage'] ?? '',
                'photo_path' => $v['photo_path'] ?? ''
            ];
        }
    }

    return $alerts;
}

function smart_get_feed_depletion_forecast(): array
{
    $feeds = db()->query(
        "SELECT i.id, i.sku, i.name, i.unit,
                COALESCE(SUM(b.quantity_on_hand), 0) AS total_kg
         FROM wh_stock_items i
         LEFT JOIN wh_stock_batches b ON b.stock_item_id = i.id AND b.quantity_on_hand > 0
         WHERE i.partition_code = 'feed_nutrition' OR i.product_class = 'feed'
         GROUP BY i.id"
    )->fetchAll();

    $cowCount = (int)db()->query("SELECT COUNT(*) FROM dairy_cows WHERE lifecycle_status NOT IN ('sold','deceased')")->fetchColumn();
    $henCount = (int)db()->query("SELECT COALESCE(SUM(initial_population - cumulative_mortality - cumulative_culled_sold), 0) FROM poultry_flocks WHERE status = 'active'")->fetchColumn();
    $fishCount = (int)db()->query("SELECT COALESCE(SUM(stocking_quantity - cumulative_mortality), 0) FROM fish_stocks WHERE status = 'active'")->fetchColumn();

    $forecast = [];
    foreach ($feeds as $f) {
        $sku = $f['sku'];
        $dailyBurn = 1.0;
        if (str_contains($sku, 'LAYER')) {
            $dailyBurn = max(5.0, round($henCount * 0.125, 1));
        } elseif (str_contains($sku, 'DAIRY')) {
            $dailyBurn = max(5.0, round($cowCount * 4.0, 1));
        } elseif (str_contains($sku, 'CALF')) {
            $dailyBurn = max(2.0, 6.0);
        } elseif (str_contains($sku, 'FISH')) {
            $dailyBurn = max(2.0, round($fishCount * 0.005, 1));
        } elseif (str_contains($sku, 'ALFALFA')) {
            $dailyBurn = max(1.0, 3.0);
        }

        $stock = (float)$f['total_kg'];

        // Check for manual override from admin/storekeeper
        $override = db()->query("SELECT daily_burn_override FROM wh_minimum_stock_rules WHERE stock_item_id = " . (int)$f['id'] . " AND warehouse_id = " . resolve_warehouse_for_item((int)$f['id']) . " LIMIT 1")->fetchColumn();
        $isManual = false;
        if ($override !== false && $override !== null && (float)$override > 0) {
            $dailyBurn = (float)$override;
            $isManual = true;
        }

        $daysLeft = $dailyBurn > 0 ? (int)floor($stock / $dailyBurn) : 999;

        $urgency = 'ok';
        if ($daysLeft <= 7) $urgency = 'critical';
        elseif ($daysLeft <= 20) $urgency = 'warning';

        $forecast[] = [
            'item_id' => $f['id'],
            'name' => $f['name'],
            'unit' => $f['unit'],
            'stock' => $stock,
            'daily_burn' => $dailyBurn,
            'days_left' => $daysLeft,
            'urgency' => $urgency,
            'is_manual' => $isManual
        ];
    }

    return $forecast;
}

function smart_detect_milk_drop_anomalies(): array
{
    $cows = db()->query("SELECT id, tag_number, name FROM dairy_cows WHERE lifecycle_status = 'milking'")->fetchAll();
    $anomalies = [];
    foreach ($cows as $c) {
        $avg = (float)db()->query("SELECT AVG(yield_liters) FROM dairy_milk_yield_entries WHERE cow_id = {$c['id']} AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)")->fetchColumn();
        $latest = (float)db()->query("SELECT yield_liters FROM dairy_milk_yield_entries WHERE cow_id = {$c['id']} ORDER BY id DESC LIMIT 1")->fetchColumn();
        if ($avg > 5.0 && $latest > 0) {
            $dropPct = round((($avg - $latest) / $avg) * 100, 1);
            if ($dropPct >= 20.0) {
                $anomalies[] = [
                    'cow_id' => $c['id'],
                    'tag_number' => $c['tag_number'],
                    'name' => $c['name'],
                    'avg_7day' => round($avg, 1),
                    'latest_yield' => round($latest, 1),
                    'drop_percent' => $dropPct
                ];
            }
        }
    }
    return $anomalies;
}

function smart_get_poultry_laying_efficiency(): array
{
    $row = db()->query("SELECT COALESCE(SUM(current_count), 0) AS total_live FROM poultry_flocks WHERE status = 'active'")->fetch();
    $live = (int)($row['total_live'] ?? 0);
    if ($live <= 0) {
        // Fallback to calculation if current_count wasn't set
        $live = (int)db()->query("SELECT COALESCE(SUM(initial_population - cumulative_mortality - cumulative_culled_sold + cumulative_transfers_in), 0) FROM poultry_flocks WHERE status = 'active'")->fetchColumn();
    }

    $today = date('Y-m-d');
    $todayEggs = (int)db()->query("SELECT COALESCE(SUM(whole_count), 0) FROM poultry_egg_collections WHERE collection_date = '{$today}'")->fetchColumn();
    $rate = $live > 0 ? round(($todayEggs / $live) * 100, 1) : 0.0;

    return [
        'live_hens' => $live,
        'today_eggs' => $todayEggs,
        'rate_percent' => $rate,
        'status' => $rate >= 80 ? 'optimal' : ($rate >= 60 ? 'moderate' : 'low')
    ];
}

/**
 * Global helper to create and distribute system notifications across user roles.
 * Resolves calls like create_notification($message, $targetRoles, $linkUrl).
 */
function create_notification(string $message, array|string $targetRoles = [], string $url = '', string $priority = 'medium'): void
{
    try {
        if (is_string($targetRoles)) {
            $targetRoles = [$targetRoles];
        }
        if (empty($targetRoles)) {
            // Default target: General Manager & Super Admin
            $targetRoles = ['general_manager', 'super_admin'];
        }

        foreach ($targetRoles as $roleSlug) {
            $role = db()->prepare("SELECT id FROM roles WHERE name = ? LIMIT 1");
            $role->execute([$roleSlug]);
            $roleId = $role->fetchColumn();
            if ($roleId) {
                $stmt = db()->prepare(
                    "INSERT INTO notifications (module, priority, message, link_url, target_role_id, created_at)
                     VALUES ('warehouse', ?, ?, ?, ?, NOW())"
                );
                $stmt->execute([$priority, $message, $url, (int)$roleId]);
            }
        }
    } catch (Throwable) {
        // Notification failure should never halt application processing
    }
}

/**
 * Per-Cow Comprehensive Financial History & Profitability Summary
 */
function cow_financial_summary(int $cowId): array
{
    $cow = db()->query("SELECT * FROM dairy_cows WHERE id = " . (int)$cowId)->fetch();
    if (!$cow) {
        throw new RuntimeException("Cow record not found.");
    }

    $milkPrice = (float)(setting_get('milk_price_per_liter') ?? 75.0);

    // 1. Total Milk Yield & Revenue
    $yieldStmt = db()->prepare(
        "SELECT COALESCE(SUM(yield_liters), 0) AS total_liters,
                COUNT(id) AS total_milking_sessions,
                COALESCE(AVG(yield_liters), 0) AS avg_per_session
         FROM dairy_milk_yield_entries
         WHERE cow_id = ?"
    );
    $yieldStmt->execute([$cowId]);
    $yieldData = $yieldStmt->fetch();

    $totalMilkLiters  = (float)$yieldData['total_liters'];
    $totalMilkRevenue = round($totalMilkLiters * $milkPrice, 2);

    // Monthly breakdown of milk revenue
    $monthlyMilkStmt = db()->prepare(
        "SELECT DATE_FORMAT(s.session_date, '%Y-%m') AS ym,
                SUM(e.yield_liters) AS monthly_liters,
                COUNT(e.id) AS session_count
         FROM dairy_milk_yield_entries e
         JOIN dairy_milking_sessions s ON s.id = e.milking_session_id
         WHERE e.cow_id = ?
         GROUP BY ym
         ORDER BY ym DESC
         LIMIT 12"
    );
    $monthlyMilkStmt->execute([$cowId]);
    $monthlyMilk = $monthlyMilkStmt->fetchAll();

    // 2. Health & Medical Costs
    $healthStmt = db()->prepare(
        "SELECT id, record_date, condition_name, treatment, cost
         FROM vet_health_records
         WHERE subject_type = 'dairy_cow' AND subject_id = ?
         ORDER BY record_date DESC"
    );
    $healthStmt->execute([$cowId]);
    $healthRecords = $healthStmt->fetchAll();
    $healthRecordsCost = (float)array_sum(array_column($healthRecords, 'cost'));
    $treatCostStmt = db()->prepare("SELECT COALESCE(SUM(treatment_cost), 0) FROM vet_treatments WHERE subject_type = 'dairy_cow' AND subject_id = ?");
    $treatCostStmt->execute([$cowId]);
    $treatCost = (float)$treatCostStmt->fetchColumn();
    $totalHealthCost = round($healthRecordsCost + $treatCost, 2);

    // 3. Vaccination Costs
    $vacStmt = db()->prepare(
        "SELECT id, vaccine_name, administered_date, cost
         FROM vet_vaccination_records
         WHERE subject_type = 'dairy_cow' AND subject_id = ? AND status = 'administered'
         ORDER BY administered_date DESC"
    );
    $vacStmt->execute([$cowId]);
    $vacRecords = $vacStmt->fetchAll();
    $totalVacCost = (float)array_sum(array_column($vacRecords, 'cost'));

    // 4. Initial Purchase Cost
    $purchaseCost = (float)($cow['acquisition_cost'] ?? $cow['purchase_price'] ?? 0.0);
    $salePrice = 0.0;
    if (($cow['lifecycle_status'] ?? '') === 'sold') {
        $salePrice = (float)($cow['sale_price'] ?? 0.0);
        if ($salePrice <= 0) {
            $stEx = db()->prepare("SELECT COALESCE(sale_price, 0) FROM dairy_cow_exit_records WHERE cow_id = ? AND exit_type = 'sale' ORDER BY id DESC LIMIT 1");
            $stEx->execute([$cowId]);
            $salePrice = (float)$stEx->fetchColumn();
        }
    }
    $totalRevenue = round($totalMilkRevenue + $salePrice, 2);

    // 5. Estimated Feed Cost
    $startDateStr = !empty($cow['acquired_date']) ? $cow['acquired_date'] : substr($cow['created_at'], 0, 10);
    $endDateStr = date('Y-m-d');
    if (in_array($cow['lifecycle_status'] ?? '', ['sold', 'deceased'], true)) {
        $exitD = db()->query("SELECT exit_date FROM dairy_cow_exit_records WHERE cow_id = {$cowId} ORDER BY id DESC LIMIT 1")->fetchColumn();
        $endDateStr = $exitD ?: substr($cow['updated_at'] ?? date('Y-m-d'), 0, 10);
    }
    $daysOnFarm = max(1, (int)ceil((strtotime($endDateStr) - strtotime($startDateStr)) / 86400));
    $dailyFeedRate = (float)(setting_get('cow_daily_feed_cost') ?? 40.0);
    $deptFeedTotal = (float)db()->query("
        SELECT COALESCE(SUM(COALESCE(r.total_cost, r.issued_quantity * r.unit_cost, 0)), 0)
        FROM dept_material_requests r
        JOIN departments d ON d.id = r.department_id
        WHERE (d.code = 'DAIRY' OR d.name LIKE '%Dairy%')
          AND r.status IN ('fulfilled', 'completed', 'sent_to_department')
    ")->fetchColumn();

    $totalHerdDays = (int)db()->query("
        SELECT COALESCE(SUM(
            GREATEST(1, DATEDIFF(
                CASE WHEN c.lifecycle_status IN ('sold','deceased')
                     THEN COALESCE((SELECT exit_date FROM dairy_cow_exit_records WHERE cow_id = c.id ORDER BY id DESC LIMIT 1), DATE(c.updated_at), CURDATE())
                     ELSE CURDATE()
                END,
                COALESCE(c.acquired_date, c.date_of_birth, DATE(c.created_at))
            ) + 1)
        ), 0) FROM dairy_cows c
    ")->fetchColumn();
    $totalHerdDays = max(1, $totalHerdDays);

    if ($deptFeedTotal > 0) {
        $totalFeedCost = round($deptFeedTotal * ($daysOnFarm / $totalHerdDays), 2);
    } else {
        $totalFeedCost = round($daysOnFarm * $dailyFeedRate, 2);
    }

    // Total Expenses & Net Profit
    $totalExpenses = round($purchaseCost + $totalHealthCost + $totalVacCost + $totalFeedCost, 2);
    $netProfit     = round($totalRevenue - $totalExpenses, 2);
    $roiPercent    = ($totalExpenses > 0) ? round(($netProfit / $totalExpenses) * 100, 1) : 0.0;

    $profitStatus = 'neutral';
    if ($netProfit > 5000) {
        $profitStatus = 'highly_profitable';
    } elseif ($netProfit >= 0) {
        $profitStatus = 'profitable';
    } else {
        $profitStatus = 'loss';
    }

    return [
        'cow'                => $cow,
        'milk_price'         => $milkPrice,
        'total_milk_liters'  => $totalMilkLiters,
        'total_milk_revenue' => $totalMilkRevenue,
        'sale_price'         => $salePrice,
        'total_revenue'      => $totalRevenue,
        'monthly_milk'       => $monthlyMilk,
        'purchase_cost'      => $purchaseCost,
        'health_cost'        => $totalHealthCost,
        'health_records'     => $healthRecords,
        'vaccination_cost'   => $totalVacCost,
        'vaccination_records'=> $vacRecords,
        'days_on_farm'       => $daysOnFarm,
        'daily_feed_rate'    => $dailyFeedRate,
        'feed_cost'          => $totalFeedCost,
        'total_expenses'     => $totalExpenses,
        'net_profit'         => $netProfit,
        'roi_percent'        => $roiPercent,
        'profit_status'      => $profitStatus,
    ];
}

/**
 * Enterprise Department Profitability Engine (Cross-Unit P&L with Date Filter)
 */
function finance_department_profitability(?string $startDate = null, ?string $endDate = null): array
{
    $startDate = $startDate ?: '2024-01-01';
    $endDate   = $endDate ?: date('Y-m-d');

    $departments = [
        'dairy' => [
            'name_am' => 'የከብቶች ምርት',
            'name_en' => 'Cattle & Dairy Production',
            'icon'    => '🐄',
            'color'   => '#1565c0',
            'scope'   => 'dairy',
            'is_profit_center' => true,
            'product_classes' => ['milk'],
            'sku_prefix'      => 'MILK%',
        ],
        'poultry' => [
            'name_am' => 'የዶሮና እንቁላል እርባታ',
            'name_en' => 'Poultry & Eggs',
            'icon'    => '🐓',
            'color'   => '#e65100',
            'scope'   => 'poultry',
            'is_profit_center' => true,
            'product_classes' => ['eggs', 'poultry_meat', 'birds'],
            'sku_prefix'      => 'EGG%',
        ],
        'fish' => [
            'name_am' => 'የዓሳ እርባታ',
            'name_en' => 'Fish Aquaculture',
            'icon'    => '🐟',
            'color'   => '#00838f',
            'scope'   => 'fish',
            'is_profit_center' => true,
            'product_classes' => ['fish', 'fingerlings'],
            'sku_prefix'      => 'FISH%',
        ],
        'feed_production' => [
            'name_am' => 'የመኖ ምርትና እርሻ',
            'name_en' => 'Feed Production & Crops',
            'icon'    => '🌾',
            'color'   => '#2e7d32',
            'scope'   => 'feed_production',
            'is_profit_center' => true,
            'product_classes' => ['feed', 'crop'],
            'sku_prefix'      => 'FEED%',
        ],
        'warehouse' => [
            'name_am' => 'መጋዘንና ግዢ (ክምችት ማዕከል)',
            'name_en' => 'Warehouse & Inventory',
            'icon'    => '📦',
            'color'   => '#6a1b9a',
            'scope'   => 'warehouse',
            'is_profit_center' => false,
            'product_classes' => ['materials_supplies', 'equipment', 'spare_parts'],
            'sku_prefix'      => 'EQUIP%',
        ],
        'distribution' => [
            'name_am' => 'ስርጭትና መዳረሻ ሱቆች (ሎጂስቲክስ)',
            'name_en' => 'Distribution & Logistics',
            'icon'    => '🚚',
            'color'   => '#ad1457',
            'scope'   => 'distribution',
            'is_profit_center' => false,
            'product_classes' => [],
            'sku_prefix'      => null,
        ],
        'veterinary' => [
            'name_am' => 'የእንስሳት ህክምናና ጤና ጥበቃ',
            'name_en' => 'Veterinary Clinic',
            'icon'    => '💉',
            'color'   => '#00695c',
            'scope'   => 'veterinary',
            'is_profit_center' => false,
            'product_classes' => ['medicine', 'vaccine'],
            'sku_prefix'      => 'MED%',
        ],
        'general_overhead' => [
            'name_am' => 'አጠቃላይ አስተዳደርና ደመወዝ',
            'name_en' => 'General Overhead & Admin',
            'icon'    => '🏢',
            'color'   => '#455a64',
            'scope'   => 'general_overhead',
            'is_profit_center' => false,
            'product_classes' => [],
            'sku_prefix'      => null,
        ],
    ];

    $summary = [];
    $totalFarmRevenue = 0.0;
    $totalFarmExpense = 0.0;

    foreach ($departments as $key => $meta) {
        $dispatchRev = 0.0;
        $cashCollected = 0.0;
        $breakdown = [
            'revenues' => [],
            'expenses' => [],
        ];

        // 1. Sales revenue from Dispatches for producing departments
        if (!empty($meta['scope']) && in_array($key, ['dairy', 'poultry', 'fish', 'feed_production', 'warehouse', 'veterinary'], true)) {
            $dispatchStmt = db()->prepare(
                "SELECT 
                    d.id,
                    DATE(COALESCE(d.dispatched_at, d.planned_dispatch_at, d.created_at)) AS dispatch_date,
                    d.destination_pos_location,
                    d.quantity_dispatched,
                    d.unit_price,
                    d.total_price,
                    d.amount_paid,
                    d.payment_status,
                    d.payment_notes,
                    i.name AS item_name,
                    i.unit
                 FROM dist_dispatches d
                 JOIN wh_stock_items i ON i.id = d.stock_item_id
                 WHERE (i.department_scope = ? OR i.sku LIKE ? OR i.product_class IN ('" . implode("','", $meta['product_classes']) . "'))
                   AND d.status NOT IN ('failed', 'cancelled')
                   AND DATE(COALESCE(d.dispatched_at, d.planned_dispatch_at, d.created_at)) BETWEEN ? AND ?
                 ORDER BY dispatch_date DESC"
            );
            $skuPattern = $meta['sku_prefix'] ?: '___NONE___';
            $dispatchStmt->execute([$meta['scope'], $skuPattern, $startDate, $endDate]);
            $dispRows = $dispatchStmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($dispRows as $dr) {
                $tot = (float)$dr['total_price'];
                $paid = (float)$dr['amount_paid'];
                $unpaid = max(0.0, $tot - $paid);
                $dispatchRev += $tot;
                $cashCollected += $paid;

                $breakdown['revenues'][] = [
                    'id'             => $dr['id'],
                    'date'           => $dr['dispatch_date'],
                    'item'           => $dr['item_name'],
                    'quantity'       => (float)$dr['quantity_dispatched'] . ' ' . $dr['unit'],
                    'unit_price'     => (float)$dr['unit_price'],
                    'destination'    => $dr['destination_pos_location'],
                    'total_amount'   => $tot,
                    'cash_paid'      => $paid,
                    'credit_unpaid'  => $unpaid,
                    'payment_status' => $dr['payment_status'],
                    'notes'          => $dr['payment_notes'] ?: '',
                ];
            }
        }

        // 2. Direct inflow transactions (excluding internal transfers and retail sales double-count)
        $txInflowStmt = db()->prepare(
            "SELECT id, transaction_date, amount, payment_method, description, category
             FROM fin_transactions
             WHERE unit_tag = ? AND direction = 'inflow' 
               AND category NOT IN ('internal_transfer', 'sales_revenue', 'product_sales', 'opening_balance', 'bank_loan_proceeds', 'cheque_deposit', 'የሰራተኛ ብድር / ቅድመ ክፍያ መመለሻ') AND (source_table IS NULL OR source_table NOT IN ('fin_bank_debts','fin_staff_loan_repayments','fin_cheques'))
               AND transaction_date BETWEEN ? AND ?
             ORDER BY transaction_date DESC"
        );
        $txInflowStmt->execute([$key, $startDate, $endDate]);
        $txInflows = $txInflowStmt->fetchAll(PDO::FETCH_ASSOC);

        $txInflow = 0.0;
        foreach ($txInflows as $ti) {
            $amt = (float)$ti['amount'];
            $txInflow += $amt;
            $cashCollected += $amt;
            $breakdown['revenues'][] = [
                'id'             => $ti['id'],
                'date'           => $ti['transaction_date'],
                'item'           => $ti['description'] ?: $ti['category'],
                'quantity'       => '1 አገልግሎት',
                'unit_price'     => $amt,
                'destination'    => 'ቀጥተኛ የፋይናንስ ገቢ (' . $ti['payment_method'] . ')',
                'total_amount'   => $amt,
                'cash_paid'      => $amt,
                'credit_unpaid'  => 0.0,
                'payment_status' => 'paid',
                'notes'          => $ti['description'] ?: '',
            ];
        }

        $totalRevenue = round($dispatchRev + $txInflow, 2);

        // 3. Operating Expenses from fin_expenses
        $expStmt = db()->prepare(
            "SELECT e.id, e.expense_date, e.category, e.withdrawal_type, e.recipient_name, e.amount, e.status, e.description,
                    b.bank_name, b.account_type
             FROM fin_expenses e
             LEFT JOIN fin_bank_accounts b ON b.id = e.bank_account_id
             WHERE e.unit_tag = ? AND e.status IN ('approved', 'paid')
               AND e.category NOT LIKE '%(Salary Advance)%' AND e.category NOT LIKE '%(Staff Loan)%'
               AND e.expense_date BETWEEN ? AND ?
             ORDER BY e.expense_date DESC"
        );
        $expStmt->execute([$key, $startDate, $endDate]);
        $directExpRows = $expStmt->fetchAll(PDO::FETCH_ASSOC);

        // 2026-11-28 (error-hunt): fin_expenses carries withdrawal_type.
        // Only 'operating_expense' rows are operating costs. Non-owner
        // withdrawals (holiday gifts, protocol, guest food) still count as
        // department costs but are tracked separately; owner_drawing is
        // equity — never a cost — and is listed as a memo only.
        $directExp = 0.0;
        $withdrawalExp = 0.0;
        foreach ($directExpRows as $de) {
            $amt = (float)$de['amount'];
            $wt = $de['withdrawal_type'] ?: 'operating_expense';
            if ($wt === 'owner_drawing') {
                $breakdown['owner_drawings'][] = [
                    'id'              => $de['id'],
                    'date'            => $de['expense_date'],
                    'category'        => $de['category'],
                    'withdrawal_type' => $wt,
                    'recipient'       => $de['recipient_name'] ?: '—',
                    'description'     => $de['description'] ?: $de['category'],
                    'bank_name'       => $de['bank_name'] ?: 'ዋና ካዝና',
                    'amount'          => $amt,
                    'status'          => 'memo — not counted as cost',
                    'source'          => 'fin_expenses',
                ];
                continue;
            }
            if ($wt !== 'operating_expense') {
                $withdrawalExp += $amt;
            } else {
                $directExp += $amt;
            }
            $breakdown['expenses'][] = [
                'id'              => $de['id'],
                'date'            => $de['expense_date'],
                'category'        => $de['category'],
                'withdrawal_type' => $wt,
                'recipient'       => $de['recipient_name'] ?: '—',
                'description'     => $de['description'] ?: $de['category'],
                'bank_name'       => $de['bank_name'] ?: 'ዋና ካዝና',
                'amount'          => $amt,
                'status'          => $de['status'],
                'source'          => 'fin_expenses',
            ];
        }
        $deptExp = $directExp + $withdrawalExp;

        // 4. Outflow transactions from fin_transactions (purchases, payments)
        $txOutflowStmt = db()->prepare(
            "SELECT id, transaction_date, category, amount, payment_method, description
             FROM fin_transactions
             WHERE unit_tag = ? AND direction = 'outflow' 
               AND category NOT IN ('internal_transfer')
               AND transaction_date BETWEEN ? AND ?
             ORDER BY transaction_date DESC"
        );
        $txOutflowStmt->execute([$key, $startDate, $endDate]);
        $txOutflowRows = $txOutflowStmt->fetchAll(PDO::FETCH_ASSOC);

        $txOutflow = 0.0;
        foreach ($txOutflowRows as $to) {
            $amt = (float)$to['amount'];
            $txOutflow += $amt;
            // Only add if not duplicate category from direct expenses
            if ($deptExp == 0 || $key === 'warehouse' || $key === 'distribution') {
                $breakdown['expenses'][] = [
                    'id'          => $to['id'],
                    'date'        => $to['transaction_date'],
                    'category'    => $to['category'],
                    'description' => $to['description'] ?: $to['category'],
                    'amount'      => $amt,
                    'status'      => 'paid (' . $to['payment_method'] . ')',
                    'source'      => 'fin_transactions',
                ];
            }
        }

        // Use the larger of direct expenses or transaction outflows for that unit
        // ($deptExp = operating expenses + non-owner withdrawals; owner drawings excluded)
        $unitOperationalCost = ($deptExp > 0 && ($key !== 'warehouse' && $key !== 'distribution')) ? $deptExp : max($deptExp, $txOutflow);

        // 5. Veterinary health & vaccination record costs (assigned to veterinary or unit)
        $vetRecordCost = 0.0;
        if ($key === 'veterinary') {
            $hStmt = db()->prepare("SELECT id, record_date, condition_name, treatment, cost FROM vet_health_records WHERE record_date BETWEEN ? AND ? ORDER BY record_date DESC");
            $hStmt->execute([$startDate, $endDate]);
            $hRows = $hStmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($hRows as $hr) {
                $c = (float)$hr['cost'];
                $vetRecordCost += $c;
                if ($c > 0) {
                    $breakdown['expenses'][] = [
                        'id'          => $hr['id'],
                        'date'        => $hr['record_date'],
                        'category'    => 'የህክምና ወጪ',
                        'description' => $hr['condition_name'] . ' - ' . $hr['treatment'],
                        'amount'      => $c,
                        'status'      => 'recorded',
                        'source'      => 'vet_health_records',
                    ];
                }
            }

            $vStmt = db()->prepare("SELECT id, administered_date, vaccine_name, cost FROM vet_vaccination_records WHERE administered_date BETWEEN ? AND ? ORDER BY administered_date DESC");
            $vStmt->execute([$startDate, $endDate]);
            $vRows = $vStmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($vRows as $vr) {
                $c = (float)$vr['cost'];
                $vetRecordCost += $c;
                if ($c > 0) {
                    $breakdown['expenses'][] = [
                        'id'          => $vr['id'],
                        'date'        => $vr['administered_date'],
                        'category'    => 'የክትባት ወጪ',
                        'description' => $vr['vaccine_name'],
                        'amount'      => $c,
                        'status'      => 'recorded',
                        'source'      => 'vet_vaccination_records',
                    ];
                }
            }
        }

        // 6. Enterprise Payroll allocation (General Overhead or by employee department)
        $payrollExp = 0.0;
        if ($key === 'general_overhead') {
            // 2026-11-28 (error-hunt): payroll cost was SUM(net_pay + allowances),
            // but net_pay ALREADY includes allowances (gross = earnedBasic +
            // allowances; net = gross - tax - pensionEmp), so every allowance
            // was counted TWICE — on the Oct 31 data that overstated the
            // expense by 24,800 ETB. True staff cost = gross pay + the 11%
            // employer pension. Only FINALIZED runs count: draft runs must
            // never reach the P&L (their slips are only previews).
            $payrollStmt = db()->prepare(
                "SELECT pr.id, pr.period_start, pr.period_end, COUNT(ps.id) as staff_count, COALESCE(SUM(ps.gross_pay + ps.pension_employer), 0) as total_payroll
                 FROM fin_payroll_runs pr
                 JOIN fin_payslips ps ON ps.payroll_run_id = pr.id
                 WHERE pr.status = 'finalized' AND (pr.period_start BETWEEN ? AND ? OR pr.period_end BETWEEN ? AND ?)
                 GROUP BY pr.id"
            );
            $payrollStmt->execute([$startDate, $endDate, $startDate, $endDate]);
            $pRuns = $payrollStmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($pRuns as $pr) {
                $pTot = (float)$pr['total_payroll'];
                $payrollExp += $pTot;
                $breakdown['expenses'][] = [
                    'id'          => $pr['id'],
                    'date'        => $pr['period_end'],
                    'category'    => 'የሰራተኞች ወርሃዊ ደመወዝ',
                    'description' => "ደመወዝ ክፍያ ({$pr['staff_count']} ሰራተኞች - {$pr['period_start']} እስከ {$pr['period_end']})",
                    'amount'      => $pTot,
                    'status'      => 'paid',
                    'source'      => 'fin_payroll_runs',
                ];
            }
        }

        $totalExpense = round($unitOperationalCost + $vetRecordCost + $payrollExp, 2);
        $netProfit    = round($totalRevenue - $totalExpense, 2);
        $margin       = ($totalRevenue > 0) ? round(($netProfit / $totalRevenue) * 100, 1) : ($netProfit < 0 ? -100.0 : 0.0);
        $creditUnpaid = max(0.0, round($totalRevenue - $cashCollected, 2));

        $summary[$key] = array_merge($meta, [
            'revenue'        => $totalRevenue,
            'cash_collected' => $cashCollected,
            'credit_unpaid'  => $creditUnpaid,
            'expense'        => $totalExpense,
            'net_profit'     => $netProfit,
            'margin'         => $margin,
            'breakdown'      => $breakdown,
        ]);

        $totalFarmRevenue += $totalRevenue;
        $totalFarmExpense += $totalExpense;
    }

    $totalFarmNetProfit = round($totalFarmRevenue - $totalFarmExpense, 2);

    return [
        'start_date'        => $startDate,
        'end_date'          => $endDate,
        'departments'       => $summary,
        'total_revenue'     => $totalFarmRevenue,
        'total_expense'     => $totalFarmExpense,
        'total_net_profit'  => $totalFarmNetProfit,
    ];
}



function poultry_mortality_record(int $flockId, string $date, int $count, string $causeCode): int
{
    if ($count <= 0) {
        throw new InvalidArgumentException('Mortality count must be greater than zero.');
    }
    $ownsTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $ownsTx = true;
    }
    try {
        $flockStmt = db()->prepare("SELECT * FROM poultry_flocks WHERE id = ? FOR UPDATE");
        $flockStmt->execute([$flockId]);
        $flock = $flockStmt->fetch();
        if (!$flock) {
            throw new RuntimeException("Flock not found.");
        }
        $currCount = (int)($flock['current_count'] ?? ($flock['initial_population'] - $flock['cumulative_mortality'] - $flock['cumulative_culled_sold'] + $flock['cumulative_transfers_in']));
        if ($count > $currCount) {
            throw new RuntimeException("Mortality count ({$count}) cannot exceed current flock count ({$currCount}).");
        }

        $userId = (function_exists('current_user') && current_user()) ? (int)(function_exists('current_user') && current_user() ? (int)current_user()['id'] : 1) : 1;
        $stmt = db()->prepare(
            "INSERT INTO poultry_mortality_logs (flock_id, log_date, count, cause_code, recorded_by)
             VALUES (?, ?, ?, ?, ?)"
        );
        $stmt->execute([$flockId, $date, $count, $causeCode, $userId]);
        $id = (int) db()->lastInsertId();

        // Update flock current_count and cumulative_mortality
        db()->prepare(
            "UPDATE poultry_flocks 
             SET current_count = GREATEST(0, current_count - ?), cumulative_mortality = cumulative_mortality + ?
             WHERE id = ?"
        )->execute([$count, $count, $flockId]);

        if ($ownsTx && db()->inTransaction()) {
            db()->commit();
        }
        log_activity('poultry', 'create', 'poultry_mortality_logs', $id, "Flock #{$flockId}: {$count} birds mortality recorded ({$causeCode})");
        return $id;
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}
function feed_formula_create(array $data, array $ingredients): int
{
    $seenItems = [];
    foreach ($ingredients as $ing) {
        $itemId = (int)($ing['stock_item_id'] ?? 0);
        if (isset($seenItems[$itemId])) {
            throw new InvalidArgumentException('Duplicate ingredient in formula.');
        }
        $seenItems[$itemId] = true;
        $pctCheck = (float)($ing['percentage'] ?? 0);
        if ($pctCheck <= 0 || $pctCheck > 100) throw new InvalidArgumentException('Each ingredient percentage must be above 0 and at most 100.');
        $sku = (string)db()->query("SELECT sku FROM wh_stock_items WHERE id = {$itemId}")->fetchColumn();
        if (!str_starts_with($sku, 'RAW-')) {
            throw new InvalidArgumentException('Formula ingredients must be raw ingredients (RAW-* items), not finished products.');
        }
    }
    $sum = 0.0;
    foreach ($ingredients as $ing) {
        $sum += (float)($ing['percentage'] ?? 0);
    }
    if (abs($sum - 100.0) > 0.01) {
        throw new InvalidArgumentException("የመኖ ቀመር ግብዓቶች ድምር በትክክል 100.0% መሆን አለበት (Formula ingredient percentages must sum to 100.0%. Current sum: {$sum}%).");
    }

    $costPerKg = 0.0;
    foreach ($ingredients as $ing) {
        $itemId = (int)$ing['stock_item_id'];
        $pct = (float)$ing['percentage'] / 100.0;
        $unitCost = (float)db()->query("SELECT COALESCE(unit_cost, 0) FROM wh_stock_batches WHERE stock_item_id = {$itemId} AND quantity_on_hand > 0 ORDER BY received_date DESC, id DESC LIMIT 1")->fetchColumn() ?: 0.0;
        $costPerKg += $pct * $unitCost;
    }

    $userId = (function_exists('current_user') && current_user()) ? (int)current_user()['id'] : 1;
    $ownsTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $ownsTx = true;
    }
    try {
        $stmt = db()->prepare(
            "INSERT INTO feed_formulas (name, code, target_animal, description, cost_per_kg, created_by)
             VALUES (?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $data['name'],
            $data['code'],
            $data['target_animal'] ?? 'general',
            $data['description'] ?? null,
            $costPerKg,
            $userId
        ]);
        $formulaId = (int) db()->lastInsertId();

        $ingStmt = db()->prepare(
            "INSERT INTO feed_formula_ingredients (formula_id, stock_item_id, percentage, notes)
             VALUES (?, ?, ?, ?)"
        );
        foreach ($ingredients as $ing) {
            $ingStmt->execute([
                $formulaId,
                (int)$ing['stock_item_id'],
                (float)$ing['percentage'],
                $ing['notes'] ?? null
            ]);
        }
        if ($ownsTx && db()->inTransaction()) {
            db()->commit();
        }
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }

    log_activity('feed_production', 'create', 'feed_formulas', $formulaId, "Created feed formula: {$data['name']} ({$data['code']})");
    return $formulaId;
}

function feed_batch_produce(int $formulaId, float $producedKg, int $targetStockItemId, ?string $notes = null): int
{
    if ($producedKg <= 0) {
        throw new InvalidArgumentException("Produced quantity must be greater than zero.");
    }
    $formula = db()->query("SELECT * FROM feed_formulas WHERE id = " . (int)$formulaId)->fetch();
    if (!$formula) {
        throw new RuntimeException("Feed formula not found.");
    }
    if (isset($formula['is_active']) && !(int)$formula['is_active']) {
        throw new RuntimeException("This feed formula is inactive and cannot be produced.");
    }
    $targetSku = (string)(db()->query("SELECT sku FROM wh_stock_items WHERE id = " . (int)$targetStockItemId)->fetchColumn() ?: '');
    if (!str_starts_with($targetSku, 'FEED-')) {
        throw new InvalidArgumentException("Finished feed target must be a FEED-* stock item.");
    }

    $ingredients = db()->query("SELECT * FROM feed_formula_ingredients WHERE formula_id = " . (int)$formulaId . " ORDER BY stock_item_id")->fetchAll();
    if (empty($ingredients)) {
        throw new RuntimeException("Formula has no ingredients configured.");
    }
    $pctSum = array_sum(array_map(fn($i) => (float)$i['percentage'], $ingredients));
    if (abs($pctSum - 100.0) > 0.01) {
        throw new RuntimeException("Formula ingredient percentages must sum to 100% (current: {$pctSum}%).");
    }

    $ownsTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $ownsTx = true;
    }

    try {
        $userId = (function_exists('current_user') && current_user()) ? (int)(function_exists('current_user') && current_user() ? (int)current_user()['id'] : 1) : 1;
        $feedWarehouseId = resolve_warehouse_for_item($targetStockItemId);
        $batchCode = 'FEED-B-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));

        $stmt = db()->prepare(
            "INSERT INTO feed_production_batches (batch_code, formula_id, target_stock_item_id, planned_quantity_kg, produced_quantity_kg, produced_by, production_date, status, notes)
             VALUES (?, ?, ?, ?, ?, ?, CURDATE(), 'in_progress', ?)"
        );
        $stmt->execute([$batchCode, $formulaId, $targetStockItemId, $producedKg, $producedKg, $userId, $notes]);
        $batchId = (int) db()->lastInsertId();

        $totalRawCost = 0.0;
        $ingInsert = db()->prepare(
            "INSERT INTO feed_batch_ingredients (production_batch_id, stock_item_id, required_quantity_kg, actual_quantity_kg, unit_cost, total_cost)
             VALUES (?, ?, ?, ?, ?, ?)"
        );

        foreach ($ingredients as $ing) {
            $itemId = (int)$ing['stock_item_id'];
            $pct = (float)$ing['percentage'] / 100.0;
            $requiredQty = round($producedKg * $pct, 2);

            if ($requiredQty < 0.01) {
                $ingInsert->execute([$batchId, $itemId, $requiredQty, 0, 0, 0]);
                continue;
            }
            // Deduct from the ingredient's resolved store (Feed Store) FIFO batches
            $issueRes = store_issue_stock(resolve_warehouse_for_item($itemId), $itemId, $requiredQty, 'feed_production', 'feed_batch_ingredient', $batchId);
            $weightedCost = (float)$issueRes['weighted_unit_cost'];
            $lineCost = (float)$issueRes['total_cost'];
            $totalRawCost += $lineCost;

            $ingInsert->execute([$batchId, $itemId, $requiredQty, $requiredQty, $weightedCost, $lineCost]);
        }

        $trueUnitCost = $producedKg > 0 ? round($totalRawCost / $producedKg, 4) : 0.0;

        // Add the finished feed to Feed Store batches with exact calculated unit cost
        $receivedBatchId = stock_receive($feedWarehouseId, $targetStockItemId, $producedKg, 'feed_production', null, $batchCode, $trueUnitCost);

        // Update batch status to completed
        db()->prepare(
            "UPDATE feed_production_batches 
             SET total_raw_cost = ?, unit_cost_per_kg = ?, status = 'completed'
             WHERE id = ?"
        )->execute([$totalRawCost, $trueUnitCost, $batchId]);

        if ($ownsTx && db()->inTransaction()) {
            db()->commit();
        }

        log_activity('feed_production', 'create', 'feed_production_batches', $batchId, "Produced {$producedKg}kg of {$formula['name']} (Batch {$batchCode}, Unit Cost {$trueUnitCost} ETB/kg)");
        return $batchId;
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}
function vet_treatment_administer(string $subjectType, int $subjectId, string $date, string $condition, string $treatment, ?int $medicationStockItemId = null, float $dosageQty = 0.0, ?string $photoPath = null, ?string $notes = null): int
{
    $userId = (function_exists('current_user') && current_user()) ? (int)(function_exists('current_user') && current_user() ? (int)current_user()['id'] : 1) : 1;
    $treatmentCost = 0.0;

    $ownsTx = false;
    if (!db()->inTransaction()) {
        db()->beginTransaction();
        $ownsTx = true;
    }

    try {
        if (!in_array($subjectType, ['dairy_cow','poultry_flock','fish_stock'], true) || $subjectId <= 0) throw new InvalidArgumentException('Invalid veterinary subject.');
        if ((bool)$medicationStockItemId !== ($dosageQty > 0)) throw new InvalidArgumentException('Medication and dosage must be given together.');
        if ($medicationStockItemId && $dosageQty > 0) {
            $unitTag = match($subjectType) {
                'dairy_cow' => 'dairy',
                'poultry_flock' => 'poultry',
                'fish_stock' => 'fish',
                default => 'veterinary'
            };
            $issueRes = store_issue_stock(resolve_warehouse_for_item($medicationStockItemId), $medicationStockItemId, $dosageQty, $unitTag, 'vet_treatment', $subjectId);
            $treatmentCost = (float)$issueRes['total_cost'];
        }

        $stmt = db()->prepare(
            "INSERT INTO vet_treatments (subject_type, subject_id, record_date, condition_name, treatment, medication_stock_item_id, medication_quantity, treatment_cost, photo_path, vet_id, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $subjectType, $subjectId, $date, $condition ?: null, $treatment ?: null,
            $medicationStockItemId ?: null, $dosageQty, $treatmentCost, $photoPath ?: null, $userId, $notes ?: null
        ]);
        $treatmentId = (int) db()->lastInsertId();

        // Also insert into vet_health_records for backwards compatibility
        db()->prepare(
            "INSERT INTO vet_health_records (subject_type, subject_id, record_date, condition_name, treatment, cost, photo_path, vet_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        )->execute([
            $subjectType, $subjectId, $date, $condition ?: null, $treatment ?: null, 0, $photoPath ?: null, $userId
        ]);

        if ($subjectType === 'dairy_cow') {
            db()->prepare("UPDATE dairy_cows SET is_sick = 1 WHERE id = ?")->execute([$subjectId]);
        }

        if ($ownsTx && db()->inTransaction()) {
            db()->commit();
        }

        log_activity('veterinary', 'create', 'vet_treatments', $treatmentId, "Treatment recorded for {$subjectType} #{$subjectId} (Cost: {$treatmentCost} ETB)");
        return $treatmentId;
    } catch (Throwable $e) {
        if ($ownsTx && db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
}
