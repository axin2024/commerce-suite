<?php require_once __DIR__ . '/catalog_media.php'; ?>
<div class="heading cart-heading"><h1>购物车</h1><a class="button secondary" href="/#catalog">继续选购</a></div>
<?php if (!$cartLines): ?>
    <section class="panel store-empty"><h2>购物车为空</h2><a class="button" href="/#catalog">浏览商品</a></section>
<?php else:
    $linesByShop = [];
    foreach ($cartLines as $line) {
        $linesByShop[$line['shop_id']][] = $line;
    }
    $selected = array_filter($cartLines, static fn(array $line): bool => $line['on_sale'] && ($line['selected'] ?? true));
    $selectedUnits = array_sum(array_column($selected, 'quantity'));
    $selectedSubtotal = array_sum(array_map(static fn(array $line): int => $line['price'] * $line['quantity'], $selected));
    ?>
    <div class="cart-layout">
        <div>
            <h2>购物车商品</h2>
            <p class="muted">已选 <?= e($selectedUnits) ?> 件 · <?= count(array_unique(array_column($selected, 'shop_id'))) ?> 家店铺 · 商品标价小计 <?= cash($selectedSubtotal) ?></p>
            <?php foreach ($linesByShop as $shopId => $shopLines): ?>
            <section class="panel cart-shop" aria-labelledby="shop-<?= e($shopId) ?>">
                <h3 id="shop-<?= e($shopId) ?>"><?= e($shopLines[0]['shop_name']) ?></h3>
                <?php foreach ($shopLines as $line): $buyable = max(0, min(99, (int) $line['available'])); ?>
                <div class="cart-line">
                    <?php $photo = catalogDemoPhoto($line); ?>
                    <?php if ($line['cover_media_id']): ?>
                        <img class="cart-line-image" src="<?= e(storefrontMediaUrl((int) $line['cover_media_id'])) ?>" width="104" height="78" alt="" loading="lazy">
                    <?php elseif ($photo): ?>
                        <img class="cart-line-image" src="/images/<?= e($photo) ?>-360.webp" width="104" height="78" alt="" loading="lazy">
                    <?php else: ?>
                        <span class="cart-line-image cart-line-placeholder" aria-hidden="true">商品</span>
                    <?php endif; ?>
                    <div class="cart-line-detail">
                        <?php if ($line['on_sale']): ?><a class="cart-line-title" href="<?= e(catalogProductUrl((int) $line['product_id'])) ?>"><?= e($line['name']) ?></a>
                        <?php else: ?><strong><?= e($line['name']) ?></strong><?php endif; ?>
                        <div class="muted"><?= e(implode(' · ', array_filter([$line['color'], $line['size'], $line['sku']]))) ?></div>
                        <?php if ($line['on_sale']): ?><div class="cart-line-price"><strong><?= cash($line['price'] * $line['quantity']) ?></strong>
                            <?php if ($line['quantity'] > 1): ?><small>单件 <?= cash($line['price']) ?></small><?php endif; ?>
                        </div><?php endif; ?>
                        <?php if (!empty($line['preorder_code'])): ?>
                            <div class="muted">预售 <?= e($line['preorder_code']) ?> · 预计 <?= e($line['expected_on']) ?> 到货</div>
                            <?php $preorderStock = match ($line['preorder_state']) {
                                'received' => '批次已入库，请按现货重新选购',
                                'closed' => '已截单',
                                default => '待到货 · 预售剩余 ' . max(0, $line['available']) . ' 件',
                            }; require __DIR__ . '/preorder_terms.php'; ?>
                        <?php endif; ?>
                        <?php if (!$line['on_sale']): ?>
                            <p class="muted">商品已失效 · 原数量 <?= e($line['quantity']) ?> 件</p>
                        <?php elseif ($buyable < $line['quantity']): ?>
                            <p class="muted">需求 <?= e($line['quantity']) ?> 件，当前最多可购 <?= e($buyable) ?> 件。请修改数量或取消勾选。</p>
                        <?php endif; ?>
                    </div>
                    <div class="cart-line-controls">
                    <?php form('cart'); echo field('product', $line['product_id']); ?>
                    <?php if ($role === 'buyer'): ?>
                        <?= field('revision', $line['revision']) ?>
                    <?php else: ?>
                        <?= field('old_preference', $line['fulfillment_preference']) ?>
                    <?php endif; ?>
                    <?php if ($line['on_sale']): ?>
                        <label class="inline"><input type="checkbox" name="selected" value="1"<?= $line['selected'] ? ' checked' : '' ?>>参加结算</label>
                    <?php $cartPreference = $line['fulfillment_preference']; $cartSku = $line; require __DIR__ . '/cart_preference.php'; ?>
                    <div class="inline">
                        <input type="number" min="0" max="<?= e(max(99, $line['quantity'])) ?>" name="quantity" value="<?= e($line['quantity']) ?>" aria-label="购买数量，填 0 移除" required>
                        <button class="secondary">更新</button>
                    </div>
                    <?php endif; ?>
                    <div class="inline">
                        <button class="secondary" name="remove" value="1" formnovalidate>移除</button>
                        <?php if ($role === 'buyer'): ?>
                            <button class="secondary" name="favorite" value="1" formnovalidate>移入收藏</button>
                        <?php endif; ?>
                    </div>
                    </form>
                    </div>
                </div>
                <?php endforeach; ?>
            </section>
            <?php endforeach; ?>
        </div>
        <section class="panel checkout-panel" id="checkout" aria-labelledby="checkout-title">
            <h2 id="checkout-title">结算</h2>
            <?php if ($role === 'guest'): ?>
                <dl class="totals cart-guest-totals">
                    <dt>商品小计</dt><dd><strong><?= cash($selectedSubtotal) ?></strong></dd>
                </dl>
                <p>登录后，同商品且履约偏好相同的数量会相加。请核对合并结果和各店运费。</p>
                <a class="button" href="/?page=account">登录或注册买家账号</a>
            <?php elseif (!$selected): ?>
                <p>请勾选可结算商品。</p>
            <?php else: ?>
            <?php
            $savedQuote = $_SESSION['quote'] ?? null;
            if (($savedQuote['channel'] ?? null) === 'store' && !isset($savedQuote['pickup_locations'])) {
                $savedQuote = null;
            }
            $checkoutOptions = $checkoutRetry['options'] ?? $savedQuote ?? [];
            $revisions = array_column($selected, 'revision', 'cart_key');
            ksort($revisions, SORT_NATURAL);
            $overStock = array_filter($selected, static fn(array $line): bool => $line['quantity'] > min(99, $line['available']));
            $coupons = $app->cartCoupons((int) $user['id'], $selected);
            $couponOptions = array_filter($coupons, static fn(array $coupon): bool => $coupon['status'] === 'available');
            $usableCoupons = array_column(array_filter($couponOptions, static fn(array $coupon): bool => $coupon['cart_reason'] === null), 'id');
            $quotedCoupon = $savedQuote['coupon'] ?? null;
            $quote = !$overStock && empty($savedQuote['requires_refresh']) && ($savedQuote['cart_revisions'] ?? null) === $revisions
                && ($quotedCoupon === null || in_array($quotedCoupon, $usableCoupons, true)) ? $savedQuote : null;
            $preferredModes = array_unique(array_map(static fn(array $line): string => $line['fulfillment_preference'] === 'auto'
                ? ($line['delivery'] ? 'web' : 'store') : $line['fulfillment_preference'], $selected));
            $chosenChannel = $checkoutOptions['channel'] ?? (count($preferredModes) > 1 ? 'mixed' : reset($preferredModes));
            if ($chosenChannel === 'mixed' && count($selected) === 1) {
                $chosenChannel = reset($preferredModes);
            }
            $loyaltyPolicy = $app->loyaltyPolicy();
            $pickupOptions = [];
            foreach ($app->checkoutPickupLocations((int) $user['id']) as $location) {
                $pickupOptions[$location['shop_id']][] = $location;
            }
            ?>
            <?php if ($savedQuote && !$quote): ?>
                <p class="flash" role="status">购物车或计价条件已变更。原应付 <?= cash($savedQuote['total']) ?> 已失效，请重新计算并核对报价。</p>
            <?php endif; ?>
            <?php form('quote'); ?>
            <label>履约方式<select name="channel">
                <option value="web">快递配送</option>
                <option value="store"<?= $chosenChannel === 'store' ? ' selected' : '' ?>>门店自提</option>
                <?php if (count($selected) > 1): ?><option value="mixed"<?= $chosenChannel === 'mixed' ? ' selected' : '' ?>>配送与自提一起结算</option><?php endif; ?>
            </select></label>
            <?php $addressQuote = $savedQuote; require __DIR__ . '/checkout_delivery.php'; ?>
            <?php if (count($selected) > 1): ?><fieldset class="cart-line-fulfillment storefront-group">
                <legend>逐件选择履约方式</legend>
                <?php foreach ($selected as $line):
                    $key = $line['cart_key'];
                    $preference = $line['fulfillment_preference'];
                    $mode = $preference === 'auto' ? ($checkoutOptions['fulfillment'][$key] ?? ($line['delivery'] ? 'web' : 'store')) : $preference;
                    $canDeliver = $line['delivery'] && $preference !== 'store';
                    $canPickup = $line['pickup'] && $preference !== 'web';
                    $caption = $preference === 'auto' ? '' : ($preference === 'web' ? ' · 配送行' : ' · 自提行'); ?>
                    <label><?= e($line['name']) ?> · <?= e($line['sku'] . $caption) ?>
                        <select name="fulfillment[<?= e($key) ?>]">
                            <?php if ($canDeliver): ?><option value="web"<?= $mode === 'web' ? ' selected' : '' ?>>快递配送</option><?php endif; ?>
                            <?php if ($canPickup): ?><option value="store"<?= $mode === 'store' ? ' selected' : '' ?>>门店自提</option><?php endif; ?>
                            <?php if (!$canDeliver && !$canPickup): ?><option value="">请修改该商品的履约偏好</option><?php endif; ?>
                        </select>
                    </label>
                <?php endforeach; ?>
                <p class="muted">请为含自提商品的店铺选择有货门店。</p>
            </fieldset><?php endif; ?>
            <?php foreach (array_column($selected, 'shop_name', 'shop_id') as $shop => $name):
                $shopPickupOptions = $pickupOptions[$shop] ?? [];
                $pickupChoice = $checkoutOptions['pickup_locations'][$shop] ?? null;
                $needsNewPickup = $pickupChoice !== null && !in_array($pickupChoice, array_column($shopPickupOptions, 'id'), true);
                ?>
                <label><?= e($name) ?>自提门店
                    <select name="pickup_locations[<?= e($shop) ?>]"<?= $needsNewPickup ? ' aria-invalid="true"' : '' ?>>
                        <option value=""><?= $needsNewPickup ? '原门店不可用，请重新选择' : ($shopPickupOptions ? '门店自提时选择' : '暂无可选门店') ?></option>
                        <?php foreach ($shopPickupOptions as $location): ?>
                            <option value="<?= e($location['id']) ?>"<?= $pickupChoice === $location['id'] ? ' selected' : '' ?>>
                                <?= e($location['name']) ?> · <?= e($location['address']) ?>
                                <?= $location['opening_hours'] ? ' · ' . e($location['opening_hours']) : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endforeach; ?>
            <?php if ($couponOptions): ?>
                <label>优惠券<select name="coupon">
                    <option value="">系统匹配可用活动</option>
                    <?php foreach ($couponOptions as $coupon): ?>
                        <option value="<?= e($coupon['id']) ?>"<?= $coupon['cart_reason'] !== null ? ' disabled'
                            : (($checkoutOptions['coupon'] ?? null) === (int) $coupon['id'] ? ' selected' : '') ?>>
                            <?= e($coupon['name']) ?><?= $coupon['cart_reason'] !== null ? ' · 当前不可用' : '' ?></option>
                    <?php endforeach; ?>
                </select></label>
            <?php endif; ?>
            <?php if ($coupons): ?>
                <details class="cart-coupons" open>
                    <summary>已领优惠券 · <?= count($usableCoupons) ?> 张适用</summary>
                    <?php foreach ($coupons as $coupon): ?>
                        <?php $reason = match ($coupon['cart_reason']) {
                            null => '可用，预计优惠 ' . cash($coupon['cart_discount']),
                            'used' => '已使用', 'held' => '已被待付款订单占用', 'expired' => '已过期', 'disabled' => '活动已暂停',
                            'no_selection' => '请先勾选参加结算的商品', 'cart_changed' => '已选商品有下架或库存不足，请调整后重试',
                            'scope' => '已选商品均不在适用范围内', 'shops' => '适用商品未覆盖两家店铺',
                            'threshold' => '范围内已选商品 ' . cash($coupon['cart_eligible_goods']) . '，尚未达到使用门槛',
                            'no_discount' => '当前已选商品未产生优惠',
                        }; ?>
                        <article class="coupon-card" aria-label="<?= e($coupon['name']) ?>">
                            <h3><?= e($coupon['name']) ?></h3>
                            <p><?= e($reason) ?></p>
                            <?php require __DIR__ . '/coupon_terms.php'; ?>
                        </article>
                    <?php endforeach; ?>
                </details>
            <?php endif; ?>
            <?php if (!empty($loyaltyPolicy['redeem_percent'])): ?>
                <?php $available = min(Commerce::MAX_POINTS_PER_ORDER, (int) $app->loyaltyAccount((int) $user['id'])['available']); ?>
                <label>积分抵扣（1 积分抵 1 分）<input type="number" min="0" max="<?= e($available) ?>" name="points"
                    value="<?= e(min($available, $checkoutOptions['loyalty']['spent'] ?? 0)) ?>"></label>
                <p class="muted">可用 <?= e($available) ?> 积分，最多抵扣商品金额的 <?= e($loyaltyPolicy['redeem_percent']) ?>%。</p>
            <?php endif; ?>
            <button class="secondary">计算费用</button></form>
            <?php if ($quote): ?>
                <h3>确认订单金额</h3>
                <?php if (isset($quote['shipping_address'])): $shippingAddress = $quote['shipping_address']; ?>
                    <p>配送至 <?= e($quote['destination']) ?> · <?= e($shippingAddress['recipient']) ?> ·
                        <?= e(maskedDeliveryPhone($shippingAddress['phone'])) ?></p>
                <?php endif; ?>
                <?php if (isset($quote['previous'])): ?>
                    <?php
                    $previous = $quote['previous'];
                    $formatAllocation = static function (array $allocation): string {
                        ksort($allocation, SORT_NUMERIC);
                        $labels = [];
                        foreach ($allocation as $warehouse => $units) {
                            $labels[] = "仓 #$warehouse × $units";
                        }
                        return implode(' / ', $labels);
                    };
                    ?>
                    <div class="table-wrap" tabindex="0" role="region" aria-label="报价变更"><table>
                        <caption>报价变更</caption>
                        <thead><tr><th scope="col">项目</th><th scope="col">原报价</th><th scope="col">新报价</th></tr></thead>
                        <tbody>
                            <?php foreach (['subtotal' => '商品小计', 'discount' => '优惠', 'shipping' => '运费', 'total' => '应付金额'] as $key => $label): ?>
                                <?php if ($key === 'total' || $previous[$key] !== $quote[$key]): ?>
                                    <tr><th scope="row"><?= e($label) ?></th><td><?= cash($previous[$key]) ?></td><td><?= cash($quote[$key]) ?></td></tr>
                                <?php endif; ?>
                            <?php endforeach; ?>
                            <?php $oldPoints = $previous['loyalty']['spent'] ?? 0; $newPoints = $quote['loyalty']['spent'] ?? 0; ?>
                            <?php if ($oldPoints !== $newPoints): ?>
                                <tr><th scope="row">抵扣积分</th><td><?= e($oldPoints) ?></td><td><?= e($newPoints) ?></td></tr>
                            <?php endif; ?>
                            <?php foreach ($quote['items'] as $product => $item): ?>
                                <?php $oldItem = $previous['items'][$product]; ?>
                                <?php if ($oldItem['unit_price'] !== $item['unit_price']): ?>
                                    <tr><th scope="row"><?= e($item['name']) ?>单价</th><td><?= cash($oldItem['unit_price']) ?></td><td><?= cash($item['unit_price']) ?></td></tr>
                                <?php endif; ?>
                                <?php if ($oldItem['allocation'] != $item['allocation']): ?>
                                    <tr><th scope="row"><?= e($item['name']) ?>分仓数量</th>
                                        <td><?= e($formatAllocation($oldItem['allocation'])) ?></td>
                                        <td><?= e($formatAllocation($item['allocation'])) ?></td></tr>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </tbody>
                    </table></div>
                <?php endif; ?>
                <?php if (!empty($quote['shops'])): ?>
                    <div class="shop-costs">
                        <?php $mixedQuote = $quote['channel'] === 'mixed'; ?>
                        <h3><?= $mixedQuote ? '按店铺和履约方式拆分' : '按店铺拆分' ?></h3>
                        <?php foreach ($quote['shops'] as $group => $shopQuote):
                            $shopId = $shopQuote['shop_id'] ?? $group;
                            $groupGoods = $groupDiscount = 0;
                            if ($mixedQuote) {
                                foreach ($quote['items'] as $quotedItem) {
                                    if ($quotedItem['fulfillment_group'] === $group) {
                                        $groupGoods += $quotedItem['unit_price'] * $quotedItem['quantity'];
                                        $groupDiscount += $quotedItem['discount'];
                                    }
                                }
                            } ?>
                            <div class="shop-cost">
                                <strong><?= e($linesByShop[$shopId][0]['shop_name'] ?? "店铺 #$shopId") ?>
                                    <?= $mixedQuote ? ($shopQuote['channel'] === 'web' ? ' · 配送' : ' · 自提') : '' ?></strong>
                                <span><?= cash($shopQuote['total']) ?></span>
                                <small><?php if ($mixedQuote): ?>商品 <?= cash($groupGoods) ?> · 优惠 <?= cash($groupDiscount) ?> · <?php endif; ?>含运费 <?= cash($shopQuote['shipping']) ?></small>
                                <?php if ($mixedQuote && $shopQuote['channel'] === 'store'): ?>
                                    <small><?= e($shopQuote['pickup']['name']) ?> · <?= e($shopQuote['pickup']['address']) ?></small>
                                    <?php if (isset($shopQuote['pickup']['opening_hours'])): ?>
                                        <small>营业时间 <?= e($shopQuote['pickup']['opening_hours']) ?></small>
                                    <?php endif; ?>
                                <?php elseif ($mixedQuote): ?>
                                    <small>配送地址 <?= e($quote['destination']) ?></small>
                                <?php endif; ?>
                                <?php if (isset($shopQuote['delivery_commitment'])):
                                    $commitment = $shopQuote['delivery_commitment'];
                                    require __DIR__ . '/delivery_commitment.php';
                                endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <dl class="totals">
                    <dt>商品标价小计</dt><dd><?= cash($quote['subtotal'] + ($quote['member_savings'] ?? 0) + ($quote['venue_savings'] ?? 0)) ?></dd>
                    <?php if ($quote['venue_savings'] ?? 0): ?><dt>会场活动价优惠</dt><dd><?= cash(-$quote['venue_savings']) ?></dd><?php endif; ?>
                    <?php if ($quote['member_savings'] ?? 0): ?><dt>会员价优惠</dt><dd><?= cash(-$quote['member_savings']) ?></dd><?php endif; ?>
                    <?php if ($quote['discount']): ?><dt><?= e($quote['promotion']['name'] ?? '跨店优惠') ?></dt><dd><?= cash(-$quote['discount']) ?></dd><?php endif; ?>
                    <?php if (!empty($quote['loyalty']['spent'])): ?><dt>积分抵扣</dt><dd><?= cash(-$quote['loyalty']['spent']) ?></dd><?php endif; ?>
                    <dt>运费</dt><dd><?= cash($quote['shipping']) ?></dd>
                    <?php if (isset($quote['shops']) && $quote['channel'] === 'web'): ?>
                        <dt>发货仓数</dt><dd><?= e(array_sum(array_map(static fn(array $shop): int => count($shop['warehouses'] ?? []), $quote['shops']))) ?></dd>
                    <?php endif; ?>
                    <dt class="checkout-total">应付金额</dt><dd class="checkout-total"><strong><?= cash($quote['total']) ?></strong></dd>
                </dl>
                <?php require __DIR__ . '/checkout_allocations.php'; ?>
                <?php if (!empty($quote['loyalty']['earned'])): ?><p class="muted">支付后预计赠 <?= e($quote['loyalty']['earned']) ?> 积分。</p><?php endif; ?>
                <?php if ($quote['channel'] === 'store'): ?>
                    <ul class="muted">
                        <?php foreach ($quote['shops'] as $totals): ?>
                            <li><?= e($totals['pickup']['name']) ?> · <?= e($totals['pickup']['address']) ?>
                                <?php if (isset($totals['pickup']['opening_hours'])): ?>
                                    · 营业时间 <?= e($totals['pickup']['opening_hours']) ?>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <?php foreach ($quote['items'] as $item): ?>
                    <?php if (isset($item['preorder'])): ?>
                        <section class="inventory" aria-label="预售 <?= e($item['preorder']['code']) ?> 核对">
                            <strong><?= e($item['name']) ?> · 预售 <?= e($item['preorder']['code']) ?></strong>
                            <p class="muted">预计 <?= e($item['preorder']['expected_on']) ?> 到货 · 完成下单后预占额度</p>
                            <?php $preorderStock = '待到货 · 本单申请 ' . $item['quantity'] . ' 件'; require __DIR__ . '/preorder_terms.php'; ?>
                        </section>
                    <?php endif; ?>
                <?php endforeach; ?>
                <?php form('place'); echo field('token', $quote['token']); ?>
                <button><?= isset($quote['previous']) ? '确认新报价并下单' : '确认订单' ?></button></form>
            <?php endif; ?>
            <?php endif; ?>
        </section>
    </div>
    <div class="cart-dock">
        <span>已选 <?= e($selectedUnits) ?> 件<?php if (!empty($quote)): ?> · <strong><?= cash($quote['total']) ?></strong><?php endif; ?></span>
        <a class="button" href="#checkout">查看结算</a>
    </div>
<?php endif; ?>
