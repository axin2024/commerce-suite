<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
$db = database();
if (!demoEnabled() || !str_ends_with($db->query('SELECT DATABASE()')->fetchColumn(), '_test')) {
    throw new RuntimeException('Run against an isolated demo database ending in _test.');
}
$app = new Commerce($db);
$otherTerminal = new Commerce(database());
$password = 'CommerceDemo-2026';
$admin = $app->authenticate('admin@example.test', $password);
$merchant = $app->authenticate('north@example.test', $password);
$otherMerchant = $app->authenticate('pond@example.test', $password);
$location = (int) $app->merchantPickupLocations($merchant)[0]['id'];
$otherLocation = (int) $app->merchantPickupLocations($otherMerchant)[0]['id'];
$tag = bin2hex(random_bytes(4));
$email = "review-$tag@example.test";
$buyer = $app->register($email, $password);
$otherBuyer = $app->register("review-other-$tag@example.test", $password);
$category = $app->createCategory($admin, "评价验收 $tag");
$makeProduct = static function (string $suffix, string $color, string $size) use ($app, $merchant, $admin, $category, $tag): int {
    $release = $app->submitSku($merchant, 0, "REV-$suffix-$tag", "评价验收 $color $size", 7990, 10, $category,
        "评价验收系列 $tag", $color, $size, true, true);
    $app->reviewSku($admin, $release, true);
    return (int) $app->rows('SELECT product_id FROM product_releases WHERE id=?', [$release])[0]['product_id'];
};
$white = $makeProduct('W', '白色', 'M');
$gray = $makeProduct('G', '灰色', 'L');
$shop = (int) $app->catalogProduct($white)['shop_id'];
$place = static function (int $customer, array $lines, string $channel) use ($app, $shop, $location): array {
    foreach ($lines as $product => $quantity) {
        $app->setCartLine($customer, $product, $quantity, true);
    }
    $quote = $app->quoteCart($customer, $channel, '收件隐私地址',
        pickupLocations: $channel === 'store' ? [$shop => $location] : [], delivery: $channel === 'web'
        ? ['recipient' => '收件隐私姓名', 'phone' => '13800138000', 'region_code' => '31', 'detail' => '收件隐私地址']
        : null);
    $order = $app->confirmCartQuote($customer, $quote['token']);
    $app->demoPay($customer, $order, "review-$order", $quote['total']);
    $suborder = (int) $app->rows('SELECT id FROM merchant_orders WHERE order_id=?', [$order])[0]['id'];
    $items = array_column($app->rows('SELECT id,product_id FROM order_items WHERE merchant_order_id=?', [$suborder]), 'id', 'product_id');
    return [$suborder, $items];
};
[$delivery, $itemIds] = $place($buyer, [$white => 2], 'web');
$item = (int) $itemIds[$white];
$allocation = $app->unshippedLines($delivery)[0];
$ship = static fn(string $suffix): int => $app->dispatchShipment($merchant, $delivery, (int) $allocation['warehouse_id'],
    'demo', "REV-$suffix-$tag", [(int) $allocation['id'] => 1], bin2hex(random_bytes(16)));
$first = $ship('FIRST');
[$pickup, $pickupItems] = $place($otherBuyer, [$white => 1, $gray => 1], 'store');
$app->preparePickup($merchant, $pickup, $location);
$code = $app->issuePickupCode($otherBuyer, $pickup);

