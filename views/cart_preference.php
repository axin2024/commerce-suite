<?php
$preferenceChoices = ['auto' => '结算时选择'];
foreach (['web' => '快递配送', 'store' => '门店自提'] as $value => $label) {
    if ($cartSku[$value === 'web' ? 'delivery' : 'pickup']) {
        $preferenceChoices[$value] = $label;
    } elseif ($cartPreference === $value) {
        $preferenceChoices[$value] = "$label（当前不可用）";
    }
}
?>
<label>履约偏好<select name="preference">
    <?php foreach ($preferenceChoices as $value => $label): ?>
        <option value="<?= e($value) ?>"<?= $cartPreference === $value ? ' selected' : '' ?>><?= e($label) ?></option>
    <?php endforeach; ?>
</select></label>
