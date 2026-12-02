<?php

declare(strict_types=1);

return static function (PDO $db, Migrator $migration): void {
    $db->exec('CREATE TABLE IF NOT EXISTS buyer_favorite_groups (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        buyer_id BIGINT UNSIGNED NOT NULL,
        name VARCHAR(60) NOT NULL,
        UNIQUE KEY favorite_group_name (buyer_id,name),
        UNIQUE KEY favorite_group_owner (buyer_id,id),
        FOREIGN KEY (buyer_id) REFERENCES users(id)
    ) ENGINE=InnoDB');
    $db->exec('CREATE TABLE IF NOT EXISTS buyer_favorites (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        buyer_id BIGINT UNSIGNED NOT NULL,
        series_key VARCHAR(30) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        recent_product_id BIGINT UNSIGNED NOT NULL,
        group_id BIGINT UNSIGNED NULL,
        UNIQUE KEY favorite_series (buyer_id,series_key),
        FOREIGN KEY (buyer_id,group_id) REFERENCES buyer_favorite_groups(buyer_id,id),
        FOREIGN KEY (buyer_id) REFERENCES users(id),
        FOREIGN KEY (recent_product_id) REFERENCES products(id)
    ) ENGINE=InnoDB');
    if (!$migration->hasColumn('market_wishes', 'location_key')) {
        $db->exec('ALTER TABLE market_wishes MODIFY location_id BIGINT UNSIGNED NULL,
            ADD location_key BIGINT UNSIGNED GENERATED ALWAYS AS (COALESCE(location_id,0)) STORED,
            ADD UNIQUE KEY wish_fulfillment_selection (buyer_id,product_id,location_key)');
    }
    $db->exec("INSERT INTO buyer_favorites (buyer_id,series_key,recent_product_id)
        SELECT legacy.buyer_id,legacy.series_key,legacy.product_id FROM (
            SELECT w.buyer_id,w.product_id,IF(r.family_id IS NULL,CONCAT('sku-',p.id),CONCAT('family-',r.family_id)) AS series_key,
                ROW_NUMBER() OVER (PARTITION BY w.buyer_id,r.family_id,IF(r.family_id IS NULL,p.id,0) ORDER BY w.id DESC) AS choice_rank
            FROM market_wishes w JOIN products p ON p.id=w.product_id
            LEFT JOIN product_releases r ON r.id=p.release_id WHERE w.location_id IS NOT NULL
        ) legacy WHERE legacy.choice_rank=1
        ON DUPLICATE KEY UPDATE group_id=buyer_favorites.group_id");
};
