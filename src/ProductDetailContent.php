<?php

declare(strict_types=1);

final class ProductDetailViolation extends RuleViolation {}

trait ProductDetailContent
{
    public const PRODUCT_DETAIL_BLOCKS = 8;

    public function releaseDetailBlocks(int $release): array
    {
        return $this->rows('SELECT d.position,d.media_id,d.alt,d.description,m.width,m.height,m.withdrawn_at
            FROM product_release_details d LEFT JOIN storefront_media m ON m.id=d.media_id
            WHERE d.release_id=? ORDER BY d.position', [$release]);
    }

    private function saveReleaseDetailBlocks(int $release, int $shop, int $source, ?array $blocks): void
    {
        if ($blocks === null) {
            if ($source) {
                $this->query('INSERT INTO product_release_details (release_id,position,media_id,alt,description)
                    SELECT ?,position,media_id,alt,description FROM product_release_details WHERE release_id=?', [$release, $source]);
            }
            return;
        }
        if (count($blocks) > self::PRODUCT_DETAIL_BLOCKS) {
            throw new ProductDetailViolation('商品图文详情最多 8 个内容块。');
        }
        $existingMedia = $source ? array_column($this->releaseDetailBlocks($source), 'media_id') : [];
        $position = 0;
        foreach ($blocks as $block) {
            $media = $block['media_id'] ?? null;
            $alt = $block['alt'] ?? '';
            $description = $block['description'] ?? '';
            if (!is_array($block) || ($media !== null && (!is_int($media) || $media < 1))
                || !is_string($alt) || !preg_match('/^.{0,160}$/usD', $alt)
                || !is_string($description) || !preg_match('/^.{0,1200}$/usD', $description)) {
                throw new ProductDetailViolation('请检查详情图片、替代说明和正文长度。');
            }
            $alt = trim($alt);
            $description = trim($description);
            if ($media === null && $alt === '' && $description === '') {
                continue;
            }
            if ($media !== null) {
                $asset = $this->one('SELECT alt,withdrawn_at FROM storefront_media WHERE id=? AND shop_id=?', [$media, $shop]);
                if (!$asset || ($asset['withdrawn_at'] !== null && !in_array($media, $existingMedia, true))) {
                    throw new ProductDetailViolation('请选择本店可用的详情图片。');
                }
                if ($alt === '') {
                    $alt = $asset['alt'];
                }
            } elseif ($alt !== '') {
                throw new ProductDetailViolation('替代说明需对应一张详情图片。');
            }
            $this->query('INSERT INTO product_release_details (release_id,position,media_id,alt,description) VALUES (?,?,?,?,?)',
                [$release, ++$position, $media, $alt, $description]);
        }
    }

    public function withdrawStorefrontMedia(int $merchant, int $media): void
    {
        $this->transaction(function () use ($merchant, $media): void {
            $shop = $this->lockMerchantCatalog($merchant);
            $asset = $this->one('SELECT withdrawn_at FROM storefront_media WHERE id=? AND shop_id=? FOR UPDATE', [$media, $shop]);
            if (!$asset) {
                throw new RuleViolation('素材不存在或不属于本店。');
            }
            if ($asset['withdrawn_at'] !== null) {
                return;
            }
            $this->query('UPDATE storefront_media SET withdrawn_at=UTC_TIMESTAMP(),withdrawn_by=? WHERE id=?', [$merchant, $media]);
            $this->audit($merchant, 'storefront.media_withdrawn', $media, ['shop_id' => $shop]);
        });
    }
}
