<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS procurement_store_approvers (
        store_id BIGINT UNSIGNED NOT NULL,
        user_id BIGINT UNSIGNED NOT NULL,
        PRIMARY KEY (store_id,user_id),
        KEY procurement_approver_stores (user_id,store_id),
        FOREIGN KEY (store_id) REFERENCES procurement_stores(id),
        FOREIGN KEY (user_id) REFERENCES users(id)
    ) ENGINE=InnoDB");
};
