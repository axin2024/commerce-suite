<?php require_once __DIR__ . '/catalog_media.php'; ?>
<nav class="store-breadcrumb" aria-label="当前位置">
    <a href="/#catalog">全部商品</a><span aria-hidden="true">/</span>
    <?php if ($catalogProduct && $catalogProduct['category_id'] !== null): ?>
        <a href="/?category=<?= e($catalogProduct['category_id']) ?>#catalog"><?= e($catalogProduct['category_name']) ?></a>
        <span aria-hidden="true">/</span>
    <?php endif; ?>
    <span aria-current="page">商品详情</span>
</nav>
<?php if (!$catalogProduct): ?>
    <section class="panel store-empty"><h1>商品暂不可购买</h1><a class="button" href="/#catalog">继续浏览商品</a></section>
<?php else:
    $p = $catalogProduct;
    $photo = catalogDemoPhoto($p);
    $gallery = $app->releaseMedia((int) $p['release_id']);
    $detailBlocks = $app->releaseDetailBlocks((int) $p['release_id']);
    $available = max(0, (int) $p['stock'] - (int) $p['reserved']);
    $variants = $p['family_id'] === null ? [] : $app->catalogVariants((int) $p['shop_id'], (int) $p['family_id']);
    $channelFilter = '';
    $batches = $app->catalogPreorders([$p['id']], $channelFilter);
    ?>
    <section class="product-detail" aria-labelledby="product-title">
        <div>
        <div class="product-detail-media">
            <?php if ($gallery): $cover = $gallery[0]; ?>
                <?php renderProductPicture($cover, zoom: true, priority: true); ?>
            <?php elseif ($photo): ?>
                <img src="/images/<?= e($photo) ?>-720.webp" width="720" height="540" alt="<?= e($p['name']) ?>" fetchpriority="high">
            <?php else: ?>
                <span><?= e($p['category_name'] ?: '商品') ?></span>
            <?php endif; ?>
        </div>
        <?php if (count($gallery) > 1): ?><ul class="storefront-assets product-spec-images" aria-label="商品图库">
            <?php foreach ($gallery as $asset): ?><li><?php renderProductPicture($asset, zoom: true); ?></li><?php endforeach; ?>
        </ul><?php endif; ?>
        </div>
        <div class="product-detail-info">
            <p class="product-shop"><?php if ($p['storefront_slug']): ?><a href="<?= e(storefrontUrl($p['storefront_slug'])) ?>"><?= e($p['storefront_title']) ?></a><?php else: ?><?= e($p['shop_name']) ?><?php endif; ?></p>
            <h1 id="product-title"><?= e($p['name']) ?></h1>
            <div class="product-price"><strong><?= cash($p['price']) ?></strong><span><?= $available ? '可售 ' . $available . ' 件' : '现货售罄' ?></span></div>
            <?php if ($p['pickup']): ?>
                <p>有货自提门店 · <?= e(implode('、', array_column($app->availablePickupForProduct((int)$p['id']), 'name')) ?: '暂无') ?></p>
            <?php endif; ?>
            <?php if (count($variants) > 1): ?>
                <div class="catalog-variants" role="group" aria-label="选择规格">
                    <?php foreach ($variants as $variant): ?>
                        <a href="<?= e(catalogProductUrl((int) $variant['id'])) ?>"<?= $variant['id'] === $p['id'] ? ' aria-current="true"' : '' ?>><?= e(implode(' · ', array_filter([$variant['color'], $variant['size'], $variant['sku']]))) ?></a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <dl class="product-facts">
                <div><dt>商品编号</dt><dd><?= e($p['sku']) ?></dd></div>
                <?php if ($p['color'] !== ''): ?><div><dt>颜色</dt><dd><?= e($p['color']) ?></dd></div><?php endif; ?>
                <?php if ($p['size'] !== ''): ?><div><dt>规格</dt><dd><?= e($p['size']) ?></dd></div><?php endif; ?>
                <div><dt>履约方式</dt><dd><?= e(implode(' · ', array_keys(array_filter(['快递配送' => $p['delivery'], '门店自提' => $p['pickup']])))) ?></dd></div>
            </dl>
            <?php $attributeDetails = $app->catalogAttributeDetails((int) $p['release_id'], $p['category_id']); ?>
            <?php if ($attributeDetails['fields']): ?>
                <section aria-label="商品参数和尺寸">
                    <h2>商品参数与尺寸</h2>
                    <?php require __DIR__ . '/catalog_attribute_details.php'; ?>
                </section>
            <?php endif; ?>
            <?php require __DIR__ . '/catalog_purchase.php'; ?>
            <?php if ($role === 'buyer'): ?>
                <?php form('favorite_save'); echo field('product', $p['id']); ?><button class="secondary">收藏商品</button></form>
                <?php $wishLocations = $p['pickup'] ? $app->catalogPickupLocations((int) $p['shop_id']) : []; ?>
                <?php if ($p['delivery'] || $wishLocations): ?>
                    <details><summary>到货提醒</summary>
                        <?php form('wish_save'); echo field('product', $p['id']), field('notify', 1); ?>
                        <label>订阅渠道<select name="location">
                            <?php if ($p['delivery']): ?><option value="web">快递配送</option><?php endif; ?>
                            <?php foreach ($wishLocations as $wishLocation): ?>
                                <option value="<?= e($wishLocation['id']) ?>"><?= e($wishLocation['name']) ?></option>
                            <?php endforeach; ?>
                        </select></label>
                        <button class="secondary">订阅到货</button></form>
                    </details>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </section>
    <?php if ($detailBlocks): ?>
        <section class="panel product-editorial-detail" aria-labelledby="product-editorial-title">
            <h2 id="product-editorial-title">图文详情</h2>
            <?php $previewDetailMedia = false; $enableDetailZoom = true; require __DIR__ . '/product_detail_blocks.php'; ?>
        </section>
    <?php endif; ?>
    <?php if ($gallery || $detailBlocks): ?>
        <dialog class="product-image-zoom" aria-label="查看商品图片" data-product-zoom-dialog>
            <form method="dialog"><button class="secondary" autofocus>关闭大图</button></form>
            <img alt="" hidden>
            <p class="product-picture-fallback" data-media-fallback hidden></p>
        </dialog>
        <script src="/product-detail-media.js" defer></script>
    <?php endif; ?>
<?php endif; ?>
