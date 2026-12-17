<?php

function ensure_category_collection_column(PDO $pdo): void
{
    $column = $pdo->query("SHOW COLUMNS FROM categories LIKE 'collection_slug'")->fetch(PDO::FETCH_ASSOC);
    if (!$column) {
        $pdo->exec("ALTER TABLE categories ADD COLUMN collection_slug VARCHAR(255) NOT NULL DEFAULT '' AFTER sub_category");
    }
}
