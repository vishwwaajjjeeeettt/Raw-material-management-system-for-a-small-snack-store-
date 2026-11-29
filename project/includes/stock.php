<?php
// ==========================================================
// includes/stock.php
// Shared stock helpers. Include AFTER includes/auth.php.
//
// STOCK IN BATCHES (oldest first):
//  - Every time stock comes IN (opening stock, purchase, addition)
//    a new batch is created with its own price and optional expiry date.
//  - Every time stock goes OUT (consumption, wastage, reduction)
//    it is taken from the OLDEST batch first (first in, first out).
//  - Every movement is also saved in stock_movements (the ledger).
// ==========================================================

// Units allowed for materials (must match the database column).
const UNITS = ['kg', 'gram', 'litre', 'ml', 'packet', 'piece'];

const INFLOW_TYPES  = ['opening', 'purchase', 'addition'];
const OUTFLOW_TYPES = ['consumption', 'wastage', 'reduction', 'production'];

// Batches expiring within this many days are shown as warnings.
const EXPIRY_WARN_DAYS = 2;   // default; the owner can change it in Settings

/** Days before expiry when a batch starts to show as a warning (0 to 14). */
function expiry_warn_days(): int
{
    return max(0, min(14, (int) setting('expiry_warn_days', (string) EXPIRY_WARN_DAYS)));
}

// Typical shelf life in days, matched by a word inside the material name.
// Edit freely. A material with no match simply gets no automatic expiry date.
const KNOWN_SHELF_LIFE = [
    'pav'       => 2,
    'bread'     => 3,
    'bun'       => 2,
    'milk'      => 2,
    'curd'      => 4,
    'paneer'    => 5,
    'coriander' => 3,
    'curry leav' => 5,
    'chilli'    => 5,
    'chili'     => 5,
    'potato'    => 20,
    'onion'     => 20,
];

/** Guess a shelf life (in days) from the material name, or null if unknown. */
function guess_shelf_life(string $name): ?int
{
    $n = mb_strtolower($name);
    foreach (KNOWN_SHELF_LIFE as $word => $days) {
        if (str_contains($n, $word)) {
            return $days;
        }
    }
    return null;
}

/** Show a quantity without useless zeros: 10.500 -> 10.5, 5.000 -> 5 */
function fmt_qty($value): string
{
    $s = number_format((float) $value, 3, '.', '');
    return rtrim(rtrim($s, '0'), '.');
}

/** Show money with the rupee sign. Output is safe HTML, print it directly. */
function fmt_money($value): string
{
    return '&#8377;' . number_format((float) $value, 2);
}

/**
 * Is this text a valid number with at most $maxScale decimals?
 * Example: is_decimal('12.5', 3) is true, is_decimal('12.5555', 3) is false.
 */
function is_decimal(string $value, int $maxScale, int $maxInt = 9): bool
{
    return (bool) preg_match('/^\d{1,' . $maxInt . '}(\.\d{1,' . $maxScale . '})?$/', $value);
}

/** Is this a real date written as YYYY-MM-DD? */
function valid_date(string $value): bool
{
    $d = DateTime::createFromFormat('Y-m-d', $value);
    return $d !== false && $d->format('Y-m-d') === $value;
}

// ---- Exact whole-number maths for quantities (milli-units) and money (paise) ----

function to_milli(string $v): int
{
    return (int) round((float) $v * 1000);
}

function from_milli(int $m): string
{
    $sign = $m < 0 ? '-' : '';
    $m = abs($m);
    return sprintf('%s%d.%03d', $sign, intdiv($m, 1000), $m % 1000);
}

function to_cents(?string $v): int
{
    return $v === null ? 0 : (int) round((float) $v * 100);
}

function from_cents(int $c): string
{
    $sign = $c < 0 ? '-' : '';
    $c = abs($c);
    return sprintf('%s%d.%02d', $sign, intdiv($c, 100), $c % 100);
}

/** Quantity x price per unit, rounded to the nearest paisa. Returns paise as a whole number. */
function line_total_cents(string $qty, string $price): int
{
    return intdiv(to_milli($qty) * to_cents($price) + 500, 1000);
}

/**
 * Record ONE stock movement.
 *
 * IMPORTANT: call this inside a database transaction
 * ($pdo->beginTransaction() ... $pdo->commit()), so everything is saved
 * together or not at all.
 *
 * $qtyChange is a signed number as text: '5' adds 5, '-2.5' removes 2.5.
 * - Stock IN  creates a new batch (with $unitCost and optional $expiryDate).
 * - Stock OUT is taken from the oldest batches first.
 * Throws RuntimeException if there is not enough stock.
 */
