<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

$db = database();
if (!demoEnabled() || !str_ends_with((string) $db->query('SELECT DATABASE()')->fetchColumn(), '_test')) {
    throw new RuntimeException('Use a freshly seeded disposable demo database ending in _test.');
}
$app = new Commerce($db);
$checks = 0;

function verify(mixed $expected, mixed $actual, string $scenario): void
{
    global $checks;
    if ($expected !== $actual) {
        throw new RuntimeException($scenario . ': ' . var_export(['expected' => $expected, 'actual' => $actual], true));
    }
    ++$checks;
}

function reject(callable $action, string $scenario): void
{
    try {
        $action();
    } catch (RuleViolation) {
        verify(true, true, $scenario);
        return;
    }
    throw new RuntimeException('Expected rejection for ' . $scenario);
}

$user = static fn(string $role): int => $app->authenticate("$role@example.test", 'CommerceDemo-2026')
    ?? throw new RuntimeException("Seeded user $role is missing.");
$buyer = $app->register('mixed-fulfillment@example.test', 'CommerceDemo-2026');
$north = $user('north');
$pond = $user('pond');
$northShop = (int) $app->profile($north)['shop_id'];
$pondShop = (int) $app->profile($pond)['shop_id'];
$northPickup = (int) $app->merchantPickupLocations($north)[0]['id'];
$pondPickup = (int) $app->merchantPickupLocations($pond)[0]['id'];
$pondWarehouse = (int) $app->merchantWarehouses($pond)[0]['id'];
$sku = static fn(string $code): int => (int) $app->catalog($code)[0]['id'];
$a = $sku('NORTH-01');
$b = $sku('POND-01');
$promotion = (int) $app->rows('SELECT id FROM promotions WHERE code=?', ['marketplace-opening'])[0]['id'];
$app->claimCoupon($buyer, $promotion);
$currentRevision = static fn(int $shop): int => (int) $app->rows('SELECT freight_policy_revision_id FROM shops WHERE id=?', [$shop])[0]['freight_policy_revision_id'];
$northPolicy = $app->publishFreightPolicy($north, $currentRevision($northShop), 'per_warehouse_v1', 1000, null);
$app->publishFreightPolicy($pond, $currentRevision($pondShop), 'per_warehouse_v1', 700, null);
$app->setCartLine($buyer, $a, 1, true);
$app->setCartLine($buyer, $b, 1, true);
$allDelivery = $app->quoteCart($buyer, 'web', '混合履约测试地址', $promotion);
verify(1700, $allDelivery['shipping'], 'both shipping groups add freight before switching to pickup');
$makeQuote = static fn(int $location): array => $app->quoteCart($buyer, 'mixed', '混合履约测试地址', $promotion,
    [$pondShop => $location], fulfillment: [$a => 'web', $b => 'store']);
$disabledQuote = $makeQuote($pondPickup);
verify(1000, $disabledQuote['shipping'], 'switching one line to pickup removes its delivery fee');
$closed = $app->merchantPickupLocations($pond)[0];
$app->savePickupLocation($pond, $pondPickup, 0, $closed['code'], $closed['name'], $closed['address'], false);
reject(fn() => $app->confirmCartQuote($buyer, $disabledQuote['token']), 'closing the selected pickup blocks placement');
verify([], $app->rows('SELECT id FROM orders WHERE buyer_id=?', [$buyer]), 'invalid quote creates no order or payable freight');
verify([$a, $b], array_column($app->cartLines($buyer), 'product_id'), 'both selected lines remain in the cart');

$pondWarehouse = $app->createWarehouse($pond, 'ALT', '备用门店仓', '备用门店所在地址');
$pondPickup = $app->savePickupLocation($pond, 0, $pondWarehouse, 'ALT', '池畔备用门店', '备用门店所在地址', true, '每天 09:00–18:00');
reject(fn() => $makeQuote($pondPickup), 'alternate pickup without stock must be rejected');
$version = (int) $app->rows('SELECT version FROM products WHERE id=?', [$b])[0]['version'];
$app->adjustStock($pond, $b, 3, $version, $pondWarehouse);
$quote = $makeQuote($pondPickup);
verify([19000, 2000, 1000], [$quote['total'], $quote['discount'], $quote['shipping']], 'one payment with proportional promotion');
verify(11800, $quote['shops']["$northShop:web"]['total'], 'delivery group amount');
verify(7200, $quote['shops']["$pondShop:store"]['total'], 'pickup group amount');
verify([$pondWarehouse => 1], $quote['items'][$b]['allocation'], 'pickup allocates the selected store warehouse');
verify([1200, 800], [$quote['items'][$a]['discount'], $quote['items'][$b]['discount']], 'line discount reconciliation');

