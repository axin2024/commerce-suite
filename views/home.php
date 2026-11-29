<?php
$search = is_string($_GET['q'] ?? null) && strlen($_GET['q']) <= 150 ? $_GET['q'] : '';
$categoryFilter = filter_var($_GET['category'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
$channelFilter = in_array($_GET['channel'] ?? '', ['web', 'store'], true) ? $_GET['channel'] : '';
$products = $app->catalog($search, $categoryFilter, $channelFilter);
$selectedVariant = filter_var($_GET['variant'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
$productGroups = [];
foreach ($products as $product) {
    $group = $product['family_id'] === null ? 'sku-' . $product['id'] : 'family-' . $product['shop_id'] . '-' . $product['family_id'];
    $productGroups[$group][(int) $product['id']] = $product;
}
$catalogFilters = array_filter(['q' => $search, 'category' => $categoryFilter, 'channel' => $channelFilter],
    static fn($value): bool => $value !== '' && $value !== null);
$preorders = [];
foreach ($app->catalogPreorders(array_column($products, 'id'), $channelFilter) as $batch) {
    $preorders[$batch['product_id']][] = $batch;
}
$offers = $app->promotionOffers();
$claimed = $role === 'buyer' ? array_column($app->buyerCoupons((int) $user['id']), 'status', 'id') : [];
$demoPhotos = demoEnabled() ? [
    '北仓选物' => [
        'NORTH-01' => ['north-01', '演示商品图：砖红帆布托特包'],
        'NORTH-02' => ['north-02', '演示商品图：打开的烟灰色收纳盒'],
    ],
    '池畔工房' => [
        'POND-01' => ['pond-01', '演示商品图：湖蓝色陶瓷杯'],
        'POND-02' => ['pond-02', '演示商品图：自然原麻色餐垫'],
    ],
] : [];
?>
<section class="hero" aria-labelledby="market-title">
    <div class="hero-copy">
        <h1 id="market-title">全渠道商城</h1>
        <p>选购不同店铺的商品，统一下单付款。支持配送到家和门店自提。</p>
        <a class="button" href="#catalog">浏览商品</a>
    </div>
    <div class="hero-picture">
        <img src="/images/marketplace-v3-640.webp"
             srcset="/images/marketplace-v3-640.webp 640w, /images/marketplace-v3-1200.webp 1200w"
             sizes="(max-width: 36rem) 100vw, 50vw" width="1200" height="800" alt="" fetchpriority="high">
    </div>
</section>
<?php if ($offers): ?>
<section class="panel">
    <h2>跨店优惠</h2>
    <?php foreach ($offers as $offer): ?>
        <div class="record">
            <div><strong><?= e($offer['name']) ?></strong>
                <p class="muted"><?= e($offer['category_name'] ?? '全场') ?> · <?= e(promotionTerms($offer)) ?>
                    <?= $offer['stack_member_price'] ? ' · 可叠加会员价' : ' · 活动商品按标价计算门槛' ?></p>
            </div>
            <?php if (!$offer['requires_claim']): ?><span>结算自动匹配</span>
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
            <h2 id="catalog-title">商品目录</h2>
            <p class="muted"><?= count($products) ?> 个可浏览的商品规格</p>
        </div>
        <form class="search" method="get" action="/">
            <input aria-label="搜索商品名称、规格或 SKU" name="q" value="<?= e($search) ?>" maxlength="100" placeholder="商品名称、规格或 SKU">
            <select aria-label="商品分类" name="category">
                <option value="">全部分类</option>
                <?php foreach ($app->categories() as $category): ?>
                    <option value="<?= e($category['id']) ?>"<?= $categoryFilter === (int) $category['id'] ? ' selected' : '' ?>><?= e($category['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <select aria-label="销售渠道" name="channel">
                <option value="">全部渠道</option>
                <option value="web"<?= $channelFilter === 'web' ? ' selected' : '' ?>>配送</option>
                <option value="store"<?= $channelFilter === 'store' ? ' selected' : '' ?>>门店自提</option>
            </select>
            <button>搜索</button>
            <?php if ($search !== '' || $categoryFilter !== null || $channelFilter !== ''): ?>
                <a href="/#catalog">清除筛选</a>
            <?php endif; ?>
        </form>
    </div>
    <?php if (!$products): ?><p class="panel">当前没有符合条件的商品。请尝试其它名称、分类或销售渠道。</p><?php endif; ?>
    <div class="product-grid">
        <?php foreach ($productGroups as $group => $variants):
            $p = $variants[$selectedVariant] ?? reset($variants);
            $available = (int) $p['stock'] - (int) $p['reserved']; ?>
            <article class="product" id="catalog-<?= e($group) ?>" tabindex="-1">
                <?php $photo = $demoPhotos[$p['shop_name']][$p['sku']] ?? null; ?>
                <?php if ($photo): ?>
                    <img class="product-image" src="/images/<?= e($photo[0]) ?>-360.webp"
                         srcset="/images/<?= e($photo[0]) ?>-360.webp 360w, /images/<?= e($photo[0]) ?>-720.webp 720w"
                         sizes="(max-width: 36rem) 85vw, 320px"
                         width="360" height="270" alt="<?= e($photo[1]) ?>" loading="lazy" decoding="async">
                <?php else: ?>
                    <div class="product-category"><?= e($p['category_name'] ?: '商品') ?></div>
                <?php endif; ?>
                <div class="product-meta"><span><?= e($p['shop_name']) ?></span><span class="sku"><?= e($p['sku']) ?></span></div>
                <h3><?= e($p['name']) ?></h3>
                <p class="muted"><?= e(implode(' · ', array_filter([$p['family_name'], $p['color'], $p['size']]))) ?></p>
                <div class="product-price"><strong><?= cash($p['price']) ?></strong><span>可售 <?= max(0, $available) ?></span></div>
                <?php if (count($variants) > 1): ?>
                    <div class="catalog-variants" role="group" aria-label="选择规格">
                        <?php foreach ($variants as $variant):
                            $current = $variant['id'] === $p['id'];
                            $caption = implode(' · ', array_filter([$variant['color'], $variant['size'], $variant['sku']]));
                            $url = '/?' . http_build_query($catalogFilters + ['variant' => $variant['id']], '', '&', PHP_QUERY_RFC3986)
                                . '#catalog-' . $group; ?>
                            <a href="<?= e($url) ?>"<?= $current ? ' aria-current="true"' : '' ?>><?= e($caption) ?></a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <div class="fulfillment-tags">
                    <?php if ($p['delivery']): ?><span>快递配送</span><?php endif; ?>
                    <?php if ($p['pickup']): ?><span>门店自提</span><?php endif; ?>
                </div>
                <?php if ($role === 'buyer' && $user['member_level'] === 'plus' && $p['member_price'] !== null): ?>
                    <p>会员价 <strong><?= cash($p['member_price']) ?></strong></p>
                <?php endif; ?>
                <?php if (in_array($role, ['guest', 'buyer'], true) && $available > 0): ?>
                    <?php form('cart'); echo field('product', $p['id']); ?>
                    <div class="inline">
                        <input type="number" name="quantity" min="1" max="<?= min(99, $available) ?>" value="<?= min($available, (int) ($cart[$p['id']] ?? 1)) ?>" aria-label="<?= e($p['name']) ?>的购买数量" required>
                        <button><?= isset($cart[$p['id']]) ? '更新购物车' : '加入购物车' ?></button>
                    </div>
                    </form>
                <?php endif; ?>
                <?php foreach ($preorders[$p['id']] ?? [] as $batch): ?>
                    <div class="inventory">
                        <strong>预售 <?= e($batch['code']) ?></strong>
                        <p class="muted">预计 <?= e($batch['expected_on']) ?> 到货</p>
                        <?php $preorderStock = '待到货 · 预售剩余 ' . $batch['available'] . ' 件'; require __DIR__ . '/preorder_terms.php'; ?>
                        <?php if ($batch['pickup_name'] && $channelFilter !== 'web'): ?>
                            <p class="muted">可在<?= e($batch['pickup_name']) ?>自提</p>
                        <?php endif; ?>
                        <?php if ($role === 'buyer'):
                            form('cart'); echo field('product', $p['id']), field('preorder_batch', $batch['id']); ?>
                            <div class="inline">
                                <input type="number" name="quantity" min="1" max="<?= min(99, $batch['available']) ?>" value="1"
                                    aria-label="预售购买数量" required>
                                <button class="secondary">选购此批次</button>
                            </div></form>
                        <?php elseif ($role === 'guest'): ?>
                            <a class="button secondary" href="/?page=account">登录后预订</a>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </article>
        <?php endforeach; ?>
    </div>
</section>
