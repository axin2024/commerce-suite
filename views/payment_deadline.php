<?php if ($paymentOrder['status'] === 'unpaid'): ?>
    <?php if ($paymentOrder['seconds_to_pay'] > 0):
        $seconds = (int) $paymentOrder['seconds_to_pay']; ?>
        <p class="muted">
            <span data-payment-countdown="<?= e($seconds) ?>">付款剩余 <?= e(sprintf('%02d:%02d', intdiv($seconds, 60), $seconds % 60)) ?></span>
            · 截止 <time datetime="<?= e(str_replace(' ', 'T', $paymentOrder['expires_at'])) ?>Z"><?= e($paymentOrder['expires_at']) ?> UTC</time>
        </p>
    <?php else: ?>
        <p class="muted">支付已超时，订单等待关闭。</p>
    <?php endif; ?>
<?php elseif ($paymentOrder['status'] === 'cancelled'): ?>
    <p class="muted">关单原因 · <?= match ($paymentOrder['close_reason']) {
        'expired' => '支付超时', 'buyer' => '买家取消', 'channel' => '订单渠道取消', default => '历史记录未标注',
    } ?><?php if ($paymentOrder['closed_at'] !== null): ?> · <?= e($paymentOrder['closed_at']) ?> UTC<?php endif; ?></p>
<?php endif; ?>
