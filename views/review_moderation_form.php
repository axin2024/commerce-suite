<?php
$target = $photo['id'] ?? null;
$state = $photo['state'] ?? $case['state'];
$hasReport = in_array($target ?? 0, $openTargets, true);
form('review_moderate');
echo field('review', $case['id']), field('image', $target ?? ''), field('version', $case['content_version']);
?>
<label>处置结果
    <select name="state" required>
        <option value="">请选择</option>
        <?php if ($state === 'pending'): ?><option value="public">审核通过并公开</option><?php endif; ?>
        <?php if ($state === 'hidden'): ?><option value="public">恢复公开</option><?php endif; ?>
        <?php if ($state === 'public' && $hasReport): ?><option value="public">维持公开并结案</option><?php endif; ?>
        <?php if ($state !== 'hidden'): ?><option value="hidden">隐藏<?= $target === null ? '整条评价' : '这张图片' ?></option><?php endif; ?>
        <?php if ($state === 'hidden' && $hasReport): ?><option value="hidden">维持隐藏并结案</option><?php endif; ?>
    </select>
</label>
<label>处置原因<textarea name="reason" maxlength="400" required></textarea></label>
<button class="secondary">记录处置</button>
</form>
