<?php
$refundId = filter_var($_GET['refund'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$itemId = filter_var($_GET['item'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$refund = $refundId ? $app->buyerAfterSalesRefund($id, $refundId) : null;
$line = !$refundId && $itemId ? $app->buyerAfterSalesLine($id, $itemId) : null;
$statuses = ['pending' => '等待商家审核', 'return_authorized' => '待寄回', 'return_in_transit' => '待验收',
    'refund_pending' => '退款处理中', 'refunded' => '退款完成', 'rejected' => '申请未通过',
    'cancelled' => '申请已撤销', 'approved' => '历史退款记录'];
?>
<div class="heading"><h1>订单售后</h1><a href="/?page=orders">返回我的订单</a></div>
<?php if (!$refund && !$line): http_response_code(404); ?>
    <p class="panel">找不到这笔售后或可申请的订单商品。</p>
<?php elseif ($line): ?>
    <section class="panel">
        <h2><?= e($line['name']) ?> · <?= e($line['sku']) ?></h2>
        <p>订单 #<?= e($line['order_id']) ?> · 已收 <?= e($line['quantity']) ?> 件</p>
        <p><strong>剩余可申请 <?= e($line['available']) ?> 件</strong></p>
        <?php if ($line['available'] > 0): ?>
            <?php form('refund', true); echo field('item', $line['id']), field('after_sales', '1'), field('key', bin2hex(random_bytes(16))); ?>
            <label>售后类型<select name="kind">
                <option value="return">退货退款 · 审核通过后寄回</option>
                <option value="refund_only">仅退款 · 商家审核后申请原路退款</option>
            </select></label>
            <label>数量及预计可退货款<select name="quantity">
                <?php foreach ($line['estimates'] as $quantity => $estimate): ?>
                    <option value="<?= e($quantity) ?>"><?= e($quantity) ?> 件 · 预计 <?= cash($estimate) ?></option>
                <?php endforeach; ?>
            </select></label>
            <p class="muted">预计金额为商品现金部分。最终退款以商家审核、实收数量和运费处理为准。</p>
            <label>申请原因<input name="reason" maxlength="80" required></label>
            <?php require __DIR__ . '/after_sales_upload.php'; ?>
            <button>提交售后申请</button></form>
            <p><a href="/?page=exchanges&amp;item=<?= e($line['id']) ?>">换货并查看替换规格和差价</a></p>
        <?php endif; ?>
    </section>
    <?php if ($line['claims'] || $line['exchanges']): ?>
        <section class="panel"><h2>这个商品的售后记录</h2>
            <ul>
                <?php foreach ($line['claims'] as $claim): ?>
                    <li><a href="/?page=after_sales&amp;refund=<?= e($claim['id']) ?>">
                        <?= e(Commerce::AFTER_SALES_TYPES[$claim['request_kind']]) ?> #<?= e($claim['id']) ?> ·
                        <?= e($statuses[$claim['status']]) ?></a></li>
                <?php endforeach; ?>
                <?php foreach ($line['exchanges'] as $exchange): ?>
                    <li><a href="/?page=exchanges&amp;exchange=<?= e($exchange['id']) ?>">换货 #<?= e($exchange['id']) ?></a></li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>
<?php else:
    $status = $refund['status'];
    $cashConfirmed = $status === 'refunded' && $refund['confirmed_at'] !== null && (int) $refund['amount'] > 0;
    $opening = [
        'created_at' => '提交申请',
        'decided_at' => $status === 'rejected' ? '商家审核未通过' : '通过审核',
        'dispatched_at' => '寄出包裹',
        'inspected_at' => '仓库验收',
    ];
    $closing = [
        'confirmed_at' => $cashConfirmed ? '原支付渠道确认到账' : '确认退还',
        'cancelled_at' => '撤销申请',
    ];
    $timeline = [];
    foreach ($opening as $key => $label) {
        if ($refund[$key] !== null) {
            $timeline[] = [$refund[$key], $label];
        }
    }
    foreach ($refund['channel_history'] as $entry) {
        $timeline[] = [$entry['created_at'], match ($entry['action']) {
            'refund.submitted_to_channel' => '提交原支付渠道',
            'refund.channel_queried' => '查询原支付渠道',
            'refund.channel_status' => $entry['result'] === 'failed' ? '渠道返回失败' : '渠道受理处理中',
        }];
    }
    foreach ($closing as $key => $label) {
        if ($refund[$key] !== null) {
            $timeline[] = [$refund[$key], $label];
        }
    }
    usort($timeline, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
    ?>
    <section class="panel">
        <div class="heading"><h2><?= e(Commerce::AFTER_SALES_TYPES[$refund['request_kind']]) ?> #<?= e($refundId) ?></h2>
            <a href="/?page=after_sales&amp;item=<?= e($refund['item_id']) ?>">查看同商品的售后</a></div>
        <p><?= e($refund['name']) ?> · <?= e($refund['sku']) ?> × <?= e($refund['quantity']) ?></p>
        <p><strong><?= $cashConfirmed ? '已到账 ' . cash($refund['amount']) : e($statuses[$status]) ?></strong></p>
        <?php if ($status === 'pending'): ?><p>请等待商家审核。</p><?php endif; ?>
        <?php if ($status === 'refund_pending'): ?>
            <p>待原路退回 <?= cash($refund['amount']) ?>。
                <?= $refund['result'] === 'failed' ? '渠道返回异常，请等待财务核查。'
                    : ($refund['timed_out'] ? '渠道确认超时，' . ($refund['can_lookup'] ? '可查询原退款进度。' : '等待财务核查。')
                        : '等待原支付渠道确认。') ?></p>
        <?php endif; ?>
        <?php if ($status === 'return_authorized'): ?>
            <p>审核通过。请将商品寄到 <?= e($refund['return_address']) ?>，并登记运单。</p>
        <?php endif; ?>
        <?php if ($refund['tracking']): ?><p>退货运单 <?= e($refund['carrier']) ?> · <?= e($refund['tracking']) ?></p><?php endif; ?>
        <p>申请原因 <?= e($refund['reason']) ?></p>
        <?php $evidence = $app->rows('SELECT id,position FROM after_sales_evidence WHERE refund_id=? ORDER BY position', [$refundId]);
        require __DIR__ . '/after_sales_evidence.php'; ?>
        <?php if ($refund['review_note']): ?><p>审核备注 <?= e($refund['review_note']) ?></p><?php endif; ?>
        <?php if ($refund['inspection_note']): ?><p>验收备注 <?= e($refund['inspection_note']) ?></p><?php endif; ?>
        <?php if (!$refund['channel_owned'] && $status === 'return_authorized'):
            form('return_dispatch'); echo field('refund', $refundId), field('after_sales', '1'); ?>
            <label>承运商<input name="carrier" maxlength="60" required></label>
            <label>运单号<input name="tracking" maxlength="100" required></label>
            <button>登记寄回</button></form>
        <?php endif; ?>
        <?php if (!$refund['channel_owned'] && in_array($status, ['pending', 'return_authorized'], true)):
            form('refund_cancel'); echo field('refund', $refundId); ?>
            <button class="secondary">撤销售后申请</button></form>
        <?php endif; ?>
        <?php if ($refund['can_lookup']): form('refund_channel_lookup'); echo field('refund', $refundId); ?>
            <button class="secondary">查询原渠道退款</button></form>
        <?php endif; ?>
    </section>
    <section class="panel">
        <h2>进度与原支付信息</h2>
        <ol class="return-timeline">
            <?php foreach ($timeline as [$time, $label]): ?><li><?= e($label) ?> · <?= e($time) ?> UTC</li><?php endforeach; ?>
        </ol>
        <?php if ($refund['payment_reference']): ?><p>原支付流水 <?= e($refund['payment_reference']) ?> ·
            <?= e($refund['payment_provider']) ?> · 实付 <?= cash($refund['payment_amount']) ?></p><?php endif; ?>
        <?php if ($refund['refund_reference']): ?><p>退款回执 <?= e($refund['refund_reference']) ?></p><?php endif; ?>
        <?php if ((int) $refund['accepted_quantity'] > 0): ?>
            <p><?= $status === 'refunded' ? '已办理' : '待处理' ?> <?= e($refund['accepted_quantity']) ?> 件 · 返还抵扣
                <?= e($refund['points_restored']) ?> 积分 · 扣回赠送 <?= e($refund['points_reversed']) ?> 积分</p>
        <?php endif; ?>
        <?php if ($refund['coupon_restored'] || $refund['coupon_used']): ?>
            <p><?= e(match (true) {
                (bool) $refund['coupon_restored'] => '本订单优惠券已返还',
                !$refund['refund_coupon'] => '该订单按原规则不返还优惠券',
                (bool) $refund['coupon_expired'] => '原优惠券已过期',
                default => '整单退完且优惠券仍有效时返还',
            }) ?></p>
        <?php endif; ?>
    </section>
<?php endif; ?>
