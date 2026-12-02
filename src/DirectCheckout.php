<?php

declare(strict_types=1);

trait DirectCheckout
{
    public function startDirectCheckout(int $buyer, int $product, int $quantity, string $fulfillment = 'auto'): string
    {
        $this->actor($buyer, 'buyer');
        $location = str_starts_with($fulfillment, 'store:')
            ? filter_var(substr($fulfillment, 6), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : null;
        if ($location === false || ($location === null && !in_array($fulfillment, ['auto', 'web'], true))) {
            throw new RuleViolation('请选择有效的履约方式和自提门店。');
        }
        $channel = $location !== null ? 'store' : ($fulfillment === 'auto' ? null : 'web');
        $sku = $this->catalogProduct($product);
        $pickupStock = $sku && $sku['pickup'] && $channel !== 'web'
            ? $this->catalogPickupStock((int) $sku['shop_id'], [$product])[$product] ?? [] : [];
        if (!$sku || $quantity < 1 || $quantity > 99 || $quantity > self::catalogPurchaseStock($sku, $pickupStock, $fulfillment)) {
            throw new InventoryUnavailable('该规格在所选履约方式下库存不足或暂不可购买，请更换规格、履约方式或订阅到货。');
        }
        $draft = bin2hex(random_bytes(16));
        $this->query('INSERT INTO direct_checkout_drafts
            (id,buyer_id,product_id,quantity,selected_release_id,preferred_channel,pickup_location_id,expires_at)
            VALUES (?,?,?,?,?,?,?,UTC_TIMESTAMP() + INTERVAL 30 MINUTE)',
            [$draft, $buyer, $product, $quantity, $sku['release_id'], $channel, $location]);
        return $draft;
    }

    public function directCheckout(int $buyer, string $draft): ?array
    {
        $this->actor($buyer, 'buyer');
        return $this->one('SELECT d.*,q.snapshot,q.order_id,l.name AS preferred_location_name FROM direct_checkout_drafts d
            LEFT JOIN quotes q ON q.token=d.quote_token AND q.buyer_id=d.buyer_id
            LEFT JOIN pickup_locations l ON l.id=d.pickup_location_id
            WHERE d.id=? AND d.buyer_id=? AND (d.expires_at>UTC_TIMESTAMP() OR q.order_id IS NOT NULL)', [$draft, $buyer]);
    }

    public function directCheckoutRelease(int $product, int $release): ?array
    {
        return $this->one('SELECT r.name,p.sku,r.price,r.member_price,r.color,r.size FROM product_releases r
            JOIN products p ON p.id=r.product_id WHERE r.id=? AND r.product_id=?',
            [$release, $product]);
    }

    public function quoteDirectCheckout(
        int $buyer, string $draft, string $channel, string $destination, ?int $location, ?array $delivery = null,
    ): array
    {
        $this->actor($buyer, 'buyer');
        $result = $this->transaction(function () use ($buyer, $draft, $channel, $destination, $location, $delivery): array|RuleViolation {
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
            if ($locations) {
                $this->pickupSelection((int) $sku['shop_id'], $location, false);
            }
            try {
                $shipping = $this->checkoutDeliveryAddress($buyer, $channel, $delivery);
                if ($shipping !== null) {
                    $destination = $shipping['region_name'] . ' ' . $shipping['detail'];
                }
                $snapshot = $this->priceCart($buyer, [$product => (int) $record['quantity']], $channel, $destination, null, false,
                    $locations, [], 0, region: $shipping['region_code'] ?? null);
            } catch (InventoryUnavailable|FreightUnavailable|DeliveryAddressViolation $error) {
                $this->invalidateDirectQuote($draft, $record['quote_token']);
                $this->query('UPDATE direct_checkout_drafts SET preferred_channel=?,pickup_location_id=? WHERE id=?',
                    [$channel, $channel === 'store' ? $location : null, $draft]);
                return $error;
            }
            if ($shipping !== null) {
                $snapshot['shipping_address'] = $shipping;
            }
            $snapshot['direct_draft'] = $draft;
            $quote = $this->recordQuote($buyer, $snapshot);
            $this->query('UPDATE direct_checkout_drafts SET quote_token=?,preferred_channel=?,pickup_location_id=?,
                expires_at=UTC_TIMESTAMP() + INTERVAL 30 MINUTE WHERE id=?',
                [$quote['token'], $channel, $channel === 'store' ? $location : null, $draft]);
            return $quote;
        });
        if ($result instanceof RuleViolation) {
            throw $result;
        }
        return $result;
    }

    private function invalidateDirectQuote(string $draft, ?string $token): void
    {
        if ($token !== null) {
            $this->query('UPDATE quotes SET expires_at=UTC_TIMESTAMP() WHERE token=? AND expires_at>UTC_TIMESTAMP()', [$token]);
            $this->query('UPDATE direct_checkout_drafts SET quote_token=NULL WHERE id=?', [$draft]);
        }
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
