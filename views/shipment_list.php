<?php if ($parcels):
    $trackingStates = ['in_transit' => '运输中', 'out_for_delivery' => '派送中', 'exception' => '配送异常'];
    ?>
    <ul class="muted">
        <?php foreach ($parcels as $parcel): ?>
            <li><?= e($parcel['warehouse_name']) ?> · <?= e($parcel['carrier']) ?> <?= e($parcel['tracking']) ?>
                · <?= e($parcel['units']) ?> 件 ·
                <?php if ($parcel['buyer_confirmed_at'] !== null): ?>
                    买家已确认收货 <?= e($parcel['buyer_confirmed_at']) ?> UTC
                <?php elseif ($parcel['delivered_at']): ?>
                    已签收 <?= e($parcel['delivered_at']) ?> UTC
                <?php elseif (isset($trackingStates[$parcel['event_type']])): ?>
                    <?= e($trackingStates[$parcel['event_type']]) ?> <?= e($parcel['occurred_at']) ?> UTC
                <?php else: ?>
                    已发货 <?= e($parcel['dispatched_at']) ?> UTC
                <?php endif; ?>
                <?php if ($role === 'buyer' && $parcel['buyer_confirmed_at'] === null && $parcel['delivered_at'] === null): ?>
                    <?php if ($parcel['has_claim']): ?>
                        <p>该包裹涉及售后，请在订单的售后记录查看进度。</p>
                    <?php elseif (in_array($merchantOrder['status'], ['partial', 'shipped'], true)):
                        form('buyer_parcel_confirm'); echo field('shipment', $parcel['id']); ?>
                        <button class="secondary">确认收到此包裹</button></form>
                    <?php endif; ?>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
