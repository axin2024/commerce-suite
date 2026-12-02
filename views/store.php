<?php require_once __DIR__ . '/catalog_media.php'; ?>
<nav class="store-breadcrumb" aria-label="当前位置"><a href="/#catalog">所有店铺商品</a><span aria-hidden="true">/</span><span aria-current="page">店铺</span></nav>
<?php if (!$storefront): ?>
    <section class="panel store-empty"><h1>店铺暂不可访问</h1><a href="/#catalog">返回商品目录</a></section>
<?php else:
    require __DIR__ . '/storefront_brand.php';
    $url = storefrontUrl($storefront['slug']);
    $search = is_string($_GET['q'] ?? null) && strlen($_GET['q']) <= 150 ? $_GET['q'] : '';
    $storeFilters = storefrontCatalogFilters();
    unset($storeFilters['shop']);
    $catalogPage = $app->publicCatalogPage($search, null, '', '', ['shop' => (int) $storefront['shop_id']] + $storeFilters, storefrontCursor());
    $catalog = [];
    foreach ($catalogPage['products'] as $variant) {
        $catalog[$variant['page_id']][] = $variant;
    }
    $pageFilters = ['q' => $search] + $storeFilters;
    foreach (['min', 'max'] as $priceField) {
        if (isset($pageFilters[$priceField])) {
            $pageFilters[$priceField] = number_format($pageFilters[$priceField] / 100, 2, '.', '');
        }
    }
    $paginationUrl = static fn(string $token): string => storefrontUrlWithFilters($url, $pageFilters + ['cursor' => $token], 'store-catalog');
    $filterPath = $url;
    $filterAnchor = 'store-catalog';
    ?>
    <section class="storefront-section" id="store-catalog" aria-labelledby="store-catalog-heading">
        <h2 id="store-catalog-heading">店内全部商品</h2>
        <p class="muted">共 <?= e($catalogPage['total']) ?> 款商品</p>
        <form method="get" action="<?= e($url) ?>#store-catalog" class="search" role="search">
            <input aria-label="搜索本店商品" name="q" value="<?= e($search) ?>" maxlength="100" placeholder="搜索本店商品">
            <?php require __DIR__ . '/storefront_filters.php'; ?>
            <button>搜索</button><a href="<?= e($url) ?>#store-catalog">清除筛选</a>
        </form>
        <?php require __DIR__ . '/catalog_active_filters.php'; ?>
        <?php if ($catalogPage['reset']): ?><p role="status">商品结果已更新，已回到第一页。</p><?php endif; ?>
        <?php if (!$catalog): ?><p class="panel store-empty">暂无符合条件的店内商品。</p><?php endif; ?>
        <div class="product-grid">
            <?php foreach ($catalog as $variants):
                $listing = $variants[0];
                require __DIR__ . '/storefront_listing.php';
            endforeach; ?>
        </div>
        <?php require __DIR__ . '/catalog_pagination.php'; ?>
    </section>
<?php endif; ?>
