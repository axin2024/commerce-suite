<?php

declare(strict_types=1);

require $argv[2] ?? __DIR__ . '/../src/bootstrap.php';
$db = database();
if (!demoEnabled() || !str_ends_with($db->query('SELECT DATABASE()')->fetchColumn(), '_test')) {
    throw new RuntimeException('Run against a seeded, isolated demo database ending in _test.');
}
$app = new Commerce($db);
$merchant = $app->authenticate('north@example.test', 'CommerceDemo-2026');
$admin = $app->authenticate('admin@example.test', 'CommerceDemo-2026');
$check = static function (bool $condition, string $description): void {
    if (!$condition) {
        throw new RuntimeException($description);
    }
};

if (($argv[1] ?? '') === 'legacy') {
    $buyer = $app->register('old-favorites@example.test', 'CommerceDemo-2026');
    $main = $app->merchantPickupLocations($merchant)[0];
    $otherWarehouse = $app->createWarehouse($merchant, 'FAV-EAST', '收藏样例东仓', '东路 6 号');
    $otherLocation = $app->savePickupLocation($merchant, 0, $otherWarehouse, 'FAV-EAST', '收藏样例东门店', '东路 6 号', true);
    $category = $app->categories()[0]['id'];
    $first = $app->submitSku($merchant, 0, 'V6-FAV-STORE', '灰色测试盖毯', 18000, 0, $category, '测试盖毯系列', '灰', 'M', true, true);
    $pickup = $app->reviewSku($admin, $first, true);
    $second = $app->submitSku($merchant, 0, 'V6-FAV-WEB', '白色测试盖毯', 19000, 0, $category, '测试盖毯系列', '白', 'M', true, false);
    $app->reviewSku($admin, $second, true);
    $app->saveWish($buyer, $pickup, $main['id'], true);
    $app->saveWish($buyer, $pickup, $otherLocation, true);
    $app->adjustStock($merchant, $pickup, 2, $app->catalogProduct($pickup)['version'], $otherWarehouse);
    $check(count($app->buyerWishes($buyer)) === 2, 'Two store subscriptions before upgrade.');
    echo "Pre-upgrade account has two subscriptions and one restock notice.\n";
    exit;
}

$buyer = $app->authenticate('old-favorites@example.test', 'CommerceDemo-2026');
$pickup = $app->catalog('V6-FAV-STORE')[0];
$delivery = $app->catalog('V6-FAV-WEB')[0];
$favorites = $app->buyerFavorites($buyer);
$check(count($favorites) === 1 && $favorites[0]['product_id'] === $pickup['id'], 'One favorite migrated from two original store subscriptions.');
$wishes = $app->buyerWishes($buyer);
$check(count($wishes) === 2 && count(array_unique(array_column($wishes, 'location_id'))) === 2,
    'Both original stores survived migration.');
$check($wishes[0]['notice_count'] === 1 && $wishes[1]['notice_count'] === 0, 'Original store restock history is intact.');
$app->removeWish($buyer, $wishes[0]['id'], true);
$wishes = $app->buyerWishes($buyer);
$check(array_column($wishes, 'notify_enabled') === [0, 1], 'Turning off one store consent is independent.');
$app->removeWish($buyer, $wishes[0]['id'], false);
$check(count($app->buyerWishes($buyer)) === 1 && count($app->buyerFavorites($buyer)) === 1, 'Removing a store subscription leaves the other and the series favorite.');

$app->createFavoriteGroup($buyer, '卧室');
$group = $app->favoriteGroups($buyer)[0]['id'];
$app->moveFavorite($buyer, $favorites[0]['id'], $group);
$app->saveFavorite($buyer, $delivery['id']);
$favorites = $app->buyerFavorites($buyer);
$check(count($favorites) === 1 && $favorites[0]['product_id'] === $delivery['id'] && $favorites[0]['group_id'] === $group,
    'Saving another variant keeps the series group and changes the saved selection.');
$other = $app->register('favorites-isolation@example.test', 'CommerceDemo-2026');
$check($app->buyerFavorites($other) === [] && $app->buyerWishes($other) === [], 'Another buyer has no access to the favorites or subscriptions.');
try {
    $app->moveFavorite($other, $favorites[0]['id'], $group);
    throw new RuntimeException('Cross-account group access should be denied.');
} catch (RuleViolation) {}

$app->saveWish($buyer, $delivery['id'], null, true);
$app->saveWish($buyer, $delivery['id'], null, true);
$check(count($app->buyerWishes($buyer)) === 2, 'Retrying delivery subscription keeps one record for that SKU and channel.');
$app->adjustStock($merchant, $delivery['id'], 2, $delivery['version']);
$app->adjustStock($merchant, $delivery['id'], 3, $app->catalogProduct($delivery['id'])['version']);
$notices = array_column($app->buyerWishes($buyer), 'notice_count', 'product_id');
$check($notices[$delivery['id']] === 1 && $notices[$pickup['id']] === 0, 'Delivery restock is deduplicated and does not notify another SKU/store.');
echo "Favorites upgrade, group and variant persistence, account isolation and delivery restock passed.\n";
