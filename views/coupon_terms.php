<dl class="coupon-terms">
    <dt>适用范围</dt><dd><?= e($coupon['category_name'] ?? '全品类') ?>，至少两家参与店铺</dd>
    <dt>使用门槛</dt><dd><?= e(promotionTerms($coupon)) ?><?= $coupon['stack_member_price'] ? ' · 可叠加会员价' : ' · 按商品标价' ?></dd>
    <dt>到期</dt><dd><?= $coupon['ends_at'] ? e($coupon['ends_at']) . ' UTC' : '无固定到期日' ?></dd>
</dl>
