<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
$db = database();
if (!demoEnabled() || !str_ends_with($db->query('SELECT DATABASE()')->fetchColumn(), '_test')) {
    throw new RuntimeException('Run against an isolated demo database ending in _test.');
}
$app = new Commerce($db);
$admin = $app->authenticate('admin@example.test', 'CommerceDemo-2026');
$north = $app->authenticate('north@example.test', 'CommerceDemo-2026');
$pond = $app->authenticate('pond@example.test', 'CommerceDemo-2026');
$category = $app->createCategory($admin, 'V6-PAGE 家纺');
$check = static function (bool $condition, string $description): void {
    if (!$condition) {
        throw new RuntimeException($description);
    }
};

for ($index = 1; $index <= 120; $index++) {
    $merchant = $index <= 60 ? $north : $pond;
    $family = 'V6-PAGE 盖毯 ' . $index;
    foreach ([['白', 'S', 100, 0], ['灰', 'L', 200, 3], ['白', 'M', 300, 3]] as $rank => [$color, $size, $price, $stock]) {
        $sku = "V6-PAGE-$index-$rank";
        $release = $app->submitSku($merchant, 0, $sku, $family, $price, $stock, $category, $family, $color, $size, true, false);
        $app->reviewSku($admin, $release, true);
    }
}

$read = static fn(string $cursor = '', string $sort = '', array $filters = []): array =>
    $app->publicCatalogPage('V6-PAGE', $category, 'web', $sort, $filters, $cursor);
$cursor = '';
$pages = [];
$series = [];
do {
    $page = $read($cursor);
    $check($page['total'] === 120, 'Every page reports the full matching series count');
    $check(count($page['products']) === 72, 'A page should load every matching variant of its 24 series');
    $ids = array_column(array_filter($page['products'], static fn(array $p): bool => (int) $p['variant_rank'] === 1), 'family_id');
    $pages[] = $ids;
    array_push($series, ...$ids);
    $cursor = $page['next'];
} while ($cursor);
$check(count($pages) === 5 && count(array_unique($series)) === 120, 'Expected 120 unique series across five pages');
$previous = $read($page['previous']);
$check($pages[3] === array_column(array_filter($previous['products'], static fn(array $p): bool => (int) $p['variant_rank'] === 1), 'family_id'),
    'Previous page should contain the same series in the same order');

$wrong = $read(filters: ['color' => '白', 'size' => 'L']);
$check($wrong['products'] === [] && $wrong['total'] === 0, 'Mixed specs from different SKUs must not satisfy a filter');
$either = $read(filters: ['color' => '白', 'size' => ['S', 'M']]);
$check(count($either['products']) === 48 && array_unique(array_column($either['products'], 'color')) === ['白'],
    'Sizes union within one dimension, then intersect with color');
$price = $read(sort: 'price-asc');
$check((int) $price['products'][0]['price'] === 200, 'Out-of-stock base SKU must not supply the purchasable series price');
$check($read($price['next'], 'price-asc', ['color' => '白'])['reset'], 'A cursor cannot carry across filter combinations');
$archived = $price['products'][0];
$owner = $app->rows("SELECT id FROM users WHERE shop_id=? AND role='merchant'", [$archived['shop_id']])[0];
$app->unlistSku((int) $owner['id'], (int) $archived['id']);
$check($app->catalogProduct((int) $archived['id']) === null, 'Unlisted variant is inaccessible from its former result');
$anchorProduct = $price['products'][69];
$anchorOwner = $app->rows("SELECT id FROM users WHERE shop_id=? AND role='merchant'", [$anchorProduct['shop_id']])[0];
$app->unlistSku((int) $anchorOwner['id'], (int) $anchorProduct['id']);
$check($read($price['next'], 'price-asc')['reset'], 'Loss of the active seek anchor should restart the results');
echo "120 series / 360 SKUs, five pages, reverse navigation, same-SKU filters and sale visibility passed.\n";
