<?php
require_once __DIR__ . '/catalog_media.php';
$search = is_string($_GET['q'] ?? null) && strlen($_GET['q']) <= 150 ? $_GET['q'] : '';
$categoryFilter = filter_var($_GET['category'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
$channelFilter = in_array($_GET['channel'] ?? '', ['web', 'store'], true) ? $_GET['channel'] : '';
$sort = in_array($_GET['sort'] ?? '', ['price-asc', 'price-desc'], true) ? $_GET['sort'] : '';
$advancedFilters = storefrontCatalogFilters();
if ($categoryFilter && is_array($_GET['attribute_input'] ?? null)) {
    foreach ($app->catalogAttributeFilterInput($categoryFilter, $_GET['attribute_input']) as $key => $value) {
        $advancedFilters['attrs'][$key] = array_values(array_unique([...($advancedFilters['attrs'][$key] ?? []), $value]));
    }
}
$cursor = storefrontCursor();
$catalogPage = $app->publicCatalogPage($search, $categoryFilter, $channelFilter, $sort, $advancedFilters, $cursor);
$products = $catalogPage['products'];
$categories = $app->categories();
$browseHome = $search === '' && $categoryFilter === null && $channelFilter === '' && $sort === '' && !$advancedFilters && $cursor === '';
$selectedVariant = filter_var($_GET['variant'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
$productGroups = [];
foreach ($products as $product) {
    $group = $product['family_id'] === null ? 'sku-' . $product['id'] : 'family-' . $product['shop_id'] . '-' . $product['family_id'];
    $productGroups[$group][(int) $product['id']] = $product;
}
$catalogFilters = array_filter(['q' => $search, 'category' => $categoryFilter, 'channel' => $channelFilter, 'sort' => $sort],
    static fn($value): bool => $value !== '' && $value !== null);
foreach ($advancedFilters as $key => $value) {
    $catalogFilters[$key] = $key === 'min' || $key === 'max' ? number_format($value / 100, 2, '.', '') : $value;
}
$categoryUrl = static function (?int $category) use ($catalogFilters): string {
    return storefrontUrlWithFilters('/', array_replace($catalogFilters, ['category' => $category, 'attrs' => null]), 'catalog');
};
$filterPath = '/';
$filterAnchor = 'catalog';
$pageFilters = $catalogFilters;
$preorders = [];
foreach ($app->catalogPreorders(array_column($products, 'id'), $channelFilter) as $batch) {
    $preorders[$batch['product_id']][] = $batch;
}
$offers = $app->promotionOffers();
$claimed = $role === 'buyer' ? array_column($app->buyerCoupons((int) $user['id']), 'status', 'id') : [];
?>
<?php $venue = $browseHome ? $app->currentVenue() : null; ?>
<?php if ($venue): ?>
    <?php if ($visitor !== null && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $app->recordVenueVisit($visitor,$id ?: null,(int)$venue['id']);
    } ?>
    <?php require __DIR__ . '/venue_shelves.php'; ?>
<?php elseif ($browseHome): ?>
<section class="hero" aria-labelledby="market-title">
    <div class="hero-copy">
        <h1 id="market-title">全渠道商城</h1>
        <p>选购家居、餐厨和随行用品。不同店铺的商品可以一次结算，支持配送到家和门店自提。</p>
        <a class="button" href="#catalog">浏览商品</a>
    </div>
    <div class="hero-picture">
        <img src="/images/marketplace-v3-640.webp"
             srcset="/images/marketplace-v3-640.webp 640w, /images/marketplace-v3-1200.webp 1200w"
             sizes="(max-width: 36rem) 100vw, 50vw" width="1200" height="800" alt="" fetchpriority="high">
    </div>
</section>
<?php endif; ?>
<?php if ($browseHome && ($calendar = $app->publicVenueCalendar())): ?>
    <details class="panel"><summary>活动日历</summary>
        <?php foreach ($calendar as $event):
            $zone = new DateTimeZone($event['timezone']);
            $localTime = static fn(string $utc): string => (new DateTimeImmutable($utc,new DateTimeZone('UTC')))->setTimezone($zone)->format('m-d H:i'); ?>
            <p><strong><?= e($event['title']) ?></strong> · <?= e($localTime($event['starts_at'])) ?> 至
                <?= e($localTime($event['ends_at'])) ?>（<?= e($event['timezone']) ?>）
                <?php if (($venue['id'] ?? null) === $event['id']): ?><a href="#venue-shelves">进入会场</a><?php endif; ?></p>
        <?php endforeach; ?>
    </details>
<?php endif; ?>
<nav class="category-nav" aria-label="购物分类">
    <a href="<?= e($categoryUrl(null)) ?>"<?= $categoryFilter === null ? ' aria-current="true"' : '' ?>>全部商品</a>
    <?php foreach ($categories as $category): ?>
        <a href="<?= e($categoryUrl((int) $category['id'])) ?>"<?= $categoryFilter === (int) $category['id'] ? ' aria-current="true"' : '' ?>><?= e($category['name']) ?></a>
    <?php endforeach; ?>
</nav>
<?php if ($offers): ?>
<section class="catalog-offers" aria-labelledby="catalog-offers-title">
    <h2 id="catalog-offers-title">跨店优惠</h2>
    <?php foreach ($offers as $offer): ?>
        <div class="catalog-offer">
            <div><strong><?= e($offer['name']) ?></strong>
                <p class="muted"><?= e($offer['category_name'] ?? '全场') ?> · <?= e(promotionTerms($offer)) ?>
                    <?= $offer['stack_member_price'] ? ' · 可叠加会员价' : ' · 活动商品按标价计算门槛' ?></p>
            </div>
            <?php if (!$offer['requires_claim']): ?><span class="muted">结算自动匹配</span>
            <?php elseif (isset($claimed[$offer['id']])): ?><a href="/?page=account#coupons">已领取</a>
            <?php elseif ($role === 'buyer'):
                form('claim_coupon'); echo field('promotion', $offer['id']); ?>
                <button class="secondary">领券</button></form>
            <?php elseif ($role === 'guest'): ?><a href="/?page=account">登录领券</a>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</section>
<?php endif; ?>
<section id="catalog" aria-labelledby="catalog-title">
    <div class="catalog-toolbar">
        <div>
            <?php if ($browseHome): ?><h2 id="catalog-title">商品目录</h2>
            <?php else: ?><h1 id="catalog-title"><?= $search !== '' ? '搜索结果' : '商品目录' ?></h1><?php endif; ?>
            <p class="muted">共 <?= e($catalogPage['total']) ?> 款商品 · 本页 <?= count($productGroups) ?> 款商品<?= count($products) !== count($productGroups) ? ' · ' . count($products) . ' 种规格' : '' ?></p>
        </div>
        <form class="search" method="get" action="/#catalog" role="search">
            <input aria-label="搜索商品名称、规格或 SKU" name="q" value="<?= e($search) ?>" maxlength="100" placeholder="商品名称、规格或 SKU">
            <select aria-label="商品分类" name="category">
                <option value="">全部分类</option>
                <?php foreach ($categories as $category): ?>
                    <option value="<?= e($category['id']) ?>"<?= $categoryFilter === (int) $category['id'] ? ' selected' : '' ?>><?= e($category['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <select aria-label="销售渠道" name="channel">
                <option value="">全部渠道</option>
                <option value="web"<?= $channelFilter === 'web' ? ' selected' : '' ?>>配送</option>
                <option value="store"<?= $channelFilter === 'store' ? ' selected' : '' ?>>门店自提</option>
            </select>
            <select aria-label="商品排序" name="sort">
                <option value="">默认排序</option>
                <option value="price-asc"<?= $sort === 'price-asc' ? ' selected' : '' ?>>价格从低到高</option>
                <option value="price-desc"<?= $sort === 'price-desc' ? ' selected' : '' ?>>价格从高到低</option>
            </select>
            <?php require __DIR__ . '/storefront_filters.php'; ?>
            <button>搜索</button>
            <?php if (!$browseHome): ?>
                <a href="/#catalog">清除筛选</a>
            <?php endif; ?>
        </form>
    </div>
    <?php require __DIR__ . '/catalog_active_filters.php'; ?>
    <?php if ($catalogPage['reset']): ?><p role="status">商品结果已更新，已回到第一页。</p><?php endif; ?>
    <?php if (!$products): ?><div class="panel store-empty"><h2>当前没有符合条件的商品</h2><p>试试其他关键词、分类或销售渠道。</p><a href="/#catalog">查看全部商品</a></div><?php endif; ?>
    <?php if ($products): ?>
        <form id="compare-products" action="/" method="get">
            <input type="hidden" name="page" value="compare">
            <button class="secondary">对比勾选商品（最多三款）</button>
        </form>
    <?php endif; ?>
    <div class="product-grid">
        <?php foreach ($productGroups as $group => $variants):
            $p = $variants[$selectedVariant] ?? reset($variants);
            $available = max(0, (int) $p['stock'] - (int) $p['reserved']);
            $photo = catalogDemoPhoto($p); ?>
            <article class="product" id="catalog-<?= e($group) ?>" tabindex="-1">
                <a class="product-link" href="<?= e(catalogProductUrl((int) $p['id'])) ?>" aria-labelledby="product-<?= e($p['id']) ?>">
                    <?php if ($p['cover_media_id']): ?>
                        <img class="product-image" src="<?= e(storefrontMediaUrl((int) $p['cover_media_id'])) ?>" width="360" height="270" alt="" loading="lazy" decoding="async">
                    <?php elseif ($photo): ?>
                        <img class="product-image" src="/images/<?= e($photo) ?>-360.webp"
                             srcset="/images/<?= e($photo) ?>-360.webp 360w, /images/<?= e($photo) ?>-720.webp 720w"
                             sizes="(max-width: 36rem) 50vw, (max-width: 62rem) 33vw, 25vw"
                             width="360" height="270" alt="" loading="lazy" decoding="async">
                    <?php else: ?>
                        <span class="product-category" aria-hidden="true"><?= e($p['category_name'] ?: '商品') ?></span>
                    <?php endif; ?>
                    <div class="product-identity">
                        <span class="product-shop"><?= e($p['storefront_title'] ?? $p['shop_name']) ?></span>
                        <h3 id="product-<?= e($p['id']) ?>"><?= e($p['name']) ?></h3>
                    </div>
                </a>
                <div class="product-content">
                <label><input type="checkbox" name="items[]" value="<?= e($p['id']) ?>" form="compare-products"> 对比此规格</label>
                <p class="product-meta"><?= e(implode(' · ', array_filter([$p['color'], $p['size'], $p['sku']]))) ?></p>
                <div class="product-price"><strong><?= cash($p['price']) ?></strong><span>可售 <?= $available ?></span></div>
                <?php if (count($variants) > 1): ?>
                    <div class="catalog-variants" role="group" aria-label="选择规格">
                        <?php foreach ($variants as $variant):
                            $current = $variant['id'] === $p['id'];
                            $caption = implode(' · ', array_filter([$variant['color'], $variant['size'], $variant['sku']]));
                            $url = storefrontUrlWithFilters('/', $catalogFilters + ['variant' => $variant['id'], 'cursor' => $cursor ?: null],
                                'catalog-' . $group); ?>
                            <a href="<?= e($url) ?>"<?= $current ? ' aria-current="true"' : '' ?>><?= e($caption) ?></a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <div class="fulfillment-tags">
                    <?php if ($p['delivery']): ?><span>快递配送</span><?php endif; ?>
                    <?php if ($p['pickup']): ?><span>门店自提</span><?php endif; ?>
                </div>
                <?php if ($role === 'buyer'): ?>
                    <?php form('favorite_save'); echo field('product', $p['id']); ?><button class="secondary">收藏</button></form>
                <?php endif; ?>
                <?php $batches = $preorders[$p['id']] ?? []; require __DIR__ . '/catalog_purchase.php'; ?>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
    <?php
    $paginationUrl = static fn(string $token): string => storefrontUrlWithFilters('/', $catalogFilters + ['cursor' => $token], 'catalog');
    require __DIR__ . '/catalog_pagination.php';
    ?>
</section>
