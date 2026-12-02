<?php

declare(strict_types=1);

return static function (PDO $db, Migrator $migration): void {
    if (!$migration->hasColumn('shipments', 'buyer_confirmed_at')) {
        $db->exec('ALTER TABLE shipments ADD buyer_confirmed_at DATETIME NULL, ADD buyer_confirmed_by BIGINT UNSIGNED NULL,
            ADD CONSTRAINT shipment_buyer_fk FOREIGN KEY (buyer_confirmed_by) REFERENCES users(id),
            ADD CONSTRAINT shipment_buyer_receipt CHECK ((buyer_confirmed_at IS NULL) = (buyer_confirmed_by IS NULL))');
    }
};
