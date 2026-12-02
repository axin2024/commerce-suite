<?php
require_once __DIR__ . '/catalog_media.php';
$draft = $_GET['draft'] ?? '';
$checkout = is_string($draft) && preg_match('/^[a-f0-9]{32}$/D', $draft) ? $app->directCheckout($id, $draft) : null;
$product = $checkout ? $app->catalogProduct((int) $checkout['product_id']) : null;
$quote = $checkout && $checkout['snapshot'] ? json_decode($checkout['snapshot'], true, flags: JSON_THROW_ON_ERROR) : null;
$chosenChannel = $checkoutRetry['options']['channel'] ?? $quote['channel'] ?? '';
?>
<div class="heading"><h1>确认购买</h1><?php if ($product): ?>
    <a href="<?= e(catalogProductUrl((int) $product['id'])) ?>">返回商品详情</a>
<?php endif; ?></div>
<?php if ($checkout && $checkout['order_id']): ?>
    <p class="panel">已生成订单 #<?= e($checkout['order_id']) ?>。<a href="/?page=orders">查看订单</a></p>
<?php elseif (!$product): ?>
    <p class="panel">本次购买已过期或商品暂不可购。<a href="/#catalog">重新选购</a></p>
<?php else: ?>
    <div class="cart-layout">
        <section class="panel">
            <h2><?= e($product['name']) ?></h2>
            <p><?= e($product['shop_name']) ?> · <?= e(implode(' · ', array_filter([$product['color'], $product['size'], $product['sku']]))) ?></p>
            <p><?= cash($product['price']) ?> × <?= e($checkout['quantity']) ?></p>
        </section>
        <section class="panel checkout-panel">
            <h2>履约与费用</h2>
            <?php form('direct_quote'); echo field('draft', $draft); ?>
            <label>履约方式<select name="channel">
                <?php if ($product['delivery']): ?><option value="web">快递配送</option><?php endif; ?>
                <?php if ($product['pickup']): ?><option value="store"<?= $chosenChannel === 'store' ? ' selected' : '' ?>>门店自提</option><?php endif; ?>
            </select></label>
            <?php if ($product['delivery']): ?>
                <?php $addressQuote = $quote; require __DIR__ . '/checkout_delivery.php'; ?>
            <?php endif; ?>
            <?php if ($product['pickup']): ?>
                <label>自提门店<select name="location"><option value="">请选择有货门店</option>
                    <?php foreach ($app->availablePickupForProduct((int) $product['id']) as $location): ?>
                        <option value="<?= e($location['id']) ?>"<?= ($checkoutRetry['options']['location'] ?? $quote['pickup_locations'][$product['shop_id']] ?? null) === $location['id'] ? ' selected' : '' ?>>
                            <?= e($location['name']) ?> · <?= e($location['address']) ?>
                            <?= $location['opening_hours'] ? ' · ' . e($location['opening_hours']) : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select></label>
            <?php endif; ?>
            <button class="secondary">计算费用</button></form>
            <?php if ($quote): ?>
                <?php if (isset($quote['shipping_address'])): $shippingAddress = $quote['shipping_address']; ?>
                    <p>配送至 <?= e($quote['destination']) ?> · <?= e($shippingAddress['recipient']) ?> ·
                        <?= e(maskedDeliveryPhone($shippingAddress['phone'])) ?></p>
                <?php endif; ?>
                <?php if ($quote['channel'] === 'store'): $pickup = reset($quote['shops'])['pickup']; ?>
                    <p>自提门店 <?= e($pickup['name']) ?> · <?= e($pickup['address']) ?>
                        <?php if (isset($pickup['opening_hours'])): ?>· 营业时间 <?= e($pickup['opening_hours']) ?><?php endif; ?>
                    </p>
                <?php endif; ?>
                <?php if (isset($quote['previous'])): ?>
                    <p role="status">原应付 <?= cash($quote['previous']['total']) ?>。请查看本次明细。</p>
                <?php endif; ?>
                <dl class="totals">
                    <dt>商品小计</dt><dd><?= cash($quote['subtotal']) ?></dd>
                    <dt>优惠</dt><dd><?= cash(-$quote['discount']) ?></dd>
                    <dt>运费</dt><dd><?= cash($quote['shipping']) ?></dd>
                    <dt>应付金额</dt><dd><strong><?= cash($quote['total']) ?></strong></dd>
                </dl>
                <?php require __DIR__ . '/checkout_allocations.php'; ?>
                <?php form('direct_place'); echo field('draft', $draft), field('token', $checkout['quote_token']); ?>
                <button>提交订单</button></form>
            <?php endif; ?>
        </section>
    </div>
<?php endif; ?>
