<?php

function catalogDemoPhoto(array $product): ?string
{
    if (!demoEnabled()) {
        return null;
    }
    $photos = [
        '北仓选物' => ['NORTH-01' => 'north-01', 'NORTH-02' => 'north-02', 'NORTH-03' => 'north-03', 'NORTH-04' => 'north-04'],
        '池畔工房' => ['POND-01' => 'pond-01', 'POND-02' => 'pond-02', 'POND-03' => 'pond-03', 'POND-04' => 'pond-04'],
    ];
    return $photos[$product['shop_name']][$product['sku']] ?? null;
}

function catalogProductUrl(int $id, string $fulfillment = 'auto', string $region = ''): string
{
    return '/?page=product&product=' . $id . ($fulfillment === 'auto' ? '' : '&fulfillment=' . rawurlencode($fulfillment))
        . ($region === '' ? '' : '&region=' . rawurlencode($region));
}

function storefrontMediaUrl(int $id, bool $preview = false): string
{
    return '/?page=store_media&media=' . $id . ($preview ? '&preview=1' : '');
}

function renderProductPicture(array $image, bool $preview = false, bool $zoom = false, bool $priority = false): void
{
    $withdrawn = $image['withdrawn_at'] !== null;
    $src = storefrontMediaUrl((int) $image['id'], $preview);
    ?>
    <div class="product-picture"<?= $withdrawn ? '' : ' data-product-picture' ?>>
        <?php if (!$withdrawn): ?>
            <?php if ($zoom): ?><a href="<?= e($src) ?>" data-product-zoom data-media-source aria-label="放大 <?= e($image['alt']) ?>"><?php endif; ?>
                <img src="<?= e($src) ?>" alt="<?= e($image['alt']) ?>" width="<?= e($image['width']) ?>" height="<?= e($image['height']) ?>"
                    <?= $priority ? 'fetchpriority="high"' : 'loading="lazy"' ?><?= $zoom ? '' : ' data-media-source' ?>>
            <?php if ($zoom): ?></a><?php endif; ?>
        <?php endif; ?>
        <span class="product-picture-fallback" data-media-fallback<?= $withdrawn ? '' : ' hidden' ?>>
            <?= e($image['alt']) ?><?= $withdrawn ? '（图片已撤回）' : '' ?>
        </span>
    </div>
    <?php
}

function storefrontUrl(string $slug): string
{
    return '/s/' . rawurlencode($slug);
}

function storefrontCatalogFilters(): array
{
    $filters = [];
    $purpose = $_GET['purpose'] ?? '';
    if (is_string($purpose) && trim($purpose) !== '' && strlen($purpose) <= 240) {
        $filters['purpose'] = trim($purpose);
    }
    foreach (['size', 'color'] as $attribute) {
        $values = [];
        foreach (array_slice((array) ($_GET[$attribute] ?? []), 0, 12) as $value) {
            if (is_string($value) && trim($value) !== '' && strlen($value) <= 100) {
                $values[] = trim($value);
            }
        }
        if ($values) {
            $filters[$attribute] = count($values) === 1 ? $values[0] : array_values(array_unique($values));
        }
    }
    $fulfillment = array_values(array_unique(array_intersect(
        array_filter(array_slice((array) ($_GET['fulfillment'] ?? []), 0, 2), 'is_string'), ['web', 'store'])));
    if ($fulfillment) {
        $filters['fulfillment'] = $fulfillment;
    }
    foreach (array_slice((array) ($_GET['attrs'] ?? []), 0, 16, true) as $key => $raw) {
        if (!preg_match('/^[a-z][a-z0-9_]{0,31}$/D', (string) $key)) {
            continue;
        }
        $values = array_filter(array_slice((array) $raw, 0, 24), static fn(mixed $value): bool =>
            is_string($value) && $value !== '' && strlen($value) <= 600 && preg_match('//u', $value));
        if ($values) {
            $filters['attrs'][$key] = array_values(array_unique($values));
        }
    }
    foreach (['shop', 'pickup_location'] as $key) {
        $value = filter_var($_GET[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($value) {
            $filters[$key] = $value;
        }
    }
    foreach (['min', 'max'] as $key) {
        $value = $_GET[$key] ?? null;
        if (is_string($value) && preg_match('/^\d{1,7}(?:\.\d{1,2})?$/D', $value)) {
            [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
            $filters[$key] = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
        }
    }
    if (($_GET['available'] ?? '') === '1') {
        $filters['available'] = true;
    }
    return $filters;
}

function storefrontCursor(): string
{
    $cursor = $_GET['cursor'] ?? '';
    return is_string($cursor) && strlen($cursor) <= 70 ? $cursor : '';
}

function storefrontUrlWithFilters(string $path, array $filters, string $anchor): string
{
    $query = http_build_query($filters, '', '&', PHP_QUERY_RFC3986);
    return $path . ($query === '' ? '' : '?' . $query) . '#' . $anchor;
}
