<?php

declare(strict_types=1);

return static function (PDO $db, Migrator $migration): void {
    $db->exec("CREATE TABLE IF NOT EXISTS category_attribute_templates (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        category_id BIGINT UNSIGNED NOT NULL,
        base_version INT UNSIGNED NOT NULL,
        version INT UNSIGNED NULL,
        fields JSON NOT NULL,
        created_by BIGINT UNSIGNED NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        published_by BIGINT UNSIGNED NULL,
        published_at DATETIME NULL,
        UNIQUE KEY category_template_version (category_id,version),
        FOREIGN KEY (category_id) REFERENCES product_categories(id),
        FOREIGN KEY (created_by) REFERENCES users(id),
        FOREIGN KEY (published_by) REFERENCES users(id)
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS catalog_release_attributes (
        release_id BIGINT UNSIGNED PRIMARY KEY,
        template_id BIGINT UNSIGNED NOT NULL,
        series_base BIGINT UNSIGNED NULL,
        series_defaults JSON NOT NULL,
        sku_overrides JSON NOT NULL,
        updates_defaults BOOLEAN NOT NULL,
        FOREIGN KEY (release_id) REFERENCES product_releases(id),
        FOREIGN KEY (template_id) REFERENCES category_attribute_templates(id),
        FOREIGN KEY (series_base) REFERENCES product_releases(id)
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS catalog_series_attributes (
        family_id BIGINT UNSIGNED NOT NULL,
        category_id BIGINT UNSIGNED NOT NULL,
        release_id BIGINT UNSIGNED NOT NULL,
        PRIMARY KEY (family_id,category_id),
        FOREIGN KEY (family_id) REFERENCES product_families(id),
        FOREIGN KEY (category_id) REFERENCES product_categories(id),
        FOREIGN KEY (release_id) REFERENCES product_releases(id)
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS catalog_release_attribute_values (
        release_id BIGINT UNSIGNED NOT NULL,
        attribute_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        value_type ENUM('text','enum','length') NOT NULL,
        filter_value VARBINARY(600) NOT NULL,
        PRIMARY KEY (release_id,attribute_key),
        KEY catalog_attribute_lookup (attribute_key,value_type,filter_value,release_id),
        FOREIGN KEY (release_id) REFERENCES catalog_release_attributes(release_id)
    ) ENGINE=InnoDB");
};
