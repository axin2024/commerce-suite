<?php
declare(strict_types=1);

trait MarketVenues
{
    public function createVenue(int $admin, string $title, string $intro, string $zone,
        string $from, string $until, int $cover, array $sections): int
    {
        $this->actor($admin, 'admin');
        $title = trim($title);
        if ($title === '' || !preg_match('/^.{1,100}$/usD', $title) || !preg_match('/^.{0,240}$/usD', $intro)
            || !in_array($zone, DateTimeZone::listIdentifiers(), true) || !$sections || count($sections) > 5) {
            throw new RuleViolation('请核对会场名称、说明、时区及主题货架。');
        }
        $bounds = [];
        foreach ([$from, $until] as $local) {
            $time = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $local, new DateTimeZone($zone));
            if (!$time || $time->format('Y-m-d\TH:i') !== $local) {
                throw new RuleViolation('请填写该时区有效的排期时间。');
            }
            $bounds[] = $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }
        if ($bounds[0] >= $bounds[1] || !$this->catalogProduct($cover)) {
            throw new RuleViolation('结束时间须晚于开始时间，封面请选择已上架商品。');
        }
        $shelves = [];
        foreach ($sections as $section) {
            $name = trim($section['name']);
            $products = array_values(array_unique($section['products']));
            if (!$products && $name === '') {
                continue;
            }
            if (!$products || count($products) > 12 || !preg_match('/^.{1,60}$/usD', $name)) {
                throw new RuleViolation('每个主题货架须填写用途名称并选取一至十二个商品。');
            }
            foreach ($products as $sku) {
                if (!$this->catalogProduct($sku)) {
                    throw new RuleViolation('货架包含未上架商品。');
                }
            }
            $shelves[] = ['name' => $name, 'products' => $products];
        }
        if (!$shelves) {
            throw new RuleViolation('至少配置一个主题货架。');
        }
        return $this->insert('INSERT INTO market_venues (title,intro,timezone,starts_at,ends_at,cover_product,sections,created_by)
            VALUES (?,?,?,?,?,?,?,?)', [$title, trim($intro), $zone, ...$bounds, $cover, json_encode($shelves, JSON_THROW_ON_ERROR), $admin]);
    }

    public function publishVenue(int $admin, int $venue): void
    {
        $this->transaction(function () use ($admin, $venue): void {
            $this->actor($admin, 'admin');
            $row = $this->one('SELECT id,published_at,ends_at>UTC_TIMESTAMP() AS valid FROM market_venues WHERE id=? FOR UPDATE', [$venue]);
            if (!$row || !$row['valid']) {
                throw new RuleViolation('该排期不存在或已结束。');
            }
            if (!$row['published_at']) {
                $this->query('UPDATE market_venues SET published_at=UTC_TIMESTAMP() WHERE id=?', [$venue]);
                $this->audit($admin, 'venue.published', $venue, []);
            }
        });
    }

    public function venueCalendar(int $admin): array
    {
        $this->actor($admin, 'admin');
        return $this->rows('SELECT id,title,timezone,starts_at,ends_at,published_at FROM market_venues ORDER BY starts_at DESC,id DESC LIMIT 100');
    }

    public function previewVenue(int $admin, int $venue): ?array
    {
        $this->actor($admin, 'admin');
        return $this->one('SELECT * FROM market_venues WHERE id=?', [$venue]);
    }