if (($argv[1] ?? '') === '--browser-fixture') {
    echo json_encode(['white' => $white, 'gray' => $gray, 'buyer' => $email, 'otherBuyer' => "review-other-$tag@example.test",
        'item' => $item, 'delivery' => $delivery, 'first' => $first, 'second' => $ship('SECOND'), 'pickup' => $pickup,
        'pickupItem' => $pickupItems[$gray], 'code' => $code, 'location' => $location, 'otherLocation' => $otherLocation],
        JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}

$checks = 0;
$same = static function (mixed $expected, mixed $actual, string $scenario) use (&$checks): void {
    if ($actual !== $expected) {
        throw new RuntimeException($scenario . ' ' . var_export(['expected' => $expected, 'actual' => $actual], true));
    }
    ++$checks;
};
$reject = static function (callable $action) use (&$checks): void {
    try {
        $action();
    } catch (RuleViolation) {
        ++$checks;
        return;
    }
    throw new RuntimeException('Expected a business rule rejection.');
};
$status = static fn(): string => $app->rows('SELECT status FROM merchant_orders WHERE id=?', [$delivery])[0]['status'];
$sales = static fn(int $suborder): array => array_column($app->rows('SELECT kind FROM ledger WHERE merchant_order_id=? ORDER BY id', [$suborder]), 'kind');
$reject(fn() => $app->confirmBuyerParcel($otherBuyer, $first));
$reject(fn() => $app->submitProductReview($buyer, $item, 5, '尚未收货', []));
$db->prepare('INSERT INTO refunds (item_id,buyer_id,request_key,quantity,reason) VALUES (?,?,?,?,?)')
    ->execute([$item, $buyer, bin2hex(random_bytes(16)), 1, '迁入的在途争议样例']);
$claim = (int) $db->lastInsertId();
$same(1, (int) $app->shipments($delivery)[0]['has_claim'], 'Open dispute marks the parcel for aftersales guidance');
$reject(fn() => $app->confirmBuyerParcel($buyer, $first));
$same([$item => 0], $app->buyerReceivedUnits($buyer, $delivery), 'Dispute cannot be changed by confirming receipt');
$db->prepare("UPDATE refunds SET status='rejected' WHERE id=?")->execute([$claim]);
$same($delivery, $app->confirmBuyerParcel($buyer, $first), 'First parcel received');
$same($delivery, $otherTerminal->confirmBuyerParcel($buyer, $first), 'Replaying receipt from another connection');
$same([$item => 1], $app->buyerReceivedUnits($buyer, $delivery), 'F04-1 only one quantity is complete');
$same([], $app->buyerReceivedUnits($otherBuyer, $delivery), 'Receipt summary private to owner');
$same('partial', $status(), 'Other unit needs dispatch');
$same([], $sales($delivery), 'Partial receipt has no settled sale');
$reject(fn() => $app->submitProductReview($buyer, $item, 5, '仍有一件', []));
$second = $ship('SECOND');
$same('shipped', $status(), 'Both parcels dispatched');
$app->recordDelivery('demo', "REV-SECOND-$tag", "review-$tag");
$same([$item => 2], $app->buyerReceivedUnits($buyer, $delivery), 'F04-1 manual plus carrier receipt complete two units');
$same('fulfilled', $status(), 'Mixed receipt sources complete one delivery group');
$same(['sale'], $sales($delivery), 'Complete parcel delivery posts one sale');
$parcels = $app->shipments($delivery);
$same([$first, $second, true, null, true], [(int) $parcels[0]['id'], (int) $parcels[1]['id'],
    $parcels[0]['buyer_confirmed_at'] !== null, $parcels[0]['delivered_at'], $parcels[1]['delivered_at'] !== null], 'Separate receipt timestamps and parcel identities');
$same(1, count($app->rows("SELECT id FROM audit_log WHERE action='shipping.buyer_confirmed' AND entity_id=?", [$first])), 'One receipt audit');
$reject(fn() => $app->submitProductReview($otherBuyer, $item, 1, '非购买人', []));
$reject(fn() => $app->submitProductReview($buyer, $item, 5, str_repeat('好', 1201), []));
$reject(fn() => $app->submitProductReview($buyer, $item, 5, "无效\x07控制字", []));
$reject(fn() => $app->submitProductReview($buyer, $item, 5, '坏图片应回滚', ['not an image']));
$same(null, $app->buyerReviewLine($buyer, $item)['review'], 'Invalid photo rolls back the review');

$reject(fn() => $app->redeemPickup($otherMerchant, $pickup, $otherLocation, $code));
$reject(fn() => $app->redeemPickup($merchant, $pickup, $otherLocation, $code));
$reject(fn() => $app->submitProductReview($otherBuyer, $pickupItems[$gray], 2, '未核销', []));
$same(true, $app->redeemPickup($merchant, $pickup, $location, $code), 'F04-2 first store redemption');
$same(false, $otherTerminal->redeemPickup($merchant, $pickup, $location, $code), 'F04-2 repeated code replays across terminals');
$same(['sale'], $sales($pickup), 'One pickup sale');
$same(1, count($app->rows("SELECT id FROM audit_log WHERE action='pickup.redeemed' AND entity_id=?", [$pickup])), 'One pickup audit');

$photos = array_map(static fn(int $i): string => file_get_contents(__DIR__ . "/../public/images/north-0$i-360.webp"), [1, 2]);
$firstReview = $app->submitProductReview($buyer, $item, 5, '已购白色大包', $photos);
$same($firstReview, $otherTerminal->submitProductReview($buyer, $item, 1, '重复送达', []), 'C06 same line returns existing review');
$app->submitProductReview($otherBuyer, $pickupItems[$white], 4, "自提白色满意 👨‍👩‍👧\n第二行", []);
$low = $app->submitProductReview($otherBuyer, $pickupItems[$gray], 2, '灰色低分样例', []);
$myReview = $app->buyerReviewLine($buyer, $item)['review'];
$same([5, '已购白色大包', '白色', 'M', "REV-W-$tag", 2],
    [(int) $myReview['rating'], $myReview['body'], $myReview['color'], $myReview['size'], $myReview['sku'], count($myReview['images'])],
    'C06 saved review and purchased SKU snapshot');
[$image, $otherImage] = array_map('intval', array_column($myReview['images'], 'id'));
$same(null, $app->productReviewImage($image), 'Pending photo is private');
$same(null, $app->productReviewImage($image, $otherBuyer), 'Other buyer cannot preview');
$same(null, $app->productReviewImage($image, $merchant), 'Store cannot preview pending photo');
$same(true, str_starts_with($app->productReviewImage($image, $buyer)['content'], 'RIFF'), 'Author sees a sanitized WebP preview');
$same(true, $app->productReviewImage($image, $admin) !== null, 'Platform sees pending photo');
$same([$firstReview], array_map('intval', array_column($app->reviewModerationQueue($admin, 0), 'id')), 'Pending photo queues case');
$read = static fn(string $variant = '', string $rating = '', bool $hasPhotos = false): array
    => $app->publicProductReviews($app->catalogProduct($white), $variant, $rating, $hasPhotos, 0);
$same([1 => 0, 2 => 1, 3 => 0, 4 => 1, 5 => 1], $read()['distribution'], 'C07 whole family rating counts');
$same(0, $read()['photos'], 'Pending photos excluded from public count');
$reject(fn() => $app->replyToProductReview($otherMerchant, $low, 0, '异店回复'));
$same(1, $app->replyToProductReview($merchant, $low, 0, '第一次回复'), 'C07 shop reply v1');
$same(2, $app->replyToProductReview($merchant, $low, 1, '更新后回复'), 'Versioned store reply');
$reject(fn() => $otherTerminal->replyToProductReview($merchant, $low, 1, '过期回复'));
$lowOnly = $read(rating: 'low')['reviews'];
$same([[$low, '更新后回复']], array_map(fn(array $r): array => [(int) $r['id'], $r['reply_body']], $lowOnly), 'C07 low rating and latest reply only');
$same(true, $lowOnly[0]['reply_at'] !== null && $lowOnly[0]['shop_name'] !== '', 'Reply includes shop and timestamp');
$same(2, count($app->rows('SELECT version FROM product_review_replies WHERE review_id=?', [$low])), 'Original reply retained');
$grayKey = array_search($gray, array_map('intval', array_column($read()['variants'], 'product_id', null)), true);
$variantKeys = array_keys($read()['variants']);
$same([$low], array_map('intval', array_column($read($variantKeys[$grayKey])['reviews'], 'id')), 'C07 variant uses purchased color and size');
$same([], array_intersect(['buyer_id', 'order_item_id'], array_keys($lowOnly[0])), 'Public fields do not carry buyer or order ID');

$reject(fn() => $app->moderateProductReview($merchant, $firstReview, $image, 1, 'public', '店铺不能审核'));
$app->moderateProductReview($admin, $firstReview, $image, 1, 'public', '通过第一张');
$app->moderateProductReview($admin, $firstReview, $otherImage, 2, 'public', '通过第二张');
$same(1, $read()['photos'], 'Count reviews with public photos rather than number of photos');
$same([$firstReview], array_map('intval', array_column($read(hasPhotos: true)['reviews'], 'id')), 'C07 public photo filter');
$report = $app->reportProductReview($otherBuyer, $firstReview, $image, '报告隐私图片样例');
$same($report, $otherTerminal->reportProductReview($otherBuyer, $firstReview, $image, '同一用户重试'), 'K03 reports deduplicate by target and reporter');
$textReport = $app->reportProductReview($otherBuyer, $firstReview, null, '正文单独举报');
$reject(fn() => $app->moderateProductReview($admin, $firstReview, $image, 2, 'hidden', '过期处置'));
$hideImage = $app->moderateProductReview($admin, $firstReview, $image, 3, 'hidden', '隐藏疑似快递面单');
$case = $app->reviewModerationCase($admin, $firstReview);
$reportDecisions = array_column($case['reports'], 'decision_id', 'id');
$same([$hideImage, null], [$reportDecisions[$report], $reportDecisions[$textReport]], 'Image moderation resolves only that image report');
$same(null, $app->productReviewImage($image), 'K03-1 first photo is withdrawn');
$same(true, $app->productReviewImage($otherImage) !== null, 'K03-1 second photo is still public');
$same('已购白色大包', array_values(array_filter($read()['reviews'], fn(array $r): bool => $r['id'] == $firstReview))[0]['body'], 'K03-1 review text remains public');
$same(1, $read()['photos'], 'Remaining image keeps review in photo totals');
$reject(fn() => $app->appealProductReview($otherBuyer, $item, $hideImage, '非作者申诉'));
$app->appealProductReview($buyer, $item, $hideImage, '这是无个人信息的样例图片');
$app->appealProductReview($buyer, $item, $hideImage, '重复申诉');
$app->resolveProductReviewAppeal($admin, $firstReview, $hideImage, 4, 'restored', '复核后恢复图片');
$same(true, $app->productReviewImage($image) !== null, 'K03-2 image restored');
$case = $app->reviewModerationCase($admin, $firstReview);
$same(['public', 'hidden'], array_column(array_slice($case['decisions'], 0, 2), 'new_state'), 'K03-2 original decision and reversal both preserved');
$same('restored', $case['decisions'][1]['resolution'], 'Appeal readback');
$same($hideImage, (int) $app->buyerReviewNotices($buyer, 0)[1]['id'], 'Author sees original decision and appeal from notices');
$app->moderateProductReview($admin, $low, null, 1, 'hidden', '测试整条限显');
$same([], $read(rating: 'low')['reviews'], 'C07 hidden text and its reply removed');
$same(0, $read()['distribution'][2], 'C07 hidden text excluded from score count');
$reject(fn() => $app->replyToProductReview($merchant, $low, 2, '隐藏时不可回复'));
$app->moderateProductReview($admin, $low, null, 2, 'public', '复核后恢复正文');
$same('更新后回复', $read(rating: 'low')['reviews'][0]['reply_body'], 'Restored review recovers current store reply');
echo "Product reviews and receipt assertions passed ($checks).", PHP_EOL;
