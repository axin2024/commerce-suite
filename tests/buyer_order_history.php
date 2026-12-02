<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
$db = database();
if (!demoEnabled() || !str_ends_with($db->query('SELECT DATABASE()')->fetchColumn(), '_test')) {
    throw new RuntimeException('Run against an isolated demo database ending in _test.');
}
$app = new Commerce($db);
$buyer = $app->authenticate('buyer@example.test', 'CommerceDemo-2026');
$other = $app->register('history-other@example.test', 'CommerceDemo-2026', '');
$sku = $app->catalog('NORTH-01')[0];
$check = static function (bool $condition, string $description): void {
    if (!$condition) {
        throw new RuntimeException($description);
    }
};

$draft = $app->startDirectCheckout($other, (int) $sku['id'], 1);
$quote = $app->quoteDirectCheckout($other, $draft, 'web', '上海徐汇测试收货地址', null);
$check($app->directCheckout($buyer, $draft) === null, 'Only the owner can access the draft');
$expire = $db->prepare('UPDATE quotes SET expires_at=UTC_TIMESTAMP() WHERE token=?');
$expire->execute([$quote['token']]);
$replacement = $app->confirmDirectQuote($other, $draft, $quote['token']);
$check(is_array($replacement) && $replacement['token'] !== $quote['token'], 'Expired quote must require renewed confirmation');
try {
    $app->confirmDirectQuote($other, $draft, $quote['token']);
    throw new RuntimeException('Obsolete quote remained actionable');
} catch (RuleViolation) {
}
$placed = $app->confirmDirectQuote($other, $draft, $replacement['token']);
$check(is_int($placed) && $app->confirmDirectQuote($other, $draft, $replacement['token']) === $placed, 'Replacement replay must return the same order');

$insert = $db->prepare("INSERT INTO orders (buyer_id,channel,status,subtotal,discount,shipping,total,destination,created_at,expires_at,payment_token)
    VALUES (?,'web','cancelled',16900,0,0,16900,'TEST','2026-12-01 16:01:00','2026-12-01 17:00:00',?)");
$ids = [];
for ($index = 0; $index < 65; $index++) {
    $insert->execute([$buyer, bin2hex(random_bytes(16))]);
    $ids[] = (int) $db->lastInsertId();
}
$older = $ids[4];
$child = $db->prepare("INSERT INTO merchant_orders (order_id,shop_id,status,total,shipping) VALUES (?,?,'cancelled',16900,0)");
$child->execute([$older, $sku['shop_id']]);
$suborder = (int) $db->lastInsertId();
$item = $db->prepare("INSERT INTO order_items (merchant_order_id,product_id,sku,name,quantity,unit_price,discount,commission)
    VALUES (?,?,?,'V6 旧商品名称',1,16900,0,0)");
$item->execute([$suborder, $sku['id'], $sku['sku']]);

$cursor = '';
$collected = [];
$filters = ['from' => '2026-12-02', 'through' => '2026-12-02', 'status' => 'cancelled'];
do {
    $history = $app->buyerOrderHistory($buyer, $filters, $cursor);
    array_push($collected, ...array_map('intval', array_column($history['orders'], 'id')));
    $cursor = $history['next'];
} while ($cursor);
$check($collected === array_reverse($ids), 'Expected 65 orders without loss or duplication on timestamp ties');
$search = $app->buyerOrderHistory($buyer, ['item' => '旧商品名称']);
$check(array_map('intval', array_column($search['orders'], 'id')) === [$older], 'Historical product name should identify the 61st most recent order');
$check(!$app->buyerOrderHistory($other, ['item' => '旧商品名称'])['orders'], 'Historical name search must stay within the buyer account');
$check(!$app->buyerOrderHistory($buyer, ['through' => '2026-12-01'])['orders'], 'Local date filter must not include later business dates');
echo "Buyer history of 65 tied-date orders, snapshots, tenant scope and direct quote refresh verified.\n";
