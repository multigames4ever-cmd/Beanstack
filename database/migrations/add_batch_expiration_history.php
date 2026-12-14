<?php

/* Adds durable batch allocation and stock-balance snapshots for ingredient history. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run this migration from the command line.\n");
}

require_once __DIR__ . '/../../config/config.php';

try {
    $requiredTables = ['ingredients', 'inventory_transactions', 'stock_batches', 'users'];
    $tableCheck = $pdo->prepare(
        'SELECT ENGINE FROM information_schema.TABLES
         WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?'
    );
    foreach ($requiredTables as $table) {
        $tableCheck->execute([$table]);
        if ($tableCheck->fetchColumn() !== 'InnoDB') {
            throw new RuntimeException("Expected {$table} to exist and use InnoDB.");
        }
    }

    $columnCheck = $pdo->prepare(
        'SELECT LOWER(COLUMN_TYPE),IS_NULLABLE
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?'
    );
    $columnsToAdd = [
        'inventory_transactions' => [
            'stock_before_snapshot' => ['DECIMAL(18,6) DEFAULT NULL', 'decimal(18,6)'],
            'stock_after_snapshot' => ['DECIMAL(18,6) DEFAULT NULL', 'decimal(18,6)'],
            'stock_before_unit_snapshot' => ['VARCHAR(30) DEFAULT NULL', 'varchar(30)'],
            'stock_after_unit_snapshot' => ['VARCHAR(30) DEFAULT NULL', 'varchar(30)'],
        ],
        'stock_batches' => [
            'source_transaction_id' => ['INT(11) DEFAULT NULL', 'int'],
        ],
    ];
    foreach ($columnsToAdd as $table => $columns) {
        foreach ($columns as $column => [$definition, $expectedType]) {
            $columnCheck->execute([$table, $column]);
            $existing = $columnCheck->fetch(PDO::FETCH_NUM);
            if ($existing === false) {
                $pdo->exec(
                    'ALTER TABLE `' . $table . '` ADD COLUMN `' . $column . '` ' . $definition
                );
                continue;
            }
            $matchingType = $existing[0] === $expectedType
                || ($expectedType === 'int' && $existing[0] === 'int(11)');
            if (!$matchingType || $existing[1] !== 'YES') {
                throw new RuntimeException("{$table}.{$column} exists with an unexpected definition; inspect the schema.");
            }
        }
    }

    $indexCheck = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=?'
    );
    $foreignKeyCheck = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
         WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME=? AND CONSTRAINT_NAME=?'
    );
    $addIndex = static function (PDO $pdo, PDOStatement $indexCheck, string $table, string $index, string $definition): void {
        $indexCheck->execute([$table, $index]);
        if ((int)$indexCheck->fetchColumn() === 0) {
            $pdo->exec('ALTER TABLE `' . $table . '` ADD ' . $definition);
        }
    };
    $addForeignKey = static function (PDO $pdo, PDOStatement $foreignKeyCheck, string $table, string $constraint, string $definition): void {
        $foreignKeyCheck->execute([$table, $constraint]);
        if ((int)$foreignKeyCheck->fetchColumn() === 0) {
            $pdo->exec('ALTER TABLE `' . $table . '` ADD CONSTRAINT `' . $constraint . '` ' . $definition);
        }
    };

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS inventory_transaction_batch_allocations (
            id INT(11) NOT NULL AUTO_INCREMENT,
            transaction_id INT(11) NOT NULL,
            batch_id INT(11) DEFAULT NULL,
            quantity DECIMAL(18,6) NOT NULL,
            expiration_date_snapshot DATE DEFAULT NULL,
            is_legacy TINYINT(1) NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY idx_itba_transaction (transaction_id),
            KEY idx_itba_batch (batch_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $allocationTableCheck = $pdo->prepare(
        'SELECT ENGINE FROM information_schema.TABLES
         WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?'
    );
    $allocationTableCheck->execute(['inventory_transaction_batch_allocations']);
    if ($allocationTableCheck->fetchColumn() !== 'InnoDB') {
        throw new RuntimeException('inventory_transaction_batch_allocations must use InnoDB.');
    }
    foreach ([
        'id' => ['int', 'NO'],
        'transaction_id' => ['int', 'NO'],
        'batch_id' => ['int', 'YES'],
        'quantity' => ['decimal(18,6)', 'NO'],
        'expiration_date_snapshot' => ['date', 'YES'],
        'is_legacy' => ['tinyint(1)', 'NO'],
    ] as $column => [$expectedType, $nullable]) {
        $columnCheck->execute(['inventory_transaction_batch_allocations', $column]);
        $existing = $columnCheck->fetch(PDO::FETCH_NUM);
        $matchingType = $existing !== false
            && ($existing[0] === $expectedType || ($expectedType === 'int' && $existing[0] === 'int(11)'));
        if (!$matchingType || $existing[1] !== $nullable) {
            throw new RuntimeException(
                "inventory_transaction_batch_allocations.{$column} has an unexpected definition; inspect the schema."
            );
        }
    }
    $allocationIdExtraCheck = $pdo->prepare(
        'SELECT EXTRA FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?'
    );
    $allocationIdExtraCheck->execute(['inventory_transaction_batch_allocations', 'id']);
    if (stripos((string)$allocationIdExtraCheck->fetchColumn(), 'auto_increment') === false) {
        throw new RuntimeException('inventory_transaction_batch_allocations.id must be AUTO_INCREMENT.');
    }
    $allocationPrimaryCheck = $pdo->prepare(
        "SELECT COUNT(*),SUM(CASE WHEN COLUMN_NAME='id' AND SEQ_IN_INDEX=1 THEN 1 ELSE 0 END)
         FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME='PRIMARY'"
    );
    $allocationPrimaryCheck->execute(['inventory_transaction_batch_allocations']);
    $primaryDetails = $allocationPrimaryCheck->fetch(PDO::FETCH_NUM);
    if ((int)$primaryDetails[0] !== 1 || (int)$primaryDetails[1] !== 1) {
        throw new RuntimeException('inventory_transaction_batch_allocations.id must be the primary key.');
    }
    $addIndex($pdo, $indexCheck, 'inventory_transaction_batch_allocations', 'idx_itba_transaction', 'KEY `idx_itba_transaction` (`transaction_id`)');
    $addIndex($pdo, $indexCheck, 'inventory_transaction_batch_allocations', 'idx_itba_batch', 'KEY `idx_itba_batch` (`batch_id`)');
    $addIndex($pdo, $indexCheck, 'stock_batches', 'idx_batch_source_transaction', 'KEY `idx_batch_source_transaction` (`source_transaction_id`)');
    $addForeignKey(
        $pdo,
        $foreignKeyCheck,
        'stock_batches',
        'fk_stock_batch_source_transaction',
        'FOREIGN KEY (`source_transaction_id`) REFERENCES `inventory_transactions` (`id`) ON DELETE SET NULL'
    );
    $addForeignKey(
        $pdo,
        $foreignKeyCheck,
        'inventory_transaction_batch_allocations',
        'fk_itba_transaction',
        'FOREIGN KEY (`transaction_id`) REFERENCES `inventory_transactions` (`id`) ON DELETE CASCADE'
    );
    $addForeignKey(
        $pdo,
        $foreignKeyCheck,
        'inventory_transaction_batch_allocations',
        'fk_itba_batch',
        'FOREIGN KEY (`batch_id`) REFERENCES `stock_batches` (`id`) ON DELETE SET NULL'
    );

    fwrite(STDOUT, "Migration complete: ingredient transactions retain stock balances and batch expiration history.\n");
    fwrite(STDOUT, "Existing stock batches were left unchanged and remain untracked unless linked to a new receipt transaction.\n");
} catch (Throwable $exception) {
    fwrite(STDERR, "Migration failed: " . $exception->getMessage() . "\n");
    exit(1);
}
