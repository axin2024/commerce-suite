<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS delivery_regions (
        code CHAR(2) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
        name VARCHAR(40) NOT NULL,
        enabled BOOLEAN NOT NULL DEFAULT TRUE
    ) ENGINE=InnoDB");
    $db->exec("INSERT IGNORE INTO delivery_regions (code,name) VALUES
        ('11','北京市'),('12','天津市'),('13','河北省'),('14','山西省'),('15','内蒙古自治区'),
        ('21','辽宁省'),('22','吉林省'),('23','黑龙江省'),('31','上海市'),('32','江苏省'),
        ('33','浙江省'),('34','安徽省'),('35','福建省'),('36','江西省'),('37','山东省'),
        ('41','河南省'),('42','湖北省'),('43','湖南省'),('44','广东省'),('45','广西壮族自治区'),
        ('46','海南省'),('50','重庆市'),('51','四川省'),('52','贵州省'),('53','云南省'),
        ('54','西藏自治区'),('61','陕西省'),('62','甘肃省'),('63','青海省'),('64','宁夏回族自治区'),
        ('65','新疆维吾尔自治区')");
    $db->exec("CREATE TABLE IF NOT EXISTS buyer_addresses (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        buyer_id BIGINT UNSIGNED NOT NULL,
        recipient VARCHAR(40) NOT NULL,
        phone VARCHAR(24) NOT NULL,
        region_code CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        detail VARCHAR(75) NOT NULL,
        is_default BOOLEAN NOT NULL DEFAULT FALSE,
        default_buyer BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN is_default THEN buyer_id END) STORED,
        UNIQUE KEY one_default_address (default_buyer),
        KEY buyer_addresses_owner (buyer_id,id),
        FOREIGN KEY (buyer_id) REFERENCES users(id),
        FOREIGN KEY (region_code) REFERENCES delivery_regions(code)
    ) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS order_shipping_addresses (
        order_id BIGINT UNSIGNED PRIMARY KEY,
        address_id BIGINT UNSIGNED NULL,
        recipient VARCHAR(40) NOT NULL,
        phone VARCHAR(24) NOT NULL,
        region_code CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        region_name VARCHAR(40) NOT NULL,
        detail VARCHAR(75) NOT NULL,
        FOREIGN KEY (order_id) REFERENCES orders(id)
    ) ENGINE=InnoDB");
};
