<?php

declare(strict_types=1);

return static function (PDO $db, Migrator $migration): void {
    $db->exec("ALTER TABLE orders MODIFY channel ENUM('web','store','mixed') NOT NULL");
    if (!$migration->hasColumn('merchant_orders', 'fulfillment_channel')) {
        $db->exec("ALTER TABLE merchant_orders ADD fulfillment_channel ENUM('web','store') NULL");
    }
    $db->exec('UPDATE merchant_orders m JOIN orders o ON o.id=m.order_id SET m.fulfillment_channel=o.channel
        WHERE m.fulfillment_channel IS NULL');
    $db->exec("ALTER TABLE merchant_orders MODIFY fulfillment_channel ENUM('web','store') NOT NULL DEFAULT 'web'");
    if (!$db->query("SHOW INDEX FROM merchant_orders WHERE Key_name='merchant_fulfillment'")->fetch()) {
        $db->exec('ALTER TABLE merchant_orders ADD UNIQUE KEY merchant_fulfillment (order_id,shop_id,fulfillment_channel)');
    }
    if ($db->query("SHOW INDEX FROM merchant_orders WHERE Key_name='merchant_order'")->fetch()) {
        $db->exec('ALTER TABLE merchant_orders DROP INDEX merchant_order');
    }
};
