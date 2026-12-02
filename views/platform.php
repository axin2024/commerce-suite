<?php
$shops = $app->rows('SELECT s.*, COALESCE(b.net,0) AS net, COALESCE(b.entries,0) AS entries FROM shops s
    LEFT JOIN (SELECT shop_id,SUM(' . Commerce::LEDGER_NET . ') AS net,COUNT(*) AS entries FROM ledger WHERE settlement_id IS NULL
    GROUP BY shop_id) b ON b.shop_id=s.id ORDER BY s.id DESC LIMIT 100');
$shopFilter = filter_var($_GET['shop'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
$entryFilter = filter_var($_GET['entry'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
$ledgerFilters = [];
if ($shopFilter) { $ledgerFilters['l.shop_id=?'] = $shopFilter; }
if ($entryFilter) { $ledgerFilters['l.id=?'] = $entryFilter; }
$filter = $ledgerFilters ? ' WHERE ' . implode(' AND ', array_keys($ledgerFilters)) : '';
$ledger = $app->rows('SELECT l.*,s.name,' . Commerce::LEDGER_NET . ' AS net
    FROM ledger l JOIN shops s ON s.id=l.shop_id' . $filter . ' ORDER BY l.id DESC LIMIT 80', array_values($ledgerFilters));
$receiptId = filter_var($_GET['receipt'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
$returnReceiptId = filter_var($_GET['return_receipt'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
$paymentAttention = $role === 'finance' && ($_GET['payment_attention'] ?? '') === '1';
$attentionCount = $role === 'finance' ? $app->rows("SELECT COUNT(*) AS total FROM payment_receipts
    WHERE status IN ('refund_required','needs_review')")[0]['total'] : 0;
?>
<div class="heading"><h1>平台运营</h1></div>
<?php if ($attentionCount): ?>
    <p class="flash" role="status"><a href="/?page=platform&amp;payment_attention=1#receipts">待处理支付异常 <?= e($attentionCount) ?> 笔</a></p>
<?php endif; ?>
<?php if ($role === 'admin'): ?><p><a href="/?page=venues">会场编排与排期</a> · <a href="/?page=funnel">会场经营漏斗</a></p><?php endif; ?>
<div class="tabs">
    <a href="#shops">店铺管理</a><a href="#ledger">结算分录</a><a href="/?page=settlements">结算单</a>
    <?php if ($role === 'admin'): ?><a href="#catalog-review">商品审核</a><a href="#storefront-review">店面审核</a><a href="#marketing">会员与营销</a><?php endif; ?>
    <a href="#receipts">支付回执</a>
    <?php if ($role === 'finance'): ?><a href="#freight">平台承担退运费</a><?php endif; ?>
    <?php if ($role === 'finance'): ?><a href="#return-refunds">退货退款回执</a><?php endif; ?>
    <?php if ($role === 'admin'): ?><a href="#audit">审计记录</a><?php endif; ?>
</div>
<section class="panel" id="shops">
    <h2>店铺管理</h2>
    <?php if ($role === 'admin'): ?>
        <details><summary>创建自营店铺</summary>
            <?php form('platform_shop'); ?>
            <div class="inputs">
                <label>店铺名称<input name="shop" maxlength="100" required></label>
                <label>收款主体<input name="payee" maxlength="160" required></label>
                <label>负责人邮箱<input name="email" type="email" maxlength="190" required></label>
                <label>初始密码<input name="password" type="password" autocomplete="new-password" minlength="12" maxlength="72" required></label>
            </div>
            <button>创建并提交审核</button></form>
        </details>
    <?php endif; ?>
    <?php if (!$shops): ?><p class="muted">暂无店铺。</p><?php endif; ?>
    <?php foreach ($shops as $shop): ?>
        <div class="record">
            <div>
                <?php if ($role === 'admin'): ?>
                    <a href="/?page=shop_review&amp;shop=<?= e($shop['id']) ?>"><?= e($shop['name']) ?></a>
                <?php else: ?>
                    <a href="/?page=platform&amp;shop=<?= e($shop['id']) ?>#ledger"><?= e($shop['name']) ?></a>
                <?php endif; ?>
                <?= badge($shop['status']) ?>
                <p class="muted"><?= $shop['kind'] === 'platform' ? '平台自营' : '入驻商家' ?> · 佣金 <?= e($shop['commission_bps'] / 100 . '%') ?>
                    · 未结净额 <?= cash($shop['net']) ?> · <?= e($shop['entries']) ?> 笔</p>
                <?php if ($role === 'admin'): ?>
                    <p>收款主体 <?= e($shop['payee_name'] ?? '未登记') ?> · 协议 <?= e($shop['agreement_version'] ?? '未确认') ?></p>
                <?php endif; ?>
            </div>
            <?php if ($role === 'admin') { require __DIR__ . '/shop_review_actions.php'; } ?>
            <?php if ($role === 'admin' && in_array($shop['status'], ['active', 'suspended'], true)): ?>
                <details><summary><?= $shop['status'] === 'active' ? '暂停营业' : '恢复营业' ?></summary>
                    <?php form('shop_status'); echo field('shop', $shop['id']), field('decision', $shop['status'] === 'active' ? 'suspend' : 'resume'); ?>
                    <label>原因<input name="reason" maxlength="250" required></label>
                    <button class="secondary">确认变更</button></form>
                </details>
            <?php endif; ?>
            <?php if ($role === 'finance' && $shop['entries']): ?>
                <a href="/?page=settlements&amp;shop=<?= e($shop['id']) ?>&amp;period=<?= e(gmdate('Y-m')) ?>">结算预览</a>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</section>
<section class="panel" id="ledger">
    <div class="heading"><h2>结算分录</h2>
        <?php if ($shopFilter || $entryFilter): ?><a href="/?page=platform#ledger">查看全部店铺</a><?php endif; ?></div>
    <?php if ($entryFilter && $returnReceiptId && $role === 'finance'): ?>
        <p><a href="#return-receipt-<?= e($returnReceiptId) ?>">返回退款回执 #<?= e($returnReceiptId) ?></a></p>
    <?php endif; ?>
    <?php if (!$ledger): ?><p class="muted">暂无分录。</p><?php else: ?>
        <div class="table-wrap"><table>
            <thead><tr><th>店铺</th><th>事件</th><th>子订单</th><th>现金</th><th>佣金</th><th>平台承担运费</th><th>积分出资</th><th>应结</th><th>批次</th></tr></thead>
            <tbody><?php foreach ($ledger as $entry): ?>
                <tr id="ledger-entry-<?= e($entry['id']) ?>" tabindex="-1"><td><?= e($entry['name']) ?></td>
                    <td><?= $entry['kind'] === 'sale' ? '销售' : '退款冲正' ?> · #<?= e($entry['id']) ?> <small><?= e($entry['event_key']) ?></small></td>
                    <td>#<?= e($entry['merchant_order_id']) ?></td><td><?= cash($entry['gross']) ?></td>
                    <td><?= cash($entry['commission']) ?></td><td><?= cash($entry['platform_freight']) ?></td>
                    <td><?= cash($entry['platform_points']) ?></td><td><?= cash($entry['net']) ?></td>
                    <td><?php if ($entry['settlement_id']): ?>
                        <a href="/?page=settlements&amp;batch=<?= e($entry['settlement_id']) ?>">#<?= e($entry['settlement_id']) ?></a>
                    <?php else: ?>待结算<?php endif; ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
    <?php endif; ?>
</section>
<section class="panel" id="receipts">
    <h2><?= $paymentAttention ? '待处理支付异常' : '渠道支付回执' ?></h2>
    <?php
    $receiptStates = ['accepted' => '已入账', 'refund_required' => '待原路退回',
        'needs_review' => '待核对', 'refunded' => '已登记退回'];
    $receiptReasons = ['unknown_intent' => '找不到支付意图', 'channel_mismatch' => '回执渠道与订单不符',
        'amount_or_currency_mismatch' => '金额或币种差异',
        'duplicate_charge' => '同订单重复实收', 'late_capture' => '订单关闭后实收'];
    $receiptFilter = $receiptId ? ' WHERE id=?' : ($paymentAttention ? " WHERE status IN ('refund_required','needs_review')" : '');
    $receipts = $app->rows('SELECT id,provider,reference,status,order_id,currency,amount,failure_code,refund_reference,received_at
        FROM payment_receipts' . $receiptFilter . ' ORDER BY id DESC LIMIT 100', $receiptId ? [$receiptId] : []);
    ?>
    <?php if (!$receipts): ?><p class="muted">暂无渠道回执。</p><?php endif; ?>
    <?php foreach ($receipts as $receipt): ?>
        <div class="record">
            <div><strong><?= e($receipt['provider']) ?> · <?= e($receipt['reference']) ?> · <?= e($receiptStates[$receipt['status']]) ?></strong>
                <p class="muted"><?= e($receipt['order_id'] ? '订单 #' . $receipt['order_id'] : '待匹配订单') ?> ·
                    <?= e($receipt['currency']) ?> <?= e($receipt['amount']) ?>（最小货币单位）
                    · <?= e($receipt['received_at']) ?> UTC</p>
                <?php if ($receipt['failure_code']): ?><p><?= e($receiptReasons[$receipt['failure_code']]) ?></p><?php endif; ?>
                <?php if ($receipt['refund_reference']): ?><p>退款回执 <?= e($receipt['refund_reference']) ?></p><?php endif; ?>
            </div>
            <?php if ($role === 'finance' && $receipt['provider'] === 'sandbox' && demoEnabled() && $receipt['status'] === 'refund_required'):
                form('sandbox_refund'); echo field('receipt', $receipt['id']); ?>
                <label>退款回执号<input name="reference" maxlength="80" required></label>
                <button class="secondary">登记渠道退款</button></form>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</section>
<?php if ($role === 'finance') { require __DIR__ . '/return_freight.php'; } ?>
<?php if ($role === 'finance'): ?>
<section class="panel" id="return-refunds">
    <h2>退货退款回执</h2>
    <?php $returnReceipts = $app->rows("SELECT r.id,r.status,r.amount,r.refund_token,r.refund_reference,r.freight_amount,r.freight_payer,
        r.request_kind,r.points_spent,r.points_restored,r.points_reversed,r.created_at,r.decided_at,r.dispatched_at,r.inspected_at,r.confirmed_at,
        a.submitted_at,a.last_lookup_at,a.result,a.result_at,
        p.reference AS payment_reference,p.provider AS payment_provider,s.name,m.shop_id,m.id AS merchant_order_id,
        sale.id AS sale_entry,sale.gross AS sale_gross,reversal.id AS reversal_entry,reversal.gross AS reversal_gross,
        (reversal.gross-reversal.commission+reversal.platform_freight+reversal.platform_points) AS reversal_net
        FROM refunds r JOIN order_items i ON i.id=r.item_id
        JOIN merchant_orders m ON m.id=i.merchant_order_id JOIN shops s ON s.id=m.shop_id
        JOIN payments p ON p.order_id=m.order_id
        LEFT JOIN return_payment_attempts a ON a.refund_id=r.id
        LEFT JOIN ledger sale ON sale.event_key=CONCAT('sale-',m.id) AND sale.shop_id=m.shop_id AND sale.merchant_order_id=m.id AND sale.kind='sale'
        LEFT JOIN ledger reversal ON reversal.event_key=CONCAT('refund-',r.id) AND reversal.shop_id=m.shop_id
            AND reversal.merchant_order_id=m.id AND reversal.kind='refund'
        WHERE r.status IN ('refund_pending','refunded')"
        . ($returnReceiptId ? ' AND r.id=?' : '') . " ORDER BY (r.status='refund_pending') DESC,r.id DESC LIMIT 50",
        $returnReceiptId ? [$returnReceiptId] : []); ?>
    <?php if (!$returnReceipts): ?><p class="muted">暂无待退款或已确认的售后。</p><?php endif; ?>
    <?php foreach ($returnReceipts as $returnReceipt):
        $entryURL = static fn(int $entry): string => '/?' . http_build_query(['page' => 'platform', 'shop' => $returnReceipt['shop_id'],
            'entry' => $entry, 'return_receipt' => $returnReceipt['id']]) . '#ledger-entry-' . $entry;
        ?>
        <div class="record" id="return-receipt-<?= e($returnReceipt['id']) ?>" tabindex="-1">
            <div><strong>#<?= e($returnReceipt['id']) ?> · <?= e($returnReceipt['name']) ?> · <?= cash($returnReceipt['amount']) ?></strong>
                <?= badge($returnReceipt['status']) ?>
                <p>子订单 #<?= e($returnReceipt['merchant_order_id']) ?>
                    <?php if ($returnReceipt['sale_entry']): ?>
                        · <a href="<?= e($entryURL((int) $returnReceipt['sale_entry'])) ?>">原销售分录 #<?= e($returnReceipt['sale_entry']) ?></a>
                        · 销售现金 <?= cash($returnReceipt['sale_gross']) ?>
                    <?php endif; ?>
                </p>
                <ol class="return-timeline" aria-label="售后时间线">
                    <?php $physicalReturn = $returnReceipt['request_kind'] === 'return';
                    foreach (['created_at' => $physicalReturn ? '发起退货' : '提交仅退款',
                        'decided_at' => $physicalReturn ? '同意退货' : '审核通过', 'dispatched_at' => '买家寄回', 'inspected_at' => '仓库验收',
                        'submitted_at' => '提交原支付渠道', 'last_lookup_at' => '查询渠道',
                        'result_at' => $returnReceipt['result'] === 'failed' ? '渠道返回失败' : '渠道处理中',
                        'confirmed_at' => '退款入账'] as $timestamp => $label):
                        if (!$returnReceipt[$timestamp]) { continue; } ?>
                        <li><?= e($label) ?> · <?= e($returnReceipt[$timestamp]) ?> UTC
                            <?php if ($timestamp === 'confirmed_at' && $returnReceipt['reversal_entry']): ?>
                                · <a href="<?= e($entryURL((int) $returnReceipt['reversal_entry'])) ?>">退款冲正分录 #<?= e($returnReceipt['reversal_entry']) ?></a>
                                · 现金冲正 <?= cash($returnReceipt['reversal_gross']) ?> · 结算净额 <?= cash($returnReceipt['reversal_net']) ?>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ol>
                <?php if ($returnReceipt['freight_amount'] > 0): ?>
                    <p>货款 <?= cash($returnReceipt['amount'] - $returnReceipt['freight_amount']) ?>
                        · 退运费 <?= cash($returnReceipt['freight_amount']) ?> · <?= e(Commerce::FREIGHT_PAYERS[$returnReceipt['freight_payer']]) ?></p>
                <?php endif; ?>
                <?php if ($returnReceipt['points_spent'] || $returnReceipt['points_reversed']): ?>
                    <p>返还抵扣 <?= e($returnReceipt['points_restored']) ?> 积分 · 扣回赠送 <?= e($returnReceipt['points_reversed']) ?> 积分</p>
                <?php endif; ?>
                <p>原支付流水 <code class="return-payment"><?= e($returnReceipt['payment_reference']) ?></code>
                    · <?= e($returnReceipt['payment_provider']) ?></p>
                <?php if ($returnReceipt['status'] === 'refund_pending'): ?>
                    <p>退款意图 <code class="return-token"><?= e($returnReceipt['refund_token']) ?></code></p>
                    <?php if ((int) $returnReceipt['amount'] === 0):
                        form('confirm_zero_return'); echo field('refund', $returnReceipt['id']); ?>
                        <button class="secondary">确认零现金退货</button></form>
                    <?php else: $actions = $app->financeReturnActions($id, $returnReceipt); ?>
                        <?php if ($actions['submit']): form('refund_channel_submit'); echo field('refund', $returnReceipt['id']); ?>
                            <button><?= $returnReceipt['submitted_at'] ? '按原退款意图重试' : '提交原路退款' ?></button></form>
                        <?php endif; ?>
                        <?php if ($actions['lookup']): form('refund_channel_lookup'); echo field('refund', $returnReceipt['id']); ?>
                            <button class="secondary">查询原退款结果</button></form>
                        <?php endif; ?>
                    <?php endif; ?>
                <?php elseif ($returnReceipt['refund_reference']): ?>
                    <p>退款流水 <?= e($returnReceipt['refund_reference']) ?></p>
                <?php endif; ?>
            </div>
        </div>
    <?php endforeach; ?>
</section>
<?php endif; ?>
<?php if ($role === 'admin'): ?>
    <?php require __DIR__ . '/storefront_review.php'; ?>
    <?php require __DIR__ . '/catalog_templates.php'; ?>
    <?php require __DIR__ . '/catalog_review.php'; ?>
    <?php require __DIR__ . '/promotion_admin.php'; ?>
    <section class="panel" id="audit">
        <h2>审计记录</h2>
        <?php foreach ($app->rows('SELECT a.*,u.email FROM audit_log a LEFT JOIN users u ON u.id=a.actor_id ORDER BY a.id DESC LIMIT 50') as $event): ?>
            <div class="record"><strong><?= e($event['action']) ?> · #<?= e($event['entity_id']) ?></strong>
                <span class="muted"><?= e($event['email'] ?? '系统') ?> · <?= e($event['created_at']) ?> UTC</span></div>
        <?php endforeach; ?>
    </section>
<?php endif; ?>
