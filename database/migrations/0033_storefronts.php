<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS storefront_media (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        shop_id BIGINT UNSIGNED NOT NULL,
        mime VARCHAR(16) NOT NULL,
        alt VARCHAR(160) NOT NULL,
        width SMALLINT UNSIGNED NOT NULL,
        height SMALLINT UNSIGNED NOT NULL,
        content MEDIUMBLOB NOT NULL,
        uploaded_by BIGINT UNSIGNED NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY media_shop (shop_id,id),
        FOREIGN KEY (shop_id) REFERENCES shops(id),
        FOREIGN KEY (uploaded_by) REFERENCES users(id)
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS storefront_revisions (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        shop_id BIGINT UNSIGNED NOT NULL,
        slug VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        title VARCHAR(100) NOT NULL,
        description VARCHAR(600) NOT NULL,
        cover_id BIGINT UNSIGNED NULL,
        sections JSON NOT NULL,
        state ENUM('draft','pending','approved','rejected','withdrawn') NOT NULL,
        updated_by BIGINT UNSIGNED NOT NULL,
        reviewed_by BIGINT UNSIGNED NULL,
        review_reason VARCHAR(250) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        reviewed_at DATETIME NULL,
        KEY storefront_shop_revision (shop_id,id),
        KEY storefront_review_queue (state,id),
        KEY storefront_cover (cover_id),
        FOREIGN KEY (shop_id) REFERENCES shops(id),
        FOREIGN KEY (cover_id) REFERENCES storefront_media(id),
        FOREIGN KEY (updated_by) REFERENCES users(id),
        FOREIGN KEY (reviewed_by) REFERENCES users(id)
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS storefront_live (
        shop_id BIGINT UNSIGNED PRIMARY KEY,
        slug VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
        revision_id BIGINT UNSIGNED NOT NULL UNIQUE,
        FOREIGN KEY (shop_id) REFERENCES shops(id),
        FOREIGN KEY (revision_id) REFERENCES storefront_revisions(id)
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS product_release_media (
        release_id BIGINT UNSIGNED NOT NULL,
        position TINYINT UNSIGNED NOT NULL,
        media_id BIGINT UNSIGNED NOT NULL,
        PRIMARY KEY (release_id,position),
        UNIQUE KEY media_once_per_release (release_id,media_id),
        KEY release_by_media (media_id,release_id),
        FOREIGN KEY (release_id) REFERENCES product_releases(id),
        FOREIGN KEY (media_id) REFERENCES storefront_media(id)
    ) ENGINE=InnoDB");
};
