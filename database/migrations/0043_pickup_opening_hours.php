<?php

declare(strict_types=1);

return static function (PDO $db, Migrator $migration): void {
    if (!$migration->hasColumn('pickup_locations', 'opening_hours')) {
        $db->exec('ALTER TABLE pickup_locations ADD opening_hours VARCHAR(120) NULL');
    }
    if (!$migration->hasColumn('order_pickups', 'opening_hours')) {
        $db->exec('ALTER TABLE order_pickups ADD opening_hours VARCHAR(120) NULL');
    }
};