    public function currentVenue(): ?array
    {
        return $this->one('SELECT * FROM market_venues WHERE published_at IS NOT NULL AND starts_at<=UTC_TIMESTAMP()
            AND ends_at>UTC_TIMESTAMP() ORDER BY starts_at DESC,id DESC LIMIT 1');
    }

    public function openVenueCalendar(int $merchant): array
    {
        $this->shopActor($merchant, 'catalog');
        return $this->rows('SELECT id,title,ends_at FROM market_venues WHERE published_at IS NOT NULL AND ends_at>UTC_TIMESTAMP()
            ORDER BY starts_at,id LIMIT 100');
    }

    public function publicVenueCalendar(): array
    {
        return $this->rows('SELECT id,title,timezone,starts_at,ends_at FROM market_venues
            WHERE published_at IS NOT NULL AND ends_at>UTC_TIMESTAMP() ORDER BY starts_at,id LIMIT 30');
    }

    public function applyVenueOffer(int $merchant, int $venue, int $product, int $price, int $quota): void
    {
        $this->transaction(function () use ($merchant,$venue,$product,$price,$quota): void {
            $shop = $this->lockMerchantCatalog($merchant);
            $sku = $this->catalogProduct($product);
            $event = $this->one('SELECT sections FROM market_venues WHERE id=? AND published_at IS NOT NULL AND ends_at>UTC_TIMESTAMP() FOR SHARE', [$venue]);
            $included = $event ? array_merge(...array_column(json_decode($event['sections'], true, flags: JSON_THROW_ON_ERROR), 'products')) : [];
            if (!$sku || (int)$sku['shop_id'] !== $shop || !in_array($product, $included, true)
                || $price < 1 || $price >= (int)$sku['price'] || $quota < 1 || $quota > 1000000) {
                throw new RuleViolation('请选择会场货架中的本店商品，填写低于标价的活动价和有效名额。');
            }
            $old = $this->one('SELECT * FROM venue_offers WHERE venue_id=? AND product_id=? FOR UPDATE', [$venue,$product]);
            if ($old && $old['state'] !== 'rejected') {
                throw new RuleViolation('该商品已有待审或已批准的活动报名。');
            }
            if ($old) {
                $this->query("UPDATE venue_offers SET price=?,quota=?,release_id=?,state='pending' WHERE id=?",
                    [$price,$quota,$sku['release_id'],$old['id']]);
            } else {
                $this->query('INSERT INTO venue_offers (venue_id,product_id,release_id,price,quota) VALUES (?,?,?,?,?)',
                    [$venue,$product,$sku['release_id'],$price,$quota]);
            }
            $this->audit($merchant, 'venue.offer_applied', $venue, ['product'=>$product,'release'=>$sku['release_id'],'price'=>$price,'quota'=>$quota]);
        });
    }

    public function reviewVenueOffer(int $admin, int $offer, bool $approve): void
    {
        $this->transaction(function () use ($admin,$offer,$approve): void {
            $this->actor($admin, 'admin');
            $updated = $this->query("UPDATE venue_offers o JOIN market_venues v ON v.id=o.venue_id
                JOIN products p ON p.id=o.product_id JOIN shops s ON s.id=p.shop_id SET o.state=?
                WHERE o.id=? AND o.state='pending' AND v.ends_at>UTC_TIMESTAMP() AND
                (?=0 OR (p.release_id=o.release_id AND p.status='active' AND s.status='active'))",
                [$approve ? 'approved' : 'rejected',$offer,(int)$approve]);
            if (!$updated->rowCount()) { throw new RuleViolation('报名已处理、商品版本已变更或活动已结束。'); }
            $this->audit($admin, 'venue.offer_reviewed', $offer, ['approved'=>$approve]);
        });
    }

    private function availableVenueOffer(int $venue, int $sku, int $release, int $quantity, bool $lock): ?array
    {
        return $this->one("SELECT id,venue_id,price FROM venue_offers
            WHERE venue_id=? AND product_id=? AND release_id=? AND state='approved' AND quota-used>=?"
            . ($lock ? ' FOR UPDATE' : ''), [$venue,$sku,$release,$quantity]);
    }

    private function releaseVenueQuota(int $order): void
    {
        $rows = $this->rows('SELECT a.item_id,a.offer_id,a.quantity FROM venue_order_allocations a
            JOIN order_items i ON i.id=a.item_id JOIN merchant_orders m ON m.id=i.merchant_order_id
            WHERE m.order_id=? AND a.released=0 ORDER BY a.offer_id FOR UPDATE', [$order]);
        foreach ($rows as $row) {
            $this->query('UPDATE venue_offers SET used=used-? WHERE id=?', [$row['quantity'],$row['offer_id']]);
            $this->query('UPDATE venue_order_allocations SET released=1 WHERE item_id=?', [$row['item_id']]);
        }
    }
}
