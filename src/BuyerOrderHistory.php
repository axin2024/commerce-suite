<?php

declare(strict_types=1);

trait BuyerOrderHistory
{
    public function buyerOrderHistory(int $buyer, array $filters, string $cursor = ''): array
    {
        $this->actor($buyer, 'buyer');
        $where = ['o.buyer_id=?'];
        $params = [$buyer];
        $orderNumber = $filters['order_number'] ?? '';
        if ($orderNumber !== '') {
            $number = ltrim($orderNumber, '#');
            if (!ctype_digit($number) || strlen($number) > 19) {
                throw new RuleViolation('请输入有效的订单号。');
            }
            $where[] = '(o.id=? OR EXISTS (SELECT 1 FROM merchant_orders m WHERE m.order_id=o.id AND m.id=?))';
            array_push($params, $number, $number);
        }
        $status = $filters['status'] ?? '';
        if (in_array($status, ['unpaid', 'paid', 'cancelled'], true)) {
            $where[] = 'o.status=?';
            $params[] = $status;
        }
        foreach (['item' => "SELECT 1 FROM merchant_orders m JOIN order_items i ON i.merchant_order_id=m.id WHERE m.order_id=o.id AND i.name",
                  'shop' => "SELECT 1 FROM merchant_orders m JOIN shops s ON s.id=m.shop_id WHERE m.order_id=o.id AND s.name"] as $key => $query) {
            $value = $filters[$key] ?? '';
            if ($value !== '') {
                $where[] = "EXISTS ($query LIKE ? ESCAPE '!')";
                $params[] = '%' . strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            }
        }
        $utc = new DateTimeZone('UTC');
        $local = new DateTimeZone('Asia/Shanghai');
        $from = $filters['from'] ?? '';
        $through = $filters['through'] ?? '';
        if ($from !== '' && $through !== '' && $from > $through) {
            throw new RuleViolation('开始日期不得晚于结束日期。');
        }
        foreach (['from' => '>=', 'through' => '<'] as $field => $operator) {
            $value = $filters[$field] ?? '';
            if ($value === '') {
                continue;
            }
            $date = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)
                ? DateTimeImmutable::createFromFormat('!Y-m-d', $value, $local) : false;
            if (!$date || $date->format('Y-m-d') !== $value || $value < '1000-01-02' || $value >= '9999-12-31') {
                throw new RuleViolation('请输入有效的订单日期。');
            }
            $where[] = "o.created_at$operator?";
            $params[] = ($field === 'through' ? $date->modify('+1 day') : $date)->setTimezone($utc)->format('Y-m-d H:i:s');
        }
        if ($cursor !== '') {
            $date = preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\|(\d{1,19})$/D', $cursor, $parts)
                ? DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $parts[1], $utc) : false;
            if (!$date || $date->format('Y-m-d H:i:s') !== $parts[1]) {
                throw new RuleViolation('订单翻页位置已失效，请回到第一页。');
            }
            $where[] = '(o.created_at<? OR (o.created_at=? AND o.id<?))';
            array_push($params, $parts[1], $parts[1], $parts[2]);
        }
        $rows = $this->rows('SELECT o.*,r.name AS promotion_name,c.restored_at AS coupon_restored_at,
            a.recipient AS delivery_recipient,a.phone AS delivery_phone,
            t.started_at AS payment_started_at,t.failed_at AS payment_failed_at,
            o.expires_at<=UTC_TIMESTAMP() AS payment_expired,' . self::ORDER_CLOSURE_COLUMNS . ' FROM orders o
            LEFT JOIN promotion_revisions r ON r.id=o.promotion_revision_id LEFT JOIN coupon_refund_restorations c ON c.order_id=o.id
            LEFT JOIN order_shipping_addresses a ON a.order_id=o.id
            LEFT JOIN buyer_payment_attempts t ON t.order_id=o.id ' . self::ORDER_CLOSURE_JOIN . '
            WHERE ' . implode(' AND ', $where) . ' ORDER BY o.created_at DESC,o.id DESC LIMIT 21', $params);
        $next = '';
        if (count($rows) > 20) {
            array_pop($rows);
            $last = $rows[array_key_last($rows)];
            $next = $last['created_at'] . '|' . $last['id'];
        }
        return ['orders' => $rows, 'next' => $next];
    }
}
