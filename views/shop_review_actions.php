<?php if ($shop['status'] === 'pending'):
    form('review'); echo field('shop', $shop['id']); ?>
    <?php if ($page === 'shop_review'): ?><?= field('return_to_review', 1) ?><?php endif; ?>
    <div class="inline">
        <?php if ($shop['payee_name'] && $shop['agreement_version']): ?><button name="decision" value="approve">通过</button><?php endif; ?>
        <button class="secondary" name="decision" value="reject">拒绝</button>
    </div></form>
<?php endif; ?>
<?php if (in_array($shop['status'], ['active', 'suspended'], true) && $shop['legacy_payee_request']): ?>
    <details><summary>复核补录的收款主体</summary>
        <p><?= e($shop['legacy_payee_request']) ?></p>
        <?php form('review_legacy_payee'); echo field('shop', $shop['id']), field('payee', $shop['legacy_payee_request']); ?>
        <?php if ($page === 'shop_review'): ?><?= field('return_to_review', 1) ?><?php endif; ?>
        <button name="decision" value="approve">确认主体</button>
        <button class="secondary" name="decision" value="reject">退回</button></form>
    </details>
<?php endif; ?>
