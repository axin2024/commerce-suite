<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
$db = database();
if (!demoEnabled() || !str_ends_with($db->query('SELECT DATABASE()')->fetchColumn(), '_test')) {
    throw new RuntimeException('Run against an isolated demo database ending in _test.');
}
$app = new Commerce($db, paymentChannels: new PaymentChannels());
$key = static fn(): string => bin2hex(random_bytes(16));
if (($argv[1] ?? '') === '--claim') {
    [, , $customer, $item, $requestKey, $gate] = $argv;
    echo "ready\n";
    fflush(STDOUT);
    $deadline = microtime(true) + 10;
    while (!file_exists($gate) && microtime(true) < $deadline) {
        usleep(10000);
    }
    if (!file_exists($gate)) {
        throw new RuntimeException('The concurrent request gate was never opened.');
    }
    try {
        echo $app->requestRefund((int) $customer, (int) $item, 1, 'Concurrent unit', $requestKey), PHP_EOL;
    } catch (RuleViolation $error) {
        echo $error->getMessage(), PHP_EOL;
    }
    exit;
}

$tag = bin2hex(random_bytes(4));
$secret = $key();
$password = 'CommerceDemo-2026';
$merchant = $app->authenticate('north@example.test', $password);
$otherMerchant = $app->authenticate('pond@example.test', $password);
$admin = $app->authenticate('admin@example.test', $password);
$finance = $app->authenticate('finance@example.test', $password);
$email = "after-sales-$tag@example.test";
$otherEmail = "after-sales-other-$tag@example.test";
$buyer = $app->register($email, $password);
$otherBuyer = $app->register($otherEmail, $password);
$warehouse = (int) $app->rows('SELECT id FROM warehouses WHERE shop_id=? ORDER BY id', [$app->profile($merchant)['shop_id']])[0]['id'];
$app->setWarehouseAddress($merchant, $warehouse, '售后测试退货地址');
$location = (int) $app->merchantPickupLocations($merchant)[0]['id'];
$category = $app->createCategory($admin, "售后验收 $tag");
$sku = static function (string $suffix, int $price) use ($app, $merchant, $admin, $tag, $category): int {
    $release = $app->submitSku($merchant, 0, "AFTER-$suffix-$tag", "售后 $suffix $tag", $price, 50, $category,
        "售后 $suffix $tag", '黑色', 'M', true, true);
    $app->reviewSku($admin, $release, true);
    return (int) $app->rows('SELECT product_id FROM product_releases WHERE id=?', [$release])[0]['product_id'];
};
$hundred = $sku('HUNDRED', 10000);
$sixtyNine = $sku('SIXTYNINE', 6900);
$shop = (int) $app->catalogProduct($hundred)['shop_id'];
$adapterCalls = [];
$response = [true => 'timeout', false => 'processing'];
$captureEvent = static fn(string $token, string $ref, int $amount): array => [
    'type' => 'capture', 'token' => $token, 'reference' => $ref, 'amount' => $amount, 'currency' => 'CNY',
];
$event = static fn(string $type, array $intent, string $reference): array => [
    'type' => $type, 'token' => $intent['refund_token'], 'reference' => $reference,
    'payment_reference' => $intent['payment_reference'], 'amount' => $intent['amount'], 'currency' => $intent['currency'],
];
$callAdapter = static function (bool $submit, array $intent) use (&$adapterCalls, &$response, $event, $tag): ?array {
    $adapterCalls[] = [$submit, $intent];
    $result = $response[$submit];
    if ($result === 'timeout') {
        throw new PaymentChannelUnavailable('Test provider timeout.');
    }
    if ($result === 'no_result') {
        return null;
    }
    return $event('return_refund_' . $result, $intent, "$result-$tag");
};
$channel = new PaymentChannels(['bridge_v1' => [
    'checkout' => static fn(array $intent): string => 'https://merchant.example.test/payment',
    'verify' => static function (string $body, array $headers) use ($secret): array {
        if (!hash_equals(hash_hmac('sha256', $body, $secret), $headers['signature'] ?? '')) {
            throw new InvalidPaymentSignature('Invalid test receipt signature.');
        }
        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    },
    'refund_submit' => static fn(array $intent): ?array => $callAdapter(true, $intent),
    'refund_lookup' => static fn(array $intent): ?array => $callAdapter(false, $intent),
]], 'bridge_v1');
$external = new Commerce($db, paymentChannels: $channel);
$send = static function (array $event, bool $signed = true) use ($external, $secret): array {
    $body = json_encode($event, JSON_THROW_ON_ERROR);
    return $external->receivePaymentChannelEvent('bridge_v1', $body,
        ['signature' => $signed ? hash_hmac('sha256', $body, $secret) : 'invalid']);
};
$place = static function (int $customer, array $lines, bool $useBridge = false) use (
    $app, $external, $shop, $location, $merchant, $tag, $send, $captureEvent,
): array {
    $sales = $useBridge ? $external : $app;
    foreach ($lines as $product => $quantity) {
        $sales->setCartLine($customer, $product, $quantity, true);
    }
    $quote = $sales->quoteCart($customer, 'store', '', pickupLocations: [$shop => $location]);
    $order = $sales->confirmCartQuote($customer, $quote['token']);
    $reference = "after-sales-$tag-$order";
    if ($useBridge) {
        $sales->startBuyerPayment($customer, $order);
        $token = $sales->rows('SELECT payment_token FROM orders WHERE id=?', [$order])[0]['payment_token'];
        $send($captureEvent($token, $reference, $quote['total']));
    } else {
        $sales->demoPay($customer, $order, $reference, $quote['total']);
    }
    $suborder = (int) $sales->rows('SELECT id FROM merchant_orders WHERE order_id=?', [$order])[0]['id'];
    $sales->preparePickup($merchant, $suborder, $location);
    $sales->redeemPickup($merchant, $suborder, $location, $sales->issuePickupCode($customer, $suborder));
    $items = array_column($sales->rows('SELECT id,product_id FROM order_items WHERE merchant_order_id=?', [$suborder]), 'id', 'product_id');
    return [$items, $suborder, $reference];
};
[$twoItems] = $place($buyer, [$hundred => 2]);
$item = (int) $twoItems[$hundred];
[$lastItems] = $place($buyer, [$sixtyNine => 1]);
$lastItem = (int) $lastItems[$sixtyNine];
[$paidItems, $paidSuborder, $paidRef] = $place($buyer, [$hundred => 1, $sixtyNine => 1], true);
$paidItem = (int) $paidItems[$hundred];

