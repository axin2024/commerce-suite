<?php

declare(strict_types=1);

return static function (PDO $db, Migrator $migration): void {
    if (!$migration->hasColumn('storefront_media', 'withdrawn_at')) {
        $db->exec('ALTER TABLE storefront_media
            ADD withdrawn_at DATETIME NULL,
            ADD withdrawn_by BIGINT UNSIGNED NULL,
            ADD FOREIGN KEY (withdrawn_by) REFERENCES users(id)');
    }
    $db->exec("CREATE TABLE IF NOT EXISTS product_release_details (
        release_id BIGINT UNSIGNED NOT NULL,
        position TINYINT UNSIGNED NOT NULL,
        media_id BIGINT UNSIGNED NULL,
        alt VARCHAR(160) NOT NULL DEFAULT '',
        description VARCHAR(1200) NOT NULL DEFAULT '',
        PRIMARY KEY (release_id,position),
        KEY detail_media_release (media_id,release_id),
        FOREIGN KEY (release_id) REFERENCES product_releases(id),
        FOREIGN KEY (media_id) REFERENCES storefront_media(id)
    ) ENGINE=InnoDB");
};
