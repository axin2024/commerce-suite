<?php
$newPickupCode = $_SESSION['pickup_code'] ?? null;
unset($_SESSION['pickup_code']);
$filters = [];
foreach (['order_number', 'item', 'shop', 'status', 'from', 'through'] as $key) {
    $value = $_GET[$key] ?? '';
    if (is_string($value) && strlen($value) <= 150 && trim($value) !== '') {
        $filters[$key] = trim($value);
    }
}
$cursor = is_string($_GET['before'] ?? null) ? $_GET['before'] : '';
$historyError = '';
try {
    $history = $app->buyerOrderHistory($id, $filters, $cursor);
} catch (RuleViolation $error) {
    $historyError = $error->getMessage();
    $history = ['orders' => [], 'next' => ''];
}
$orders = $history['orders'];
$refunds = $app->rows('SELECT r.*,i.name FROM refunds r JOIN order_items i ON i.id=r.item_id
    WHERE r.buyer_id=? ORDER BY r.id DESC LIMIT 50', [$id]);
$merchantOrdersByOrder = [];
if ($orders) {
    $orderIds = array_column($orders, 'id');
    $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
    $merchantOrders = $app->rows("SELECT m.*,s.name,p.location_name,p.location_address,p.opening_hours,p.prepared_at,p.used_at,p.code_expires_at,
        EXISTS (SELECT 1 FROM shipments sh WHERE sh.merchant_order_id=m.id
            AND (sh.delivered_at IS NOT NULL OR sh.buyer_confirmed_at IS NOT NULL)) AS has_received_parcel
        FROM merchant_orders m JOIN shops s ON s.id=m.shop_id LEFT JOIN order_pickups p ON p.merchant_order_id=m.id
        WHERE m.order_id IN ($placeholders) ORDER BY m.id", $orderIds);
    foreach ($merchantOrders as $merchantOrder) {
        $merchantOrder['fulfillment_status'] = $merchantOrder['status'];
        if ($merchantOrder['status'] === 'ready' && $merchantOrder['location_name']) {
            $merchantOrder['fulfillment_status'] = $merchantOrder['prepared_at'] ? 'pickup_prepared' : 'pickup_pending';
        } elseif ($merchantOrder['has_received_parcel'] && in_array($merchantOrder['status'], ['partial', 'shipped'], true)) {
            $merchantOrder['fulfillment_status'] = 'partially_received';
        }
        $merchantOrdersByOrder[$merchantOrder['order_id']][] = $merchantOrder;
    }
}
$fulfillment = ['web' => [], 'store' => []];
foreach ($orders as $order) {
    foreach ($merchantOrdersByOrder[$order['id']] ?? [] as $merchantOrder) {
        $fulfillment[$merchantOrder['fulfillment_channel']][] = $merchantOrder;
    }
}
?>
<div class="heading"><h1>我的订单</h1><a href="/?page=exchanges">我的换货单</a></div>
<form class="panel search" method="get" action="/#order-history" role="search" aria-label="查找订单">
    <input type="hidden" name="page" value="orders">
    <label>订单或子订单号<input name="order_number" maxlength="20" value="<?= e($filters['order_number'] ?? '') ?>"></label>
    <label>商品名称<input name="item" maxlength="120" value="<?= e($filters['item'] ?? '') ?>"></label>
    <label>店铺名称<input name="shop" maxlength="100" value="<?= e($filters['shop'] ?? '') ?>"></label>
    <label>付款状态<select name="status"><option value="">全部</option>
        <?php foreach (['unpaid' => '待付款', 'paid' => '已付款', 'cancelled' => '已关闭'] as $state => $label): ?>
            <option value="<?= e($state) ?>"<?= ($filters['status'] ?? '') === $state ? ' selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
    </select></label>
    <label>开始日期（北京时间）<input type="date" name="from" value="<?= e($filters['from'] ?? '') ?>"></label>
    <label>结束日期（北京时间）<input type="date" name="through" value="<?= e($filters['through'] ?? '') ?>"></label>
    <button>查询订单</button><a href="/?page=orders">清除筛选</a>
</form>
<?php if ($historyError !== ''): ?><p class="flash error" role="alert"><?= e($historyError) ?></p>
<?php elseif (!$orders): ?><p class="panel" id="order-history"><?= $filters || $cursor !== '' ? '没有符合条件的订单。' : '还没有订单。' ?></p><?php endif; ?>
<?php if ($orders): ?>
    <div class="order-fulfillment">
        <?php foreach (['web' => '物流配送', 'store' => '门店自提'] as $channel => $label): ?>
            <section class="panel" aria-labelledby="fulfillment-<?= e($channel) ?>">
                <h2 id="fulfillment-<?= e($channel) ?>"><?= e($label) ?></h2>
                <?php if (!$fulfillment[$channel]): ?>
                    <p class="muted">暂无<?= e($label) ?>订单。</p>
                <?php else: ?>
                    <ul>
                        <?php foreach (array_slice($fulfillment[$channel], 0, 3) as $merchantOrder): ?>
                            <li>
                                <a href="#suborder-<?= e($merchantOrder['id']) ?>"><?= e($merchantOrder['name']) ?> #<?= e($merchantOrder['id']) ?></a>
                                <?= badge($merchantOrder['fulfillment_status']) ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if (count($fulfillment[$channel]) > 3): ?><a href="#order-history">查看最近订单</a><?php endif; ?>
                <?php endif; ?>
            </section>
        <?php endforeach; ?>
    </div>
    <h2 id="order-history" tabindex="-1"><?= $filters ? '订单查询结果' : '订单记录' ?></h2>
<?php endif; ?>
<?php foreach ($orders as $order): ?>
    <article class="panel order" data-payment-scope>
        <div class="heading">
            <h2>订单 #<?= e($order['id']) ?> <?= badge($order['status']) ?></h2>
            <strong class="amount"><?= cash($order['total']) ?></strong>
        </div>
        <p class="muted"><?= match ($order['channel']) {
            'store' => '门店自提', 'mixed' => '配送与自提 · 配送地址 ' . e($order['destination']), default => '配送 · ' . e($order['destination']),
        } ?>
            · <?= e($order['created_at']) ?> UTC</p>
        <?php if ($order['delivery_recipient'] !== null): ?>
            <p class="muted">收件人 <?= e($order['delivery_recipient']) ?> · <?= e(maskedDeliveryPhone($order['delivery_phone'])) ?></p>
        <?php endif; ?>
        <?php if ($order['channel'] !== 'store'): ?><p class="muted">配送运费 <?= cash($order['shipping']) ?></p><?php endif; ?>
        <?php if ($order['promotion_name']): ?>
            <p class="muted"><?= e($order['promotion_name']) ?> · 优惠 <?= cash($order['discount']) ?></p>
        <?php endif; ?>
        <?php if ($order['coupon_restored_at']): ?>
            <p>优惠券已返还 · <?= e($order['coupon_restored_at']) ?> UTC <a href="/?page=account#coupons">查看优惠券</a></p>
        <?php endif; ?>
        <?php if ($order['status'] !== 'cancelled' && ($order['points_spent'] || $order['points_earned'])): ?>
            <p class="muted">抵扣 <?= e($order['points_spent']) ?> 积分
                · <?= $order['status'] === 'paid' ? '支付获赠' : '支付后预计赠' ?> <?= e($order['points_earned']) ?> 积分
                · 规则 #<?= e($order['loyalty_revision_id']) ?> <a href="/?page=account#points">查看积分明细</a></p>
        <?php endif; ?>
        <?php if ($order['payment_provider'] === null && sandboxWebhookSecret() !== null): ?>
            <p class="muted">沙箱支付意图 <code><?= e($order['payment_token']) ?></code></p>
        <?php endif; ?>
        <?php $confirmingPayment = $order['payment_started_at'] !== null && $order['payment_failed_at'] === null; ?>
        <?php if ($order['payment_provider'] !== null): ?>
            <p><a href="/?page=cashier&amp;order=<?= e($order['id']) ?>">
                <?= $order['status'] === 'unpaid' && $confirmingPayment ? '支付确认中 · 查询原支付' : '查看收银台' ?>
            </a></p>
        <?php endif; ?>
        <?php $paymentOrder = $order; require __DIR__ . '/payment_deadline.php'; ?>
        <?php if ($order['status'] === 'unpaid' && !$order['payment_expired']): ?>
            <div class="inline">
                <?php if ($order['payment_provider'] !== null): ?>
                    <?php if ($order['payment_started_at'] === null): form('channel_pay'); echo field('order', $order['id']); ?>
                        <button data-payment-before-deadline>发起支付</button></form>
                    <?php elseif ($order['payment_failed_at'] !== null): ?><span>渠道已确认支付失败</span><?php endif; ?>
                <?php elseif (demoEnabled()): form('pay'); echo field('order', $order['id']), field('amount', $order['total']); ?>
                    <button data-payment-before-deadline>模拟支付</button></form>
                <?php endif; ?>
                <?php if (!$confirmingPayment): form('cancel'); echo field('order', $order['id']); ?>
                    <button class="secondary" data-payment-before-deadline>取消订单</button></form>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <?php foreach ($merchantOrdersByOrder[$order['id']] ?? [] as $merchantOrder): ?>
            <section class="suborder" id="suborder-<?= e($merchantOrder['id']) ?>" tabindex="-1">
                <div class="heading"><h3><?= e($merchantOrder['name']) ?>
                    <?= badge($merchantOrder['fulfillment_status']) ?></h3>
                    <strong><?= cash($merchantOrder['total']) ?></strong></div>
                <?php if ($merchantOrder['tracking']): ?><p class="muted">履约单号 <?= e($merchantOrder['tracking']) ?></p><?php endif; ?>
                <?php if ($merchantOrder['delivery_commitment'] !== null):
                    $commitment = json_decode($merchantOrder['delivery_commitment'], true, flags: JSON_THROW_ON_ERROR);
                    require __DIR__ . '/delivery_commitment.php';
                endif; ?>
                <?php if ($merchantOrder['fulfillment_channel'] === 'web'):
                    ?><p class="muted">子订单 #<?= e($merchantOrder['id']) ?> · 含运费 <?= cash($merchantOrder['shipping']) ?></p><?php
                    ?><p class="muted">配送地址 <?= e($order['destination']) ?></p><?php
                    $parcels = $app->shipments((int) $merchantOrder['id']);
                    require __DIR__ . '/shipment_list.php';
                endif; ?>
                <?php if ($merchantOrder['location_name']): ?>
                    <p class="muted">子订单 #<?= e($merchantOrder['id']) ?> · <?= e($merchantOrder['location_name']) ?>
                        · <?= e($merchantOrder['location_address']) ?></p>
                    <?php if ($merchantOrder['opening_hours']): ?>
                        <p class="muted">营业时间 <?= e($merchantOrder['opening_hours']) ?></p>
                    <?php endif; ?>
                    <?php if ($merchantOrder['used_at']): ?>
                        <p class="muted">已提货 <?= e($merchantOrder['used_at']) ?> UTC</p>
                    <?php elseif ($merchantOrder['status'] === 'ready' && $merchantOrder['prepared_at']): ?>
                        <?php if (($newPickupCode['order'] ?? null) === (int) $merchantOrder['id']):
                            $pickupCode = $newPickupCode['code'];
                            require __DIR__ . '/pickup_barcode.php';
                        else:
                            form('pickup_issue'); echo field('merchant_order', $merchantOrder['id']); ?>
                            <?php if ($merchantOrder['code_expires_at']): ?>
                                <p class="muted">重新生成后，前一个提货码作废。</p>
                            <?php endif; ?>
                            <button type="submit" class="secondary"><?= $merchantOrder['code_expires_at'] ? '重新生成提货码' : '生成提货码' ?></button>
                            </form>
                        <?php endif; ?>
                    <?php endif; ?>
                <?php endif; ?>
                <?php $receivedUnits = $order['status'] === 'paid' ? $app->buyerReceivedUnits($id, (int) $merchantOrder['id']) : [];
                foreach ($app->rows('SELECT i.*,r.color,r.size,attributes.release_id AS attribute_release,
                    EXISTS (SELECT 1 FROM product_release_details d WHERE d.release_id=i.product_release_id) AS has_detail_snapshot,
                    b.code AS preorder_code,b.expected_on,b.received_at,op.state AS preorder_allocation,
                    (SELECT COALESCE(SUM(' . Commerce::OPEN_RETURN_QUANTITY . '),0) FROM refunds r WHERE r.item_id=i.id) AS pending_qty
                    ,(SELECT COUNT(*) FROM sale_exchanges x WHERE x.item_id=i.id AND x.state NOT IN (\'cancelled\',\'rejected\')) AS exchange_qty
                    ,v.title AS venue_title,a.saving AS venue_saving,o.venue_id,pr.id AS review_id
                    FROM order_items i LEFT JOIN product_releases r ON r.id=i.product_release_id
                    LEFT JOIN product_reviews pr ON pr.order_item_id=i.id
                    LEFT JOIN catalog_release_attributes attributes ON attributes.release_id=r.id
                    LEFT JOIN venue_order_allocations a ON a.item_id=i.id LEFT JOIN venue_offers o ON o.id=a.offer_id
                    LEFT JOIN market_venues v ON v.id=o.venue_id
                    LEFT JOIN order_preorders op ON op.order_item_id=i.id LEFT JOIN preorder_batches b ON b.id=op.batch_id
                    WHERE i.merchant_order_id=? ORDER BY i.id', [$merchantOrder['id']]) as $item):
                    $remaining = (int) $item['quantity'] - (int) $item['refunded_quantity'] - (int) $item['pending_qty'] - (int) $item['exchange_qty']; ?>
                    <div class="record">
                        <div><?= e($item['name']) ?> × <?= e($item['quantity']) ?>
                            <div class="muted"><?= e($item['sku']) ?> <?= e(trim((string) $item['color'] . ' ' . (string) $item['size'])) ?></div>
                            <?php if ($item['attribute_release']): ?>
                                <?php $attributeDetails = $app->catalogAttributeDetails((int) $item['attribute_release'], historical: true); ?>
                                <?php if ($attributeDetails['fields']): ?>
                                    <details><summary>下单时的商品参数</summary>
                                        <?php require __DIR__ . '/catalog_attribute_details.php'; ?>
                                    </details>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php if ($item['has_detail_snapshot']): ?>
                                <details><summary>下单时的图文说明</summary>
                                    <p class="muted">商品版本 #<?= e($item['product_release_id']) ?></p>
                                    <ol class="product-detail-blocks">
                                        <?php foreach ($app->releaseDetailBlocks((int) $item['product_release_id']) as $block): ?>
                                            <li>
                                                <?php if ($block['media_id'] !== null): ?>
                                                    <span><?= e($block['alt']) ?> · 素材 #<?= e($block['media_id']) ?></span>
                                                <?php endif; ?>
                                                <?php if ($block['description'] !== ''): ?><p class="product-detail-description"><?= e($block['description']) ?></p><?php endif; ?>
                                            </li>
                                        <?php endforeach; ?>
                                    </ol>
                                </details>
                            <?php endif; ?>
                            <?php if ($item['preorder_code']): ?>
                                <div class="muted">预售 <?= e($item['preorder_code']) ?> ·
                                    <?= $item['received_at'] ? '已到货' : '预计 ' . e($item['expected_on']) . ' 到货' ?></div>
                                <?php $preorderStock = match (true) {
                                    $item['preorder_allocation'] === 'released' => '已释放预占',
                                    $item['received_at'] !== null => '已到货',
                                    $item['preorder_allocation'] === 'held' => '已预占 · 等待付款与到货',
                                    default => '已预订 · 等待到货',
                                }; require __DIR__ . '/preorder_terms.php'; ?>
                            <?php endif; ?>
                            <?php if ($item['venue_id']): ?><p><?= e($item['venue_title']) ?> #<?= e($item['venue_id']) ?> · 会场优惠 <?= cash($item['venue_saving']) ?></p><?php endif; ?>
                            <div class="muted">实付 <?= cash($item['quantity'] * $item['unit_price'] - $item['discount']) ?> · 已退 <?= e($item['refunded_quantity']) ?></div>
                            <?php if (isset($receivedUnits[$item['id']])): $received = $receivedUnits[$item['id']]; ?>
                                <p class="muted" data-received-item="<?= e($item['id']) ?>">已收 <?= e($received) ?> 件 · 待收 <?= e($item['quantity'] - $received) ?> 件</p>
                                <?php if ($received === (int) $item['quantity']): ?>
                                    <a href="/?page=write_review&amp;item=<?= e($item['id']) ?>"><?= $item['review_id'] ? '查看我的评价' : '评价已购商品' ?></a>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                        <?php if ($merchantOrder['status'] === 'fulfilled' && $remaining > 0): ?>
                            <a href="/?page=exchanges&amp;item=<?= e($item['id']) ?>">选择替换商品</a>
                            <details><summary>申请退货退款</summary>
                                <?php form('refund'); echo field('item', $item['id']), field('key', bin2hex(random_bytes(16))); ?>
                                <label>数量<input type="number" min="1" max="<?= $remaining ?>" name="quantity" value="1" required></label>
                                <label>原因<input name="reason" maxlength="80" required></label>
                                <button>提交申请</button></form>
                            </details>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </section>
        <?php endforeach; ?>
    </article>
<?php endforeach; ?>
<?php if ($cursor !== '' || $history['next'] !== ''):
    $query = ['page' => 'orders'] + $filters; ?>
    <nav class="category-nav" aria-label="订单分页">
        <?php if ($cursor !== ''): ?><a href="/?<?= e(http_build_query($query)) ?>#order-history">回到第一页</a><?php endif; ?>
        <?php if ($history['next'] !== ''): ?><a rel="next" href="/?<?= e(http_build_query($query + ['before' => $history['next']])) ?>#order-history">更早订单</a><?php endif; ?>
    </nav>
<?php endif; ?>
<?php if ($refunds): ?>
    <section class="panel">
        <h2>售后记录</h2>
        <?php foreach ($refunds as $refund): ?>
            <div class="record">
                <div>
                    <strong>#<?= e($refund['id']) ?> · <?= e($refund['name']) ?> × <?= e($refund['quantity']) ?></strong>
                    <?= badge($refund['status']) ?>
                    <?php if ($refund['return_address']): ?><p>寄回地址 <?= e($refund['return_address']) ?></p><?php endif; ?>
                    <?php if ($refund['review_note']): ?><p>审核备注 <?= e($refund['review_note']) ?></p><?php endif; ?>
                    <?php if ($refund['tracking']): ?>
                        <p>退货运单 <?= e($refund['carrier']) ?> · <?= e($refund['tracking']) ?></p>
                    <?php endif; ?>
                    <?php if ($refund['accepted_quantity'] !== null): ?><p>验收 <?= e($refund['accepted_quantity']) ?> 件</p><?php endif; ?>
                    <?php if ($refund['inspection_note']): ?><p>验收备注 <?= e($refund['inspection_note']) ?></p><?php endif; ?>
                    <?php if ($refund['freight_amount'] > 0 && $refund['status'] !== 'rejected'): ?>
                        <p>退运费 <?= cash($refund['freight_amount']) ?> · <?= e(Commerce::FREIGHT_PAYERS[$refund['freight_payer']]) ?></p>
                    <?php endif; ?>
                    <?php if ($refund['refund_reference']): ?><p>退款流水 <?= e($refund['refund_reference']) ?></p><?php endif; ?>
                    <?php if ($refund['points_restored'] || $refund['points_reversed']): ?>
                        <p><?= $refund['status'] === 'refund_pending' ? '退款确认后' : '' ?>
                            返还抵扣 <?= e($refund['points_restored']) ?> 积分 · 扣回赠送 <?= e($refund['points_reversed']) ?> 积分</p>
                    <?php endif; ?>
                </div>
                <?php if ($refund['status'] === 'return_authorized'):
                    form('return_dispatch'); echo field('refund', $refund['id']); ?>
                    <label>承运商代码<input name="carrier" maxlength="32" pattern="[A-Za-z0-9_\-]+" required></label>
                    <label>退货运单号<input name="tracking" maxlength="80" pattern="[A-Za-z0-9_\-]+" required></label>
                    <button>登记寄回</button></form>
                <?php elseif (in_array($refund['status'], ['approved', 'refund_pending', 'refunded'], true)): ?>
                    <strong><?= cash($refund['amount']) ?></strong>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </section>
<?php endif; ?>
