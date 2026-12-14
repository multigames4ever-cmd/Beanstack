<?php

/** Validates an optional calendar date without converting it through a time zone. */
function beanstack_parse_optional_expiration_date(mixed $value): ?string
{
    if ($value === null || $value === '') {
        return null;
    }
    if (!is_string($value) || !beanstack_is_valid_date($value)) {
        throw new RuntimeException('Enter a valid expiration date.');
    }
    return $value;
}

/** Converts a stored six-decimal quantity to integer micro-units for allocation. */
function beanstack_quantity_to_micros(mixed $quantity): int
{
    $formatted = beanstack_quantity_for_storage((float)$quantity);
    if (!preg_match('/^(\d+)\.(\d{6})$/D', $formatted, $matches) || strlen($matches[1]) > 10) {
        throw new RuntimeException('An inventory quantity is outside the supported batch range.');
    }

    return ((int)$matches[1] * 1000000) + (int)$matches[2];
}

/** Formats integer micro-units as a DECIMAL(18,6)-compatible string. */
function beanstack_micros_to_quantity(int $quantity): string
{
    if ($quantity < 0) {
        throw new RuntimeException('A batch allocation cannot be negative.');
    }

    return intdiv($quantity, 1000000) . '.' . str_pad((string)($quantity % 1000000), 6, '0', STR_PAD_LEFT);
}

/** Creates a tracked receipt batch and returns its database ID. */
function beanstack_create_tracked_stock_batch(
    PDO $pdo,
    int $ingredientId,
    string $quantity,
    int $userId,
    ?string $expirationDate,
    int $transactionId
): int {
    $insert = $pdo->prepare(
        'INSERT INTO stock_batches
         (ingredient_id,received_quantity,remaining_quantity,expiration_date,received_by,source_transaction_id)
         VALUES (?,?,?,?,?,?)'
    );
    $insert->execute([$ingredientId, $quantity, $quantity, $expirationDate, $userId, $transactionId]);

    return (int)$pdo->lastInsertId();
}

/** Stores the batch/legacy quantities associated with an inventory transaction. */
function beanstack_save_batch_allocations(PDO $pdo, int $transactionId, array $allocations): void
{
    if ($allocations === []) {
        return;
    }

    $insert = $pdo->prepare(
        'INSERT INTO inventory_transaction_batch_allocations
         (transaction_id,batch_id,quantity,expiration_date_snapshot,is_legacy)
         VALUES (?,?,?,?,?)'
    );
    foreach ($allocations as $allocation) {
        $quantity = (string)$allocation['quantity'];
        if (beanstack_quantity_to_micros($quantity) <= 0) {
            continue;
        }
        $insert->execute([
            $transactionId,
            $allocation['batch_id'],
            $quantity,
            $allocation['expiration_date_snapshot'],
            !empty($allocation['is_legacy']) ? 1 : 0,
        ]);
    }
}