$db->prepare('UPDATE quotes SET expires_at=UTC_TIMESTAMP() WHERE token=?')->execute([$quote['token']]);
reject(fn() => $app->place($buyer, $quote['token']), 'expired quote cannot reserve or pay');
$fresh = $app->confirmCartQuote($buyer, $quote['token']);
verify(19000, $fresh['previous']['total'], 'expired quote has reviewable prior amount');
verify(null, $app->rows('SELECT order_id FROM quotes WHERE token=?', [$fresh['token']])[0]['order_id'], 'refresh does not create an order');
$order = $app->confirmCartQuote($buyer, $fresh['token']);
verify($order, $app->confirmCartQuote($buyer, $fresh['token']), 'confirmation replay returns original order');
$groups = array_column($app->rows('SELECT id,shop_id,fulfillment_channel,total,shipping,freight_policy_revision_id
    FROM merchant_orders WHERE order_id=?', [$order]),
    null, 'fulfillment_channel');
verify(2, count($groups), 'one delivery and one pickup group persisted');
verify([$northShop, 11800, $pondShop, 7200], [(int) $groups['web']['shop_id'], (int) $groups['web']['total'],
    (int) $groups['store']['shop_id'], (int) $groups['store']['total']], 'persisted group amounts match quote');
verify([1000, $northPolicy, 0, null], [$groups['web']['shipping'], $groups['web']['freight_policy_revision_id'],
    $groups['store']['shipping'], $groups['store']['freight_policy_revision_id']], 'save freight and its policy revision only on the delivery suborder');
$delivery = (int) $groups['web']['id'];
$pickup = (int) $groups['store']['id'];
$app->savePickupLocation($pond, $pondPickup, 0, 'ALT', '池畔备用门店', '备用门店所在地址', true, '每天 08:00–19:00');
verify(['pickup_location_id' => $pondPickup, 'opening_hours' => '每天 09:00–18:00'],
    $app->rows('SELECT pickup_location_id,opening_hours FROM order_pickups WHERE merchant_order_id=?', [$pickup])[0],
    'order keeps original pickup location and hours after the store edits its schedule');
$app->demoPay($buyer, $order, 'mixed-payment', 19000);
$app->demoPay($buyer, $order, 'mixed-payment', 19000);
verify(1, count($app->rows('SELECT id FROM payments WHERE order_id=?', [$order])), 'payment replay posts one receipt');
$unit = $app->unshippedLines($delivery)[0];
$shipmentAction = static fn(int $merchant, string $key): int => $app->dispatchShipment($merchant, $delivery, (int) $unit['warehouse_id'],
    'demo', 'MIXED-001', [(int) $unit['id'] => 1], $key);
reject(fn() => $shipmentAction($pond, str_repeat('1', 32)), 'other shop cannot dispatch delivery');
$shipment = $shipmentAction($north, str_repeat('2', 32));
verify($shipment, $shipmentAction($north, str_repeat('2', 32)), 'shipment replays to same parcel');
reject(fn() => $app->preparePickup($north, $delivery, $northPickup), 'delivery group has no pickup');
$app->preparePickup($pond, $pickup, $pondPickup);
$code = $app->issuePickupCode($buyer, $pickup);
verify(true, $app->redeemPickup($pond, $pickup, $pondPickup, $code), 'pickup completed separately');
verify(false, $app->redeemPickup($pond, $pickup, $pondPickup, $code), 'pickup replay makes no second change');
verify(['shipped', 'fulfilled'], array_column($app->rows('SELECT status FROM merchant_orders WHERE id IN (?,?) ORDER BY FIELD(id,?,?)',
    [$delivery, $pickup, $delivery, $pickup]), 'status'), 'delivery still awaits receipt when pickup is complete');

$item = (int) $app->rows('SELECT id FROM order_items WHERE merchant_order_id=?', [$pickup])[0]['id'];
$refund = $app->requestRefund($buyer, $item, 1, '混合订单自提退款', str_repeat('3', 32));
reject(fn() => $app->reviewReturn($north, $refund, $pondWarehouse, '池畔退货仓', ''), 'other shop cannot administer pickup refund');
$app->reviewReturn($pond, $refund, $pondWarehouse, '池畔退货仓', '');
$app->dispatchReturn($buyer, $refund, 'demo', 'MIXED-RETURN-001');
$app->inspectReturn($pond, $refund, 1, 1, '');
$token = $app->rows('SELECT refund_token FROM refunds WHERE id=?', [$refund])[0]['refund_token'];
for ($attempt = 0; $attempt < 2; ++$attempt) {
    verify(['refund_id' => $refund, 'status' => 'refunded'], $app->recordReturnReceipt($token, 'mixed-refund', 'mixed-payment', 'CNY', 7200),
        'independent pickup refund returns its original receipt');
}
verify(['sale', 'refund'], array_column($app->rows('SELECT kind FROM ledger WHERE merchant_order_id=? ORDER BY id', [$pickup]), 'kind'),
    'pickup sale and refund each post once');
verify('MIXED-001', $app->shipments($delivery)[0]['tracking'], 'pickup refund preserves delivery tracking');
verify(11800, (int) $app->rows('SELECT total FROM merchant_orders WHERE id=?', [$delivery])[0]['total'], 'pickup refund preserves delivery amount');

$sameShopSku = $sku('NORTH-02');
$app->setCartLine($buyer, $a, 1, true);
$app->setCartLine($buyer, $sameShopSku, 1, true);
$sameShop = $app->quoteCart($buyer, 'mixed', '单商家混合履约地址', pickupLocations: [$northShop => $northPickup],
    fulfillment: [$a => 'web', $sameShopSku => 'store']);
$sameOrder = $app->confirmCartQuote($buyer, $sameShop['token']);
verify(['store', 'web'], array_column($app->rows('SELECT fulfillment_channel FROM merchant_orders WHERE order_id=? AND shop_id=?
    ORDER BY CAST(fulfillment_channel AS CHAR)', [$sameOrder, $northShop]), 'fulfillment_channel'), 'one shop can fulfill both modes');
$app->cancel($sameOrder, $buyer);

echo "$checks mixed fulfillment checks passed.\n";
