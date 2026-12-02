<?php
$service = $commitment['service'] ?? null;
$rates = $app->freightStrategyLabels();
?>
<?php if (isset($commitment['rate_groups'])): ?>
    <details class="delivery-commitment">
        <summary>运费明细 · <?= $commitment['freight_version'] ? '运费模板 #' . e($commitment['freight_version']) : '默认运费模板 v1' ?></summary>
        <p><?= !empty($publicDeliveryEstimate) ? '按一件商品原价试算，结算时使用券后、积分抵扣前的商品金额。原价'
            : '本店配送商品券后、积分抵扣前金额' ?> <?= cash($commitment['goods_basis']) ?></p>
        <ul>
            <?php foreach ($commitment['rate_groups'] as $rate): ?>
                <li><?= e($rates[$commitment['strategy']] ?? $commitment['strategy']) ?> · <?= count($rate['warehouse_units']) ?> 个发货仓
                    · 基础运费 <?= cash($rate['base_fee']) ?><?= $rate['free_threshold'] !== null ? ' · 满 ' . cash($rate['free_threshold']) . ' 包邮' : '' ?>
                    · 运费 <?= cash($rate['shipping']) ?></li>
            <?php endforeach; ?>
        </ul>
    </details>
<?php endif; ?>
<?php if ($service !== null): ?>
    <?php if ($service['dispatch_min_days'] !== null): ?>
        <p class="delivery-service">预计付款后 <?= e($service['dispatch_min_days']) ?> 至 <?= e($service['dispatch_max_days']) ?> 天发货</p>
    <?php endif; ?>
    <p class="delivery-service">退换条件 <?= e($service['returns']) ?> · 服务版本 #<?= e($service['service_version']) ?></p>
<?php endif; ?>
