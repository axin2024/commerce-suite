<?php

declare(strict_types=1);

return static function (PDO $db, Migrator $migration): void {
    if (!$migration->hasColumn('product_releases', 'review_fields')) {
        $db->exec("ALTER TABLE product_releases
            MODIFY state ENUM('legacy','pending','approved','rejected','withdrawn','draft','needs_changes') NOT NULL,
            ADD review_fields JSON NULL,
            ADD review_base_id BIGINT UNSIGNED NULL,
            ADD draft_origin_id BIGINT UNSIGNED NULL,
            ADD FOREIGN KEY (review_base_id) REFERENCES product_releases(id),
            ADD FOREIGN KEY (draft_origin_id) REFERENCES product_releases(id)");
    }
    if (!$migration->hasColumn('storefront_revisions', 'review_fields')) {
        $db->exec("ALTER TABLE storefront_revisions
            MODIFY state ENUM('draft','pending','approved','rejected','withdrawn','needs_changes') NOT NULL,
            ADD review_fields JSON NULL,
            ADD review_base_id BIGINT UNSIGNED NULL,
            ADD pending_shop_id BIGINT UNSIGNED GENERATED ALWAYS AS (IF(state='pending',shop_id,NULL)) STORED,
            ADD UNIQUE KEY storefront_one_pending (pending_shop_id),
            ADD FOREIGN KEY (review_base_id) REFERENCES storefront_revisions(id)");
    }
    $db->exec("UPDATE product_releases r JOIN products p ON p.id=r.product_id
        SET r.review_base_id=p.release_id WHERE r.state='pending' AND r.review_base_id IS NULL AND p.release_id IS NOT NULL");
    $db->exec("UPDATE storefront_revisions r JOIN storefront_live l ON l.shop_id=r.shop_id
        SET r.review_base_id=l.revision_id WHERE r.state='pending' AND r.review_base_id IS NULL");
};