if (($argv[1] ?? '') === '--browser-fixture') {
    echo json_encode(compact('email', 'otherEmail', 'item', 'lastItem', 'paidItem', 'paidRef'), JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}

$checks = 0;
$same = static function (mixed $expected, mixed $actual, string $scenario) use (&$checks): void {
    if ($expected !== $actual) {
        throw new RuntimeException($scenario . ' ' . var_export(['expected' => $expected, 'actual' => $actual], true));
    }
    ++$checks;
};
$reject = static function (callable $action, string $exception = RuleViolation::class) use (&$checks): void {
    try {
        $action();
    } catch (Throwable $error) {
        if (!$error instanceof $exception) {
            throw $error;
        }
        ++$checks;
        return;
    }
    throw new RuntimeException("Expected $exception.");
};
$available = static fn(int $line): int => $app->buyerAfterSalesLine($buyer, $line)['available'];
$photo = file_get_contents(__DIR__ . '/../public/images/north-01-360.webp');
$same(2, $available($item), 'F05-1 two available to start');
$same(null, $app->buyerAfterSalesLine($otherBuyer, $item), 'Line hidden from another buyer');
$requestKey = $key();
$refund = $app->requestRefund($buyer, $item, 1, '一件需要退款', $requestKey, 'return', [$photo]);
$same(1, $available($item), 'F05-1 one unit held');
$same($refund, $app->requestRefund($buyer, $item, 1, '一件需要退款', $requestKey, 'return', [$photo]), 'Same request replay');
$reject(fn() => $app->requestRefund($buyer, $item, 1, '一件需要退款', $requestKey, 'refund_only', [$photo]));
$reject(fn() => $app->requestRefund($buyer, $item, 1, '坏凭证应回滚', $key(), 'return', ['invalid']));
$same(1, $available($item), 'Invalid evidence does not retain a unit');
$photoId = (int) $app->rows('SELECT id FROM after_sales_evidence WHERE refund_id=?', [$refund])[0]['id'];
foreach ([$buyer, $merchant, $admin] as $viewer) {
    $same(true, str_starts_with($app->afterSalesEvidence($viewer, $photoId)['content'], 'RIFF'), 'Allowed participant sees sanitized evidence');
}
foreach ([0, $otherBuyer, $otherMerchant] as $viewer) {
    $same(null, $app->afterSalesEvidence($viewer, $photoId), 'Other participants cannot download private evidence');
}
$reject(fn() => $app->cancelAfterSales($otherBuyer, $refund));
$app->cancelAfterSales($buyer, $refund);
$app->cancelAfterSales($buyer, $refund);
$same(2, $available($item), 'F05-1 cancel releases unit once');
$same('cancelled', $app->buyerAfterSalesRefund($buyer, $refund)['status'], 'Cancelled remains in history');
$same(1, count($app->rows("SELECT id FROM audit_log WHERE action='refund.cancelled' AND entity_id=?", [$refund])), 'One cancellation audit');
$approved = $app->requestRefund($buyer, $item, 1, '仓库可审核', $key());
$app->reviewReturn($merchant, $approved, $warehouse, '售后测试退货地址', '');
$app->cancelAfterSales($buyer, $approved);
$same(2, $available($item), 'Approved shipment not yet sent can be cancelled');
$exchange = $app->requestExchange($buyer, $item, $sixtyNine, $key(), 6900, '更换规格', [$photo]);
$same(1, $available($item), 'Exchange uses the same availability');
$same($exchange, (int) $app->buyerAfterSalesLine($buyer, $item)['exchanges'][0]['id'], 'Exchange visible from the order line');
$app->cancelExchange($buyer, $exchange);
$same(2, $available($item), 'Exchange cancel releases reservation');

$gate = tempnam(sys_get_temp_dir(), 'after-sales-');
unlink($gate);
$children = [];
try {
    for ($terminal = 0; $terminal < 2; $terminal++) {
        $options = PHP_OS_FAMILY === 'Windows' ? ['-d', 'extension=pdo_mysql'] : [];
        $process = proc_open([PHP_BINARY, ...$options, __FILE__, '--claim', (string) $buyer, (string) $lastItem, $key(), $gate],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start a second terminal.');
        }
        $children[] = [$process, $pipes];
    }
    foreach ($children as [, $pipes]) {
        $same('ready', trim(fgets($pipes[1])), 'Independent DB terminals reached barrier');
    }
    touch($gate);
    $outcomes = [];
    foreach ($children as [$process, $pipes]) {
        $outcomes[] = trim(stream_get_contents($pipes[1]));
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException($error);
        }
    }
} finally {
    if (file_exists($gate)) {
        unlink($gate);
    }
    foreach ($children as [$process, $pipes]) {
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
    }
}
$winner = (int) array_values(array_filter($outcomes, 'ctype_digit'))[0];
$same(true, in_array('当前可申请的数量不足。', $outcomes, true), 'F05-2 one conflicting terminal refused');
$same([$winner], array_map('intval', array_column($app->buyerAfterSalesLine($buyer, $lastItem)['claims'], 'id')),
    'F05-2 the existing application remains visible on last-unit conflict');
