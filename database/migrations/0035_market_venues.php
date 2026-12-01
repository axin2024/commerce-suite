<?php
declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS market_venues (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(100) NOT NULL,
        intro VARCHAR(240) NOT NULL,
        timezone VARCHAR(64) NOT NULL,
        starts_at DATETIME NOT NULL,
        ends_at DATETIME NOT NULL,
        cover_product BIGINT UNSIGNED NOT NULL REFERENCES products(id),
        sections JSON NOT NULL,
        created_by BIGINT UNSIGNED NOT NULL REFERENCES users(id),
        published_at DATETIME NULL,
        INDEX venue_schedule (starts_at,ends_at),
        CHECK (ends_at > starts_at)
    ) ENGINE=InnoDB");
};
