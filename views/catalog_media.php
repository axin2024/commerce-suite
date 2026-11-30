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

function catalogProductUrl(int $id): string
{
    return '/?page=product&product=' . $id;
}

function storefrontMediaUrl(int $id, bool $preview = false): string
{
    return '/?page=store_media&media=' . $id . ($preview ? '&preview=1' : '');
}

function storefrontUrl(string $slug): string
{
    return '/s/' . rawurlencode($slug);
}

function storefrontCatalogFilters(): array
{
    $filters = [];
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