/** Applies an expiration date to on-hand stock that does not already have one. */
function beanstack_assign_expiration_to_undated_stock(
    PDO $pdo,
    int $ingredientId,
    string $stock,
    string $unit,
    string $name,
    int $userId,
    string $expirationDate
): string {
    if (!beanstack_is_valid_date($expirationDate)) {
        throw new RuntimeException('Enter a valid expiration date.');
    }

    if (!is_numeric($stock) || !is_finite((float)$stock) || (float)$stock <= 0) {
        throw new RuntimeException('There is no on-hand stock to assign an expiration date to.');
    }
    $stockMicros = beanstack_quantity_to_micros($stock);

    $batchStmt = $pdo->prepare(
        'SELECT id,remaining_quantity,expiration_date
         FROM stock_batches
         WHERE ingredient_id=? AND source_transaction_id IS NOT NULL AND remaining_quantity>0
         ORDER BY id FOR UPDATE'
    );
    $batchStmt->execute([$ingredientId]);
    $batches = $batchStmt->fetchAll(PDO::FETCH_ASSOC);
    $trackedMicros = 0;
    $undatedBatches = [];
    foreach ($batches as $batch) {
        $batchMicros = beanstack_quantity_to_micros($batch['remaining_quantity']);
        if ($batchMicros > $stockMicros - $trackedMicros) {
            throw new RuntimeException('Tracked batch balances exceed current stock. Review the ingredient batches before assigning an expiration date.');
        }
        $trackedMicros += $batchMicros;
        if ($batch['expiration_date'] === null) {
            $undatedBatches[] = $batch;
        }
    }

    $untrackedMicros = $stockMicros - $trackedMicros;
    $undatedMicros = 0;
    foreach ($undatedBatches as $batch) {
        $undatedMicros += beanstack_quantity_to_micros($batch['remaining_quantity']);
    }
    $assignedMicros = $untrackedMicros + $undatedMicros;
    if ($assignedMicros <= 0) {
        throw new RuntimeException('All on-hand stock already has an expiration date.');
    }

    $assignedQuantity = beanstack_micros_to_quantity($assignedMicros);
    $remarks = 'Expiration date assigned to undated stock; ' . $assignedQuantity . ' ' . $unit
        . ' assigned expiration ' . $expirationDate . '. Stock quantity unchanged.';
    if (strlen($remarks) > 255) {
        throw new RuntimeException('Expiration details exceed the transaction log limit; no changes were saved.');
    }

    $transactionStmt = $pdo->prepare(
        "INSERT INTO inventory_transactions
         (ingredient_id,user_id,transaction_type,quantity,remarks,ingredient_name_snapshot,ingredient_unit_snapshot,
          stock_before_snapshot,stock_after_snapshot,stock_before_unit_snapshot,stock_after_unit_snapshot)
         VALUES (?,?,'Adjustment',0,?,?,?,?,?,?,?)"
    );
    $transactionStmt->execute([
        $ingredientId,
        $userId,
        $remarks,
        $name,
        $unit,
        $stock,
        $stock,
        $unit,
        $unit,
    ]);
    $transactionId = (int)$pdo->lastInsertId();
    if ($transactionId <= 0) {
        throw new RuntimeException('The expiration update could not be recorded.');
    }

    $allocations = [];
    $updateBatch = $pdo->prepare(
        'UPDATE stock_batches SET expiration_date=?
         WHERE id=? AND ingredient_id=? AND source_transaction_id IS NOT NULL
           AND expiration_date IS NULL AND remaining_quantity=?'
    );
    foreach ($undatedBatches as $batch) {
        $updateBatch->execute([
            $expirationDate,
            (int)$batch['id'],
            $ingredientId,
            (string)$batch['remaining_quantity'],
        ]);
        if ($updateBatch->rowCount() !== 1) {
            throw new RuntimeException('A stock batch changed while its expiration date was being updated. Retry the edit.');
        }
        $allocations[] = [
            'batch_id' => (int)$batch['id'],
            'quantity' => (string)$batch['remaining_quantity'],
            'expiration_date_snapshot' => $expirationDate,
            'is_legacy' => false,
        ];
    }

    if ($untrackedMicros > 0) {
        $untrackedQuantity = beanstack_micros_to_quantity($untrackedMicros);
        $batchId = beanstack_create_tracked_stock_batch(
            $pdo,
            $ingredientId,
            $untrackedQuantity,
            $userId,
            $expirationDate,
            $transactionId
        );
        $allocations[] = [
            'batch_id' => $batchId,
            'quantity' => $untrackedQuantity,
            'expiration_date_snapshot' => $expirationDate,
            'is_legacy' => false,
        ];
    }

    beanstack_save_batch_allocations($pdo, $transactionId, $allocations);

    return $assignedQuantity;
}

/**
 * Consumes tracked batches earliest-expiration-first, leaving older untracked stock untouched.
 * Any remainder is recorded as legacy stock because its expiration cannot be established.
 */
