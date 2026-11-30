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
