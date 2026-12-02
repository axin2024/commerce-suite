<?php

declare(strict_types=1);

trait BuyerReceipts
{
    private const OPEN_PARCEL_CLAIM = "EXISTS (SELECT 1 FROM shipment_items ci
        JOIN order_inventory_allocations ca ON ca.id=ci.allocation_id
        WHERE ci.shipment_id=s.id AND (
            EXISTS (SELECT 1 FROM refunds r WHERE r.item_id=ca.order_item_id AND (" . self::OPEN_RETURN_QUANTITY . ")>0)
            OR EXISTS (SELECT 1 FROM sale_exchanges x WHERE x.item_id=ca.order_item_id
                AND x.state NOT IN ('cancelled','rejected'))))";

    public function confirmBuyerParcel(int $buyer, int $shipment): int
    {
        $this->actor($buyer, 'buyer');
        return $this->transaction(function () use ($buyer, $shipment): int {
            $scope = $this->one("SELECT m.id,m.shop_id FROM shipments s JOIN merchant_orders m ON m.id=s.merchant_order_id
                JOIN orders o ON o.id=m.order_id WHERE s.id=? AND o.buyer_id=? AND o.status='paid'", [$shipment, $buyer]);
            if (!$scope) {
                throw new RuleViolation('该包裹当前不可确认。');
            }
            $order = $this->lockDeliveryOrder((int) $scope['id'], (int) $scope['shop_id']);
            $parcel = $this->one('SELECT s.buyer_confirmed_at,s.delivered_at,' . self::OPEN_PARCEL_CLAIM . ' AS has_claim
                FROM shipments s WHERE s.id=? FOR UPDATE', [$shipment]);
            if ($parcel['buyer_confirmed_at'] !== null || $parcel['delivered_at'] !== null) {
                return (int) $scope['id'];
            }
            if (!in_array($order['status'], ['partial', 'shipped'], true) || $parcel['has_claim']) {
                throw new RuleViolation('该包裹当前不可确认。涉及售后的商品可在订单内查看进度。');
            }
            $this->query('UPDATE shipments SET buyer_confirmed_at=UTC_TIMESTAMP(),buyer_confirmed_by=? WHERE id=?', [$buyer, $shipment]);
            $this->audit($buyer, 'shipping.buyer_confirmed', $shipment, ['merchant_order_id' => (int) $scope['id']]);
            $this->completeDeliveredOrder($order, $buyer);
            return (int) $scope['id'];
        });
    }

    private function completeDeliveredOrder(array $order, ?int $actor): void
    {
        if ($order['status'] === 'shipped' && !$this->one('SELECT id FROM shipments
            WHERE merchant_order_id=? AND delivered_at IS NULL AND buyer_confirmed_at IS NULL LIMIT 1 FOR SHARE', [$order['id']])) {
            $this->completeMerchantOrder($order, $actor);
        }
    }

    private const DELIVERED_ORDER_ITEM_UNITS = "CASE WHEN m.status='fulfilled' THEN i.quantity
        WHEN m.fulfillment_channel='web' THEN COALESCE((
            SELECT SUM(si.quantity) FROM order_inventory_allocations da JOIN shipment_items si ON si.allocation_id=da.id
            JOIN shipments ds ON ds.id=si.shipment_id AND ds.merchant_order_id=m.id
            WHERE da.order_item_id=i.id AND (ds.delivered_at IS NOT NULL OR ds.buyer_confirmed_at IS NOT NULL)),0)
        ELSE 0 END";

    public function buyerReceivedUnits(int $buyer, int $merchantOrder): array
    {
        return array_map('intval', array_column($this->rows('SELECT i.id,' . self::DELIVERED_ORDER_ITEM_UNITS . ' AS received
            FROM order_items i JOIN merchant_orders m ON m.id=i.merchant_order_id JOIN orders o ON o.id=m.order_id
            WHERE m.id=? AND o.buyer_id=?', [$merchantOrder, $buyer]), 'received', 'id'));
    }
}
