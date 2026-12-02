<?php

declare(strict_types=1);

trait DirectCheckout
{
    public function startDirectCheckout(int $buyer, int $product, int $quantity): string
    {
        $this->actor($buyer, 'buyer');
        $sku = $this->catalogProduct($product);
        if (!$sku || $quantity < 1 || $quantity > 99 || $quantity > $sku['stock'] - $sku['reserved']) {
            throw new RuleViolation('该规格当前库存不足或不可购买，请重新选择。');
        }
        $draft = bin2hex(random_bytes(16));
        $this->query('INSERT INTO direct_checkout_drafts (id,buyer_id,product_id,quantity,expires_at)
            VALUES (?,?,?,?,UTC_TIMESTAMP() + INTERVAL 30 MINUTE)', [$draft, $buyer, $product, $quantity]);
        return $draft;
    }

    public function directCheckout(int $buyer, string $draft): ?array
    {
        $this->actor($buyer, 'buyer');
        return $this->one('SELECT d.*,q.snapshot,q.order_id FROM direct_checkout_drafts d
            LEFT JOIN quotes q ON q.token=d.quote_token AND q.buyer_id=d.buyer_id
            WHERE d.id=? AND d.buyer_id=? AND (d.expires_at>UTC_TIMESTAMP() OR q.order_id IS NOT NULL)', [$draft, $buyer]);
    }

    public function quoteDirectCheckout(
        int $buyer, string $draft, string $channel, string $destination, ?int $location, ?array $delivery = null,
    ): array
    {
        $this->actor($buyer, 'buyer');
        return $this->transaction(function () use ($buyer, $draft, $channel, $destination, $location, $delivery): array {
            $this->lockCart($buyer);
            $record = $this->lockDirectCheckout($buyer, $draft);
            if ($record['expired']) {
                throw new RuleViolation('本次购买已过期，请重新选购。');
            }
            $product = (int) $record['product_id'];
            $sku = $this->catalogProduct($product);
            if (!$sku) {
                throw new RuleViolation('商品已下架或店铺已停业。');
            }
            $oldQuote = $record['quote_token'] ? $this->one('SELECT order_id FROM quotes WHERE token=?', [$record['quote_token']]) : null;
            if ($oldQuote['order_id'] ?? null) {
                throw new RuleViolation('本次购买已生成订单，请到订单页查看。');
            }
            $locations = $channel === 'store' && $location !== null ? [$sku['shop_id'] => $location] : [];
            $shipping = $this->checkoutDeliveryAddress($buyer, $channel, $delivery);
            if ($shipping !== null) {
                $destination = $shipping['region_name'] . ' ' . $shipping['detail'];
            }
            $snapshot = $this->priceCart($buyer, [$product => (int) $record['quantity']], $channel, $destination, null, false, $locations, [], 0);
            if ($shipping !== null) {
                $snapshot['shipping_address'] = $shipping;
            }
            $snapshot['direct_draft'] = $draft;
            $quote = $this->recordQuote($buyer, $snapshot);
            $this->query('UPDATE direct_checkout_drafts SET quote_token=?,expires_at=UTC_TIMESTAMP() + INTERVAL 30 MINUTE WHERE id=?',
                [$quote['token'], $draft]);
            return $quote;
        });
    }

    private function lockDirectCheckout(int $buyer, string $draft): array
    {
        $record = $this->one('SELECT *,expires_at<=UTC_TIMESTAMP() AS expired FROM direct_checkout_drafts
            WHERE id=? AND buyer_id=? FOR UPDATE', [$draft, $buyer]);
        if (!$record) {
            throw new RuleViolation('未找到本次购买，请重新选购。');
        }
        return $record;
    }

    public function confirmDirectQuote(int $buyer, string $draft, string $token): int|array
    {
        return $this->placeQuote($buyer, $token, false, true, $draft);
    }
}
