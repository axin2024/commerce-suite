<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
ini_set('session.use_strict_mode', '1');
session_name('commerce_suite');
session_set_cookie_params([
    'httponly' => true, 'samesite' => 'Lax',
    'secure' => getenv('COMMERCE_SECURE_COOKIES') === '1' || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
]);
session_start();
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));

function input(string $key, string $default = ''): string
{
    $value = $_POST[$key] ?? $default;
    if (!is_string($value) || !preg_match('//u', $value)) {
        throw new RuleViolation('提交的表单格式无效。');
    }
    return $value;
}

function number(string $key, int $min = 1, int $max = PHP_INT_MAX): int
{
    $value = filter_var(input($key), FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
    if ($value === false) {
        throw new RuleViolation('请检查填写的数字。');
    }
    return $value;
}

function deliveryFields(): array
{
    return ['recipient' => input('recipient'), 'phone' => input('phone'), 'region_code' => input('region_code'), 'detail' => input('destination')];
}

function checkoutDelivery(string $channel): ?array
{
    if ($channel === 'store') {
        return null;
    }
    $address = input('address');
    return ['id' => $address === '' ? null : number('address', 0)] + deliveryFields();
}

function maskedDeliveryPhone(string $phone): string
{
    return substr($phone, 0, 2) . str_repeat('*', strlen($phone) - 5) . substr($phone, -3);
}

function storefrontIds(mixed $raw, int $limit): array
{
    if (!is_array($raw) || count($raw) > $limit) {
        throw new RuleViolation('提交的素材或分组选择无效。');
    }
    $ids = [];
    foreach ($raw as $value) {
        if ($value === '') {
            continue;
        }
        $number = is_string($value) ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
        if ($number === false) {
            throw new RuleViolation('提交的素材或商品编号无效。');
        }
        $ids[] = $number;
    }
    return $ids;
}

function storefrontFormSections(): array
{
    $values = $_POST['sections'] ?? [];
    if (!is_array($values) || count($values) > 5) {
        throw new RuleViolation('最多配置五个店内分组。');
    }
    $sections = [];
    foreach ($values as $row) {
        if (!is_array($row) || !is_string($row['name'] ?? null)) {
            throw new RuleViolation('店内分组格式无效。');
        }
        $sections[] = ['name' => $row['name'], 'products' => storefrontIds($row['products'] ?? [], 12)];
    }
    return $sections;
}

function catalogReviewFields(): array
{
    $fields = $_POST['review_fields'] ?? [];
    if (!is_array($fields)) {
        throw new RuleViolation('提交的字段审核意见格式无效。');
    }
    return $fields;
}

function productDetailForm(): ?array
{
    if (!isset($_POST['detail_editor'])) {
        return null;
    }
    $rows = $_POST['detail_blocks'] ?? [];
    if (!is_array($rows) || count($rows) > Commerce::PRODUCT_DETAIL_BLOCKS) {
        throw new RuleViolation('商品图文详情最多 8 个内容块。');
    }
    $blocks = [];
    foreach ($rows as $row) {
        if (!is_array($row) || !is_string($row['alt'] ?? null)
            || !is_string($row['description'] ?? null) || !is_string($row['media_id'] ?? null)) {
            throw new RuleViolation('图文详情表单无效。');
        }
        $media = storefrontIds([$row['media_id']], 1)[0] ?? null;
        $blocks[] = ['media_id' => $media, 'alt' => $row['alt'], 'description' => $row['description']];
    }
    return $blocks;
}

function procurementAllocationAmounts(): array
{
    $lines = $_POST['lines'] ?? [];
    $amounts = $_POST['amounts'] ?? [];
    if (!is_array($lines) || !is_array($amounts) || count($lines)>100) {
        throw new RuleViolation('请选择 1 至 100 笔应收。');
    }
    $selected = [];
    foreach ($lines as $value) {
        $line = is_string($value) ? filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) : false;
        $input = $line===false ? null : ($amounts[$line] ?? null);
        $amount = is_string($input) ? filter_var($input,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) : false;
        if ($amount===false || isset($selected[$line])) {
            throw new RuleViolation('请核对勾选的应收行及其分配金额。');
        }
        $selected[$line] = $amount;
    }
    return $selected;
}

function billUpload(): string
{
    $file = $_FILES['bill'] ?? null;
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
        || !is_string($file['tmp_name'] ?? null) || $file['size'] > Commerce::CHANNEL_BILL_MAX_BYTES
        || !is_uploaded_file($file['tmp_name'])) {
        throw new RuleViolation('请上传 256 KiB 以内的 CSV 账单。');
    }
    $csv = file_get_contents($file['tmp_name'], length: Commerce::CHANNEL_BILL_MAX_BYTES + 1);
    if ($csv === false) {
        throw new RuleViolation('无法读取上传的账单。');
    }
    return $csv;
}

function cents(string $key = 'price'): int
{
    if (!preg_match('/^(\d{1,9})(?:\.(\d{1,2}))?$/D', trim(input($key)), $matches)) {
        throw new RuleViolation('金额最多保留两位小数。');
    }
    return (int) $matches[1] * 100 + (int) str_pad($matches[2] ?? '', 2, '0');
}

function freightDeliverySettings(): ?array
{
    if (input('delivery_settings') !== '1') {
        return null;
    }
    $slots = $_POST['region_rules'] ?? [];
    if (!is_array($slots) || count($slots) > Commerce::MAX_REGIONAL_FREIGHT_RULES) {
        throw new RuleViolation('请检查区域运费规则。');
    }
    $rules = [];
    foreach ($slots as $slot) {
        if (!is_string($slot) || !preg_match('/^[0-9]{1,6}$/D', $slot)) {
            throw new RuleViolation('请检查区域运费规则。');
        }
        $region = input("region_$slot");
        if ($region === '') {
            continue;
        }
        $kind = input("kind_$slot");
        $rules[] = [
            'region_code' => $region, 'kind' => $kind,
            'warehouse_id' => input("warehouse_$slot") === '' ? null : number("warehouse_$slot"),
            'priority' => number("priority_$slot", 0, 1000),
            'base_fee' => $kind === 'rate' ? cents("fee_$slot") : null,
            'free_threshold' => $kind === 'rate' && input("threshold_$slot") !== '' ? cents("threshold_$slot") : null,
        ];
    }
    $service = null;
    if (input('dispatch_min') !== '' || input('dispatch_max') !== '' || trim(input('returns')) !== '') {
        $service = ['dispatch_min_days' => number('dispatch_min', 0, 90),
            'dispatch_max_days' => number('dispatch_max', 0, 90), 'returns' => input('returns')];
    }
    return ['regions' => $rules, 'service' => $service];
}

function procurementFormQuantities(): array
{
    $quantities = filter_var($_POST['qty'] ?? null,FILTER_VALIDATE_INT,FILTER_REQUIRE_ARRAY);
    if (!is_array($quantities) || count($quantities)>100) {
        throw new RuleViolation('请逐行填写数量。');
    }
    $items = [];
    foreach ($quantities as $line=>$qty) {
        if (!is_int($line) || $line<1 || $qty===false || $qty<0) {
            throw new RuleViolation('采购行和数量必须为整数。');
        }
        if ($qty>0) {
            $items[] = ['line'=>$line,'qty'=>$qty];
        }
    }
    return $items;
}

function redirect(string $page, array $params = [], string $fragment = ''): never
{
    header('Location: /?' . http_build_query(['page' => $page] + $params) . ($fragment === '' ? '' : '#' . rawurlencode($fragment)), true, 303);
    exit;
}

function loginAs(Commerce $app, array $user): void
{
    $cart = $_SESSION['cart'] ?? [];
    $cartToken = $_SESSION['cart_import_token'] ?? null;
    $cartSelections = $_SESSION['cart_selections'] ?? [];
    $direct = $_SESSION['direct_intent'] ?? null;
    $visitor = $_SESSION['venue_visitor'] ?? null;
    session_regenerate_id(true);
    $_SESSION = ['user' => (int) $user['id'], 'csrf' => bin2hex(random_bytes(32)),
        'access_version' => $user['access_version'] ?? null];
    if ($user['role'] === 'buyer' && $visitor !== null) {
        $app->claimVenueVisits($visitor,(int)$user['id']);
        $_SESSION['venue_visitor'] = $visitor;
    }
    if ($user['role'] === 'buyer' && $cart) {
        $_SESSION['cart'] = $cart;
        $_SESSION['cart_import_token'] = $cartToken ?? bin2hex(random_bytes(16));
        $_SESSION['cart_selections'] = $cartSelections;
    }
    if ($user['role'] === 'buyer' && $direct && $direct['expires'] > time()) {
        try {
            $draft = $app->startDirectCheckout((int) $user['id'], $direct['product'], $direct['quantity'], $direct['fulfillment'] ?? 'auto');
            redirect('direct_checkout', ['draft' => $draft]);
        } catch (RuleViolation $error) {
            $_SESSION['failure'] = $error->getMessage();
            redirect('product', ['product' => $direct['product'], 'fulfillment' => $direct['fulfillment'] ?? 'auto']);
        }
    }
}

