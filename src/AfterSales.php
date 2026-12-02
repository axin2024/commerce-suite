<?php

declare(strict_types=1);

trait AfterSales
{
    public const AFTER_SALES_TYPES = ['return' => '退货退款', 'refund_only' => '仅退款'];

    private static function evidenceDigest(array $images): ?string
    {
        if (count($images) > self::REVIEW_MAX_IMAGES) {
            throw new RuleViolation('最多可上传三张售后凭证。');
        }
        $digests = [];
        foreach ($images as $image) {
            if (!is_string($image) || strlen($image) > self::REVIEW_IMAGE_BYTES) {
                throw new RuleViolation('每张凭证图片须在 2 MiB 以内。');
            }
            $digests[] = hash('sha256', $image);
        }
        return $digests ? hash('sha256', implode('', $digests)) : null;
    }

    private function saveAfterSalesEvidence(?int $refund, ?int $exchange, array $images): void
    {
        foreach (array_values($images) as $index => $image) {
            [$content] = self::encodeUserPhoto($image);
            $this->query('INSERT INTO after_sales_evidence (refund_id,exchange_id,position,content) VALUES (?,?,?,?)',
                [$refund, $exchange, $index + 1, $content]);
        }
    }

    public function afterSalesEvidence(int $viewer, int $id): ?array
    {
        if ($viewer < 1) {
            return null;
        }
        $actor = $this->profile($viewer);
        $row = $this->one('SELECT COALESCE(r.buyer_id,x.buyer_id) AS buyer_id,COALESCE(m.shop_id,x.shop_id) AS shop_id
            FROM after_sales_evidence f LEFT JOIN refunds r ON r.id=f.refund_id
            LEFT JOIN order_items i ON i.id=r.item_id LEFT JOIN merchant_orders m ON m.id=i.merchant_order_id
            LEFT JOIN sale_exchanges x ON x.id=f.exchange_id WHERE f.id=?', [$id]);
        if (!$row) {
            return null;
        }
        $shopAccess = $actor['role'] === 'merchant' && (int) $actor['shop_id'] === (int) $row['shop_id']
            && (self::canManage($actor, 'support') || self::canManage($actor, 'fulfillment'));
        if ((int) $row['buyer_id'] !== $viewer && $actor['role'] !== 'admin' && !$shopAccess) {
            return null;
        }
        return $this->one('SELECT content FROM after_sales_evidence WHERE id=?', [$id]);
    }

    public function buyerAfterSalesLine(int $buyer, int $item): ?array
    {
        $this->actor($buyer, 'buyer');
        return $this->transaction(function () use ($buyer, $item): ?array {
            $line = $this->one("SELECT i.*,m.order_id,m.shop_id,lr.return_spent
                FROM order_items i JOIN merchant_orders m ON m.id=i.merchant_order_id JOIN orders o ON o.id=m.order_id
                LEFT JOIN loyalty_revisions lr ON lr.id=o.loyalty_revision_id
                WHERE i.id=? AND o.buyer_id=? AND o.status='paid' AND m.status='fulfilled'", [$item, $buyer]);
            if (!$line) {
                return null;
            }
            $line['claims'] = $this->rows('SELECT r.id,r.status,r.request_kind,r.quantity,
                ' . self::OPEN_RETURN_QUANTITY . ' AS held
                FROM refunds r WHERE r.item_id=? AND r.buyer_id=? ORDER BY r.id DESC', [$item, $buyer]);
            $line['exchanges'] = $this->rows('SELECT id,state FROM sale_exchanges WHERE item_id=? AND buyer_id=? ORDER BY id DESC', [$item, $buyer]);
            $exchangeUsage = count(array_filter($line['exchanges'], static fn(array $x): bool => !in_array($x['state'], ['cancelled', 'rejected'], true)));
            $held = array_sum(array_column($line['claims'], 'held')) + (int) $line['refunded_quantity'];
            $line['available'] = max(0, (int) $line['quantity'] - $held - $exchangeUsage);
            $line['estimates'] = [];
            $cash = (int) $line['quantity'] * (int) $line['unit_price'] - (int) $line['discount'] - (int) $line['points_spent'];
            for ($requested = 1; $requested <= min(99, $line['available']); $requested++) {
                $line['estimates'][$requested] = self::returnShare($cash, $held, $held + $requested, (int) $line['quantity']);
            }
            return $line;
        });
    }

    public function cancelAfterSales(int $buyer, int $refund): void
    {
        $this->actor($buyer, 'buyer');
        $this->transaction(function () use ($buyer, $refund): void {
            $this->one('SELECT id FROM users WHERE id=? FOR UPDATE', [$buyer]);
            $line = $this->one('SELECT i.id FROM refunds r JOIN order_items i ON i.id=r.item_id
                WHERE r.id=? AND r.buyer_id=? AND NOT EXISTS (SELECT 1 FROM channel_returns c WHERE c.refund_id=r.id)
                FOR UPDATE OF i', [$refund, $buyer]);
            if (!$line) {
                throw new RuleViolation('售后申请不存在。');
            }
            $row = $this->one('SELECT status FROM refunds WHERE id=? FOR UPDATE', [$refund]);
            if ($row['status'] === 'cancelled') {
                return;
            }
            if (!in_array($row['status'], ['pending', 'return_authorized'], true)) {
                throw new RuleViolation('货物已经寄回或已开始退款，无法撤销申请。');
            }
            $this->query("UPDATE refunds SET status='cancelled',cancelled_at=UTC_TIMESTAMP() WHERE id=?", [$refund]);
            $this->audit($buyer, 'refund.cancelled', $refund, ['item_id' => (int) $line['id']]);
        });
    }

    public function buyerAfterSalesRefund(int $buyer, int $refund): ?array
    {
        $this->actor($buyer, 'buyer');
        $row = $this->one('SELECT r.*,i.name,i.sku,m.order_id,o.promotion_revision_id,pr.refund_coupon,
            p.reference AS payment_reference,p.provider AS payment_provider,p.amount AS payment_amount,
            a.result,
            ' . self::RETURN_TIMED_OUT . ' AS timed_out,
            pr.ends_at IS NOT NULL AND pr.ends_at<=UTC_TIMESTAMP() AS coupon_expired,
            EXISTS(SELECT 1 FROM coupon_claims c WHERE c.order_id=m.order_id AND c.redeemed_at IS NOT NULL) AS coupon_used,
            EXISTS(SELECT 1 FROM coupon_refund_restorations c WHERE c.order_id=m.order_id) AS coupon_restored,
            EXISTS(SELECT 1 FROM channel_returns c WHERE c.refund_id=r.id) AS channel_owned
            FROM refunds r JOIN order_items i ON i.id=r.item_id JOIN merchant_orders m ON m.id=i.merchant_order_id
            JOIN orders o ON o.id=m.order_id LEFT JOIN payments p ON p.order_id=m.order_id
            LEFT JOIN promotion_revisions pr ON pr.id=o.promotion_revision_id
            LEFT JOIN return_payment_attempts a ON a.refund_id=r.id
            WHERE r.id=? AND r.buyer_id=?', [$refund, $buyer]);
        if ($row) {
            $row['can_lookup'] = $row['status'] === 'refund_pending' && $row['payment_provider'] !== null
                && (int) $row['amount'] > 0
                && $this->paymentChannels->canLookupReturn($row['payment_provider']);
            $row['channel_history'] = $this->rows("SELECT action,created_at,JSON_UNQUOTE(JSON_EXTRACT(details,'$.result')) AS result
                FROM audit_log WHERE entity_id=? AND action IN
                ('refund.submitted_to_channel','refund.channel_queried','refund.channel_status') ORDER BY id", [$refund]);
        }
        return $row;
    }

    private static function returnShare(int $total, int $before, int $after, int $quantity): int
    {
        return intdiv($total * $after, $quantity) - intdiv($total * $before, $quantity);
    }
}
