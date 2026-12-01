<?php
declare(strict_types=1);

trait MarketWishes
{
    public function saveWish(int $buyer, int $sku, int $location, bool $notify): void
    {
        $this->transaction(function () use ($buyer, $sku, $location, $notify): void {
            $this->actor($buyer, 'buyer');
            $product = $this->one("SELECT p.id FROM products p JOIN shops s ON s.id=p.shop_id
                JOIN product_releases r ON r.id=p.release_id JOIN pickup_locations l ON l.shop_id=s.id
                WHERE p.id=? AND l.id=? AND l.enabled=1 AND r.pickup=1 AND p.status='active' AND s.status='active'
                FOR UPDATE", [$sku,$location]);
            if (!$product) {
                throw new RuleViolation('该商品或自提门店当前不可用。');
            }
            $this->query('INSERT INTO market_wishes (buyer_id,product_id,location_id,notify_enabled) VALUES (?,?,?,?)
                ON DUPLICATE KEY UPDATE notify_enabled=?', [$buyer,$sku,$location,(int)$notify,(int)$notify]);
        });
    }

    public function removeWish(int $buyer, int $wish, bool $unsubscribeOnly): void
    {
        $this->actor($buyer, 'buyer');
        $sql = $unsubscribeOnly ? 'UPDATE market_wishes SET notify_enabled=0' : 'DELETE FROM market_wishes';
        $this->query($sql . ' WHERE id=? AND buyer_id=?', [$wish,$buyer]);
    }

    public function buyerWishes(int $buyer): array
    {
        $this->actor($buyer, 'buyer');
        return $this->rows("SELECT w.*,p.name,p.sku,l.name AS location_name,
            (SELECT COUNT(*) FROM market_restock_notices n WHERE n.wish_id=w.id) AS notice_count,
            (SELECT MAX(n.created_at) FROM market_restock_notices n WHERE n.wish_id=w.id) AS last_notice,
            (l.enabled AND r.pickup AND p.status='active' AND s.status='active') AS listed
            FROM market_wishes w JOIN products p ON p.id=w.product_id JOIN shops s ON s.id=p.shop_id
            JOIN product_releases r ON r.id=p.release_id JOIN pickup_locations l ON l.id=w.location_id
            WHERE w.buyer_id=? ORDER BY last_notice DESC,w.id DESC", [$buyer]);
    }

    private function notifyRestock(int $product, int $warehouse, int $addedAvailable): void
    {
        if ($addedAvailable <= 0) {
            return;
        }
        // The product lock serializes inventory changes and registration. Only a zero-to-positive transition qualifies.
        $this->query("INSERT INTO market_restock_notices (wish_id,stock_version)
            SELECT w.id,p.version FROM products p JOIN shops s ON s.id=p.shop_id AND s.status='active'
            JOIN product_releases r ON r.id=p.release_id AND r.pickup=1
            JOIN warehouse_stock b ON b.product_id=p.id
            JOIN pickup_locations l ON l.warehouse_id=b.warehouse_id AND l.shop_id=p.shop_id AND l.enabled=1
            JOIN market_wishes w ON w.product_id=p.id AND w.location_id=l.id AND w.notify_enabled=1
            WHERE p.id=? AND p.status='active' AND b.warehouse_id=? AND b.stock>b.reserved AND b.stock-b.reserved<=?
            ON DUPLICATE KEY UPDATE stock_version=market_restock_notices.stock_version", [$product,$warehouse,$addedAvailable]);
    }
}
