<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS direct_checkout_drafts (
        id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
        buyer_id BIGINT UNSIGNED NOT NULL,
        product_id BIGINT UNSIGNED NOT NULL,
        quantity SMALLINT UNSIGNED NOT NULL,
        quote_token CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
        expires_at DATETIME NOT NULL,
        FOREIGN KEY (buyer_id) REFERENCES users(id),
        FOREIGN KEY (product_id) REFERENCES products(id),
        KEY buyer_expiry (buyer_id, expires_at)
    ) ENGINE=InnoDB");
};
