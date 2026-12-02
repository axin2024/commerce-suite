<?php
$buyerId = (int) $user['id'];
$favoriteGroups = $app->favoriteGroups($buyerId);
$favoritesByGroup = [];
foreach ($app->buyerFavorites($buyerId) as $favorite) {
    $favoritesByGroup[$favorite['group_id'] ?? 0][] = $favorite;
}
?>
<section class="panel" id="favorites" aria-labelledby="favorites-heading">
    <h2 id="favorites-heading">收藏夹</h2>
    <?php form('favorite_group_create'); ?>
        <label>分组名称<input name="name" maxlength="60" required></label>
        <button class="secondary">新建分组</button>
    </form>
    <?php if (!$favoritesByGroup): ?><p>还没有收藏的商品。</p><?php endif; ?>
    <?php foreach ([['id' => 0, 'name' => '未分组'], ...$favoriteGroups] as $group): ?>
        <?php if ($group['id'] === 0 && empty($favoritesByGroup[0])) { continue; } ?>
        <section aria-labelledby="favorite-group-<?= e($group['id']) ?>">
            <h3 id="favorite-group-<?= e($group['id']) ?>"><?= e($group['name']) ?></h3>
            <?php if (empty($favoritesByGroup[$group['id']])): ?><p>分组暂无商品。</p><?php endif; ?>
            <?php foreach ($favoritesByGroup[$group['id']] ?? [] as $favorite): ?>
                <article>
                    <h4><?php if ($favorite['listed']): ?>
                        <a href="/?page=product&amp;product=<?= e($favorite['product_id']) ?>"><?= e($favorite['name']) ?></a>
                    <?php else: ?><?= e($favorite['name']) ?> <span class="muted">暂不可购买</span><?php endif; ?></h4>
                    <p><?= e(implode(' · ', array_filter([$favorite['color'], $favorite['size'], $favorite['sku']]))) ?></p>
                    <?php form('favorite_move'); echo field('favorite', $favorite['id']); ?>
                        <label>移动分组<select name="group">
                            <option value="">未分组</option>
                            <?php foreach ($favoriteGroups as $groupOption): ?>
                                <option value="<?= e($groupOption['id']) ?>"<?= $favorite['group_id'] === $groupOption['id'] ? ' selected' : '' ?>><?= e($groupOption['name']) ?></option>
                            <?php endforeach; ?>
                        </select></label>
                        <button class="secondary">移动</button>
                    </form>
                    <?php form('favorite_remove'); echo field('favorite', $favorite['id']); ?>
                        <button class="secondary">移除收藏</button>
                    </form>
                </article>
            <?php endforeach; ?>
        </section>
    <?php endforeach; ?>
</section>