function beanstack_consume_tracked_stock_batches(
    PDO $pdo,
    int $ingredientId,
    string $quantity,
    string $stockBefore
): array {
    $remainingMicros = beanstack_quantity_to_micros($quantity);
    $stockBeforeMicros = beanstack_quantity_to_micros($stockBefore);
    if ($remainingMicros <= 0 || $remainingMicros > $stockBeforeMicros) {
        throw new RuntimeException('The batch deduction does not match the available stock.');
    }

    $batchStmt = $pdo->prepare(
        'SELECT id,remaining_quantity,expiration_date
         FROM stock_batches
         WHERE ingredient_id=? AND source_transaction_id IS NOT NULL AND remaining_quantity>0
         ORDER BY expiration_date IS NULL,expiration_date,received_at,id
         FOR UPDATE'
    );
    $batchStmt->execute([$ingredientId]);
    $batches = $batchStmt->fetchAll(PDO::FETCH_ASSOC);
    $trackedMicros = 0;
    foreach ($batches as $batch) {
        $trackedMicros += beanstack_quantity_to_micros($batch['remaining_quantity']);
    }
    if ($trackedMicros > $stockBeforeMicros) {
        throw new RuntimeException('Tracked batch balances exceed current stock. Review the ingredient batches before recording another deduction.');
    }

    $updateBatch = $pdo->prepare(
        'UPDATE stock_batches
         SET remaining_quantity=remaining_quantity-CAST(? AS DECIMAL(18,6))
         WHERE id=? AND remaining_quantity>=CAST(? AS DECIMAL(18,6))'
    );
    $allocations = [];
    foreach ($batches as $batch) {
        if ($remainingMicros <= 0) {
            break;
        }
        $availableMicros = beanstack_quantity_to_micros($batch['remaining_quantity']);
        $usedMicros = min($availableMicros, $remainingMicros);
        if ($usedMicros <= 0) {
            continue;
        }
        $used = beanstack_micros_to_quantity($usedMicros);
        $updateBatch->execute([$used, (int)$batch['id'], $used]);
        if ($updateBatch->rowCount() !== 1) {
            throw new RuntimeException('A stock batch changed while the deduction was being recorded. Retry the transaction.');
        }
        $allocations[] = [
            'batch_id' => (int)$batch['id'],
            'quantity' => $used,
            'expiration_date_snapshot' => $batch['expiration_date'],
            'is_legacy' => false,
        ];
        $remainingMicros -= $usedMicros;
    }

    if ($remainingMicros > 0) {
        $allocations[] = [
            'batch_id' => null,
            'quantity' => beanstack_micros_to_quantity($remainingMicros),
            'expiration_date_snapshot' => null,
            'is_legacy' => true,
        ];
    }

    return $allocations;
}