function record_movement(
    PDO $pdo,
    int $materialId,
    string $type,
    string $qtyChange,
    ?string $unitCost,
    ?string $reason,
    ?string $refType = null,
    ?int $refId = null,
    ?string $movementDate = null,
    ?string $expiryDate = null,
    ?int $purchaseItemId = null
): void {
    $isInflow  = in_array($type, INFLOW_TYPES, true);
    $isOutflow = in_array($type, OUTFLOW_TYPES, true);
    if (!$isInflow && !$isOutflow) {
        throw new RuntimeException('Unknown movement type.');
    }
    $amount = (float) $qtyChange;
    if (($isInflow && $amount <= 0) || ($isOutflow && $amount >= 0)) {
        throw new RuntimeException('Quantity has the wrong sign for this movement.');
    }

    // Lock this material's row so two actions cannot change it at the same moment
    $stmt = $pdo->prepare('SELECT latest_price FROM materials WHERE id = ? FOR UPDATE');
    $stmt->execute([$materialId]);
    $material = $stmt->fetch();
    if (!$material) {
        throw new RuntimeException('Material not found.');
    }

    $movementDate = $movementDate ?? date('Y-m-d H:i:s');

    // 1. Update the cached total, but never allow it to go below zero
    $stmt = $pdo->prepare(
        'UPDATE materials SET current_stock = current_stock + CAST(? AS DECIMAL(12,3))
         WHERE id = ? AND current_stock + CAST(? AS DECIMAL(12,3)) >= 0'
    );
    $stmt->execute([$qtyChange, $materialId, $qtyChange]);
    if ($stmt->rowCount() === 0) {
        throw new RuntimeException('Not enough stock available for this action.');
    }

    // 2. Save the movement in the ledger
    $stmt = $pdo->prepare(
        'INSERT INTO stock_movements
           (material_id, movement_type, quantity_change, unit_cost, reason,
            reference_type, reference_id, movement_date, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $materialId, $type, $qtyChange, $unitCost, $reason,
        $refType, $refId, $movementDate, $_SESSION['user_id'],
    ]);
    $movementId = (int) $pdo->lastInsertId();

    // 3a. Stock IN: create a new batch
    if ($isInflow) {
        $cost = $unitCost ?? $material['latest_price'];
        $stmt = $pdo->prepare(
            'INSERT INTO stock_batches
               (material_id, source_movement_id, purchase_item_id, received_date,
                expiry_date, qty_received, qty_remaining, unit_cost)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $materialId, $movementId, $purchaseItemId, substr($movementDate, 0, 10),
            $expiryDate, $qtyChange, $qtyChange, $cost,
        ]);
        return;
    }

    // 3b. Stock OUT: take from the oldest batches first
    $need = to_milli(ltrim($qtyChange, '-'));

    $stmt = $pdo->prepare(
        'SELECT id, qty_remaining, unit_cost FROM stock_batches
         WHERE material_id = ? AND qty_remaining > 0
         ORDER BY received_date ASC, id ASC FOR UPDATE'
    );
    $stmt->execute([$materialId]);
    $batches = $stmt->fetchAll();

    $takeBatch = $pdo->prepare(
        'UPDATE stock_batches SET qty_remaining = qty_remaining - CAST(? AS DECIMAL(12,3)) WHERE id = ?'
    );
    $logTake = $pdo->prepare(
        'INSERT INTO stock_movement_batches (movement_id, batch_id, quantity, unit_cost) VALUES (?, ?, ?, ?)'
    );

    $totalTaken = 0;
    $costSum    = 0;   // milli-units x paise
    foreach ($batches as $b) {
        if ($need <= 0) {
            break;
        }
        $take    = min(to_milli($b['qty_remaining']), $need);
        $takeStr = from_milli($take);

        $takeBatch->execute([$takeStr, $b['id']]);
        $logTake->execute([$movementId, $b['id'], $takeStr, $b['unit_cost']]);

        $need       -= $take;
        $totalTaken += $take;
        $costSum    += $take * to_cents($b['unit_cost']);
    }

    if ($need > 0) {
        throw new RuntimeException('Batch records do not match the stock total. Please contact support.');
    }

    // Save the average cost of what was taken on the movement (useful for reports)
    if ($totalTaken > 0) {
        $avg = from_cents((int) round($costSum / $totalTaken));
        $stmt = $pdo->prepare('UPDATE stock_movements SET unit_cost = ? WHERE id = ?');
        $stmt->execute([$avg, $movementId]);
    }
}
