<?php
declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS venue_offers (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        venue_id BIGINT UNSIGNED NOT NULL, product_id BIGINT UNSIGNED NOT NULL,
        release_id BIGINT UNSIGNED NOT NULL, price INT UNSIGNED NOT NULL,
        quota INT UNSIGNED NOT NULL, used INT UNSIGNED NOT NULL DEFAULT 0,
        state ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
        UNIQUE KEY venue_sku (venue_id,product_id),
        FOREIGN KEY (venue_id) REFERENCES market_venues(id),
        FOREIGN KEY (product_id) REFERENCES products(id),
        CHECK (price>0 AND quota>0 AND used<=quota)
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS venue_order_allocations (
        item_id BIGINT UNSIGNED PRIMARY KEY, offer_id BIGINT UNSIGNED NOT NULL,
        quantity INT UNSIGNED NOT NULL, saving INT UNSIGNED NOT NULL, released BOOLEAN NOT NULL DEFAULT 0,
        FOREIGN KEY (item_id) REFERENCES order_items(id), FOREIGN KEY (offer_id) REFERENCES venue_offers(id)
    ) ENGINE=InnoDB");
};
