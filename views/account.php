<div class="heading"><h1>账号</h1></div>
<?php if ($user): ?>
    <?php $roles = ['buyer' => '买家', 'merchant' => '商家', 'admin' => '平台运营', 'finance' => '财务', 'payout' => '出纳']; ?>
    <section class="panel"><h2><?= e($user['email']) ?></h2><p><?= e($roles[$role]) ?></p>
        <?php form('logout'); ?><button class="secondary">退出登录</button></form>
    </section>
    <?php if ($role === 'buyer'): ?>
        <p><a href="/?page=review_notices">评价处置与申诉通知</a></p>
        <?php require __DIR__ . '/account_delivery.php'; ?>
        <?php require __DIR__ . '/favorites.php'; ?>
        <section class="panel" id="wishes"><h2>到货订阅</h2>
            <?php $wishes = $app->buyerWishes((int) $user['id']); if (!$wishes): ?><p>还没有到货订阅。</p><?php endif; ?>
            <?php foreach ($wishes as $wish): ?>
            <article><h3><?= e($wish['name']) ?> · <?= e($wish['sku']) ?></h3>
                <p><?= e($wish['location_name']) ?> · <?= $wish['notify_enabled'] ? '到货提醒已开启' : '到货提醒已关闭' ?></p>
                <?php if ($wish['last_notice']): ?><p>最近到货 <?= e($wish['last_notice']) ?> UTC · 共 <?= e($wish['notice_count']) ?> 次</p><?php endif; ?>
                <?php if ($wish['listed']): ?><a href="/?page=product&amp;product=<?= e($wish['product_id']) ?>">查看当前价格和库存</a><?php else: ?><p>该规格或渠道暂不可购买</p><?php endif; ?>
                <?php if ($wish['notify_enabled']): form('wish_unsubscribe'); echo field('wish', $wish['id']); ?><button class="secondary">关闭提醒</button></form><?php endif; ?>
                <?php form('wish_remove'); echo field('wish', $wish['id']); ?><button class="secondary">移除订阅</button></form>
            </article>
            <?php endforeach; ?>
        </section>
        <?php
        $points = $app->loyaltyAccount((int) $user['id']);
        $pointsHistory = $app->loyaltyHistory((int) $user['id']);
        ?>
        <?php if ($app->loyaltyPolicy() || $pointsHistory): ?>
            <section class="panel" id="points">
                <h2>会员积分</h2>
                <p>可用积分 <strong><?= e($points['available']) ?></strong> · 待付款预占 <?= e($points['held']) ?></p>
                <?php if ($points['balance'] < 0): ?>
                    <p>退货扣回后余额 <?= e($points['balance']) ?>，后续获得的积分先抵扣这笔欠额。</p>
                <?php endif; ?>
                <?php if ($pointsHistory): ?>
                    <div class="table-wrap"><table>
                        <thead><tr><th>来源</th><th>类型</th><th>余额变动</th><th>预占变动</th><th>时间 UTC</th></tr></thead>
                        <tbody><?php foreach ($pointsHistory as $entry): ?>
                            <tr><td>订单 #<?= e($entry['order_id']) ?><?= $entry['refund_id'] ? ' · 售后 #' . e($entry['refund_id']) : '' ?></td>
                                <td><?= e(Commerce::POINT_EVENTS[$entry['kind']]) ?></td>
                                <td><?= e($entry['balance_delta']) ?></td><td><?= e($entry['held_delta']) ?></td>
                                <td><?= e($entry['created_at']) ?></td></tr>
                        <?php endforeach; ?></tbody>
                    </table></div>
                <?php endif; ?>
            </section>
        <?php endif; ?>
        <section class="panel" id="coupons">
            <h2>会员与优惠券</h2>
            <p>会员等级 · <?= $user['member_level'] === 'plus' ? '优享会员' : '普通会员' ?></p>
            <?php
            $coupons = $app->buyerCoupons((int) $user['id']);
            $states = ['available' => '可用', 'held' => '订单待付款', 'used' => '已使用', 'unavailable' => '活动不可用'];
            ?>
            <?php if (!$coupons): ?><p class="muted">暂无优惠券。</p><?php endif; ?>
            <?php foreach ($coupons as $coupon): ?>
                <article class="coupon-card" aria-label="<?= e($coupon['name']) ?>">
                    <h3><?= e($coupon['name']) ?></h3>
                    <p><?= e($coupon['status'] === 'unavailable' && $coupon['unavailable_reason'] === 'expired' ? '已过期' : $states[$coupon['status']]) ?></p>
                    <?php require __DIR__ . '/coupon_terms.php'; ?>
                    <?php if ($coupon['refund_coupon']): ?><p class="muted">全单退完返还未过期券</p><?php endif; ?>
                </article>
            <?php endforeach; ?>
            <a href="/">查看商城活动</a>
        </section>
    <?php endif; ?>
<?php else: ?>
    <div class="two">
        <section class="panel">
            <h2>登录</h2>
            <?php form('login'); ?>
            <label>邮箱<input type="email" name="email" autocomplete="username" maxlength="190" required></label>
            <label>密码<input type="password" name="password" autocomplete="current-password" maxlength="72" required></label>
            <button>登录</button></form>
        </section>
        <section class="panel">
            <h2>注册</h2>
            <?php form('register'); ?>
            <label>邮箱<input type="email" name="email" autocomplete="email" maxlength="190" required></label>
            <label>密码<input type="password" name="password" minlength="12" maxlength="72" autocomplete="new-password" required></label>
            <label>店铺名称 <span class="muted">填写即申请商家入驻</span><input name="shop" maxlength="33" autocomplete="organization"></label>
            <button>创建账号</button></form>
        </section>
    </div>
<?php endif; ?>
