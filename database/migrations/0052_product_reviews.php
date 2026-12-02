<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS product_reviews (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        order_item_id BIGINT UNSIGNED NOT NULL UNIQUE,
        buyer_id BIGINT UNSIGNED NOT NULL,
        shop_id BIGINT UNSIGNED NOT NULL,
        product_id BIGINT UNSIGNED NOT NULL,
        family_id BIGINT UNSIGNED NULL,
        sku VARCHAR(64) NOT NULL,
        color VARCHAR(80) NOT NULL,
        size VARCHAR(80) NOT NULL,
        rating TINYINT UNSIGNED NOT NULL CHECK (rating BETWEEN 1 AND 5),
        body VARCHAR(1200) NOT NULL,
        state ENUM('public','hidden') NOT NULL DEFAULT 'public',
        content_version INT UNSIGNED NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY review_product (product_id,state,id),
        KEY review_family (shop_id,family_id,state,id),
        KEY review_buyer (buyer_id,id),
        KEY review_shop (shop_id,state,id),
        FOREIGN KEY (order_item_id) REFERENCES order_items(id),
        FOREIGN KEY (buyer_id) REFERENCES users(id),
        FOREIGN KEY (shop_id) REFERENCES shops(id),
        FOREIGN KEY (product_id) REFERENCES products(id),
        FOREIGN KEY (family_id) REFERENCES product_families(id)
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS product_review_images (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        review_id BIGINT UNSIGNED NOT NULL,
        position TINYINT UNSIGNED NOT NULL,
        state ENUM('pending','public','hidden') NOT NULL DEFAULT 'pending',
        width SMALLINT UNSIGNED NOT NULL,
        height SMALLINT UNSIGNED NOT NULL,
        content MEDIUMBLOB NOT NULL,
        UNIQUE KEY review_image_position (review_id,position),
        FOREIGN KEY (review_id) REFERENCES product_reviews(id)
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS product_review_replies (
        review_id BIGINT UNSIGNED NOT NULL,
        version INT UNSIGNED NOT NULL,
        merchant_id BIGINT UNSIGNED NOT NULL,
        body VARCHAR(1200) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (review_id,version),
        FOREIGN KEY (review_id) REFERENCES product_reviews(id),
        FOREIGN KEY (merchant_id) REFERENCES users(id)
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS product_review_decisions (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        review_id BIGINT UNSIGNED NOT NULL,
        image_id BIGINT UNSIGNED NULL,
        reviewer_id BIGINT UNSIGNED NOT NULL,
        content_version INT UNSIGNED NOT NULL,
        old_state ENUM('pending','public','hidden') NOT NULL,
        new_state ENUM('public','hidden') NOT NULL,
        reason VARCHAR(400) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY review_decision_version (review_id,content_version),
        FOREIGN KEY (review_id) REFERENCES product_reviews(id),
        FOREIGN KEY (image_id) REFERENCES product_review_images(id),
        FOREIGN KEY (reviewer_id) REFERENCES users(id)
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS product_review_reports (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        review_id BIGINT UNSIGNED NOT NULL,
        image_id BIGINT UNSIGNED NULL,
        target_key BIGINT UNSIGNED GENERATED ALWAYS AS (COALESCE(image_id,0)) STORED,
        reporter_id BIGINT UNSIGNED NOT NULL,
        content_version INT UNSIGNED NOT NULL,
        reason VARCHAR(400) NOT NULL,
        decision_id BIGINT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY review_report_once (review_id,target_key,reporter_id),
        KEY review_report_queue (decision_id,review_id),
        FOREIGN KEY (review_id) REFERENCES product_reviews(id),
        FOREIGN KEY (image_id) REFERENCES product_review_images(id),
        FOREIGN KEY (reporter_id) REFERENCES users(id),
        FOREIGN KEY (decision_id) REFERENCES product_review_decisions(id)
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS product_review_appeals (
        decision_id BIGINT UNSIGNED PRIMARY KEY,
        buyer_id BIGINT UNSIGNED NOT NULL,
        body VARCHAR(400) NOT NULL,
        resolved_by BIGINT UNSIGNED NULL,
        response VARCHAR(400) NULL,
        resolution ENUM('upheld','restored','superseded') NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        resolved_at DATETIME NULL,
        FOREIGN KEY (decision_id) REFERENCES product_review_decisions(id),
        FOREIGN KEY (buyer_id) REFERENCES users(id),
        FOREIGN KEY (resolved_by) REFERENCES users(id)
    ) ENGINE=InnoDB");
};
