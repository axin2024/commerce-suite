<?php
$deliveryMethodShown = $p['delivery'] && !str_starts_with($productFulfillment, 'store:');
$pickupChoices = [];
if ($p['pickup'] && $productFulfillment !== 'web') {
    foreach ($locations as $location) {
        $method = 'store:' . $location['id'];
        if (($productFulfillment === 'auto' || $productFulfillment === $method)
            && Commerce::catalogPurchaseStock($p, $pickupStock[$p['id']] ?? [], $method) > 0) {
            $pickupChoices[] = $location;
        }
    }
}
if ($deliveryMethodShown || $pickupChoices): ?>
    <section aria-labelledby="delivery-estimate">
        <h2 id="delivery-estimate">配送与服务</h2>
        <?php if ($deliveryMethodShown):
            $batchOptions = array_column($batches, 'code', 'id');
            $requestedBatch = $_GET['delivery_batch'] ?? '';
            $previewBatch = is_string($requestedBatch) && isset($batchOptions[$requestedBatch]) ? (int) $requestedBatch : null;
            ?>
            <form method="get" action="/#delivery-estimate" class="inline">
                <?= field('page', 'product'), field('product', $p['id']), field('fulfillment', $productFulfillment) ?>
                <label>送至<select name="region" required>
                    <option value="">选择省级配送地区</option>
                    <?php foreach ($regions as $code => $name): ?>
                        <option value="<?= e($code) ?>"<?= (string) $code === $productRegion ? ' selected' : '' ?>><?= e($name) ?></option>
                    <?php endforeach; ?>
                </select></label>
                <?php if ($batchOptions): ?>
                    <label>配送库存<select name="delivery_batch">
                        <option value="">现货</option>
                        <?php foreach ($batchOptions as $batchId => $batchCode): ?>
                            <option value="<?= e($batchId) ?>"<?= (int) $batchId === $previewBatch ? ' selected' : '' ?>>预售 <?= e($batchCode) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                <?php endif; ?>
                <button class="secondary">试算配送</button>
            </form>
            <?php if ($productRegion === ''): ?>
                <p class="muted">请选择地区查看运费与预计发货时间。</p>
            <?php else:
                try {
                    $estimate = $app->estimateProductDelivery((int) $p['id'], $productRegion, $previewBatch);
                } catch (RuleViolation $error) {
                    $estimate = null;
                }
                ?>
                <?php if ($estimate === null): ?>
                    <p role="status"><?= e($error->getMessage()) ?></p>
                <?php else: ?>
                    <p role="status"><?= e($estimate['region_name']) ?>可配送 · 运费 <?= cash($estimate['shipping']) ?></p>
                    <?php $commitment = $estimate['delivery_commitment']; $publicDeliveryEstimate = true;
                    require __DIR__ . '/delivery_commitment.php'; unset($publicDeliveryEstimate); ?>
                <?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>
        <?php foreach ($pickupChoices as $pickupChoice): ?>
            <p>可到 <?= e($pickupChoice['name']) ?> 自提 · 免运费
                <?php if (!empty($pickupChoice['opening_hours'])): ?> · <?= e($pickupChoice['opening_hours']) ?><?php endif; ?></p>
        <?php endforeach; ?>
        <?php if ($pickupChoices && empty($commitment['service'])):
            $pickupService = $app->estimateProductPickupService((int) $p['shop_id']);
            if ($pickupService !== null) {
                $commitment = ['service' => $pickupService];
                require __DIR__ . '/delivery_commitment.php';
            }
        endif; ?>
    </section>
<?php endif; ?>
