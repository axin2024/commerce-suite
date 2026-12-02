<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS return_payment_attempts (
        refund_id BIGINT UNSIGNED PRIMARY KEY,
        submitted_at DATETIME NULL,
        last_submit_at DATETIME NULL,
        submit_count INT UNSIGNED NOT NULL DEFAULT 0,
        last_lookup_at DATETIME NULL,
        lookup_completed_at DATETIME NULL,
        result ENUM('processing','failed') NULL,
        result_reference VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NULL,
        result_at DATETIME NULL,
        FOREIGN KEY (refund_id) REFERENCES refunds(id)
    ) ENGINE=InnoDB");
};
