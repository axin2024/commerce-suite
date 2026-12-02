<?php
require_once __DIR__ . '/catalog_media.php';
$draft = $_GET['draft'] ?? '';
$checkout = is_string($draft) && preg_match('/^[a-f0-9]{32}$/D', $draft) ? $app->directCheckout($id, $draft) : null;
$product = $checkout ? $app->catalogProduct((int) $checkout['product_id']) : null;
$quote = $checkout && $checkout['snapshot'] ? json_decode($checkout['snapshot'], true, flags: JSON_THROW_ON_ERROR) : null;
$chosenChannel = $checkoutRetry['options']['channel'] ?? $checkout['preferred_channel'] ?? $quote['channel'] ?? null;
$chosenLocation = $chosenChannel !== 'store' ? null : (isset($checkoutRetry['options']) ? $checkoutRetry['options']['location']
    : ($checkout['pickup_location_id'] ?? $quote['pickup_locations'][$product['shop_id'] ?? 0] ?? null));
$fulfillment = $chosenChannel === 'store' && $chosenLocation !== null ? 'store:' . $chosenLocation : ($chosenChannel === 'web' ? 'web' : 'auto');
?>
<div class="heading"><h1>确认购买</h1><?php if ($product): ?>
    <a href="<?= e(catalogProductUrl((int) $product['id'], $fulfillment)) ?>">返回商品详情</a>
<?php endif; ?></div>
<?php if ($checkout && $checkout['order_id']): ?>
    <p class="panel">已生成订单 #<?= e($checkout['order_id']) ?>。<a href="/?page=orders">查看订单</a></p>
<?php elseif (!$product): ?>
    <p class="panel">本次购买已过期或商品暂不可购。<a href="/#catalog">重新选购</a></p>
<?php else:
    $method = $chosenChannel ?? ($product['delivery'] ? 'web' : 'store');
    $eligibleLocations = $product['pickup'] ? array_column(array_filter($app->availablePickupForProduct((int) $product['id']),
        static fn(array $location): bool => $location['available'] >= $checkout['quantity']), null, 'id') : [];
    $deliveryEligible = $product['delivery'] && $product['stock'] - $product['reserved'] >= $checkout['quantity'];
    $selectionUnavailable = $method === 'web' ? !$deliveryEligible
        : ($chosenLocation === null ? !$eligibleLocations : !isset($eligibleLocations[$chosenLocation]));
    $quotedItem = $quote['items'][$product['id']] ?? null;
    $shownRelease = (int) ($quotedItem['release_id'] ?? $checkout['selected_release_id'] ?? $product['release_id']);
    $sameRelease = $shownRelease === (int) $product['release_id'];
    $display = $sameRelease ? $product : ($app->directCheckoutRelease((int) $product['id'], $shownRelease) ?? $product);
    $price = $quotedItem['unit_price'] ?? ($user['member_level'] === 'plus' ? $display['member_price'] ?? $display['price'] : $display['price']);
    $gallery = $app->releaseMedia($shownRelease);
    $photo = catalogDemoPhoto($product);
    ?>
    <div class="cart-layout">
        <section class="panel">
            <h2><?= e($display['name']) ?></h2>
            <div class="direct-sku-picture">
                <?php if ($gallery && $sameRelease): ?>
                    <?php renderProductPicture($gallery[0]); ?>
                <?php elseif ($gallery): ?><span class="product-picture-fallback"><?= e($gallery[0]['alt']) ?></span>
                <?php elseif ($photo): ?>
                    <img src="/images/<?= e($photo) ?>-360.webp" alt="<?= e($display['name']) ?>" width="360" height="270">
                <?php endif; ?>
            </div>
            <p><?= e($product['shop_name']) ?> · <?= e(implode(' · ', array_filter([$display['color'], $display['size'], $display['sku']]))) ?></p>
            <p><strong><?= cash($price) ?></strong> × <?= e($checkout['quantity']) ?></p>
            <?php if (!$sameRelease): ?><p class="muted">商品版本已更新。请核对新的报价后确认订单。</p><?php endif; ?>
            <?php if ($selectionUnavailable): ?>
                <p class="inline" role="status">当前履约方式库存不足或暂不可用，已保留原规格和数量。
                    <a href="<?= e(catalogProductUrl((int) $product['id'], $fulfillment)) ?>">更换规格或履约方式</a>
                    <?php if ($product['delivery'] || $product['pickup']): ?>
                        <a href="<?= e(catalogProductUrl((int) $product['id'], $fulfillment)) ?>#restock">到货提醒</a>
                    <?php endif; ?>
                </p>
            <?php endif; ?>
        </section>
        <section class="panel checkout-panel">
            <h2>履约与费用</h2>
            <?php form('direct_quote'); echo field('draft', $draft); ?>
            <label>履约方式<select name="channel">
                <?php if ($product['delivery'] || $method === 'web'): ?><option value="web"<?= $method === 'web' ? ' selected' : '' ?><?= $deliveryEligible ? '' : ' disabled' ?>>快递配送<?= $deliveryEligible ? '' : '（不可购）' ?></option><?php endif; ?>
                <?php if ($product['pickup'] || $method === 'store'): ?><option value="store"<?= $method === 'store' ? ' selected' : '' ?><?= $eligibleLocations ? '' : ' disabled' ?>>门店自提<?= $eligibleLocations ? '' : '（不可购）' ?></option><?php endif; ?>
            </select></label>
            <?php if ($product['delivery']): ?>
                <?php $addressQuote = $quote; require __DIR__ . '/checkout_delivery.php'; ?>
            <?php endif; ?>
            <?php if ($product['pickup'] || $chosenLocation !== null): ?>
                <label>自提门店<select name="location"><option value="">请选择有货门店</option>
                    <?php if ($chosenLocation !== null && !isset($eligibleLocations[$chosenLocation])): ?>
                        <option value="<?= e($chosenLocation) ?>" selected disabled><?= e($checkout['preferred_location_name'] ?? '所选门店') ?>（不可购）</option>
                    <?php endif; ?>
                    <?php foreach ($eligibleLocations as $location): ?>
                        <option value="<?= e($location['id']) ?>"<?= $chosenLocation === $location['id'] ? ' selected' : '' ?>>
                            <?= e($location['name']) ?> · <?= e($location['address']) ?>
                            <?= $location['opening_hours'] ? ' · ' . e($location['opening_hours']) : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select></label>
            <?php endif; ?>
            <button class="secondary"<?= $deliveryEligible || $eligibleLocations ? '' : ' disabled' ?>>计算费用</button></form>
            <?php if ($quote && !$selectionUnavailable && !$checkoutRetry): ?>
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
                <?php $quotedShop = reset($quote['shops']);
                if (isset($quotedShop['delivery_commitment'])):
                    $commitment = $quotedShop['delivery_commitment'];
                    require __DIR__ . '/delivery_commitment.php';
                endif; ?>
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
    <?php if ($gallery && $sameRelease): ?><script src="/product-detail-media.js" defer></script><?php endif; ?>
<?php endif; ?>
