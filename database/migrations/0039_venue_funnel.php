<?php
declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS venue_visits (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, venue_id BIGINT UNSIGNED NOT NULL,
        visitor CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, buyer_id BIGINT UNSIGNED NULL,
        visit_day DATE NOT NULL, clicked_at DATETIME(6) NULL,
        UNIQUE KEY visitor_day (visitor,visit_day,venue_id),
        KEY buyer_click (buyer_id,clicked_at), KEY visitor_click (visitor,clicked_at), KEY report_range (visit_day,venue_id),
        FOREIGN KEY (venue_id) REFERENCES market_venues(id), FOREIGN KEY (buyer_id) REFERENCES users(id)
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS venue_visit_shops (
        visit_id BIGINT UNSIGNED NOT NULL, shop_id BIGINT UNSIGNED NOT NULL, carted BOOLEAN NOT NULL DEFAULT 0,
        PRIMARY KEY (visit_id,shop_id), KEY shop_visits (shop_id,visit_id),
        FOREIGN KEY (visit_id) REFERENCES venue_visits(id), FOREIGN KEY (shop_id) REFERENCES shops(id)
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS venue_paid_orders (
        merchant_order_id BIGINT UNSIGNED PRIMARY KEY, visit_id BIGINT UNSIGNED NOT NULL, shop_id BIGINT UNSIGNED NOT NULL,
        attributed_at DATETIME(6) NOT NULL, clicked_at DATETIME(6) NOT NULL,
        FOREIGN KEY (merchant_order_id) REFERENCES merchant_orders(id),
        FOREIGN KEY (visit_id,shop_id) REFERENCES venue_visit_shops(visit_id,shop_id)
    ) ENGINE=InnoDB");
};
