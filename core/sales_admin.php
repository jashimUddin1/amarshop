<?php

function ensure_sales_return_tables(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS sales_returns (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            return_code VARCHAR(40) NOT NULL,
            sale_id INT NOT NULL,
            total_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            refunded_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            reason VARCHAR(500) DEFAULT NULL,
            created_by_admin_id BIGINT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_sales_returns_code (return_code),
            KEY idx_sales_returns_sale (sale_id, created_at),
            CONSTRAINT fk_sales_returns_sale FOREIGN KEY (sale_id) REFERENCES sales (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS sales_return_items (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            return_id BIGINT UNSIGNED NOT NULL,
            sale_item_id INT NOT NULL,
            product_id INT NOT NULL DEFAULT 0,
            quantity INT UNSIGNED NOT NULL,
            unit_price DECIMAL(12,2) NOT NULL,
            line_total DECIMAL(12,2) NOT NULL,
            PRIMARY KEY (id),
            KEY idx_sales_return_items_return (return_id, id),
            KEY idx_sales_return_items_sale_item (sale_item_id),
            CONSTRAINT fk_sales_return_items_return FOREIGN KEY (return_id) REFERENCES sales_returns (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
    ");
}
