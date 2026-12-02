<?php

declare(strict_types=1);

return static function (PDO $db, Migrator $migration): void {
    if (!$migration->hasColumn('direct_checkout_drafts', 'selected_release_id')) {
        $db->exec('ALTER TABLE direct_checkout_drafts
            ADD selected_release_id BIGINT UNSIGNED NULL,
            ADD preferred_channel VARCHAR(5) NULL,
            ADD pickup_location_id BIGINT UNSIGNED NULL,
            ADD FOREIGN KEY (selected_release_id) REFERENCES product_releases(id),
            ADD FOREIGN KEY (pickup_location_id) REFERENCES pickup_locations(id)');
    }
};
