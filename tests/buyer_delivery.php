<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
$db = database();
if (!demoEnabled() || !str_ends_with($db->query('SELECT DATABASE()')->fetchColumn(), '_test')) {
    throw new RuntimeException('Run against an isolated demo database ending in _test.');
}
$app = new Commerce($db);
$buyer = $app->register('addresses@example.test', 'CommerceDemo-2026', '');
$other = $app->register('addresses-other@example.test', 'CommerceDemo-2026', '');
$north = $app->catalog('NORTH-01')[0];
$pond = $app->catalog('POND-01')[0];
$check = static function (bool $condition, string $description): void {
    if (!$condition) {
        throw new RuntimeException($description);
    }
};
$denied = static function (callable $attempt, string $message) use ($check): void {
    try {
        $attempt();
    } catch (RuleViolation $error) {
        $check(str_contains($error->getMessage(), $message), $error->getMessage());
        return;
    }
    throw new RuntimeException('Expected rule violation: ' . $message);
};
$firstFields = ['recipient' => '李收件', 'phone' => '138 1234 5678', 'region_code' => '31', 'detail' => '徐汇区地址一'];
$secondFields = ['recipient' => '周收件', 'phone' => '18012345679', 'region_code' => '32', 'detail' => '南京市地址二'];
$first = $app->saveBuyerAddress($buyer, null, $firstFields, false);
$second = $app->saveBuyerAddress($buyer, null, $secondFields, false);
$app->setCartLine($buyer, $north['id'], 1, true);
$firstQuote = $app->quoteCart($buyer, 'web', '', delivery: []);
$check($firstQuote['shipping_address']['address_id'] === $first, 'First address should be the default.');
$check($firstQuote['shipping_address']['phone'] === '13812345678', 'Phone should be normalized.');
$firstOrder = $app->confirmCartQuote($buyer, $firstQuote['token']);
$check(is_int($firstOrder), 'First order should persist.');
$app->saveBuyerAddress($buyer, $second, $secondFields, true);
$check(array_column($app->buyerAddresses($buyer), 'is_default') === [1, 0], 'One address should remain default.');
$draft = $app->startDirectCheckout($buyer, $north['id'], 1);
$secondQuote = $app->quoteDirectCheckout($buyer, $draft, 'web', '', null, []);
$check($secondQuote['shipping_address']['address_id'] === $second, 'New default should apply to direct checkout.');
$secondOrder = $app->confirmDirectQuote($buyer, $draft, $secondQuote['token']);
$app->saveBuyerAddress($buyer, $first, array_replace($firstFields, ['recipient' => '更新姓名']), false);
$app->deleteBuyerAddress($buyer, $first);
$snapshots = $app->rows('SELECT address_id,recipient,phone,region_code,detail FROM order_shipping_addresses
    WHERE order_id IN (?,?) ORDER BY order_id', [$firstOrder, $secondOrder]);
$check($snapshots === [
    ['address_id' => $first, 'recipient' => '李收件', 'phone' => '13812345678', 'region_code' => '31', 'detail' => '徐汇区地址一'],
    ['address_id' => $second, ...$secondFields],
], 'Saved order snapshots must outlive address edits and deletion.');
$denied(fn() => $app->deleteBuyerAddress($other, $second), '不可用');
$otherDraft = $app->startDirectCheckout($other, $north['id'], 1);
$denied(fn() => $app->quoteDirectCheckout($other, $otherDraft, 'web', '', null, ['id' => $second]), '不可用');

$draft = $app->startDirectCheckout($buyer, $north['id'], 1);
$quote = $app->quoteDirectCheckout($buyer, $draft, 'web', '', null, []);
$db->exec("UPDATE delivery_regions SET enabled=0 WHERE code='32'");
try {
    $denied(fn() => $app->confirmDirectQuote($buyer, $draft, $quote['token']), '收件地区');
    $denied(fn() => $app->quoteDirectCheckout($buyer, $draft, 'web', '', null, []), '收件地区');
} finally {
    $db->exec("UPDATE delivery_regions SET enabled=1 WHERE code='32'");
}

$app->setCartLine($other, $pond['id'], 1, true);
$pickup = $app->availablePickupForProduct($pond['id'])[0];
$locations = [$pond['shop_id'] => $pickup['id']];
$quote = $app->quoteCart($other, 'store', '', pickupLocations: $locations, delivery: []);
$order = $app->confirmCartQuote($other, $quote['token']);
$check(is_int($order) && !$app->rows('SELECT order_id FROM order_shipping_addresses WHERE order_id=?', [$order]),
    'Pickup-only order must not require or store a shipping address.');
$app->setCartLine($other, $pond['id'], 1, true);
$app->setCartLine($other, $north['id'], 1, true);
$denied(fn() => $app->quoteCart($other, 'mixed', '', pickupLocations: $locations,
    fulfillment: [$pond['id'] => 'store', $north['id'] => 'web'],
    delivery: array_replace($firstFields, ['phone' => ''])), '配送联系电话');
echo "Buyer address ownership, defaults, immutable order snapshots, disabled regions and pickup rules verified.\n";
