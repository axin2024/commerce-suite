<?php
require_once __DIR__ . '/catalog_media.php';
$cover = $app->catalogProduct((int)$venue['cover_product']);
$photo = $cover ? catalogDemoPhoto($cover) : null;
$coverUrl = !empty($cover['cover_media_id']) ? storefrontMediaUrl((int)$cover['cover_media_id'])
    : ($photo ? '/images/' . $photo . '-720.webp' : null);
$sections = json_decode($venue['sections'], true, flags: JSON_THROW_ON_ERROR);
$brands = [];
?>
<section class="hero" aria-label="主题会场">
    <div class="hero-copy"><h1><?= e($venue['title']) ?></h1><p><?= e($venue['intro']) ?></p>
        <a class="button" href="#venue-shelves">逛主题货架</a></div>
    <?php if ($coverUrl): ?><div class="hero-picture"><img src="<?= e($coverUrl) ?>" alt="<?= e($cover['name']) ?>" width="720" height="540"></div><?php endif; ?>
</section>
<section id="venue-shelves">
<?php foreach ($sections as $shelf): ?>
    <h2><?= e($shelf['name']) ?></h2>
    <div class="product-grid">
    <?php foreach ($shelf['products'] as $sku):
        $item = $app->catalogProduct((int)$sku);
        if (!$item) { continue; }
        if ($item['storefront_slug']) { $brands[$item['storefront_slug']] = $item['storefront_title']; }
        $photo = catalogDemoPhoto($item);
    ?>
        <article class="panel">
            <a href="<?= e(catalogProductUrl((int)$sku) . '&venue=' . $venue['id']) ?>">
                <?php if ($item['cover_media_id'] || $photo): ?>
                    <img class="product-image" loading="lazy" width="360" height="270"
                        src="<?= e($item['cover_media_id'] ? storefrontMediaUrl((int)$item['cover_media_id']) : '/images/' . $photo . '-360.webp') ?>" alt="">
                <?php endif; ?>
                <?= e($item['name']) ?> · <?= e($item['sku']) ?>
            </a>
            <p><?= cash($item['price']) ?> · <?= $item['stock'] > $item['reserved'] ? '现货' : '暂时缺货' ?></p>
            <?php if ($role === 'buyer' && empty($preview)): ?>
                <?php form('favorite_save'); echo field('product', $item['id']); ?><button class="secondary">收藏</button></form>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
    </div>
<?php endforeach; ?>
<?php if ($brands): ?><nav aria-label="会场品牌店"><?php foreach ($brands as $slug => $label): ?>
    <a class="button secondary" href="<?= e(storefrontUrl($slug) . '?venue=' . $venue['id']) ?>"><?= e($label) ?></a>
<?php endforeach; ?></nav><?php endif; ?>
</section>
