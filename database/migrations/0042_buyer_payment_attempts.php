<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS buyer_payment_attempts (
        order_id BIGINT UNSIGNED PRIMARY KEY,
        provider VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        failure_reference VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NULL,
        failed_at DATETIME NULL,
        UNIQUE KEY buyer_payment_failure_reference (provider,failure_reference),
        FOREIGN KEY (order_id) REFERENCES orders(id)
    ) ENGINE=InnoDB");
};
