<?php
declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS sale_exchanges (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        buyer_id BIGINT UNSIGNED NOT NULL, shop_id BIGINT UNSIGNED NOT NULL,
        item_id BIGINT UNSIGNED NOT NULL, replacement_id BIGINT UNSIGNED NOT NULL, release_id BIGINT UNSIGNED NOT NULL,
        warehouse_id BIGINT UNSIGNED NOT NULL, return_address VARCHAR(250) NOT NULL,
        request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        token CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
        original_credit INT UNSIGNED NOT NULL, replacement_price INT UNSIGNED NOT NULL,
        cash_delta INT NOT NULL, point_credit INT UNSIGNED NOT NULL DEFAULT 0,
        point_restore INT UNSIGNED NOT NULL DEFAULT 0, commission_delta INT NOT NULL,
        provider VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        payment_reference VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        receipt_reference VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NULL,
        state ENUM('await_return','in_transit','await_payment','ready','shipped','cancelled','rejected') NOT NULL,
        return_tracking VARCHAR(100) NULL, ship_tracking VARCHAR(100) NULL, inspection VARCHAR(250) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, inspected_at DATETIME NULL,
        settled_at DATETIME NULL, shipped_at DATETIME NULL,
        UNIQUE KEY buyer_request (buyer_id,request_key), UNIQUE KEY channel_receipt(provider,receipt_reference),
        KEY item_state(item_id,state), KEY shop_queue(shop_id,state,id),
        FOREIGN KEY(item_id) REFERENCES order_items(id), FOREIGN KEY(replacement_id) REFERENCES products(id),
        FOREIGN KEY(release_id) REFERENCES product_releases(id), FOREIGN KEY(warehouse_id) REFERENCES warehouses(id)
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS exchange_demo_transfers (
        token CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
        reference VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
        amount INT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB");
};
