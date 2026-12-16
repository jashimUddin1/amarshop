<?php

function ensure_cash_flow_tables(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS cash_flow_entries (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            entry_type VARCHAR(10) NOT NULL,
            entry_date DATE NOT NULL,
            title VARCHAR(180) NOT NULL,
            amount DECIMAL(12,2) NOT NULL,
            note VARCHAR(500) NULL,
            created_by_admin_id BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_cash_flow_entries_date (entry_date, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}