/** Restores a cancelled order's original batch quantities where that history is available. */
function beanstack_restore_transaction_batches(
    PDO $pdo,
    int $originalTransactionId,
    int $reversalTransactionId,
    int $ingredientId,
    string $reversalQuantity,
    string $currentUnit,
    int $userId
): void {
    $allocationStmt = $pdo->prepare(
        'SELECT a.batch_id,a.quantity,a.expiration_date_snapshot,a.is_legacy,t.ingredient_unit_snapshot
         FROM inventory_transaction_batch_allocations a
         JOIN inventory_transactions t ON t.id=a.transaction_id
         WHERE a.transaction_id=?
         ORDER BY a.id'
    );
    $allocationStmt->execute([$originalTransactionId]);
    $originalAllocations = $allocationStmt->fetchAll(PDO::FETCH_ASSOC);
    $remainingMicros = beanstack_quantity_to_micros($reversalQuantity);

    if ($originalAllocations === []) {
        $batchId = beanstack_create_tracked_stock_batch(
            $pdo,
            $ingredientId,
            $reversalQuantity,
            $userId,
            null,
            $reversalTransactionId
        );
        beanstack_save_batch_allocations($pdo, $reversalTransactionId, [[
            'batch_id' => $batchId,
            'quantity' => $reversalQuantity,
            'expiration_date_snapshot' => null,
            'is_legacy' => false,
        ]]);
        return;
    }

    $batchLock = $pdo->prepare(
        'SELECT id,received_quantity,remaining_quantity
         FROM stock_batches WHERE id=? AND ingredient_id=? FOR UPDATE'
    );
    $increaseBatch = $pdo->prepare(
        'UPDATE stock_batches
         SET remaining_quantity=remaining_quantity+CAST(? AS DECIMAL(18,6))
         WHERE id=? AND ingredient_id=?'
    );
    $restoredAllocations = [];

    foreach ($originalAllocations as $allocation) {
        $sourceUnit = (string)($allocation['ingredient_unit_snapshot'] ?? '');
        if ($sourceUnit === '') {
            throw new RuntimeException('The original stock transaction has no unit snapshot; its batch cannot be restored safely.');
        }
        $converted = beanstack_convert_quantity((float)$allocation['quantity'], $sourceUnit, $currentUnit);
        if ($converted === null) {
            throw new RuntimeException('The original stock batch uses an incompatible unit; no order reversal was applied.');
        }
        $convertedQuantity = beanstack_quantity_for_storage(round($converted, 6, PHP_ROUND_HALF_UP));
        $convertedMicros = beanstack_quantity_to_micros($convertedQuantity);
        if ($convertedMicros <= 0) {
            continue;
        }
        if ($convertedMicros > $remainingMicros) {
            throw new RuntimeException('The original batch allocations exceed the order deduction; no reversal was applied.');
        }
        $remainingMicros -= $convertedMicros;

        $batchId = $allocation['batch_id'] === null ? null : (int)$allocation['batch_id'];
        $expirationDate = $allocation['expiration_date_snapshot'];
        $isLegacy = (bool)$allocation['is_legacy'];
        if ($batchId !== null) {
            $batchLock->execute([$batchId, $ingredientId]);
            $batch = $batchLock->fetch(PDO::FETCH_ASSOC);
            if ($batch) {
                $nextRemaining = beanstack_quantity_to_micros($batch['remaining_quantity']) + $convertedMicros;
                if ($nextRemaining > beanstack_quantity_to_micros($batch['received_quantity'])) {
                    throw new RuntimeException('A batch restoration would exceed its received quantity. Review this ingredient before cancelling the order.');
                }
                $increaseBatch->execute([$convertedQuantity, $batchId, $ingredientId]);
                if ($increaseBatch->rowCount() !== 1) {
                    throw new RuntimeException('A stock batch could not be restored. Retry the order cancellation.');
                }
            } else {
                $batchId = beanstack_create_tracked_stock_batch(
                    $pdo,
                    $ingredientId,
                    $convertedQuantity,
                    $userId,
                    $expirationDate,
                    $reversalTransactionId
                );
            }
        } elseif ($expirationDate !== null || !$isLegacy) {
            $batchId = beanstack_create_tracked_stock_batch(
                $pdo,
                $ingredientId,
                $convertedQuantity,
                $userId,
                $expirationDate,
                $reversalTransactionId
            );
            $isLegacy = false;
        }

        $restoredAllocations[] = [
            'batch_id' => $batchId,
            'quantity' => $convertedQuantity,
            'expiration_date_snapshot' => $expirationDate,
            'is_legacy' => $isLegacy,
        ];
    }

    if ($remainingMicros > 0) {
        $remainder = beanstack_micros_to_quantity($remainingMicros);
        $batchId = beanstack_create_tracked_stock_batch(
            $pdo,
            $ingredientId,
            $remainder,
            $userId,
            null,
            $reversalTransactionId
        );
        $restoredAllocations[] = [
            'batch_id' => $batchId,
            'quantity' => $remainder,
            'expiration_date_snapshot' => null,
            'is_legacy' => false,
        ];
    }

    beanstack_save_batch_allocations($pdo, $reversalTransactionId, $restoredAllocations);
}

/** Converts only app-managed batch balances when an ingredient's unit is changed. */
function beanstack_convert_tracked_batch_quantities(PDO $pdo, int $ingredientId, float $factor): int
{
    $batchStmt = $pdo->prepare(
        'SELECT id,received_quantity,remaining_quantity
         FROM stock_batches
         WHERE ingredient_id=? AND source_transaction_id IS NOT NULL
         ORDER BY id FOR UPDATE'
    );
    $batchStmt->execute([$ingredientId]);
    $batches = $batchStmt->fetchAll(PDO::FETCH_ASSOC);
    $updateBatch = $pdo->prepare(
        'UPDATE stock_batches SET received_quantity=?,remaining_quantity=? WHERE id=?'
    );

    foreach ($batches as $batch) {
        $received = (float)$batch['received_quantity'] * $factor;
        $remaining = (float)$batch['remaining_quantity'] * $factor;
        if (!is_finite($received) || !is_finite($remaining)
            || $received > 9999999999.999999 || $remaining > 9999999999.999999) {
            throw new RuntimeException('Converted batch quantities exceed the supported inventory range.');
        }
        $updateBatch->execute([
            beanstack_quantity_for_storage($received),
            beanstack_quantity_for_storage($remaining),
            (int)$batch['id'],
        ]);
        if ($updateBatch->rowCount() !== 1) {
            throw new RuntimeException('A tracked batch could not be converted. No ingredient changes were saved.');
        }
    }

    return count($batches);
}
