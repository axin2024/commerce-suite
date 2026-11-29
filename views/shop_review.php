<?php
$events = $app->rows("SELECT a.id,a.action,a.details,a.created_at,u.email FROM audit_log a
    LEFT JOIN users u ON u.id=a.actor_id
    WHERE a.entity_id=? AND a.action IN ('shop.applied','shop.agreement_submitted','shop.reviewed',
        'shop.legacy_payee_submitted','shop.legacy_payee_reviewed')
    ORDER BY a.id DESC LIMIT 50", [$shop['id']]);
?>
<div class="heading"><h1><?= e($shop['name']) ?> · 入驻审查</h1><?= badge($shop['status']) ?></div>
<div class="tabs">
    <a href="/?page=platform#shops">返回店铺管理</a>
    <a href="/?page=platform&amp;shop=<?= e($shop['id']) ?>#ledger">结算分录</a>
</div>
<section class="panel" aria-labelledby="subject-heading">
    <h2 id="subject-heading">经营主体 · 店铺 #<?= e($shop['id']) ?></h2>
    <?php require __DIR__ . '/shop_application.php'; ?>
    <?php require __DIR__ . '/shop_review_actions.php'; ?>
</section>
<section class="panel" aria-labelledby="history-heading">
    <h2 id="history-heading">审查记录</h2>
    <?php if (!$events): ?><p class="muted">暂无入驻审查记录。</p><?php endif; ?>
    <?php foreach ($events as $event):
        $details = json_decode($event['details'], true, 512, JSON_THROW_ON_ERROR);
        $label = match ($event['action']) {
            'shop.applied' => '提交入驻申请',
            'shop.reviewed' => match ($details['status'] ?? null) {
                'active' => '入驻通过', 'rejected' => '入驻拒绝', default => '完成入驻审查',
            },
            'shop.agreement_submitted' => '提交结算协议',
            'shop.legacy_payee_submitted' => '提交主体补录',
            'shop.legacy_payee_reviewed' => ($details['approved'] ?? false) ? '补录通过' : '补录退回',
        };
        $payee = $details['payee_name'] ?? $details['payee'] ?? null;
        $agreement = $details['agreement_version'] ?? $details['version'] ?? null;
        ?>
        <article class="record" id="review-<?= e($event['id']) ?>">
            <div>
                <h3><?= e($label) ?> · #<?= e($event['id']) ?></h3>
                <p class="muted"><?= e($event['email'] ?? '系统') ?> · <?= e($event['created_at']) ?> UTC</p>
                <?php if ($payee): ?><p>收款主体 <?= e($payee) ?></p><?php endif; ?>
                <?php if ($agreement): ?><p>协议版本 <?= e($agreement) ?></p><?php endif; ?>
            </div>
        </article>
    <?php endforeach; ?>
</section>
