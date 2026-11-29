<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

$db = database();
if (!demoEnabled() || !str_ends_with((string) $db->query('SELECT DATABASE()')->fetchColumn(), '_test')) {
    throw new RuntimeException('Use only the seeded local test database.');
}
$app = new Commerce($db);
$password = 'CommerceDemo-2026';
$admin = $app->authenticate('admin@example.test', $password);
$buyer = $app->authenticate('buyer@example.test', $password);
$north = $app->authenticate('north@example.test', $password);
$pond = $app->authenticate('pond@example.test', $password);
$northShop = (int) $app->profile($north)['shop_id'];
$pondShop = (int) $app->profile($pond)['shop_id'];
$company = $app->enrollProcurementCompany($admin, 'QUOTE-FIXTURE', '演练采购法人', 'buyer@example.test');
$store = $app->addProcurementStore($buyer, $company, 'C', '报价测试门店', '采购组', '试用场地址');
$app->authorizeProcurementSupplier($buyer, $company, $northShop, true);
$app->authorizeProcurementSupplier($buyer, $company, $pondShop, true);
$product = $app->rows('SELECT id FROM products WHERE sku=?', ['NORTH-01'])[0]['id'];
$tier = ['min' => 1, 'max' => 1000, 'price_minor' => 900, 'priority' => 0];
$app->publishProcurementPricing($north, $company, (int) $product, 0, gmdate('Y-m-d'), gmdate('Y-m-d', time() + 86400), [$tier]);
$lines = [['specification' => '一批', 'quantity' => 60], ['specification' => '二批', 'quantity' => 40]];
$invitations = [$northShop, $pondShop];
$due = gmdate('Y-m-d H:i:s', time() + 3600);
$mixed = $app->openProcurementTender($buyer, $store, '已报价和缺项', $due, $lines, $invitations);
$bid = $app->submitProcurementBid($north, $mixed, 0, [1 => (int) $product, 2 => (int) $product], 600);
$late = $app->openProcurementTender($buyer, $store, '只有迟到报价', $due, $lines, $invitations);
$db->prepare('UPDATE procurement_rfqs SET deadline=UTC_TIMESTAMP() WHERE id IN (?,?)')->execute([$mixed, $late]);
$archived = $app->submitProcurementBid($north, $late, 0, [1 => (int) $product, 2 => (int) $product], 0);
echo json_encode(['store' => $store, 'mixed' => $mixed, 'bid' => $bid, 'late' => $late, 'archived' => $archived], JSON_THROW_ON_ERROR), PHP_EOL;
