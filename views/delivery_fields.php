<label>收件人姓名<input name="recipient" maxlength="40" autocomplete="shipping name"
    value="<?= e($addressFields['recipient'] ?? '') ?>"<?= $requireAddressFields ? ' required' : '' ?>
    <?= ($invalidAddressField ?? null) === 'recipient' ? ' aria-invalid="true" autofocus' : '' ?>></label>
<label>配送联系电话<input type="tel" name="phone" maxlength="24" autocomplete="shipping tel"
    value="<?= e($addressFields['phone'] ?? '') ?>"<?= $requireAddressFields ? ' required' : '' ?>
    <?= ($invalidAddressField ?? null) === 'phone' ? ' aria-invalid="true" autofocus' : '' ?>></label>
<label>收件地区<select name="region_code" autocomplete="shipping address-level1"<?= $requireAddressFields ? ' required' : '' ?>
    <?= ($invalidAddressField ?? null) === 'region_code' ? ' aria-invalid="true" autofocus' : '' ?>>
    <option value="">请选择地区</option>
    <?php foreach ($deliveryRegions as $region): ?>
        <option value="<?= e($region['code']) ?>"<?= ($addressFields['region_code'] ?? null) === $region['code'] ? ' selected' : '' ?>>
            <?= e($region['name']) ?></option>
    <?php endforeach; ?>
</select></label>
<label>配送详细地址<input name="destination" maxlength="75" autocomplete="shipping street-address"
    value="<?= e($addressFields['detail'] ?? '') ?>"<?= $requireAddressFields ? ' required' : '' ?>
    <?= ($invalidAddressField ?? null) === 'detail' ? ' aria-invalid="true" autofocus' : '' ?>></label>
