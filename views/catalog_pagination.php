<?php if ($catalogPage['previous'] || $catalogPage['next']): ?>
    <nav class="category-nav" aria-label="商品分页">
        <?php if ($catalogPage['previous']): ?><a rel="prev" href="<?= e($paginationUrl($catalogPage['previous'])) ?>">上一页</a><?php endif; ?>
        <?php if ($catalogPage['next']): ?><a rel="next" href="<?= e($paginationUrl($catalogPage['next'])) ?>">下一页</a><?php endif; ?>
    </nav>
<?php endif; ?>