$app->reviewReturn($merchant, $winner, $warehouse, '售后测试退货地址', '');
$app->dispatchReturn($buyer, $winner, 'demo', "parcel-$tag");
$reject(fn() => $app->cancelAfterSales($buyer, $winner));

$paid = $external->requestRefund($buyer, $paidItem, 1, '仅退款验证', $key(), 'refund_only');
$reject(fn() => $external->approveRefundOnly($otherMerchant, $paid, '越权审核'));
$reject(fn() => $external->reviewReturn($merchant, $paid, $warehouse, '售后测试退货地址', ''));
$external->approveRefundOnly($merchant, $paid, '同意');
$external->approveRefundOnly($merchant, $paid, '同意');
$status = static fn(): array => $external->buyerAfterSalesRefund($buyer, $paid);
$row = $status();
$same(['refund_pending', 16900, 10000, $paidRef, null], [$row['status'], (int) $row['payment_amount'],
    (int) $row['amount'], $row['payment_reference'], $row['confirmed_at']], 'F06-1 approving ¥100 refund on ¥169 purchase is still pending');
$reject(fn() => $external->submitReturnPayment($buyer, $paid));
$reject(fn() => $external->lookupReturnPayment($otherBuyer, $paid));
$reject(fn() => $external->submitReturnPayment($finance, $paid));
$same('refund_pending', $status()['status'], 'Transport timeout remains pending');
$otherRefund = $external->requestRefund($buyer, (int) $paidItems[$sixtyNine], 1, '同一笔支付的另一件', $key(), 'refund_only');
$external->approveRefundOnly($merchant, $otherRefund, '同意');
$changeAmount = $db->prepare('UPDATE refunds SET amount=? WHERE id=?');
$changeAmount->execute([7000, $otherRefund]);
$reject(fn() => $external->submitReturnPayment($finance, $otherRefund));
$same(1, count($adapterCalls), 'An outbound reservation protects the original capture before another submission');
$changeAmount->execute([6900, $otherRefund]);
$reject(fn() => $external->submitReturnPayment($finance, $paid));
$db->prepare('UPDATE return_payment_attempts SET last_submit_at=UTC_TIMESTAMP()-INTERVAL 11 MINUTE WHERE refund_id=?')->execute([$paid]);
$same(1, (int) $status()['timed_out'], 'Pending refund times out for lookup');
$reject(fn() => $external->submitReturnPayment($finance, $paid));
$external->lookupReturnPayment($buyer, $paid);
$same('processing', $status()['result'], 'Verified lookup reports interim processing without credit');
$response[true] = 'failed';
$external->submitReturnPayment($finance, $paid);
$same('failed', $status()['result'], 'Verified failed result stays pending');
$same([$adapterCalls[0][1], $adapterCalls[0][1]], [$adapterCalls[1][1], $adapterCalls[2][1]], 'Submit, lookup and retry all use original token and amount');
$intent = $adapterCalls[0][1];
$settlement = $event('return_refund', $intent, "final-$tag");
$reject(fn() => $send($settlement, false), InvalidPaymentSignature::class);
$reject(fn() => $send(array_replace($settlement, ['payment_reference' => 'other-sale'])));
$reject(fn() => $send(array_replace($settlement, ['amount' => 10001])));
$same('refund_pending', $status()['status'], 'Unverified or mismatching success cannot credit');
$settledResult = $send($settlement);
$same('refunded', $status()['status'], 'F06-1 verified receipt credits the ¥100 return');
$same($settledResult, $send($settlement), 'F06-2 duplicated terminal receipt replays');
$same('refunded', $send($event('return_refund_processing', $intent, "late-$tag"))['status'], 'F06-2 late processing ignored');
$same(['refunded', 10000, "final-$tag"], [$status()['status'], (int) $status()['amount'], $status()['refund_reference']],
    'F06-2 stored amount and receipt are stable');
$same(['refund.submitted_to_channel', 'refund.channel_queried', 'refund.channel_status',
    'refund.submitted_to_channel', 'refund.channel_status'], array_column($status()['channel_history'], 'action'),
    'Buyer history preserves the submit attempt, lookup, processing, retry and failure');
$ledger = $external->rows("SELECT gross FROM ledger WHERE merchant_order_id=? AND kind='refund'", [$paidSuborder]);
$same([-10000], array_map('intval', array_column($ledger, 'gross')), 'Exactly one cash reversal');
$changeAmount->execute([7000, $otherRefund]);
$reject(fn() => $external->submitReturnPayment($finance, $otherRefund));
$same(3, count($adapterCalls), 'A confirmed refund reduces the original capture balance');
$changeAmount->execute([6900, $otherRefund]);
echo "After-sales and signed refund checks passed: $checks\n";
