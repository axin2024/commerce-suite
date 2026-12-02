<?php
$appliedDiscount = $quote['promotion']['name'] ?? '跨店优惠';
$promotionLabel = ($quote['promotion']['claimed'] ?? false) ? '平台券' : '平台活动';
$shippingLines = [];
?>
<details open>
    <summary>逐件优惠与实付</summary>
    <div class="table-wrap" tabindex="0" role="region" aria-label="逐件优惠与实付"><table>
        <thead><tr>
            <th scope="col">商品</th><th scope="col">标价</th><th scope="col">店铺让利</th>
            <th scope="col"><?= e($promotionLabel) ?>分摊</th><th scope="col">积分抵扣</th>
            <th scope="col">商品实付 / 现金退款上限</th>
        </tr></thead>
        <tbody>
        <?php foreach ($quote['items'] as $item):
            $list = $item['list_price'] * $item['quantity'];
            $goods = $item['unit_price'] * $item['quantity'];
            $points = $item['points_spent'] ?? 0;
            $shippingLines[$item['fulfillment_group'] ?? $item['shop']][] = $item['sku'];
            ?>
            <tr>
                <th scope="row"><?= e($item['name']) ?> · <?= e($item['sku']) ?> × <?= e($item['quantity']) ?></th>
                <td><?= cash($list) ?></td><td><?= cash($list - $goods) ?></td><td><?= cash($item['discount']) ?></td>
                <td><?= cash($points) ?></td><td><?= cash($goods - $item['discount'] - $points) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php if (($quote['member_savings'] ?? 0) || ($quote['venue_savings'] ?? 0)): ?>
        <p class="muted">会员价及会场价让利由对应店铺承担。</p>
    <?php endif; ?>
    <?php if ($quote['discount']): ?>
        <p class="muted"><?= e($appliedDiscount) ?>由平台发布，逐件优惠从对应店铺的商品款扣减。</p>
    <?php endif; ?>
    <?php if (!empty($quote['loyalty']['spent'])): ?><p class="muted">积分抵扣由平台承担。</p><?php endif; ?>
    <?php if ($quote['shipping']): ?>
        <ul class="muted">
        <?php foreach ($quote['shops'] as $group => $totals): ?>
            <?php if ($totals['shipping']): ?>
                <li>买家支付运费 <?= cash($totals['shipping']) ?> · <?= e(implode('、', $shippingLines[$group])) ?></li>
            <?php endif; ?>
        <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <p class="muted">按订单保存的分摊计算商品现金退款，运费按售后复核结果处理。</p>
</details>