function e(string|int|null $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function cash(string|int|null $cents): string
{
    $num = (int) $cents;
    $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', (string) abs(intdiv($num, 100)));
    return ($num < 0 ? '−' : '') . '¥' . $whole . '.' . str_pad((string) abs($num % 100), 2, '0', STR_PAD_LEFT);
}

function promotionTerms(array $campaign): string
{
    $terms = '满 ' . cash($campaign['threshold']);
    if ($campaign['discount_strategy'] === PromotionStrategies::FIXED) {
        return $terms . ' 减 ' . cash($campaign['discount']);
    }
    $terms .= ' · ' . $campaign['strategy_label'];
    if ($campaign['rate_bps'] !== null) {
        $rate = rtrim(rtrim(number_format((int) $campaign['rate_bps'] / 100, 2, '.', ''), '0'), '.');
        $terms .= ' ' . $rate . '%';
    }
    return $terms . ' · 最高减 ' . cash($campaign['discount']);
}

function field(string $name, string|int $value): string
{
    return '<input type="hidden" name="' . e($name) . '" value="' . e($value) . '">';
}

function form(string $action, bool $upload = false): void
{
    echo '<form method="post" action="/"', $upload ? ' enctype="multipart/form-data"' : '', '>',
        field('csrf', $_SESSION['csrf']), field('action', $action);
}

function uploadedPhotos(string $field): array
{
    $uploads = $_FILES[$field] ?? ['error' => []];
    if (!is_array($uploads['error']) || count($uploads['error']) > Commerce::REVIEW_MAX_IMAGES) {
        throw new RuleViolation('最多可上传三张图片。');
    }
    $images = [];
    foreach ($uploads['error'] as $index => $error) {
        if ($error === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $path = $uploads['tmp_name'][$index] ?? null;
        if ($error !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)
            || ($uploads['size'][$index] ?? PHP_INT_MAX) > Commerce::REVIEW_IMAGE_BYTES) {
            throw new RuleViolation('图片上传失败，每张图片须在 2 MiB 以内。');
        }
        $content = file_get_contents($path, length: Commerce::REVIEW_IMAGE_BYTES + 1);
        if ($content === false) {
            throw new RuleViolation('图片读取失败，请重新选择文件。');
        }
        $images[] = $content;
    }
    return $images;
}

function badge(string $status): string
{
    $labels = [
        'pending' => '待审核', 'active' => '已启用', 'rejected' => '已拒绝', 'suspended' => '暂停营业',
        'draft' => '草稿', 'archived' => '已归档', 'unpaid' => '待付款',
        'paid' => '已付款', 'ready' => '待履约', 'fulfilled' => '已履约', 'partial' => '部分发货', 'partially_received' => '部分收货',
        'shipped' => '待签收',
        'pickup_pending' => '待备货', 'pickup_prepared' => '待提货',
        'cancelled' => '已取消', 'approved' => '已退款',
        'return_authorized' => '待寄回', 'return_in_transit' => '待验收',
        'refund_pending' => '待渠道退款', 'refunded' => '已退款',
        'legacy' => '历史批次', 'review_pending' => '待复核', 'payable' => '待打款',
        'cleared' => '零额结清', 'transfer_paid' => '已登记打款',
    ];
    return '<span class="badge ' . e($status) . '">' . e($labels[$status] ?? $status) . '</span>';
}

try {
    $app = new Commerce(database());
    $id = (int) ($_SESSION['user'] ?? 0);
    $user = $id ? $app->profile($id) : null;
    if (($user['role'] ?? null) === 'merchant'
        && (!$user['enabled'] || $user['access_version'] !== ($_SESSION['access_version'] ?? null))) {
        session_regenerate_id(true);
        $message = $user['enabled'] ? '店铺授权已变更，请重新登录。' : '该店铺账号已停用。';
        $_SESSION = ['csrf' => bin2hex(random_bytes(32)), 'failure' => $message];
        redirect('account');
    }
    $role = $user['role'] ?? 'guest';
    $visitor = in_array($role,['guest','buyer'],true) ? ($_SESSION['venue_visitor'] ??= bin2hex(random_bytes(16))) : null;
    if (parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH)==='/procurement/awards') {
        require_once __DIR__ . '/../src/procurement-award-http.php';
        procurementAwardHttp($app,$id,$role);
    }
    if ($role === 'buyer' && isset($_SESSION['cart'])) {
        $skipped = $app->importSessionCart($id, $_SESSION['cart'], $_SESSION['cart_import_token'] ?? null, $_SESSION['cart_selections'] ?? []);
        unset($_SESSION['cart'], $_SESSION['cart_import_token'], $_SESSION['cart_selections'], $_SESSION['quote']);
        $_SESSION['notice'] ??= $skipped
            ? "游客购物车已合并。另有 $skipped 行未合并，请检查是否超过 30 行、商品已移除或与预售批次冲突。"
            : '游客购物车已合并，请核对各行数量。';
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $next = match ($role) {
            'merchant' => 'merchant',
            'admin', 'finance' => 'platform',
            'payout' => 'settlements',
            'buyer' => 'orders',
            default => 'account',
        };
        $nextParams = [];
        $nextFragment = '';
        try {
            if (!hash_equals($_SESSION['csrf'], input('csrf'))) {
                throw new RuleViolation('表单已失效，请刷新后重试。');
            }
            $action = input('action');
            if ($action === 'cart' && input('direct') === '1') {
                $action = 'direct_start';
            }
            switch ($action) {
                case 'procurement_intake':
                    $next = 'procurement';
                    $app->setProcurementIntake($id,number('company'),number('enabled',0,1)===1);
                    $_SESSION['notice'] = '法人新询价受理状态已保存。';
                    redirect($next);
                case 'procurement_close':
                    $next = 'procurement';
                    $statement = $app->closeProcurementPeriod($id,number('company'),input('month'));
                    $_SESSION['notice'] = "法人账单 #$statement 已关账。";
                    redirect($next);
                case 'procurement_import':
                    $next = 'procurement';
                    $bank = $app->importProcurementBankCsv($id,number('company'),billUpload());
                    $_SESSION['notice'] = '已核对 ' . count($bank) . ' 笔流水。';
                    redirect($next);
                case 'procurement_allocate':
                    $next = 'procurement';
                    $bank = number('bank');
                    $company = number('company');
                    $nextParams = ['allocation_bank'=>$bank];
                    if (input('allocation_mode')==='batch') {
                        $allocations = $app->allocateProcurementBatch($id,$company,$bank,procurementAllocationAmounts(),input('key'));
                        $receipts = '#' . implode('、#',$allocations);
                        $_SESSION['notice'] = "核销回执 $receipts 已保存。";
                    } else {
                        $allocation = $app->allocateProcurementPayment($id,$company,$bank,number('line'),number('amount'),input('key'));
                        $_SESSION['notice'] = "核销回执 #$allocation 已保存。";
                    }
                    redirect($next,$nextParams);
                case 'procurement_return':
                    $next = 'procurement';
                    $nextParams = ['store'=>number('store')];
                    $line = $app->returnProcurementReceipt($id,number('receipt'),input('reference'),number('quantity'));
                    $_SESSION['notice'] = "退货贷项 #$line 已入账。";
                    redirect($next,$nextParams);
                case 'procurement_receive':
                    $next = 'procurement';
                    $nextParams = ['store'=>number('store')];
                    $receipt = $app->receiveProcurementLine($id,number('order'),number('line'),input('delivery_ref'),
                        number('accepted',0),number('damaged',0));
                    $_SESSION['notice'] = '签收回执 #' . $receipt['id'] . '，本行待补 ' . $receipt['open_qty'] . ' 件。';
                    redirect($next,$nextParams);
                case 'procurement_limit':
                    $next = 'procurement';
                    $app->setProcurementCredit($id,number('company'),number('credit',0));
                    $_SESSION['notice'] = '法人授信额度已保存。';
                    redirect($next);
                case 'procurement_budget':
                    $next = 'procurement';
                    $nextParams = ['store'=>number('store')];
                    $app->setProcurementBudget($id,$nextParams['store'],input('period'),number('limit',0),number('threshold',0));
                    $_SESSION['notice'] = '月度预算已保存。';
                    redirect($next,$nextParams);
                case 'procurement_award':
                    $next = 'procurement';
                    $nextParams = ['store'=>number('store')];
                    $result = $app->proposeProcurementAward($id,number('rfq'),number('bid'),number('ship_to'),procurementFormQuantities(),input('key'));
                    $_SESSION['notice'] = '授标 #' . $result['award_id'] . ($result['order_id'] ? ' 已生成采购单 #' . $result['order_id'] : ' 已提交总部复核');
                    redirect($next,['store'=>number('ship_to')]);
                case 'procurement_decision':
                    $next = 'procurement';
                    $nextParams = ['store'=>number('store')];
                    $result = $app->decideProcurementAward($id,number('award'),procurementFormQuantities(),input('reason'));
                    $_SESSION['notice'] = $result['order_id'] ? '已生成采购单 #' . $result['order_id'] : '申请已驳回，预算已释放。';
                    redirect($next,$nextParams);
                case 'procurement_tender':
                    $next = 'procurement';
                    $store = number('store');
                    $nextParams = ['store'=>$store];
                    $lines = [];
                    foreach (preg_split('/\R/', trim(input('lines'))) as $line) {
                        if (!preg_match('/^(.+),\s*([1-9][0-9]{0,6})\s*$/uD', $line, $m)) {
                            throw new RuleViolation('请按每行“规格,数量”填写需求。');
                        }
                        $lines[] = ['specification'=>trim($m[1]), 'quantity'=>(int)$m[2]];
                    }
                    $shops = filter_var($_POST['shops'] ?? null, FILTER_VALIDATE_INT, FILTER_REQUIRE_ARRAY);
                    $due = str_replace('T',' ',input('deadline'));
                    $rfq = $app->openProcurementTender($id,$store,input('subject'),strlen($due)===16 ? $due . ':00' : $due,$lines,$shops ?: []);
                    $_SESSION['notice'] = "询价单 #$rfq 已发送。";
                    redirect($next,$nextParams);
                case 'procurement_bid':
                    $next = 'procurement';
                    $products = filter_var($_POST['products'] ?? null,FILTER_VALIDATE_INT,FILTER_REQUIRE_ARRAY);
                    $bid = $app->submitProcurementBid($id,number('rfq'),number('revision',0),$products ?: [],number('freight',0));
                    $_SESSION['notice'] = "报价 #$bid 已记录。";
                    redirect($next);
                case 'procurement_company':
                    $next = 'procurement';
                    $app->enrollProcurementCompany($id, input('code'), input('billing_name'), input('email'),input('time_zone','UTC'));
                    $_SESSION['notice'] = '采购法人已登记。';
                    redirect($next);
                case 'procurement_supplier':
                    $next = 'procurement';
                    $app->authorizeProcurementSupplier($id, number('company'), number('shop'), number('enabled', 0, 1) === 1);
                    $_SESSION['notice'] = '签约商家权限已更新。';
                    redirect($next);
                case 'procurement_pricing':
                    $next = 'procurement';
                    $pricingCompany = number('company');
                    $pricingProduct = number('product');
                    $nextParams = ['preview_company'=>$pricingCompany,'preview_sku'=>$pricingProduct,'sku_search'=>input('sku_search')];
                    $tiers = [];
                    foreach (preg_split('/\R/', trim(input('tiers'))) as $line) {
                        if (!preg_match('/^\s*([0-9]{1,7})\s*,\s*([0-9]{1,7})\s*,\s*([0-9]{1,5})\s*,\s*([0-9]{1,9})\s*$/D', $line, $m)) {
                            throw new RuleViolation('每行填写起订量、上限、优先级和整数分单价，用英文逗号分隔。');
                        }
                        $tiers[] = ['min' => (int) $m[1], 'max' => (int) $m[2], 'priority' => (int) $m[3], 'price_minor' => (int) $m[4]];
                        if (count($tiers) > 64) {
                            throw new RuleViolation('最多填写 64 行阶梯。');
                        }
                    }
                    $app->publishProcurementPricing($id, $pricingCompany, $pricingProduct, number('revision', 0),
                        input('from'), input('until'), $tiers);
                    $_SESSION['notice'] = '企业协议价已发布。';
                    redirect($next,$nextParams);
                case 'procurement_store':
                    $next = 'procurement';
                    $app->addProcurementStore($id, number('company'), input('code'), input('name'), input('center'), input('address'));
                    $_SESSION['notice'] = '采购门店已登记。';
                    redirect($next);
                case 'procurement_approval_preview':
                    $next = 'procurement';
                    unset($_SESSION['procurement_approval_preview']);
                    $company = number('company');
                    $store = input('branch')==='all' ? null : number('branch',0);
                    $_SESSION['procurement_approval_preview'] = $app->previewProcurementApprover($id,$company,input('email'),$store);
                    redirect($next);
                case 'procurement_approval_scope':
                    $next = 'procurement';
                    $change = $_SESSION['procurement_approval_preview'] ?? null;
                    if (!$change || !hash_equals($change['revision'],input('revision'))) {
                        throw new RuleViolation('请先预览本次审批范围。',409);
                    }
                    if (empty($change['saved'])) {
                        $app->updateProcurementApprover($id,$change['company'],$change['email'],$change['selected_store'],$change['revision']);
                        $_SESSION['procurement_approval_preview']['saved'] = true;
                    }
                    $_SESSION['notice'] = '审批范围已保存。';
                    redirect($next);
                case 'procurement_grant':
                case 'procurement_revoke':
                    $next = 'procurement';
                    $app->changeProcurementMember($id, number('store'), input('email'), $action === 'procurement_grant',input('duty','purchaser'));
                    $_SESSION['notice'] = '门店授权已更新。';
                    redirect($next);
                case 'login':
                    if ($id) {
                        throw new RuleViolation('当前已有登录账号。');
                    }
                    $attempts = array_values(array_filter($_SESSION['login_attempts'] ?? [],
                        static fn(int $time): bool => $time > time() - 60));
                    if (count($attempts) >= 8) {
                        throw new RuleViolation('尝试次数过多，请稍后再试。');
                    }
                    $attempts[] = time();
                    $_SESSION['login_attempts'] = $attempts;
                    $password = input('password');
                    $login = strlen($password) <= 72 ? $app->authenticate(input('email'), $password) : null;
                    if (!$login) {
                        throw new RuleViolation('邮箱或密码有误。');
                    }
                    loginAs($app,$app->profile($login));
                    redirect(isset($_SESSION['cart']) ? 'cart' : 'home');
                case 'register':
                    if ($id) {
                        throw new RuleViolation('请退出当前账号后再注册。');
                    }
                    $account = $app->register(input('email'), input('password'), input('shop'));
                    loginAs($app,$app->profile($account));
                    redirect(isset($_SESSION['cart']) ? 'cart' : 'home');
                case 'logout':
                    $_SESSION = [];
                    session_regenerate_id(true);
                    redirect('home');
                case 'cart':
                    $next = 'cart';
                    if (!in_array($role, ['guest', 'buyer'], true)) {
                        $next = 'account';
                        throw new RuleViolation('请先使用买家账号登录。');
                    }
                    $productId = number('product');
                    $revision = input('revision');
                    if (input('favorite') === '1') {
                        $app->moveCartLineToFavorites($id, $productId, $revision);
                        $_SESSION['notice'] = '已移入收藏夹。';
                        redirect('cart');
                    }
                    $qty = input('remove') === '1' ? 0 : number('quantity', 0);
                    $preference = input('preference') ?: 'auto';
                    $oldPreference = input('old_preference') ?: $preference;
                    foreach ([$preference, $oldPreference] as $mode) {
                        if (!in_array($mode, ['auto', 'web', 'store'], true)) {
                            throw new RuleViolation('请选择有效的履约偏好。');
                        }
                    }
                    $selected = $revision === '' || input('selected') === '1';
                    $batch = input('preorder_batch') === '' ? null : number('preorder_batch');
                    if ($role === 'guest') {
                        if ($batch !== null) {
                            throw new RuleViolation('请先登录后预订。');
                        }
                        $cart = $_SESSION['cart'] ?? [];
                        $selections = $_SESSION['cart_selections'] ?? [];
                        $key = Commerce::cartLineKey($productId, $preference);
                        $oldKey = Commerce::cartLineKey($productId, $oldPreference);
                        if ($qty === 0) {
                            unset($cart[$oldKey]);
                            unset($selections[$oldKey]);
                        } else {
                            if ($qty > 99 && $qty !== ($cart[$oldKey] ?? null)) {
                                throw new RuleViolation('每种 SKU 单次购买数量须为 1–99。');
                            }
                            $sku = $app->catalogProduct($productId);
                            if (!$sku || ($preference !== 'auto' && !$sku[$preference === 'web' ? 'delivery' : 'pickup'])) {
                                throw new RuleViolation('该商品或履约方式目前不可加入购物车。');
                            }
                            if (!isset($cart[$key]) && !isset($cart[$oldKey]) && count($cart) >= 30) {
                                throw new RuleViolation('购物车最多容纳 30 行。');
                            }
                            if ($qty > ($cart[$oldKey] ?? 0)) { $app->recordVenueCart(null,$visitor,$productId); }
                            $guestSelected = input('old_preference') === '' || input('selected') === '1';
                            if ($oldKey !== $key) {
                                unset($cart[$oldKey]);
                                unset($selections[$oldKey]);
                                $qty += $cart[$key] ?? 0;
                                $guestSelected = $guestSelected || (isset($cart[$key]) && ($selections[$key] ?? true));
                            }
                            $cart[$key] = $qty;
                            $selections[$key] = $guestSelected;
                        }
                        $_SESSION['cart'] = $cart;
                        $_SESSION['cart_selections'] = $selections;
                        $_SESSION['cart_import_token'] ??= bin2hex(random_bytes(16));
                        break;
                    }
                    $app->setCartLine($id, $productId, $qty, $selected, $revision === '' ? null : $revision, $batch, $preference);
                    break;
                case 'direct_start':
                    $product = number('product');
                    $quantity = number('quantity', 1, 99);
                    $next = 'product';
                    $nextParams = ['product' => $product];
                    $fulfillment = input('fulfillment', 'auto');
                    if (!preg_match('/\A(?:auto|web|store:[1-9][0-9]{0,18})\z/', $fulfillment)) {
                        throw new RuleViolation('请选择有效的履约方式和自提门店。');
                    }
                    $nextParams['fulfillment'] = $fulfillment;
                    if ($role === 'guest') {
                        $_SESSION['direct_intent'] = ['product' => $product, 'quantity' => $quantity,
                            'fulfillment' => $fulfillment, 'expires' => time() + 1800];
                        redirect('account');
                    }
                    redirect('direct_checkout', ['draft' => $app->startDirectCheckout($id, $product, $quantity, $fulfillment)]);
                case 'direct_quote':
                case 'direct_place':
                    $next = 'direct_checkout';
                    $draft = input('draft');
                    $nextParams = ['draft' => $draft];
                    if ($action === 'direct_quote') {
                        $mode = input('channel');
                        if (!in_array($mode, ['web', 'store'], true)) {
                            throw new RuleViolation('请选择可用的履约方式。');
                        }
                        $location = $mode === 'store' && input('location') !== '' ? number('location') : null;
                        $checkoutOptions = ['channel' => $mode, 'location' => $location];
                        $delivery = checkoutDelivery($mode);
                        $app->quoteDirectCheckout($id, $draft, $mode, '', $location, $delivery);
                        redirect($next, $nextParams);
                    }
                    $directOrder = $app->confirmDirectQuote($id, $draft, input('token'));
                    if (is_array($directOrder)) {
                        $_SESSION['notice'] = '请核对新的报价后重新确认。';
                        redirect($next, $nextParams);
                    }
                    $_SESSION['notice'] = "订单 #$directOrder 已创建。";
                    redirect('orders');
                case 'quote':
                    $next = 'cart';
                    unset($_SESSION['quote']);
                    $coupon = input('coupon') === '' ? null : number('coupon');
                    $points = input('points') === '' ? 0 : number('points', 0, Commerce::MAX_POINTS_PER_ORDER);
                    $channel = input('channel');
                    if (!in_array($channel, ['web', 'store', 'mixed'], true)) {
                        throw new RuleViolation('请选择可用的履约方式。');
                    }
                    $locations = [];
                    if ($channel === 'store' || $channel === 'mixed') {
                        $submitted = $_POST['pickup_locations'] ?? [];
                        if (!is_array($submitted) || count($submitted) > 30) {
                            throw new RuleViolation('自提门店选择无效。');
                        }
                        foreach ($submitted as $shop => $choice) {
                            if ($choice === '') {
                                continue;
                            }
                            $location = is_string($choice) ? filter_var($choice, FILTER_VALIDATE_INT,
                                ['options' => ['min_range' => 1]]) : false;
                            if (!is_int($shop) || $shop < 1 || $location === false) {
                                throw new RuleViolation('自提门店选择无效。');
                            }
                            $locations[$shop] = $location;
                        }
                    }
                    $fulfillment = $channel === 'mixed' ? ($_POST['fulfillment'] ?? []) : [];
                    if (!is_array($fulfillment) || count($fulfillment) > 30) {
                        throw new RuleViolation('商品履约方式无效。');
                    }
                    $checkoutOptions = ['channel' => $channel, 'pickup_locations' => $locations,
                        'fulfillment' => array_filter($fulfillment, static fn(mixed $mode): bool => in_array($mode, ['web', 'store'], true)),
                        'coupon' => $coupon, 'loyalty' => ['spent' => $points]];
                    $delivery = checkoutDelivery($channel);
                    $_SESSION['quote'] = $app->quoteCart($id, $channel, '', $coupon, $locations, $points, $fulfillment, $delivery);
                    break;
                case 'place':
                    $next = 'cart';
                    $token = input('token');
                    try {
                        $order = $app->confirmCartQuote($id, $token);
                    } catch (RuleViolation $error) {
                        if (($_SESSION['quote']['token'] ?? null) === $token) {
                            $_SESSION['quote']['requires_refresh'] = true;
                        }
                        throw $error;
                    }
                    if (is_array($order)) {
                        $_SESSION['quote'] = $order;
                        $_SESSION['notice'] = '商品、价格、运费、积分规则或分仓结果已变化，请核对新报价后重新确认。';
                        redirect('cart');
                    }
                    if (($_SESSION['quote']['token'] ?? null) === $token) {
                        unset($_SESSION['quote']);
                    }
                    $paymentState = $app->rows('SELECT status FROM orders WHERE id=? AND buyer_id=?', [$order, $id])[0]['status'];
                    $_SESSION['notice'] = $paymentState === 'unpaid'
                        ? "订单 #$order 已创建，请在 15 分钟内完成支付。"
                        : "已确认订单 #$order。";
                    redirect('orders');
                case 'claim_coupon':
                    $_SESSION['notice'] = $app->claimCoupon($id, number('promotion')) ? '优惠券已领取。' : '该优惠券已领取。';
                    redirect('account');
                case 'address_save':
                    $next = 'account';
                    $address = input('address') === '' ? null : number('address');
                    $app->saveBuyerAddress($id, $address, deliveryFields(), input('make_default') === '1');
                    break;
                case 'address_delete':
                    $next = 'account';
                    $app->deleteBuyerAddress($id, number('address'));
                    break;
                case 'pay':
                    $order = number('order');
                    if (input('from_cashier') === '1') {
                        $next = 'cashier';
                        $nextParams = ['order' => $order];
                    }
                    $app->demoPay($id, $order, 'demo-order-' . $order, number('amount'));
                    break;
                case 'channel_pay':
                    $order = number('order');
                    $next = 'cashier';
                    $nextParams = ['order' => $order];
                    $_SESSION['checkout_link'] = ['order' => $order, 'url' => $app->startBuyerPayment($id, $order)];
                    redirect($next, $nextParams);
                case 'payment_lookup':
                    $order = number('order');
                    $next = 'cashier';
                    $nextParams = ['order' => $order];
                    $app->lookupBuyerPayment($id, $order);
                    redirect($next, $nextParams);
                case 'cancel':
                    $order = number('order');
                    if (input('from_cashier') === '1') {
                        $next = 'cashier';
                        $nextParams = ['order' => $order];
                    }
                    if (!$app->cancel($order, $id) && $app->buyerCashier($id, $order)['status'] !== 'cancelled') {
                        throw new RuleViolation('订单当前不可取消。');
                    }
                    $_SESSION['notice'] = '订单已关闭。原订单占用的库存、优惠券和积分已释放。';
                    redirect($next, $nextParams);
                case 'buyer_parcel_confirm':
                    $next = 'orders';
                    $suborder = $app->confirmBuyerParcel($id, number('shipment'));
                    $_SESSION['notice'] = '包裹已确认收货。';
                    redirect('orders', ['order_number' => $suborder], 'suborder-' . $suborder);
                case 'product_review':
                    $next = 'write_review';
                    $item = number('item');
                    $nextParams = ['item' => $item];
                    $images = uploadedPhotos('review_images');
                    if ($images && input('share_photos') !== '1') {
                        throw new RuleViolation('请确认同意公开展示通过审核的晒单图片。');
                    }
                    $app->submitProductReview($id, $item, number('rating', 1, 5), input('body'), $images);
                    $_SESSION['notice'] = '评价已提交，晒单图片通过审核后会公开。';
                    redirect($next, $nextParams);
                case 'review_report':
                    $next = 'product';
                    $nextParams = ['product' => number('product')];
                    $nextFragment = 'product-reviews';
                    $app->reportProductReview($id, number('review'),
                        input('image') === '' ? null : number('image'), input('reason'));
                    break;
                case 'review_reply':
                    $next = 'review_replies';
                    $nextParams = ['before' => number('before', 0)];
                    $nextFragment = 'review-' . number('review');
                    $app->replyToProductReview($id, number('review'), number('version', 0), input('body'));
                    break;
                case 'review_moderate':
                case 'review_appeal_decide':
                    $next = 'review_moderation';
                    $review = number('review');
                    $nextParams = ['review' => $review];
                    if ($action === 'review_moderate') {
                        $app->moderateProductReview($id, $review, input('image') === '' ? null : number('image'),
                            number('version'), input('state'), input('reason'));
                    } else {
                        $app->resolveProductReviewAppeal($id, $review, number('decision'), number('version'),
                            input('resolution'), input('reason'));
                    }
                    break;
                case 'review_appeal':
                    $next = 'write_review';
                    $item = number('item');
                    $decision = number('decision');
                    $nextParams = ['item' => $item];
                    $nextFragment = 'decision-' . $decision;
                    $app->appealProductReview($id, $item, $decision, input('reason'));
                    break;
                case 'review':
                    $shop = number('shop');
                    if ($role === 'admin' && input('return_to_review') === '1') {
                        $next = 'shop_review';
                        $nextParams = ['shop' => $shop];
                    }
                    $decision = input('decision');
                    if (!in_array($decision, ['approve', 'reject'], true)) {
                        throw new RuleViolation('店铺审核操作无效。');
                    }
                    $app->reviewShop($id, $shop, $decision === 'approve');
                    break;
                case 'shop_agreement':
                    $app->submitShopAgreement($id, input('payee'));
                    break;
                case 'shop_status':
                    $decision = input('decision');
                    if (!in_array($decision, ['suspend', 'resume'], true)) {
                        throw new RuleViolation('经营状态操作无效。');
                    }
                    $app->setShopSuspended($id, number('shop'), $decision === 'suspend', input('reason'));
                    break;
                case 'platform_shop':
                    $app->createPlatformShop($id, input('email'), input('password'), input('shop'), input('payee'));
                    break;
                case 'shop_member':
                    $location = input('pickup_location') === '' ? null : number('pickup_location');
                    $app->addShopMember($id, input('email'), input('password'), input('position'), $location);
                    break;
                case 'shop_member_access':
                    $enabled = input('enabled');
                    if (!in_array($enabled, ['0', '1'], true)) {
                        throw new RuleViolation('账号状态操作无效。');
                    }
                    $app->setShopMemberEnabled($id, number('member'), $enabled === '1');
                    break;
                case 'exchange_request':
                    $next = 'exchanges';
                    $nextParams = ['item' => number('item')];
                    $exchange = $app->requestExchange($id, number('item'), number('replacement'), input('key'),
                        number('price'), input('reason'), uploadedPhotos('evidence'));
                    $nextParams = ['exchange' => $exchange];
                    break;
                case 'exchange_return':
                case 'exchange_cancel':
                case 'exchange_inspect':
                case 'exchange_pay':
                case 'exchange_lookup':
                case 'exchange_ship':
                    $next = 'exchanges';
                    $exchange = number('exchange');
                    $nextParams = ['exchange' => $exchange];
                    switch ($action) {
                        case 'exchange_return': $app->sendExchangeReturn($id, $exchange, input('tracking')); break;
                        case 'exchange_cancel': $app->cancelExchange($id, $exchange); break;
                        case 'exchange_inspect':
                            if (!in_array(input('decision'), ['accept','reject'], true)) { throw new RuleViolation('验收结果无效。'); }
                            $app->inspectExchange($id, $exchange, input('decision') === 'accept', input('note'));
                            break;
                        case 'exchange_pay':
                            if (input('demo') === '1') {
                                $app->demoExchangeTransfer($id, $exchange);
                                $app->reconcileExchange($id, $exchange);
                            } else {
                                $_SESSION['exchange_checkout'] = ['id' => $exchange, 'url' => $app->exchangeCheckout($id, $exchange)];
                            }
                            break;
                        case 'exchange_lookup': $app->reconcileExchange($id, $exchange); break;
                        case 'exchange_ship': $app->shipExchange($id, $exchange, input('tracking')); break;
                    }
                    break;
                case 'favorite_save':
                    $next = 'account';
                    $app->saveFavorite($id, number('product'));
                    $_SESSION['notice'] = '已收藏商品。';
                    redirect('account');
                case 'favorite_group_create':
                    $next = 'account';
                    $app->createFavoriteGroup($id, input('name'));
                    break;
                case 'favorite_move':
                    $next = 'account';
                    $app->moveFavorite($id, number('favorite'), input('group') === '' ? null : number('group'));
                    break;
                case 'favorite_remove':
                    $next = 'account';
                    $app->removeFavorite($id, number('favorite'));
                    break;
                case 'wish_save':
                    $next = 'account';
                    $location = input('location') === 'web' ? null : number('location');
                    $app->saveWish($id, number('product'), $location, input('notify') === '1');
                    $_SESSION['notice'] = '已保存到货订阅。';
                    redirect('account');
                case 'wish_remove':
                case 'wish_unsubscribe':
                    $next = 'account';
                    $app->removeWish($id, number('wish'), $action === 'wish_unsubscribe');
                    break;
                case 'venue_create':
                    $next = 'venues';
                    $venueId = $app->createVenue($id, input('title'), input('intro'), input('timezone'),
                        input('starts_at'), input('ends_at'), number('cover_product'), storefrontFormSections());
                    $nextParams = ['preview' => $venueId];
                    break;
                case 'venue_apply':
                    $next = 'merchant';
                    $app->applyVenueOffer($id, number('venue'), number('product'), cents(), number('quota'));
                    break;
                case 'venue_decide':
                    $next = 'venues';
                    if (!in_array(input('decision'), ['approve','reject'], true)) { throw new RuleViolation('审核决定无效。'); }
                    $app->reviewVenueOffer($id, number('offer'), input('decision') === 'approve');
                    break;
                case 'venue_publish':
                    $next = 'venues';
                    $app->publishVenue($id, number('venue'));
                    break;
                case 'storefront_upload':
                    $next = 'storefront_manage';
                    $photo = $_FILES['storefront_photo'] ?? [];
                    if (($photo['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($photo['tmp_name'] ?? null)
                        || !is_uploaded_file($photo['tmp_name']) || ($photo['size'] ?? 0) > 2 * 1024 * 1024) {
                        throw new RuleViolation('未能接收图片，请选择 2 MiB 内的有效文件。');
                    }
                    $content = file_get_contents($photo['tmp_name']);
                    $app->uploadStorefrontMedia($id, $content === false ? '' : $content, input('alt'));
                    break;
                case 'storefront_withdraw_media':
                    $next = 'storefront_manage';
                    $nextFragment = 'storefront-media';
                    $app->withdrawStorefrontMedia($id, number('media'));
                    break;
                case 'storefront_save':
                    $next = 'storefront_manage';
                    $cover = input('cover_id') === '' ? null : number('cover_id');
                    $app->saveStorefront($id, number('revision', 0), input('slug'), input('title'), input('description'), $cover,
                        storefrontFormSections());
                    break;
                case 'storefront_submit':
                    $next = 'storefront_manage';
                    $app->submitStorefront($id, number('revision'));
                    break;
                case 'storefront_withdraw':
                    $next = 'storefront_manage';
                    $app->withdrawStorefrontReview($id, number('revision'));
                    break;
                case 'storefront_review':
                    $nextFragment = 'storefront-review';
                    $decision = input('decision');
                    if (!in_array($decision, ['approve', 'reject', 'supplement'], true)) {
                        throw new RuleViolation('店面审核操作无效。');
                    }
                    $app->reviewStorefront($id, number('revision'), $decision === 'approve', input('reason'),
                        catalogReviewFields(), $decision === 'supplement');
                    break;
                case 'sku_submit':
                    $categoryId = number('category');
                    $skuProduct = number('product', 0);
                    $attributeSets = $_POST['attributes'] ?? [];
                    if (!is_array($attributeSets) || (isset($attributeSets[$categoryId]) && !is_array($attributeSets[$categoryId]))) {
                        throw new RuleViolation('提交的商品属性格式无效。');
                    }
                    $attributeInput = $attributeSets[$categoryId] ?? ['template' => 0];
                    $draft = input('stage') === 'draft';
                    $detailInput = productDetailForm();
                    $savedRelease = $app->submitSku($id, $skuProduct, input('sku'), input('name'), cents(),
                        number('stock', 0, 1_000_000_000), $categoryId, input('family'), input('color'), input('size'),
                        input('delivery') === '1', input('pickup') === '1', number('revision', 0),
                        input('member_price') === '' ? null : cents('member_price'),
                        isset($_POST['gallery']) ? storefrontIds($_POST['gallery'], 6) : null, $attributeInput, $draft, detailBlocks: $detailInput);
                    if ($draft) {
                        $nextParams['sku_version'] = $savedRelease;
                        $nextFragment = 'sku-version-' . $savedRelease;
                    }
                    break;
                case 'sku_submit_draft':
                    $release = number('release');
                    $nextParams['sku_version'] = $release;
                    $nextFragment = 'sku-version-' . $release;
                    $app->submitSkuDraft($id, number('product'), $release);
                    break;
                case 'sku_withdraw_review':
                    $nextFragment = 'products';
                    $app->withdrawSkuReview($id, number('product'), number('release'));
                    break;
                case 'sku_rollback':
                    $nextFragment = 'products';
                    $savedRelease = $app->prepareSkuRollback($id, number('product'), number('revision'), number('origin'));
                    $nextParams['sku_version'] = $savedRelease;
                    $nextFragment = 'sku-version-' . $savedRelease;
                    break;
                case 'sku_stock':
                    $app->adjustStock($id, number('product'), number('stock', 0, 1_000_000_000), number('version', 0),
                        number('warehouse'));
                    break;
                case 'warehouse_create':
                    $app->createWarehouse($id, input('code'), input('name'), input('address'));
                    break;
                case 'warehouse_address':
                    $next = 'merchant';
                    $app->setWarehouseAddress($id, number('warehouse'), input('address'));
                    break;
                case 'freight_publish':
                    $next = 'merchant';
                    $nextFragment = 'freight';
                    $app->publishFreightPolicy($id, number('revision', 0), input('strategy'), cents('base_fee'),
                        input('free_threshold') === '' ? null : cents('free_threshold'), freightDeliverySettings());
                    break;
                case 'preorder_create':
                    $app->createPreorder($id, number('product'), number('warehouse'), input('code'),
                        number('quota', 1, 1_000_000), input('cutoff'), input('expected'));
                    break;
                case 'preorder_close':
                    $app->closePreorder($id, number('batch'));
                    break;
                case 'preorder_receive':
                    $app->receivePreorder($id, number('batch'), number('units', 1, 1_000_000_000));
                    break;
                case 'pickup_location_save':
                    $app->savePickupLocation($id, number('pickup_location', 0), number('warehouse', 0),
                        input('code'), input('name'), input('address'), input('enabled') === '1', input('opening_hours'));
                    break;
                case 'sku_unlist':
                    $app->unlistSku($id, number('product'));
                    break;
                case 'catalog_category':
                    $app->createCategory($id, input('name'));
                    break;
                case 'catalog_template_preview':
                case 'catalog_template_publish':
                    $categoryId = number('category');
                    $nextParams = ['template_category' => $categoryId];
                    $nextFragment = 'category-templates';
                    if ($action === 'catalog_template_preview') {
                        $fields = $_POST['fields'] ?? [];
                        if (!is_array($fields)) {
                            throw new RuleViolation('类目属性格式无效。');
                        }
                        $nextParams['template_draft'] = $app->saveCategoryTemplateDraft($id, $categoryId, number('base', 0), $fields);
                        redirect('platform', $nextParams, $nextFragment);
                    }
                    $version = $app->publishCategoryTemplate($id, $categoryId, number('draft'));
                    $_SESSION['notice'] = "类目模板 v$version 已发布。";
                    redirect('platform', $nextParams, $nextFragment);
                case 'catalog_channel_create':
                    $next = 'sales_channels';
                    $credential = $app->createCatalogChannel($id, trim(input('code')), input('label'));
                    $nextParams = ['channel' => $credential['id']];
                    $_SESSION['catalog_credential'] = $credential;
                    break;
                case 'catalog_channel_rotate':
                case 'catalog_channel_revoke':
                    $next = 'sales_channels';
                    $channel = number('channel');
                    $nextParams = ['channel' => $channel];
                    $token = $app->changeCatalogCredential($id, $channel, number('generation'), $action === 'catalog_channel_revoke');
                    if ($token !== null) {
                        $_SESSION['catalog_credential'] = ['id' => $channel, 'token' => $token];
                    } else {
                        unset($_SESSION['catalog_credential']);
                    }
                    break;
                case 'catalog_channel_listing':
                    $next = 'sales_channels';
                    $channel = number('channel');
                    $nextParams = ['channel' => $channel];
                    $enabled = input('enabled');
                    if (!in_array($enabled, ['0', '1'], true)) {
                        throw new RuleViolation('请选择渠道商品状态。');
                    }
                    $app->setCatalogChannelListing($id, $channel, trim(input('sku')), $enabled === '1', number('revision', 0));
                    break;
                case 'channel_order_issue':
                case 'channel_order_disable':
                    $next = 'sales_channels';
                    $channel = number('channel');
                    $nextParams = ['channel' => $channel];
                    $token = $app->changeChannelOrderAccess($id, $channel, number('revision', 0), $action === 'channel_order_disable');
                    if ($token === null) {
                        unset($_SESSION['channel_order_credential']);
                    } else {
                        $_SESSION['channel_order_credential'] = ['id' => $channel, 'token' => $token];
                    }
                    break;
                case 'member_level':
                    $app->setMemberLevel($id, input('email'), input('level'));
                    break;
                case 'loyalty_publish':
                    $app->publishLoyalty($id, number('earn', 0, 10), number('redeem', 0, 100), input('return_spent') === '1');
                    break;
                case 'promotion_publish':
                    $category = input('category') === '' ? null : number('category');
                    $app->publishPromotion($id, input('code'), input('name'), cents('threshold'), cents('discount'),
                        input('requires_claim') === '1', input('stack_member_price') === '1', $category, input('ends_at'),
                        input('refund_coupon') === '1', input('discount_strategy', PromotionStrategies::FIXED),
                        input('rate_percent') === '' ? null : cents('rate_percent'));
                    break;
                case 'promotion_access':
                    $enabled = input('enabled');
                    if (!in_array($enabled, ['0', '1'], true)) {
                        throw new RuleViolation('活动状态无效。');
                    }
                    $app->setPromotionEnabled($id, number('promotion'), $enabled === '1');
                    break;
                case 'sku_review':
                    $nextFragment = 'catalog-review';
                    $decision = input('decision');
                    if (!in_array($decision, ['approve', 'reject', 'supplement'], true)) {
                        throw new RuleViolation('商品审核操作无效。');
                    }
                    $app->reviewSku($id, number('release'), $decision === 'approve', input('reason'),
                        catalogReviewFields(), $decision === 'supplement');
                    break;
                case 'pickup_prepare':
                    $app->preparePickup($id, number('merchant_order'), number('pickup_location'));
                    break;
                case 'pickup_issue':
                    $order = number('merchant_order');
                    $_SESSION['pickup_code'] = ['order' => $order, 'code' => $app->issuePickupCode($id, $order)];
                    redirect('orders');
                case 'pickup_redeem':
                    $_SESSION['notice'] = $app->redeemPickup($id, number('merchant_order'), number('pickup_location'),
                        input('code')) ? '已完成提货核销。' : '该提货码已核销。';
                    redirect('merchant');
                    break;
                case 'shipment_dispatch':
                    $submitted = $_POST['quantities'] ?? null;
                    if (!is_array($submitted) || count($submitted) > 30) {
                        throw new RuleViolation('包裹商品明细无效。');
                    }
                    $quantities = [];
                    foreach ($submitted as $allocation => $value) {
                        if (!is_int($allocation) || $allocation < 1 || !is_string($value)
                            || !preg_match('/^(?:0|[1-9][0-9]?)$/D', $value)) {
                            throw new RuleViolation('发货数量须为 0–99 的整数。');
                        }
                        if ($value !== '0') {
                            $quantities[$allocation] = (int) $value;
                        }
                    }
                    $app->dispatchShipment($id, number('merchant_order'), number('warehouse'),
                        input('carrier'), input('tracking'), $quantities, input('key'));
                    break;
                case 'refund':
                    $item = number('item');
                    $afterSales = input('after_sales') === '1';
                    if ($afterSales) {
                        $next = 'after_sales';
                        $nextParams = ['item' => $item];
                    }
                    $refund = $app->requestRefund($id, $item, number('quantity', 1, 99), input('reason'), input('key'),
                        input('kind', 'return'), uploadedPhotos('evidence'));
                    if ($afterSales) {
                        $nextParams = ['refund' => $refund];
                    }
                    break;
                case 'refund_cancel':
                    $next = 'after_sales';
                    $refund = number('refund');
                    $nextParams = ['refund' => $refund];
                    $app->cancelAfterSales($id, $refund);
                    break;
                case 'refund_only_approve':
                    $refund = number('refund');
                    $nextFragment = 'refund-' . $refund;
                    $app->approveRefundOnly($id, $refund, input('note'));
                    break;
                case 'return_approve':
                    $app->reviewReturn($id, number('refund'), number('warehouse'), input('address'), input('note'));
                    break;
                case 'return_reject':
                    $app->reviewReturn($id, number('refund'), null, '', input('note'));
                    break;
                case 'return_dispatch':
                    $refund = number('refund');
                    if (input('after_sales') === '1') {
                        $next = 'after_sales';
                        $nextParams = ['refund' => $refund];
                    }
                    $app->dispatchReturn($id, $refund, input('carrier'), input('tracking'));
                    break;
                case 'refund_channel_submit':
                case 'refund_channel_lookup':
                    $refund = number('refund');
                    $next = $role === 'buyer' ? 'after_sales' : 'platform';
                    $nextParams = [$role === 'buyer' ? 'refund' : 'return_receipt' => $refund];
                    $nextFragment = $role === 'finance' ? 'return-receipt-' . $refund : '';
                    if ($action === 'refund_channel_submit') {
                        $app->submitReturnPayment($id, $refund);
                    } else {
                        $app->lookupReturnPayment($id, $refund);
                    }
                    break;
                case 'return_freight':
                    $refund = number('refund');
                    if ($role === 'finance') {
                        $nextParams = ['freight_return' => $refund];
                    }
                    $app->decideReturnFreight($id, $refund, cents('freight'), input('note'));
                    break;
                case 'return_inspect':
                    $app->inspectReturn($id, number('refund'), number('accepted', 0, 99), number('restocked', 0, 99), input('note'));
                    break;
                case 'review_legacy_payee':
                    $shop = number('shop');
                    if ($role === 'admin' && input('return_to_review') === '1') {
                        $next = 'shop_review';
                        $nextParams = ['shop' => $shop];
                    }
                    $decision = input('decision');
                    if (!in_array($decision, ['approve', 'reject'], true)) {
                        throw new RuleViolation('请选择收款主体核验结果。');
                    }
                    $app->reviewLegacyPayee($id, $shop, input('payee'), $decision === 'approve');
                    break;
                case 'settlement_freeze':
                    $next = 'settlements';
                    $shop = number('shop');
                    $period = input('period');
                    $nextParams = ['shop' => $shop, 'period' => $period];
                    $batch = $app->freezeSettlement($id, $shop, $period, input('currency'), input('preview_hash'));
                    $_SESSION['notice'] = '结算单已冻结。';
                    redirect('settlements', ['batch' => $batch]);
                case 'settlement_review':
                    $next = 'settlements';
                    $batch = number('batch');
                    $nextParams = ['batch' => $batch];
                    $app->reviewSettlement($id, $batch, number('verified_amount', 0));
                    $_SESSION['notice'] = '复核已保存。';
                    redirect('settlements', ['batch' => $batch]);
                case 'settlement_transfer':
                    $next = 'settlements';
                    $batch = number('batch');
                    $nextParams = ['batch' => $batch];
                    $app->recordSettlementTransfer($id, $batch, input('reference'), number('transfer_amount'));
                    $_SESSION['notice'] = '打款流水已登记。';
                    redirect('settlements', ['batch' => $batch]);
                case 'sandbox_refund':
                    $app->recordSandboxRefund($id, number('receipt'), input('reference'));
                    break;
                case 'confirm_zero_return':
                    $refund = number('refund');
                    $nextParams = ['return_receipt' => $refund];
                    $app->confirmZeroCashReturn($id, $refund);
                    break;
                case 'bill_import':
                    $next = 'channel_bills';
                    $billId = $app->importChannelBill($id, billUpload());
                    $_SESSION['notice'] = '账单已保存，可按任务编号查看进度。';
                    redirect($next, ['bill' => $billId]);
                case 'bill_retry':
                    $next = 'channel_bills';
                    $billId = number('bill');
                    $nextParams = ['bill' => $billId];
                    $count = $app->retryChannelBill($id, $billId);
                    $_SESSION['notice'] = '重新排队 ' . $count . ' 条记录。';
                    redirect($next, $nextParams);
                case 'bill_retry_selection':
                    $next = 'channel_bills';
                    $billId = number('bill');
                    $nextParams = ['bill' => $billId];
                    $lines = $_POST['lines'] ?? [];
                    if (!is_array($lines) || count($lines) > Commerce::CHANNEL_BILL_RETRY_LIMIT) {
                        throw new RuleViolation('请选择 1 至 ' . Commerce::CHANNEL_BILL_RETRY_LIMIT . ' 条明细重新核对。');
                    }
                    $lines = array_map(static fn(mixed $line): int => is_string($line)
                        ? (filter_var($line, FILTER_VALIDATE_INT) ?: 0) : 0, $lines);
                    $_SESSION['bill_retry_selection'] = [
                        'bill' => $billId, 'results' => $app->retryChannelBillSelection($id, $billId, $lines),
                    ];
                    redirect($next, $nextParams);
                default:
                    throw new RuleViolation('未知操作。');
            }
            $_SESSION['notice'] = '操作已保存。';
        } catch (RuleViolation $error) {
            $_SESSION['failure'] = $error->getMessage();
            if (($error instanceof CatalogAttributeViolation || $error instanceof ProductDetailViolation)
                && isset($skuProduct, $attributeInput)) {
                $nextFragment = 'products';
                $retryForm = array_intersect_key($_POST, array_flip(['sku', 'name', 'family', 'stock', 'color', 'size',
                    'price', 'member_price', 'delivery', 'pickup']));
                $retryForm = array_filter($retryForm, 'is_string');
                $retryForm['gallery'] = array_filter(array_slice((array) ($_POST['gallery'] ?? []), 0, 6), 'is_string');
                if (isset($detailInput)) {
                    $retryForm['detail_blocks'] = array_map(static fn(array $block): array => [
                        'media_id' => $block['media_id'],
                        'alt' => preg_match('/^.{0,160}$/usD', $block['alt']) ? $block['alt'] : '',
                        'description' => preg_match('/^.{0,1200}$/usD', $block['description']) ? $block['description'] : '',
                    ], $detailInput);
                }
                $retryAttributes = [];
                foreach (['defaults', 'overrides', 'clear_defaults', 'clear_overrides'] as $part) {
                    $retryAttributes[$part] = array_filter(array_slice((array) ($attributeInput[$part] ?? []), 0, 16, true),
                        static fn(mixed $value): bool => is_string($value) && strlen($value) <= 1_200);
                }
                $_SESSION['catalog_attribute_retry'] = ['product' => $skuProduct, 'category' => $categoryId,
                    'field' => $error instanceof CatalogAttributeViolation ? $error->field : null,
                    'input' => $retryAttributes, 'form' => $retryForm];
            }
            if (isset($checkoutOptions)) {
                $_SESSION['checkout_retry'] = ['page' => $next, 'field' => $error instanceof DeliveryAddressViolation ? $error->field : null,
                    'input' => array_filter($delivery ?? [], static fn(mixed $value): bool => !is_string($value) || strlen($value) <= 300),
                    'options' => $checkoutOptions];
            }
        }
        redirect($next, $nextParams, $nextFragment);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'HEAD') {
        http_response_code(405);
        header('Allow: GET, HEAD, POST');
        exit;
    }
    $page = is_string($_GET['page'] ?? null) ? $_GET['page'] : 'home';
    $requestPath = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $storeSlug = is_string($_GET['slug'] ?? null) ? $_GET['slug'] : '';
    if (preg_match('~^/s/([a-z0-9-]{3,48})/?$~D', (string) $requestPath, $match)) {
        $page = 'store';
        $storeSlug = $match[1];
    }
    if (in_array($page, ['review_image', 'after_sales_evidence'], true)) {
        $imageId = filter_var($_GET['image'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $private = ($_GET['preview'] ?? '') === '1';
        header('Cache-Control: private, no-store');
        $image = $imageId ? match ($page) {
            'after_sales_evidence' => $app->afterSalesEvidence($id, $imageId),
            'review_image' => !$private || $id ? $app->productReviewImage($imageId, $private ? $id : 0) : null,
        } : null;
        if (!$image) {
            http_response_code(404);
            exit;
        }
        header('Content-Type: image/webp');
        header('Content-Length: ' . strlen($image['content']));
        session_write_close();
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            echo $image['content'];
        }
        exit;
    }
    if ($page === 'store_media') {
        $mediaId = filter_var($_GET['media'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $private = ($_GET['preview'] ?? '') === '1';
        $media = $mediaId && (!$private || $id) ? $app->storefrontMedia($mediaId, $private ? $id : 0) : null;
        if (!$media) {
            http_response_code(404);
            exit;
        }
        header('Content-Type: ' . $media['mime']);
        header('Content-Length: ' . strlen($media['content']));
        session_write_close();
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            echo $media['content'];
        }
        exit;
    }
    $scope = [
        'home' => ['guest', 'buyer', 'merchant', 'admin', 'finance', 'payout'],
        'product' => ['guest', 'buyer', 'merchant', 'admin', 'finance', 'payout'],
        'compare' => ['guest', 'buyer', 'merchant', 'admin', 'finance', 'payout'],
        'store' => ['guest', 'buyer', 'merchant', 'admin', 'finance', 'payout'],
        'storefront_manage' => ['merchant'],
        'venues' => ['admin'],
        'exchanges' => ['buyer', 'merchant'],
        'after_sales' => ['buyer'],
        'funnel' => ['admin','merchant'],
        'account' => ['guest', 'buyer', 'merchant', 'admin', 'finance', 'payout'],
        'cart' => ['guest', 'buyer'], 'direct_checkout' => ['buyer'], 'orders' => ['buyer'], 'cashier' => ['buyer'],
        'merchant' => ['merchant'], 'platform' => ['admin', 'finance'],
        'shop_review' => ['admin'],
        'settlements' => ['admin', 'finance', 'merchant', 'payout'],
        'channel_bills' => ['finance', 'merchant'],
        'merchant_orders' => ['merchant'], 'sales_channels' => ['merchant'],
        'write_review' => ['buyer'], 'review_notices' => ['buyer'],
        'review_replies' => ['merchant'], 'review_moderation' => ['admin'],
        'procurement' => ['admin', 'buyer', 'merchant', 'finance'],
    ];
    if ($page==='procurement' && isset($_GET['download'])) {
        $kind = $_GET['download'];
        $document = filter_var($_GET['document'] ?? null,FILTER_VALIDATE_INT);
        if (!is_string($kind) || !$document || $document<1) {
            http_response_code(400);
            exit('下载参数无效。');
        }
        try {
            $rows = $app->procurementBillingExport($id,$kind,$document);
        } catch (RuleViolation $error) {
            http_response_code($error->getCode() ?: 403);
            exit(e($error->getMessage()));
        }
        session_write_close();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $kind . '-' . $document . '.csv"');
        if ($_SERVER['REQUEST_METHOD']==='GET') {
            $out = fopen('php://output','wb');
            fputcsv($out,$rows ? array_keys($rows[0]) : ['statement_id','billing_line_id','period','kind','receipt_id','order_id','line_no','award_id','ship_to','quantity','amount_minor','posted_at'],',','"','');
            foreach ($rows as $row) {
                fputcsv($out,$row,',','"','');
            }
            fclose($out);
        }
        exit;
    }
    if ($page === 'settlements' && ($_GET['download'] ?? '') === 'csv') {
        $batch = filter_var($_GET['batch'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$batch) {
            http_response_code(400);
            exit('结算单编号无效。');
        }
        try {
            $csv = $app->exportSettlement($id, $batch);
            $csv->rewind();
        } catch (RuleViolation $error) {
            http_response_code(403);
            exit(e($error->getMessage()));
        }
        session_write_close();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="settlement-' . $batch . '.csv"');
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            $output = fopen('php://output', 'wb');
            foreach ($csv as $row) {
                fputcsv($output, $row, ',', '"', '');
            }
            fclose($output);
        }
        exit;
    }
    if (!isset($scope[$page])) {
        http_response_code(404);
        $page = 'home';
    } elseif (!in_array($role, $scope[$page], true)
        || ($page === 'merchant_orders' && !Commerce::canManage($user, 'fulfillment'))
        || ($page === 'review_replies' && !Commerce::canManage($user, 'support'))
        || ($page === 'exchanges' && $role === 'merchant' && !Commerce::canManage($user, 'fulfillment'))
        || ($page === 'funnel' && $role === 'merchant' && !Commerce::canManage($user,'finance'))
        || ($page === 'storefront_manage' && !Commerce::canManage($user, 'catalog'))
        || ($page === 'procurement' && $role === 'merchant' && !Commerce::canManage($user, 'catalog'))
        || ($page === 'sales_channels' && !Commerce::canManage($user, 'owner'))) {
        http_response_code(403);
        $page = 'account';
    }
    if ($page === 'product') {
        $productId = filter_var($_GET['product'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $catalogProduct = $productId ? $app->catalogProduct($productId) : null;
        if (!$catalogProduct) {
            http_response_code(404);
        }
    }
    if ($page === 'store') {
        $storefront = $app->publishedStorefront(substr($storeSlug, 0, 49));
        if (!$storefront) {
            http_response_code(404);
        }
    }
    $venueSource = filter_var($_GET['venue'] ?? '', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if ($visitor !== null && $venueSource && $_SERVER['REQUEST_METHOD'] === 'GET') {
        if ($page === 'product' && $catalogProduct) {
            $app->recordVenueVisit($visitor,$id ?: null,$venueSource,$productId);
            redirect('product',['product'=>$productId]);
        }
        if ($page === 'store' && $storefront) {
            $app->recordVenueVisit($visitor,$id ?: null,$venueSource,clickedShop:(int)$storefront['shop_id']);
            redirect('store',['slug'=>$storeSlug]);
        }
    }
    if ($page === 'shop_review') {
        $shopId = filter_var($_GET['shop'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$shopId) {
            http_response_code(400);
            exit('无效的店铺编号。');
        }
        $shop = $app->rows('SELECT * FROM shops WHERE id=?', [$shopId])[0] ?? null;
        if (!$shop) {
            http_response_code(404);
            exit('未找到该店铺。');
        }
    }
    $procurementStores = [];
    if ($page === 'procurement' && $role === 'buyer') {
        $storeFilter = isset($_GET['store']) ? filter_var($_GET['store'], FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]) : null;
        if ($storeFilter === false) {
            http_response_code(400);
            exit('无效的门店编号。');
        }
        $procurementStores = $app->procurementStores($id, $storeFilter,true);
        if ($storeFilter !== null && !$procurementStores) {
            http_response_code(404);
            exit('未找到该采购门店。');
        }
        $orderFilter = filter_var($_GET['order'] ?? null,FILTER_VALIDATE_INT);
        if (isset($_GET['order']) && (!$orderFilter || !$storeFilter || !$app->procurementStoreAwards($id,$storeFilter,$orderFilter))) {
            http_response_code(404);
            exit('未找到该门店的采购单。');
        }
    }
    $cartLines = $role === 'buyer' ? $app->cartLines($id) : [];
    $cart = $role === 'guest' ? ($_SESSION['cart'] ?? []) : array_column($cartLines, 'quantity', 'cart_key');
    if ($role === 'guest' && $page === 'cart') {
        $cartLines = $app->guestCartLines($cart, $_SESSION['cart_selections'] ?? []);
    }
    $checkoutRetry = $_SESSION['checkout_retry'] ?? [];
    if (($checkoutRetry['page'] ?? null) === $page) {
        unset($_SESSION['checkout_retry']);
    } else {
        $checkoutRetry = [];
    }
    ob_start();
    require __DIR__ . '/../views/layout.php';
    ob_end_flush();
} catch (Throwable $error) {
    if (ob_get_level() > 0) {
        ob_end_clean();
    }
    error_log($error::class . ' [' . $error->getCode() . '] at ' . basename($error->getFile()) . ':' . $error->getLine());
    http_response_code(500);
    echo '<h1>暂时无法处理请求</h1><p>请检查服务日志及数据库配置。</p>';
}
