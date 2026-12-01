<?php
declare(strict_types=1);

trait VenueFunnel
{
    /** A session visitor survives login; a logout starts a fresh anonymous identity. */
    public function claimVenueVisits(string $visitor, int $buyer): void
    {
        $this->actor($buyer,'buyer');
        $this->query('UPDATE venue_visits SET buyer_id=? WHERE visitor=? AND buyer_id IS NULL', [$buyer,$visitor]);
    }

    public function recordVenueVisit(string $visitor, ?int $buyer, int $venue, ?int $clickedProduct = null, ?int $clickedShop = null): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$visitor)) { throw new InvalidArgumentException('Invalid visitor key'); }
        $this->transaction(function () use ($visitor,$buyer,$venue,$clickedProduct,$clickedShop): void {
            $live = $this->currentVenue();
            if (!$live || (int)$live['id'] !== $venue) { return; }
            $sections = json_decode($live['sections'],true,flags:JSON_THROW_ON_ERROR);
            $products = array_unique(array_merge(...array_column($sections,'products')));
            $slots = implode(',',array_fill(0,count($products),'?'));
            $listed = $this->rows("SELECT p.id,p.shop_id FROM products p JOIN shops s ON s.id=p.shop_id
                WHERE p.id IN ($slots) AND p.status='active' AND s.status='active'",array_values($products));
            $shops = array_unique(array_column($listed,'shop_id'));
            if (!$listed || ($clickedProduct !== null && !in_array($clickedProduct,array_column($listed,'id')))
                || ($clickedShop !== null && !in_array($clickedShop,$shops))) { return; }
            $click = (int)($clickedProduct !== null || $clickedShop !== null);
            $this->query('INSERT INTO venue_visits(venue_id,visitor,buyer_id,visit_day,clicked_at)
                VALUES(?,?,?,UTC_DATE(),IF(?,UTC_TIMESTAMP(6),NULL))
                ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id),clicked_at=IF(?,UTC_TIMESTAMP(6),clicked_at)',
                [$venue,$visitor,$buyer,$click,$click]);
            $visit = (int)$this->db->lastInsertId();
            $values = implode(',',array_fill(0,count($shops),'(?,?)'));
            $args = [];
            foreach ($shops as $shop) { array_push($args,$visit,$shop); }
            $this->query("INSERT INTO venue_visit_shops(visit_id,shop_id) VALUES $values
                ON DUPLICATE KEY UPDATE carted=carted",$args);
        });
    }

    private function lastVenueClick(?int $buyer, ?string $visitor): ?array
    {
        $identity = $buyer === null ? 'visitor=? AND buyer_id IS NULL' : 'buyer_id=?';
        return $this->one("SELECT id,clicked_at FROM venue_visits WHERE $identity
            AND clicked_at BETWEEN UTC_TIMESTAMP(6)-INTERVAL 7 DAY AND UTC_TIMESTAMP(6)
            ORDER BY clicked_at DESC,id DESC LIMIT 1",[$buyer ?? $visitor]);
    }

    public function recordVenueCart(?int $buyer, ?string $visitor, int $product): void
    {
        $visit = $this->lastVenueClick($buyer,$visitor);
        if ($visit) {
            $this->query('UPDATE venue_visit_shops v JOIN products p ON p.shop_id=v.shop_id AND p.id=?
                SET v.carted=1 WHERE v.visit_id=?',[$product,$visit['id']]);
        }
    }

    private function attributeVenuePayment(int $order): void
    {
        $buyer = $this->one('SELECT buyer_id FROM orders WHERE id=?',[$order]);
        $visit = $this->lastVenueClick((int)$buyer['buyer_id'],null);
        if ($visit) {
            $this->query('INSERT INTO venue_paid_orders(merchant_order_id,visit_id,shop_id,attributed_at,clicked_at)
                SELECT m.id,v.visit_id,m.shop_id,UTC_TIMESTAMP(6),? FROM merchant_orders m
                JOIN venue_visit_shops v ON v.shop_id=m.shop_id AND v.visit_id=? WHERE m.order_id=?',
                [$visit['clicked_at'],$visit['id'],$order]);
        }
    }

    public function venueFunnel(int $actor,string $from,string $until,?int $venue,?int $shop): array
    {
        $user = $this->actor($actor,'admin','merchant');
        if ($user['role'] === 'merchant') {
            $own = (int)$this->shopActor($actor,'finance')['shop_id'];
            if ($shop !== null && $shop !== $own) { throw new RuleViolation('无权读取其他店铺的经营数据。',403); }
            $shop = $own;
        }
        foreach ([$from,$until] as $day) {
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d',$day);
            if (!$parsed || $parsed->format('Y-m-d') !== $day) { throw new RuleViolation('请选择有效日期。',400); }
        }
        if ($from > $until) { throw new RuleViolation('结束日期须晚于或等于开始日期。',400); }
        $where = 'v.visit_day BETWEEN ? AND ?';
        $args = [$from,$until];
        if ($venue !== null) { $where .= ' AND v.venue_id=?'; $args[] = $venue; }
        if ($shop !== null) { $where .= ' AND s.shop_id=?'; $args[] = $shop; }
        $cohort = "WITH cohort AS (SELECT v.id,v.venue_id,s.shop_id,s.carted,
            IF(v.buyer_id IS NULL,CONCAT('v',v.visitor),CONCAT('b',v.buyer_id)) AS person
            FROM venue_visits v JOIN venue_visit_shops s ON s.visit_id=v.id WHERE $where),
            sales AS (SELECT c.person,c.venue_id,a.merchant_order_id,a.clicked_at,a.attributed_at,m.order_id,m.shop_id,m.total
                FROM cohort c JOIN venue_paid_orders a ON a.visit_id=c.id AND a.shop_id=c.shop_id
                JOIN merchant_orders m ON m.id=a.merchant_order_id)";
        $totals = $this->one($cohort . " SELECT COUNT(DISTINCT person) AS visitors,
            COUNT(DISTINCT IF(carted,person,NULL)) AS carts,
            (SELECT COUNT(DISTINCT person) FROM sales) AS buyers,
            (SELECT COUNT(DISTINCT order_id) FROM sales) AS orders,
            (SELECT COALESCE(SUM(total),0) FROM sales) AS paid,
            (SELECT COALESCE(SUM(l.gross),0) FROM sales x JOIN ledger l ON l.merchant_order_id=x.merchant_order_id
                AND l.event_key LIKE 'refund-%') AS refunds,
            (SELECT COALESCE(SUM(l.gross),0) FROM sales x JOIN ledger l ON l.merchant_order_id=x.merchant_order_id
                AND l.event_key LIKE 'exchange-%') AS exchanges FROM cohort",$args);
        $details = $this->rows($cohort . " SELECT x.order_id,x.merchant_order_id,x.total,x.shop_id,s.name AS shop,
            x.venue_id,v.title,x.clicked_at,x.attributed_at,
            COALESCE((SELECT SUM(l.gross) FROM ledger l WHERE l.merchant_order_id=x.merchant_order_id
                AND l.event_key LIKE 'refund-%'),0) AS refunds,
            COALESCE((SELECT SUM(l.gross) FROM ledger l WHERE l.merchant_order_id=x.merchant_order_id
                AND l.event_key LIKE 'exchange-%'),0) AS exchanges
            FROM sales x JOIN shops s ON s.id=x.shop_id JOIN market_venues v ON v.id=x.venue_id
            ORDER BY x.attributed_at DESC,x.merchant_order_id DESC LIMIT 100",$args);
        $totals = array_map('intval',$totals);
        $totals['net'] = $totals['paid']+$totals['refunds']+$totals['exchanges'];
        $totals['conversion'] = $totals['visitors'] ? round(100*$totals['buyers']/$totals['visitors'],2) : 0;
        return ['totals'=>$totals,'details'=>$details];
    }
}
