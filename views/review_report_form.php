<details class="review-report">
    <summary><?= $photo === null ? '举报评价' : '举报这张图片' ?></summary>
    <?php form('review_report');
    echo field('product', $catalogProduct['id']), field('review', $review['id']), field('image', $photo['id'] ?? ''); ?>
    <label>举报原因<textarea name="reason" maxlength="400" required></textarea></label>
    <button class="secondary">提交举报</button>
    </form>
</details>
