<?php

declare(strict_types=1);

return static function (PDO $db, Migrator $migration): void {
    if (!$migration->hasColumn('freight_policy_revisions', 'delivery_settings')) {
        $db->exec('ALTER TABLE freight_policy_revisions ADD delivery_settings JSON NULL');
    }
    if (!$migration->hasColumn('merchant_orders', 'delivery_commitment')) {
        $db->exec('ALTER TABLE merchant_orders ADD delivery_commitment JSON NULL');
    }
};
