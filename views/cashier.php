<?php
$order = filter_var($_GET['order'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$cashier = $order ? $app->buyerCashier($id, $order) : null;
$checkoutLink = $_SESSION['checkout_link'] ?? null;
if (($checkoutLink['order'] ?? null) === $order) {
    unset($_SESSION['checkout_link']);
}
?>
<div class="heading"><h1>收银台</h1><a href="/?page=orders">我的订单</a></div>
<?php if (!$cashier): ?>
    <p class="panel">未找到订单的支付记录。</p>
<?php else:
    $state = $cashier['state'];
    $label = match ($state) {
        'paid' => '支付成功',
        'failed' => '支付失败',
        'confirming' => '支付确认中',
        'late_capture' => '订单关闭后收到付款',
        'refunded' => '迟到付款已退回',
        'closed' => '支付已关闭',
        default => '待支付',
    };
    $statusPath = '/?page=cashier&amp;order=' . e($order);
    ?>
    <section class="panel" aria-labelledby="payment-state" data-payment-scope>
        <div class="heading"><h2 id="payment-state"><?= e($label) ?></h2><strong class="amount"><?= cash($cashier['total']) ?></strong></div>
        <dl class="totals">
            <dt>母单</dt><dd>#<?= e($order) ?></dd>
            <dt>支付意图尾号</dt><dd><code><?= e($cashier['intent_suffix']) ?></code></dd>
            <dt>应付金额</dt><dd><?= cash($cashier['total']) ?></dd>
            <?php if ($state === 'paid'): ?>
                <dt>渠道流水</dt><dd><?= e($cashier['reference']) ?></dd>
                <dt>确认时间</dt><dd><?= e($cashier['confirmed_at']) ?> UTC</dd>
            <?php elseif ($state === 'failed'): ?>
                <dt>失败回执</dt><dd><?= e($cashier['failure_reference']) ?></dd>
                <dt>确认时间</dt><dd><?= e($cashier['failed_at']) ?> UTC</dd>
            <?php endif; ?>
        </dl>
        <?php $paymentOrder = $cashier; require __DIR__ . '/payment_deadline.php'; ?>
        <?php if ($state === 'paid'): ?>
            <h3>各店实付</h3>
            <ul>
                <?php foreach ($cashier['shops'] as $shop): ?>
                    <li><?= e($shop['name']) ?> · <?= $shop['fulfillment_channel'] === 'store' ? '自提' : '配送' ?>
                        · 子订单 #<?= e($shop['id']) ?> · <?= cash($shop['total']) ?></li>
                <?php endforeach; ?>
            </ul>
        <?php elseif ($state === 'confirming'): ?>
            <?php if ($cashier['status'] === 'unpaid' && !$cashier['expired'] && ($checkoutLink['order'] ?? null) === $order): ?>
                <a class="button" data-payment-before-deadline href="<?= e($checkoutLink['url']) ?>" rel="noreferrer">前往支付渠道</a>
            <?php else: ?>
                <p>正在确认原支付。如果已扣款，请等待渠道回执。</p>
            <?php endif; ?>
            <div class="inline">
                <a href="<?= $statusPath ?>">查询原支付状态</a>
                <?php if ($cashier['can_lookup']): form('payment_lookup'); echo field('order', $order); ?>
                    <button class="secondary">向原支付渠道查询</button></form>
                <?php endif; ?>
            </div>
        <?php elseif ($state === 'failed' && $cashier['status'] === 'unpaid' && !$cashier['expired']): ?>
            <p>渠道已确认本次支付失败。您可以取消该订单后重新下单。</p>
        <?php elseif ($state === 'late_capture'): ?>
            <p>这笔付款已进入财务的原路退款队列。您可以在此查询结果。</p>
            <a href="<?= $statusPath ?>">查询原支付状态</a>
        <?php elseif ($state === 'refunded'): ?>
            <p>支付渠道已确认原路退款。</p>
        <?php elseif ($state === 'pending'): ?>
            <?php if ($cashier['payment_provider'] !== null): form('channel_pay'); echo field('order', $order); ?>
                <button data-payment-before-deadline>发起支付</button></form>
            <?php elseif (demoEnabled()): form('pay'); echo field('order', $order), field('amount', $cashier['total']), field('from_cashier', 1); ?>
                <button data-payment-before-deadline>模拟支付</button></form>
            <?php endif; ?>
        <?php endif; ?>
        <?php if (in_array($state, ['pending', 'failed'], true) && $cashier['status'] === 'unpaid' && !$cashier['expired']):
            form('cancel'); echo field('order', $order), field('from_cashier', 1); ?>
            <button class="secondary" data-payment-before-deadline>取消订单</button></form>
        <?php endif; ?>
    </section>
<?php endif; ?>
