<?php
$deliveryRegions = $app->deliveryRegions();
$addresses = $app->buyerAddresses($id);
$requireAddressFields = true;
?>
<section class="panel" id="addresses">
    <h2>收货地址簿</h2>
    <?php foreach ($addresses as $address): ?>
        <article>
            <p><?= e($address['recipient']) ?> · <?= e(maskedDeliveryPhone($address['phone'])) ?> ·
                <?= e($address['region_name'] . ' ' . $address['detail']) ?>
                <?= $address['is_default'] ? ' · 默认地址' : '' ?>
                <?= $address['enabled'] ? '' : ' · 地区已停用' ?></p>
            <details>
                <summary>编辑地址</summary>
                <?php form('address_save'); echo field('address', $address['id']); $addressFields = $address;
                require __DIR__ . '/delivery_fields.php'; ?>
                <?php if (!$address['is_default']): ?><label><input type="checkbox" name="make_default" value="1">设为默认地址</label><?php endif; ?>
                <button>保存修改</button></form>
                <?php form('address_delete'); echo field('address', $address['id']); ?>
                <button class="secondary">删除地址</button></form>
            </details>
        </article>
    <?php endforeach; ?>
    <details<?= $addresses ? '' : ' open' ?>>
        <summary>新增收货地址</summary>
        <?php form('address_save'); $addressFields = []; require __DIR__ . '/delivery_fields.php'; ?>
        <label><input type="checkbox" name="make_default" value="1">设为默认地址</label>
        <button>保存新地址</button></form>
    </details>
</section>
