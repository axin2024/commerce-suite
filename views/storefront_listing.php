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
    </div>
</article>
