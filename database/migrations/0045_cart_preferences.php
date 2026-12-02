<?php

declare(strict_types=1);

return static function (PDO $db, Migrator $migration): void {
    if (!$migration->hasColumn('cart_lines', 'fulfillment_preference')) {
        $db->exec("ALTER TABLE cart_lines DROP CHECK cart_lines_chk_1,
            MODIFY quantity INT UNSIGNED NOT NULL,
            ADD CONSTRAINT cart_quantity_positive CHECK (quantity>=1),
            ADD fulfillment_preference ENUM('auto','web','store') NOT NULL DEFAULT 'auto',
            DROP PRIMARY KEY, ADD PRIMARY KEY (buyer_id,product_id,fulfillment_preference)");
    }
    $db->exec("CREATE TABLE IF NOT EXISTS buyer_cart_imports (
        buyer_id BIGINT UNSIGNED NOT NULL,
        token CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        skipped TINYINT UNSIGNED NOT NULL,
        PRIMARY KEY (buyer_id,token),
        FOREIGN KEY (buyer_id) REFERENCES users(id)
    ) ENGINE=InnoDB");
};
