<?php

declare(strict_types=1);

return static function (PDO $db, Migrator $migration): void {
    if (!$migration->hasColumn('refunds', 'request_kind')) {
        $db->exec("ALTER TABLE refunds
            MODIFY status ENUM('pending','approved','rejected','return_authorized','return_in_transit',
                'refund_pending','refunded','cancelled') NOT NULL DEFAULT 'pending',
            ADD request_kind ENUM('return','refund_only') NOT NULL DEFAULT 'return',
            ADD cancelled_at DATETIME NULL,
            ADD evidence_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL");
    }
    if (!$migration->hasColumn('sale_exchanges', 'reason')) {
        $db->exec('ALTER TABLE sale_exchanges ADD reason VARCHAR(250) NULL,
            ADD evidence_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL');
    }
    $db->exec("CREATE TABLE IF NOT EXISTS after_sales_evidence (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        refund_id BIGINT UNSIGNED NULL,
        exchange_id BIGINT UNSIGNED NULL,
        position TINYINT UNSIGNED NOT NULL,
        content MEDIUMBLOB NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY refund_evidence_position (refund_id,position),
        UNIQUE KEY exchange_evidence_position (exchange_id,position),
        FOREIGN KEY (refund_id) REFERENCES refunds(id),
        FOREIGN KEY (exchange_id) REFERENCES sale_exchanges(id),
        CHECK ((refund_id IS NULL) <> (exchange_id IS NULL))
    ) ENGINE=InnoDB");
};
