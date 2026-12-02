<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
$db = database();
if (!str_ends_with($db->query('SELECT DATABASE()')->fetchColumn(), '_test')) {
    throw new RuntimeException('Run against an isolated test database ending in _test.');
}
$reply = $checkout = $lookup = null;
$calls = 0;
$channels = new PaymentChannels(['lookup_v1' => [
    'checkout' => static function (array $intent) use (&$checkout): string {
        $checkout = $intent;
        return 'https://checkout.example.test/session';
    },
    'verify' => static fn(string $body): array => json_decode($body, true, flags: JSON_THROW_ON_ERROR),
    'capture_lookup' => static function (array $intent) use (&$reply, &$lookup, &$calls): ?array {
        $lookup = $intent;
        $calls++;
        return $reply;
    },
]], 'lookup_v1');
$app = new Commerce($db, paymentChannels: $channels);
$buyer = $app->register('cashier-lookup@example.test', 'CommerceDemo-2026');
$other = $app->register('cashier-other@example.test', 'CommerceDemo-2026');
$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$cart = $locations = [];
foreach (['NORTH-01', 'POND-01'] as $sku) {
    $product = $app->catalog($sku)[0];
    $cart[$product['id']] = 1;
    $locations[$product['shop_id']] = $app->availablePickupForProduct($product['id'])[0]['id'];
}
$quote = $app->quote($buyer, $cart, 'store', '', pickupLocations: $locations);
$order = $app->place($buyer, $quote['token']);
$check($app->buyerCashier($buyer, $order)['state'] === 'pending', 'Initial payment should be pending.');
$check($app->buyerCashier($other, $order) === null, 'Cashier must be scoped to order owner.');
$app->startBuyerPayment($buyer, $order);
try {
    $app->lookupBuyerPayment($other, $order);
    throw new RuntimeException('Another buyer queried the original adapter.');
} catch (RuleViolation) {
    $check($calls === 0, 'Other buyers must not reach the provider.');
}
$app->lookupBuyerPayment($buyer, $order);
$state = $app->buyerCashier($buyer, $order);
$check($state['state'] === 'confirming' && $state['can_lookup'] && $state['reference'] === null,
    'Unknown provider result must keep the original payment confirming.');
$check($lookup === array_diff_key($checkout, ['return_path' => true]), 'Lookup must use the original provider, intent and total.');
$reply = ['type' => 'capture', 'token' => str_repeat('a', 32), 'reference' => 'lookup-capture', 'currency' => 'CNY', 'amount' => 20000];
try {
    $app->lookupBuyerPayment($buyer, $order);
    throw new RuntimeException('Unrelated capture changed the order.');
} catch (UnexpectedValueException) {
    $check($app->buyerCashier($buyer, $order)['state'] === 'confirming', 'Reject results for another intent.');
}
$reply['token'] = $checkout['payment_token'];
$app->lookupBuyerPayment($buyer, $order);
$captured = $app->buyerCashier($buyer, $order);
$check($captured['state'] === 'paid' && !$captured['can_lookup'] && $captured['total'] === 20000
    && $captured['reference'] === 'lookup-capture' && $captured['confirmed_at'] !== null, 'Persist successful lookup.');
$check(array_column($captured['shops'], 'name') === ['北仓选物', '池畔工房']
    && array_column($captured['shops'], 'total') === [12000, 8000], 'Paid cashier must show both shop amounts.');
$receipt = static fn(): array => $app->receivePaymentChannelEvent('lookup_v1', json_encode($reply, JSON_THROW_ON_ERROR), []);
$check($receipt() === $receipt(), 'Webhook must deduplicate the capture found during lookup.');
$check($app->rows('SELECT reference,amount FROM payments WHERE order_id=?', [$order]) === [['reference' => 'lookup-capture', 'amount' => 20000]]
    && count($app->rows("SELECT id FROM payment_receipts WHERE order_id=? AND status='accepted'", [$order])) === 1,
    'Lookup and two webhooks must leave exactly one accepted receipt and one captured payment.');
echo "Cashier channel lookup, buyer scope, two shop totals and payment idempotency verified.\n";
