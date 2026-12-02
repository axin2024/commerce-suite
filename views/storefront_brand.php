<?php
$brandSections = json_decode($storefront['sections'], true, 512, JSON_THROW_ON_ERROR);
$featured = $app->storefrontSectionProducts((int) $storefront['shop_id'], $brandSections);
?>
<section class="hero storefront-hero" aria-labelledby="storefront-title">
    <div class="hero-copy">
        <h1 id="storefront-title"><?= e($storefront['title']) ?></h1>
        <?php if ($storefront['description'] !== ''): ?><p><?= nl2br(e($storefront['description'])) ?></p><?php endif; ?>
        <?php if (empty($preview)): ?><a class="button" href="#store-catalog">全部商品</a><?php endif; ?>
    </div>
    <?php if ($storefront['cover_id']): ?><div class="hero-picture">
        <?php if ($storefront['cover_withdrawn_at'] === null): ?>
            <img src="<?= e(storefrontMediaUrl((int) $storefront['cover_id'], !empty($preview))) ?>" alt="<?= e($storefront['cover_alt']) ?>" width="960" height="640" fetchpriority="high">
        <?php else: ?><span class="product-picture-fallback"><?= e($storefront['cover_alt']) ?>（图片已撤回）</span><?php endif; ?>
    </div><?php endif; ?>
</section>
<?php foreach ($brandSections as $section):
    $sectionProducts = array_intersect_key($featured, array_flip($section['products']));
    if (!$sectionProducts) { continue; } ?>
    <section class="storefront-section">
        <h2><?= e($section['name']) ?></h2>
        <div class="product-grid">
            <?php foreach ($section['products'] as $productId):
                $listing = $sectionProducts[$productId] ?? null;
                if ($listing) { require __DIR__ . '/storefront_listing.php'; }
            endforeach; ?>
        </div>
    </section>
<?php endforeach; ?>
