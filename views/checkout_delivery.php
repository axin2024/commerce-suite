<?php
$addresses = array_filter($app->buyerAddresses($id), static fn(array $address): bool => (bool) $address['enabled']);
$lastAddress = $addressQuote['shipping_address'] ?? null;
$selectedAddress = $lastAddress ? $lastAddress['address_id'] : ($addresses ? reset($addresses)['id'] : null);
if ($lastAddress && $selectedAddress !== null && !in_array($selectedAddress, array_column($addresses, 'id'), true)) {
    $selectedAddress = null;
}
$deliveryRegions = $app->deliveryRegions();
$addressFields = $selectedAddress === null ? ($lastAddress ?? []) : [];
$invalidAddressField = $checkoutRetry['field'] ?? null;
if ($checkoutRetry['input'] ?? []) {
    $requested = $checkoutRetry['input']['id'] ?? $selectedAddress;
    $selectedAddress = $invalidAddressField === null && in_array($requested, array_column($addresses, 'id'), true) ? $requested : null;
    $addressFields = $selectedAddress === null ? $checkoutRetry['input'] : [];
}
$requireAddressFields = false;
?>
<label>配送地址<select name="address">
    <?php foreach ($addresses as $address): ?>
        <option value="<?= e($address['id']) ?>"<?= $selectedAddress === $address['id'] ? ' selected' : '' ?>>
            <?= $address['is_default'] ? '默认 · ' : '' ?><?= e($address['recipient']) ?> · <?= e($address['region_name'] . ' ' . $address['detail']) ?>
        </option>
    <?php endforeach; ?>
    <option value="0"<?= $selectedAddress === null ? ' selected' : '' ?>>填写临时配送地址</option>
</select></label>
<details<?= $selectedAddress === null ? ' open' : '' ?>>
    <summary>临时配送地址</summary>
    <p class="muted">选择“填写临时配送地址”时填写以下信息。纯自提订单可跳过。</p>
    <?php require __DIR__ . '/delivery_fields.php'; ?>
</details>
<a href="/?page=account#addresses">管理地址簿</a>
