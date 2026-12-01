<?php
declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS market_wishes (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        buyer_id BIGINT UNSIGNED NOT NULL,
        product_id BIGINT UNSIGNED NOT NULL,
        location_id BIGINT UNSIGNED NOT NULL,
        notify_enabled BOOLEAN NOT NULL,
        UNIQUE KEY wish_selection (buyer_id,product_id,location_id),
        KEY wish_stock (product_id,location_id,notify_enabled),
        FOREIGN KEY (buyer_id) REFERENCES users(id),
        FOREIGN KEY (product_id) REFERENCES products(id),
        FOREIGN KEY (location_id) REFERENCES pickup_locations(id)
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS market_restock_notices (
        wish_id BIGINT UNSIGNED NOT NULL,
        stock_version BIGINT UNSIGNED NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (wish_id,stock_version),
        FOREIGN KEY (wish_id) REFERENCES market_wishes(id) ON DELETE CASCADE
    ) ENGINE=InnoDB");
};
