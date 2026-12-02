<?php

declare(strict_types=1);

trait BuyerFavorites
{
    public function saveFavorite(int $buyer, int $product): void
    {
        $this->actor($buyer, 'buyer');
        $this->transaction(fn() => $this->storeFavorite($buyer, $product));
    }

    public function moveCartLineToFavorites(int $buyer, int $product, string $revision): void
    {
        $this->actor($buyer, 'buyer');
        $this->transaction(function () use ($buyer, $product, $revision): void {
            $this->lockCart($buyer);
            $line = $this->one('SELECT revision FROM cart_lines WHERE buyer_id=? AND product_id=? AND revision=?', [$buyer, $product, $revision]);
            if (!$line) {
                throw new RuleViolation('购物车已在其他页面更新，请刷新后重试。');
            }
            $this->storeFavorite($buyer, $product, true);
            $this->query('DELETE FROM cart_lines WHERE buyer_id=? AND product_id=? AND revision=?', [$buyer, $product, $revision]);
        });
    }

    private function storeFavorite(int $buyer, int $product, bool $allowUnlisted = false): void
    {
        $sku = $this->one("SELECT p.id,r.family_id,(p.status='active' AND s.status='active' AND r.id IS NOT NULL) AS listed
            FROM products p JOIN shops s ON s.id=p.shop_id LEFT JOIN product_releases r ON r.id=p.release_id
            WHERE p.id=? FOR SHARE OF p", [$product]);
        if (!$sku || (!$allowUnlisted && !$sku['listed'])) {
            throw new RuleViolation('该商品当前不可收藏。');
        }
        $series = $sku['family_id'] === null ? 'sku-' . $product : 'family-' . $sku['family_id'];
        $this->query('INSERT INTO buyer_favorites (buyer_id,series_key,recent_product_id) VALUES (?,?,?)
            ON DUPLICATE KEY UPDATE recent_product_id=?', [$buyer, $series, $product, $product]);
    }

    public function createFavoriteGroup(int $buyer, string $name): void
    {
        $this->actor($buyer, 'buyer');
        $name = trim($name);
        if (!preg_match('/^[^\p{C}]{1,60}$/uD', $name)) {
            throw new RuleViolation('请填写 1–60 个字符的分组名称。');
        }
        $this->query('INSERT INTO buyer_favorite_groups (buyer_id,name) VALUES (?,?)
            ON DUPLICATE KEY UPDATE id=buyer_favorite_groups.id', [$buyer, $name]);
    }

    public function moveFavorite(int $buyer, int $favorite, ?int $group): void
    {
        $this->actor($buyer, 'buyer');
        if ($group !== null && !$this->one('SELECT id FROM buyer_favorite_groups WHERE id=? AND buyer_id=?', [$group, $buyer])) {
            throw new RuleViolation('收藏分组不存在。');
        }
        $this->query('UPDATE buyer_favorites SET group_id=? WHERE id=? AND buyer_id=?', [$group, $favorite, $buyer]);
    }

    public function removeFavorite(int $buyer, int $favorite): void
    {
        $this->actor($buyer, 'buyer');
        $this->query('DELETE FROM buyer_favorites WHERE id=? AND buyer_id=?', [$favorite, $buyer]);
    }

    public function favoriteGroups(int $buyer): array
    {
        $this->actor($buyer, 'buyer');
        return $this->rows('SELECT id,name FROM buyer_favorite_groups WHERE buyer_id=? ORDER BY name,id', [$buyer]);
    }

    public function buyerFavorites(int $buyer): array
    {
        $this->actor($buyer, 'buyer');
        return $this->rows("SELECT f.id,f.group_id,p.id AS product_id,p.name,p.sku,r.color,r.size,
            (p.status='active' AND s.status='active' AND r.id IS NOT NULL) AS listed
            FROM buyer_favorites f JOIN products p ON p.id=f.recent_product_id JOIN shops s ON s.id=p.shop_id
            LEFT JOIN product_releases r ON r.id=p.release_id WHERE f.buyer_id=? ORDER BY f.id DESC", [$buyer]);
    }
}
