<dl class="shop-application">
    <dt>收款主体</dt>
    <dd><?= e($shop['payee_name'] ?? ($shop['legacy_payee_request'] ? '待平台核验 · ' . $shop['legacy_payee_request'] : '缺少主体名称')) ?></dd>
    <dt>结算协议</dt>
    <dd><?= e($shop['agreement_version'] ?? ($shop['legacy_payee_request'] ? '待平台核验' : '待确认协议')) ?></dd>
</dl>
