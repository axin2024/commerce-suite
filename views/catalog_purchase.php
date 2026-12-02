<?php if ($role === 'buyer' && $user['member_level'] === 'plus' && $p['member_price'] !== null): ?>
    <p class="member-price">会员价 <strong><?= cash($p['member_price']) ?></strong></p>
<?php endif; ?>
<?php if (in_array($role, ['guest', 'buyer'], true) && $available > 0): ?>
    <?php $cartProduct = (int) $p['id'];
    $cartPreference = 'auto';
    $chosenFulfillment = $productFulfillment ?? 'auto';
    if ($chosenFulfillment !== 'auto') {
        $cartPreference = $chosenFulfillment === 'web' ? 'web' : 'store';
    } elseif ($page === 'product' && !isset($cart[$cartProduct])) {
        foreach (['web' => 'delivery', 'store' => 'pickup'] as $mode => $flag) {
            if ($p[$flag] && isset($cart[Commerce::cartLineKey($cartProduct, $mode)])) {
                $cartPreference = $mode;
                break;
            }
        }
    }
    $cartKey = Commerce::cartLineKey($cartProduct, $cartPreference); ?>
    <?php form('cart'); echo field('product', $p['id']); ?>
    <?php if ($page === 'product'):
        echo field('fulfillment', $chosenFulfillment);
        if ($chosenFulfillment === 'auto') { $cartSku = $p; require __DIR__ . '/cart_preference.php'; }
        else { echo field('preference', $cartPreference); }
    endif; ?>
    <div class="inline catalog-purchase">
        <input type="number" name="quantity" min="1" max="<?= min(99, $available) ?>"
               value="<?= min(99, $available, (int) ($cart[$cartKey] ?? 1)) ?>" aria-label="<?= e($p['name']) ?>的购买数量" required>
        <button><?= isset($cart[$cartKey]) ? '更新购物车' : '加入购物车' ?></button>
        <?php if ($page === 'product'): ?>
            <button class="secondary" name="direct" value="1">立即购买</button>
        <?php endif; ?>
    </div>
    </form>
<?php endif; ?>
<?php foreach ($batches as $batch): ?>
    <div class="inventory">
        <strong>预售 <?= e($batch['code']) ?></strong>
        <p class="muted">预计 <?= e($batch['expected_on']) ?> 到货</p>
        <?php $preorderStock = '待到货 · 预售剩余 ' . $batch['available'] . ' 件'; require __DIR__ . '/preorder_terms.php'; ?>
        <?php if ($batch['pickup_name'] && $channelFilter !== 'web'): ?>
            <p class="muted">可在<?= e($batch['pickup_name']) ?>自提</p>
        <?php endif; ?>
        <?php if ($role === 'buyer'):
            form('cart'); echo field('product', $p['id']), field('preorder_batch', $batch['id']); ?>
            <div class="inline">
                <input type="number" name="quantity" min="1" max="<?= min(99, $batch['available']) ?>" value="1"
                       aria-label="预售购买数量" required>
                <button class="secondary">选购此批次</button>
            </div></form>
        <?php elseif ($role === 'guest'): ?>
            <a class="button secondary" href="/?page=account">登录后预订</a>
        <?php endif; ?>
    </div>
<?php endforeach; ?>
