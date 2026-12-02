<article class="product">
    <a class="product-link" href="<?= e(catalogProductUrl((int) $listing['id'])) ?>">
        <?php if ($listing['cover_media_id']): ?>
            <img class="product-image" src="<?= e(storefrontMediaUrl((int) $listing['cover_media_id'])) ?>" width="360" height="270" alt="" loading="lazy">
        <?php elseif ($fallback = catalogDemoPhoto($listing)): ?>
            <img class="product-image" src="/images/<?= e($fallback) ?>-360.webp" width="360" height="270" alt="" loading="lazy">
        <?php else: ?>
            <span class="product-category" aria-hidden="true"><?= e($listing['category_name'] ?: '商品') ?></span>
        <?php endif; ?>
        <div class="product-identity"><h3><?= e($listing['name']) ?></h3></div>
    </a>
    <div class="product-content">
        <div class="product-price"><strong><?= cash($listing['price']) ?></strong><span>可售 <?= max(0, (int) $listing['stock'] - (int) $listing['reserved']) ?></span></div>
        <?php if (count($variants ?? []) > 1): ?><div class="catalog-variants" role="group" aria-label="本系列其他规格">
            <?php foreach (array_slice($variants, 1) as $variant): ?>
                <a href="<?= e(catalogProductUrl((int) $variant['id'])) ?>"><?= e($variant['name'] !== $listing['name']
                    ? $variant['name'] : implode(' · ', array_filter([$variant['color'], $variant['size'], $variant['sku']]))) ?></a>
            <?php endforeach; ?>
        </div><?php endif; ?>
        <?php if ($role === 'buyer' && empty($preview)): ?>
            <?php form('favorite_save'); echo field('product', $listing['id']); ?><button class="secondary">收藏</button></form>
        <?php endif; ?>
    </div>
</article>
