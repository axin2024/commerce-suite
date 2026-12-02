<?php

declare(strict_types=1);

require_once __DIR__ . '/CatalogOperations.php';
require_once __DIR__ . '/CatalogReview.php';
require_once __DIR__ . '/ProductDetailContent.php';
require_once __DIR__ . '/CatalogAttributes.php';
require_once __DIR__ . '/StorefrontOperations.php';
require_once __DIR__ . '/ProcurementOperations.php';
require_once __DIR__ . '/ProcurementPricing.php';
require_once __DIR__ . '/ProcurementTenders.php';
require_once __DIR__ . '/ProcurementApprovals.php';
require_once __DIR__ . '/ProcurementReceiving.php';
require_once __DIR__ . '/ProcurementBilling.php';
require_once __DIR__ . '/ProcurementRecovery.php';
require_once __DIR__ . '/ChannelCatalogOperations.php';
require_once __DIR__ . '/ChannelOrderOperations.php';
require_once __DIR__ . '/ChannelReturnOperations.php';
require_once __DIR__ . '/InventoryOperations.php';
require_once __DIR__ . '/PickupOperations.php';
require_once __DIR__ . '/PreorderOperations.php';
require_once __DIR__ . '/PromotionOperations.php';
require_once __DIR__ . '/PromotionStrategies.php';
require_once __DIR__ . '/LoyaltyOperations.php';
require_once __DIR__ . '/ShippingOperations.php';
require_once __DIR__ . '/BuyerReceipts.php';
require_once __DIR__ . '/ProductReviews.php';
require_once __DIR__ . '/ProductReviewModeration.php';
require_once __DIR__ . '/AfterSales.php';
require_once __DIR__ . '/ReturnPaymentOperations.php';
require_once __DIR__ . '/CarrierAdapters.php';
require_once __DIR__ . '/ReturnOperations.php';
require_once __DIR__ . '/SettlementOperations.php';
require_once __DIR__ . '/ChannelBillOperations.php';
require_once __DIR__ . '/MarketVenues.php';
require_once __DIR__ . '/VenueFunnel.php';
require_once __DIR__ . '/MarketWishes.php';
require_once __DIR__ . '/BuyerFavorites.php';
require_once __DIR__ . '/ExchangeOperations.php';
require_once __DIR__ . '/MerchantOrderHistory.php';
require_once __DIR__ . '/BuyerOrderHistory.php';
require_once __DIR__ . '/DirectCheckout.php';
require_once __DIR__ . '/BuyerAddresses.php';
require_once __DIR__ . '/FreightStrategies.php';
require_once __DIR__ . '/FreightPolicyOperations.php';
require_once __DIR__ . '/PaymentChannels.php';
require_once __DIR__ . '/PaymentChannelOperations.php';

class RuleViolation extends RuntimeException {}

final class DeliveryAddressViolation extends RuleViolation
{
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}

final class Commerce
{
    use CatalogOperations;
    use CatalogReview;
    use ProductDetailContent;
    use CatalogAttributes;
    use StorefrontOperations;
    use MarketVenues;
    use VenueFunnel;
    use MarketWishes;
    use BuyerFavorites;
    use ExchangeOperations;
    use ProcurementOperations;
    use ProcurementPricing;
    use ProcurementTenders;
    use ProcurementApprovals;
    use ProcurementReceiving;
    use ProcurementBilling;
    use ProcurementRecovery;
    use ChannelCatalogOperations;
    use ChannelOrderOperations;
    use ChannelReturnOperations;
    use InventoryOperations;
    use PickupOperations;
    use PreorderOperations;
    use PromotionOperations;
    use LoyaltyOperations;
    use ShippingOperations;
    use BuyerReceipts;
    use ProductReviews;
    use ProductReviewModeration;
    use AfterSales;
    use ReturnPaymentOperations;
    use ReturnOperations;
    use SettlementOperations;
    use ChannelBillOperations;
    use MerchantOrderHistory;
    use BuyerOrderHistory;
    use DirectCheckout;
    use BuyerAddresses;
    use FreightPolicyOperations;
    use PaymentChannelOperations;

    public const AGREEMENT_VERSION = 'marketplace-1';
    public const STAFF_POSITIONS = [
        'catalog' => '商品运营',
        'fulfillment' => '订单履约',
        'pickup' => '门店核销',
        'support' => '售后客服',
        'finance' => '店铺财务',
    ];

    private readonly FreightStrategies $freightStrategies;
    private readonly PaymentChannels $paymentChannels;
    private readonly PromotionStrategies $promotionStrategies;
    private readonly CarrierAdapters $carrierAdapters;

    public function __construct(private readonly PDO $db, ?FreightStrategies $freightStrategies = null,
        ?PaymentChannels $paymentChannels = null, ?PromotionStrategies $promotionStrategies = null,
        ?CarrierAdapters $carrierAdapters = null)
    {
        $this->freightStrategies = $freightStrategies ?? FreightStrategies::fromEnvironment();
        $this->paymentChannels = $paymentChannels ?? PaymentChannels::fromEnvironment();
        $this->promotionStrategies = $promotionStrategies ?? PromotionStrategies::fromEnvironment();
        $this->carrierAdapters = $carrierAdapters ?? CarrierAdapters::fromEnvironment();
    }

    public function rows(string $sql, array $params = []): array
    {
        return $this->query($sql, $params)->fetchAll();
    }

    private function query(string $sql, array $params = []): PDOStatement
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    private function one(string $sql, array $params = []): ?array
    {
        return $this->query($sql, $params)->fetch() ?: null;
    }

    private function insert(string $sql, array $params): int
    {
        $this->query($sql, $params);
        return (int) $this->db->lastInsertId();
    }

    private function transaction(callable $work): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            $this->db->beginTransaction();
            try {
                $result = $work();
                $this->db->commit();
                return $result;
            } catch (Throwable $error) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                if ($attempt === 3 || !$error instanceof PDOException
                    || !in_array((int) ($error->errorInfo[1] ?? 0), [1205, 1213], true)) {
                    throw $error;
                }
                usleep(random_int(10_000, 70_000));
            }
        }
    }

    private function audit(?int $actor, string $action, int $entity, array $details = []): void
    {
        $this->query('INSERT INTO audit_log (actor_id,action,entity_id,details) VALUES (?,?,?,?)',
            [$actor, $action, $entity, json_encode($details, JSON_THROW_ON_ERROR)]);
    }

    private function actor(int $id, string ...$roles): array
    {
        $actor = $this->one('SELECT id,role,shop_id,email,member_level FROM users WHERE id=?', [$id]);
        if (!$actor || ($roles && !in_array($actor['role'], $roles, true))) {
            throw new RuleViolation('当前账号无权执行该操作。');
        }
        return $actor;
    }

    public function profile(int $id): array
    {
        $actor = $this->actor($id);
        if ($actor['role'] !== 'merchant') {
            return $actor;
        }
        $member = $this->one('SELECT position,enabled,access_version FROM shop_members WHERE user_id=? AND shop_id=?',
            [$id, $actor['shop_id']]);
        return $actor + ['position' => $member['position'] ?? null, 'enabled' => !empty($member['enabled']),
            'access_version' => (int) ($member['access_version'] ?? 0)];
    }

    public static function canManage(array $actor, string $position): bool
    {
        return !empty($actor['enabled']) && in_array($actor['position'], ['owner', $position], true);
    }

    private function shopActor(int $id, string $position): array
    {
        $actor = $this->one("SELECT u.id,m.shop_id,m.position,m.enabled,m.pickup_location_id FROM users u
            JOIN shop_members m ON m.user_id=u.id AND m.shop_id=u.shop_id
            WHERE u.id=? AND u.role='merchant'" . ($this->db->inTransaction() ? ' FOR SHARE' : ''), [$id]);
        if (!$actor || !self::canManage($actor, $position)) {
            throw new RuleViolation('当前店铺岗位无权执行该操作。');
        }
        return $actor;
    }

    public function authenticate(string $email, string $password): ?int
    {
        $user = $this->one("SELECT u.id,u.password_hash FROM users u
            LEFT JOIN shop_members m ON m.user_id=u.id AND m.shop_id=u.shop_id
            WHERE u.email=? AND (u.role<>'merchant' OR m.enabled=1)", [strtolower(trim($email))]);
        return $user && password_verify($password, $user['password_hash']) ? (int) $user['id'] : null;
    }

    private static function validateAccount(string $email, string $password): string
    {
        $email = strtolower(trim($email));
        if (strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) {
            throw new RuleViolation('请输入有效邮箱及 12–72 字节的密码。');
        }
        return $email;
    }

    public function register(string $email, string $password, string $shopName = '', string $payee = ''): int
    {
        return $this->createAccount($email, $password, $shopName, $payee, null);
    }

    public function createPlatformShop(int $admin, string $email, string $password, string $shopName, string $payee): int
    {
        $this->actor($admin, 'admin');
        if (trim($shopName) === '') {
            throw new RuleViolation('请填写自营店铺名称。');
        }
        return $this->createAccount($email, $password, $shopName, $payee, $admin);
    }

    private function createAccount(string $email, string $password, string $shopName, string $payee, ?int $admin): int
    {
        $email = self::validateAccount($email, $password);
        $shopName = trim($shopName);
        $payee = trim($payee);
        if (strlen($shopName) > 100 || strlen($payee) > 160) {
            throw new RuleViolation('店铺名称或收款主体名称过长。');
        }
        if ($shopName === '' && $payee !== '') {
            throw new RuleViolation('请同时填写店铺名称。');
        }
        try {
            return $this->transaction(function () use ($email, $password, $shopName, $payee, $admin): int {
                $shop = $shopName === '' ? null : $this->insert('INSERT INTO shops (name,kind,payee_name,agreement_version)
                    VALUES (?,?,?,?)', [$shopName, $admin === null ? 'marketplace' : 'platform',
                        $payee === '' ? null : $payee, $payee === '' ? null : self::AGREEMENT_VERSION]);
                $id = $this->insert('INSERT INTO users (email,password_hash,role,shop_id) VALUES (?,?,?,?)',
                    [$email, password_hash($password, PASSWORD_DEFAULT), $shop ? 'merchant' : 'buyer', $shop]);
                if ($shop) {
                    $this->query("INSERT INTO warehouses (shop_id,code,name) VALUES (?,'MAIN','主仓')", [$shop]);
                    $this->query("INSERT INTO shop_members (user_id,shop_id,position) VALUES (?,?,'owner')", [$id, $shop]);
                    $this->audit($admin ?? $id, 'shop.applied', $shop, ['owner_id' => $id]);
                }
                return $id;
            });
        } catch (PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) === 1062) {
                throw new RuleViolation('邮箱已注册。');
            }
            throw $error;
        }
    }

    public function provisionOperator(string $email, string $password, string $role): int
    {
        if (!in_array($role, ['admin', 'finance', 'payout'], true)) {
            throw new RuleViolation('运营角色须为 admin、finance 或 payout。');
        }
        return $this->insert('INSERT INTO users (email,password_hash,role) VALUES (?,?,?)',
            [self::validateAccount($email, $password), password_hash($password, PASSWORD_DEFAULT), $role]);
    }

    public function reviewShop(int $admin, int $shop, bool $approve): void
    {
        $this->actor($admin, 'admin');
        $this->transaction(function () use ($admin, $shop, $approve): void {
            $application = $this->one("SELECT kind,payee_name,agreement_version FROM shops
                WHERE id=? AND status='pending' FOR UPDATE", [$shop]);
            if (!$application) {
                throw new RuleViolation('该店铺已处理或不存在。');
            }
            if ($approve && (!$application['payee_name'] || !$application['agreement_version'])) {
                throw new RuleViolation('店主须先填写收款主体并确认结算协议。');
            }
            $status = $approve ? 'active' : 'rejected';
            $this->query('UPDATE shops SET status=? WHERE id=?', [$status, $shop]);
            $this->audit($admin, 'shop.reviewed', $shop, ['status' => $status] + $application);
        });
    }

    public function submitShopAgreement(int $owner, string $payee): void
    {
        $payee = trim($payee);
        if ($payee === '' || strlen($payee) > 160) {
            throw new RuleViolation('请填写有效的收款主体名称。');
        }
        $this->transaction(function () use ($owner, $payee): void {
            $actor = $this->shopActor($owner, 'owner');
            $shop = $this->one('SELECT status,payee_name,agreement_version,legacy_payee_request FROM shops WHERE id=? FOR UPDATE',
                [$actor['shop_id']]);
            if (in_array($shop['status'], ['active', 'suspended'], true)
                && $shop['payee_name'] === null && $shop['agreement_version'] === null) {
                if ($shop['legacy_payee_request'] !== $payee) {
                    $this->query('UPDATE shops SET legacy_payee_request=? WHERE id=?', [$payee, $actor['shop_id']]);
                    $this->audit($owner, 'shop.legacy_payee_submitted', (int) $actor['shop_id'],
                        ['payee' => $payee, 'version' => self::AGREEMENT_VERSION]);
                }
                return;
            }
            if (!in_array($shop['status'], ['pending', 'rejected'], true)) {
                throw new RuleViolation('已审核店铺的收款主体及协议不可直接变更。');
            }
            $this->query("UPDATE shops SET status='pending',payee_name=?,agreement_version=? WHERE id=?",
                [$payee, self::AGREEMENT_VERSION, $actor['shop_id']]);
            $this->audit($owner, 'shop.agreement_submitted', (int) $actor['shop_id'], ['version' => self::AGREEMENT_VERSION]);
        });
    }

    public function reviewLegacyPayee(int $admin, int $shop, string $payee, bool $approve): void
    {
        $this->actor($admin, 'admin');
        $this->transaction(function () use ($admin, $shop, $payee, $approve): void {
            $row = $this->one("SELECT legacy_payee_request FROM shops WHERE id=? AND status IN ('active','suspended')
                AND payee_name IS NULL AND agreement_version IS NULL FOR UPDATE", [$shop]);
            if (!$row || !$row['legacy_payee_request'] || $row['legacy_payee_request'] !== $payee) {
                throw new RuleViolation('补录申请已变化，请刷新核对。');
            }
            if ($approve) {
                $this->query('UPDATE shops SET payee_name=?,agreement_version=?,legacy_payee_request=NULL WHERE id=?',
                    [$payee, self::AGREEMENT_VERSION, $shop]);
            } else {
                $this->query('UPDATE shops SET legacy_payee_request=NULL WHERE id=?', [$shop]);
            }
            $this->audit($admin, 'shop.legacy_payee_reviewed', $shop, ['payee' => $payee, 'approved' => $approve]);
        });
    }

    public function setShopSuspended(int $admin, int $shop, bool $suspended, string $reason): void
    {
        $this->actor($admin, 'admin');
        $reason = trim($reason);
        if ($reason === '' || strlen($reason) > 250) {
            throw new RuleViolation('请填写经营状态变更原因。');
        }
        $this->transaction(function () use ($admin, $shop, $suspended, $reason): void {
            $from = $suspended ? 'active' : 'suspended';
            $to = $suspended ? 'suspended' : 'active';
            $update = $this->query('UPDATE shops SET status=? WHERE id=? AND status=?', [$to, $shop, $from]);
            if (!$update->rowCount()) {
                throw new RuleViolation('店铺状态已变化，请刷新后重试。');
            }
            $this->audit($admin, 'shop.status_changed', $shop, ['from' => $from, 'to' => $to, 'reason' => $reason]);
        });
    }

    public function addShopMember(int $owner, string $email, string $password, string $position, ?int $pickupLocation = null): int
    {
        $email = self::validateAccount($email, $password);
        if (!isset(self::STAFF_POSITIONS[$position])) {
            throw new RuleViolation('请选择有效的店铺岗位。');
        }
        if (($position === 'pickup') !== ($pickupLocation !== null)) {
            throw new RuleViolation('门店核销岗位需要绑定一个自提门店。');
        }
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        try {
            return $this->transaction(function () use ($owner, $email, $passwordHash, $position, $pickupLocation): int {
                $actor = $this->shopActor($owner, 'owner');
                if ($pickupLocation !== null && !$this->one('SELECT id FROM pickup_locations WHERE id=? AND shop_id=?',
                    [$pickupLocation, $actor['shop_id']])) {
                    throw new RuleViolation('请选择本店的自提门店。');
                }
                $id = $this->insert("INSERT INTO users (email,password_hash,role,shop_id) VALUES (?,?,'merchant',?)",
                    [$email, $passwordHash, $actor['shop_id']]);
                $this->query('INSERT INTO shop_members (user_id,shop_id,position,pickup_location_id) VALUES (?,?,?,?)',
                    [$id, $actor['shop_id'], $position, $pickupLocation]);
                $this->audit($owner, 'shop.member_added', (int) $actor['shop_id'],
                    ['user_id' => $id, 'position' => $position, 'pickup_location_id' => $pickupLocation]);
                return $id;
            });
        } catch (PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) === 1062) {
                throw new RuleViolation('邮箱已注册。');
            }
            throw $error;
        }
    }

    public function setShopMemberEnabled(int $owner, int $member, bool $enabled): void
    {
        $this->transaction(function () use ($owner, $member, $enabled): void {
            $actor = $this->shopActor($owner, 'owner');
            $target = $this->one("SELECT enabled FROM shop_members
                WHERE user_id=? AND shop_id=? AND position<>'owner' FOR UPDATE", [$member, $actor['shop_id']]);
            if (!$target) {
                throw new RuleViolation('店铺成员不存在或不可停用。');
            }
            if ((bool) $target['enabled'] !== $enabled) {
                $this->query('UPDATE shop_members SET enabled=?,access_version=access_version+1 WHERE user_id=?',
                    [(int) $enabled, $member]);
                $this->audit($owner, 'shop.member_access_changed', (int) $actor['shop_id'],
                    ['user_id' => $member, 'enabled' => $enabled]);
            }
        });
    }

    public function merchantLedger(int $merchant): array
    {
        $actor = $this->shopActor($merchant, 'finance');
        return $this->rows('SELECT id,merchant_order_id,event_key,kind,gross,commission,settlement_id,created_at,platform_freight,platform_points,'
            . self::LEDGER_NET . ' AS net
            FROM ledger WHERE shop_id=? ORDER BY id DESC LIMIT 100', [$actor['shop_id']]);
    }

    private const CART_ON_SALE = "p.status='active' AND s.status='active' AND r.id IS NOT NULL
        AND (c.fulfillment_preference='auto' OR (c.fulfillment_preference='web' AND r.delivery)
            OR (c.fulfillment_preference='store' AND r.pickup))
        AND (b.id IS NULL OR (b.state='open' AND b.closes_at>UTC_TIMESTAMP()))";
    private const CART_PICKUP_STOCK = 'COALESCE((SELECT MAX(w.stock-w.reserved) FROM pickup_locations l
        JOIN warehouse_stock w ON w.warehouse_id=l.warehouse_id AND w.product_id=p.id
        WHERE l.shop_id=p.shop_id AND l.enabled=1),0)';

    public static function cartLineKey(int $product, string $preference): int|string
    {
        return $preference === 'auto' ? $product : "$product:$preference";
    }

    private static function cartLineProduct(int|string $key): int
    {
        if (is_int($key) && $key > 0) {
            return $key;
        }
        if (is_string($key) && preg_match('/^([1-9][0-9]*):(web|store)$/D', $key, $parts)
            && (string) (int) $parts[1] === $parts[1]) {
            return (int) $parts[1];
        }
        throw new RuleViolation('购物车中的商品无效，请刷新。');
    }

    public function cartLines(int $buyer): array
    {
        $this->actor($buyer, 'buyer');
        $lines = $this->rows("SELECT c.product_id,c.quantity,c.selected,c.revision,c.fulfillment_preference,
            p.sku,p.name,p.price,p.shop_id,
            r.color,r.size,r.category_id,r.member_price,r.delivery,r.pickup,s.name AS shop_name,b.code AS preorder_code,b.expected_on,
            media.id AS cover_media_id,
            CASE WHEN b.state='open' AND b.closes_at<=UTC_TIMESTAMP() THEN 'closed' ELSE b.state END AS preorder_state,
            CASE WHEN b.id IS NOT NULL THEN b.quota-b.held-b.sold
                WHEN c.fulfillment_preference='store' OR (c.fulfillment_preference='auto' AND NOT r.delivery)
                    THEN " . self::CART_PICKUP_STOCK . " ELSE p.stock-p.reserved END AS available,
            (" . self::CART_ON_SALE . ") AS on_sale
            FROM cart_lines c JOIN products p ON p.id=c.product_id JOIN shops s ON s.id=p.shop_id
            LEFT JOIN product_releases r ON r.id=p.release_id
            LEFT JOIN product_release_media cover ON cover.release_id=r.id AND cover.position=1
            LEFT JOIN storefront_media media ON media.id=cover.media_id AND media.shop_id=p.shop_id AND media.withdrawn_at IS NULL
            LEFT JOIN preorder_batches b ON b.id=c.preorder_batch_id
            WHERE c.buyer_id=? ORDER BY c.product_id,c.fulfillment_preference", [$buyer]);
        foreach ($lines as &$line) {
            $line['cart_key'] = self::cartLineKey((int) $line['product_id'], $line['fulfillment_preference']);
        }
        unset($line);
        return $lines;
    }

    public function guestCartLines(array $cart, array $selections = []): array
    {
        if (!$cart) {
            return [];
        }
        $products = array_values(array_unique(array_map(self::cartLineProduct(...), array_keys($cart))));
        $placeholders = implode(',', array_fill(0, count($products), '?'));
        $skus = $this->rows("SELECT p.id AS product_id,p.sku,p.name,p.price,p.shop_id,p.stock-p.reserved AS available,
            " . self::CART_PICKUP_STOCK . " AS pickup_stock,
            r.color,r.size,r.delivery,r.pickup,s.name AS shop_name,media.id AS cover_media_id,
            (p.status='active' AND s.status='active' AND r.id IS NOT NULL) AS on_sale
            FROM products p JOIN shops s ON s.id=p.shop_id LEFT JOIN product_releases r ON r.id=p.release_id
            LEFT JOIN product_release_media cover ON cover.release_id=r.id AND cover.position=1
            LEFT JOIN storefront_media media ON media.id=cover.media_id AND media.shop_id=p.shop_id AND media.withdrawn_at IS NULL
            WHERE p.id IN ($placeholders)", $products);
        $bySku = array_column($skus, null, 'product_id');
        $lines = [];
        ksort($cart, SORT_NATURAL);
        foreach ($cart as $key => $quantity) {
            $product = self::cartLineProduct($key);
            if (isset($bySku[$product])) {
                $preference = is_int($key) ? 'auto' : explode(':', $key, 2)[1];
                $line = $bySku[$product];
                if (($preference === 'store' && !$line['pickup']) || ($preference === 'web' && !$line['delivery'])) {
                    $line['on_sale'] = 0;
                }
                if ($preference === 'store' || ($preference === 'auto' && !$line['delivery'])) {
                    $line['available'] = $line['pickup_stock'];
                }
                $lines[] = $line + ['quantity' => $quantity, 'cart_key' => $key, 'selected' => $selections[$key] ?? true,
                    'fulfillment_preference' => $preference];
            }
        }
        return $lines;
    }

    public function setCartLine(
        int $buyer, int $product, int $quantity, bool $selected, ?string $revision = null, ?int $preorderBatch = null,
        string $preference = 'auto',
    ): void {
        $this->actor($buyer, 'buyer');
        if (!in_array($preference, ['auto', 'web', 'store'], true)) {
            throw new RuleViolation('请选择有效的履约偏好。');
        }
        $this->transaction(function () use ($buyer, $product, $quantity, $selected, $revision, $preorderBatch, $preference): void {
            $this->lockCart($buyer);
            $line = $this->one('SELECT revision,quantity,selected,preorder_batch_id,fulfillment_preference FROM cart_lines
                WHERE buyer_id=? AND product_id=? AND ' . ($revision === null ? 'fulfillment_preference=?' : 'revision=?'),
                [$buyer, $product, $revision ?? $preference]);
            if ($revision !== null && !$line) {
                throw new RuleViolation('购物车已在其他页面更新，请刷新后重试。');
            }
            if ($quantity === 0) {
                if ($line) {
                    $this->query('DELETE FROM cart_lines WHERE buyer_id=? AND product_id=? AND revision=?', [$buyer, $product, $line['revision']]);
                }
                return;
            }
            if ($quantity < 0 || ($quantity > 99 && $quantity !== ($line['quantity'] ?? null))) {
                throw new RuleViolation('每种 SKU 单次购买数量须为 1–99。');
            }
            if ($revision === null || $preference !== $line['fulfillment_preference']) {
                $sku = $this->catalogProduct($product);
                if (!$sku || ($preference !== 'auto' && !$sku[$preference === 'web' ? 'delivery' : 'pickup'])) {
                    throw new RuleViolation('该商品或履约方式目前不可加入购物车。');
                }
            }
            if ($revision === null) {
                if ($preorderBatch !== null) {
                    $this->selectPreorder($product, $preorderBatch, $quantity, false);
                }
            } else {
                $preorderBatch = $line['preorder_batch_id'];
            }
            if (!$line) {
                $count = (int) $this->one('SELECT COUNT(*) AS total FROM cart_lines WHERE buyer_id=?', [$buyer])['total'];
                if ($count >= 30) {
                    throw new RuleViolation('购物车最多容纳 30 行。');
                }
                $this->query('INSERT INTO cart_lines (buyer_id,product_id,quantity,selected,revision,preorder_batch_id,fulfillment_preference)
                    VALUES (?,?,?,?,?,?,?)', [$buyer, $product, $quantity, (int) $selected, bin2hex(random_bytes(16)), $preorderBatch, $preference]);
                $this->recordVenueCart($buyer,null,$product);
                return;
            }
            if ($preference !== $line['fulfillment_preference']) {
                $target = $this->one('SELECT quantity,selected,revision,preorder_batch_id FROM cart_lines
                    WHERE buyer_id=? AND product_id=? AND fulfillment_preference=?', [$buyer, $product, $preference]);
                if ($target) {
                    if ($target['preorder_batch_id'] !== $preorderBatch) {
                        throw new RuleViolation('现货和不同预售批次请分开保留。');
                    }
                    $this->query('DELETE FROM cart_lines WHERE buyer_id=? AND product_id=? AND revision=?', [$buyer, $product, $target['revision']]);
                    $quantity += $target['quantity'];
                    $selected = $selected || (bool) $target['selected'];
                }
            }
            $this->query('UPDATE cart_lines SET quantity=?,selected=?,revision=?,preorder_batch_id=?,fulfillment_preference=?
                WHERE buyer_id=? AND product_id=? AND revision=?',
                [$quantity, (int) $selected, bin2hex(random_bytes(16)), $preorderBatch, $preference, $buyer, $product, $line['revision']]);
            if ($quantity > (int)$line['quantity']) { $this->recordVenueCart($buyer,null,$product); }
        });
    }

    public function importSessionCart(int $buyer, array $cart, ?string $token = null, array $selections = []): int
    {
        $this->actor($buyer, 'buyer');
        return $this->transaction(function () use ($buyer, $cart, $token, $selections): int {
            $this->lockCart($buyer);
            if ($token !== null) {
                $prior = $this->one('SELECT skipped FROM buyer_cart_imports WHERE buyer_id=? AND token=?', [$buyer, $token]);
                if ($prior !== null) {
                    return (int) $prior['skipped'];
                }
            }
            $count = (int) $this->one('SELECT COUNT(*) AS total FROM cart_lines WHERE buyer_id=?', [$buyer])['total'];
            $remaining = 30 - $count;
            $skipped = 0;
            foreach ($cart as $key => $quantity) {
                if (!is_int($quantity) || $quantity < 1 || $quantity > 4_294_967_295) {
                    continue;
                }
                try {
                    $product = self::cartLineProduct($key);
                } catch (RuleViolation) {
                    continue;
                }
                $preference = is_int($key) ? 'auto' : explode(':', $key, 2)[1];
                $line = $this->one('SELECT preorder_batch_id FROM cart_lines WHERE buyer_id=? AND product_id=? AND fulfillment_preference=?',
                    [$buyer, $product, $preference]);
                if ($line && $line['preorder_batch_id'] === null) {
                    $this->query('UPDATE cart_lines SET quantity=quantity+?,revision=? WHERE buyer_id=? AND product_id=? AND fulfillment_preference=?',
                        [$quantity, bin2hex(random_bytes(16)), $buyer, $product, $preference]);
                    continue;
                }
                if ($line) {
                    $skipped++;
                    continue;
                }
                if ($remaining <= 0) {
                    $skipped++;
                    continue;
                }
                $insert = $this->query('INSERT INTO cart_lines (buyer_id,product_id,quantity,revision,fulfillment_preference,selected)
                    SELECT ?,p.id,?,?,?,? FROM products p WHERE p.id=?',
                    [$buyer, $quantity, bin2hex(random_bytes(16)), $preference, (int) ($selections[$key] ?? true), $product]);
                $remaining -= $insert->rowCount();
                $skipped += 1 - $insert->rowCount();
            }
            if ($token !== null) {
                $this->query('INSERT INTO buyer_cart_imports (buyer_id,token,skipped) VALUES (?,?,?)', [$buyer, $token, $skipped]);
            }
            return $skipped;
        });
    }

    private function lockCart(int $buyer): void
    {
        $this->one('SELECT id FROM users WHERE id=? FOR UPDATE', [$buyer]);
    }

    private function selectedCart(int $buyer): array
    {
        $lines = $this->rows('SELECT c.product_id,c.quantity,c.revision,c.preorder_batch_id,c.fulfillment_preference
            FROM cart_lines c JOIN products p ON p.id=c.product_id JOIN shops s ON s.id=p.shop_id
            LEFT JOIN product_releases r ON r.id=p.release_id LEFT JOIN preorder_batches b ON b.id=c.preorder_batch_id
            WHERE c.buyer_id=? AND c.selected=1 AND ' . self::CART_ON_SALE . ' ORDER BY c.product_id,c.fulfillment_preference', [$buyer]);
        $cart = $revisions = $preorders = [];
        foreach ($lines as $line) {
            $key = self::cartLineKey((int) $line['product_id'], $line['fulfillment_preference']);
            $cart[$key] = (int) $line['quantity'];
            $revisions[$key] = $line['revision'];
            if ($line['preorder_batch_id'] !== null) {
                $preorders[$key] = (int) $line['preorder_batch_id'];
            }
        }
        ksort($revisions, SORT_NATURAL);
        return [$cart, $revisions, $preorders];
    }

    public static function allocate(int $amount, array $weights): array
    {
        if (!$amount) {
            return array_fill_keys(array_keys($weights), 0);
        }
        $total = array_sum($weights);
        $parts = [];
        foreach ($weights as $id => $weight) {
            $parts[$id] = intdiv($amount * $weight, $total);
        }
        $remainder = $amount - array_sum($parts);
        krsort($weights, SORT_NUMERIC);
        foreach ($weights as $id => $weight) {
            $extra = min($remainder, $weight - $parts[$id]);
            $parts[$id] += $extra;
            $remainder -= $extra;
            if ($remainder === 0) {
                break;
            }
        }
        return $parts;
    }

    private function priceCart(
        ?int $buyer, array $cart, string $channel, string $destination, ?int $coupon, bool $lock, array $pickupLocations, array $preorders,
        int $points, array $fulfillment = [], ?string $region = null,
    ): array {
        $mixed = $channel === 'mixed';
        $destination = $channel === 'store' ? '门店自提' : trim($destination);
        if (!in_array($channel, ['web', 'store', 'mixed'], true) || $destination === '' || strlen($destination) > 250
            || !$cart || count($cart) > 30 || ($channel === 'web' && $pickupLocations)) {
            throw new RuleViolation('请选择履约方式，配送需填写地址，购物车最多容纳 30 种 SKU。');
        }
        if ($mixed && (array_diff_key($cart, $fulfillment) || array_diff_key($fulfillment, $cart)
                || !in_array('web', $fulfillment, true) || !in_array('store', $fulfillment, true))) {
            throw new RuleViolation('请为每件已选商品指定履约方式，混合结算须包含配送和自提。');
        }
        if (array_diff_key($preorders, $cart)) {
            throw new RuleViolation('预售批次与当前商品不符，请刷新。');
        }
        $member = $buyer === null ? null
            : $this->one('SELECT member_level FROM users WHERE id=?' . ($lock ? ' FOR SHARE' : ''), [$buyer]);
        $hasMemberPrice = ($member['member_level'] ?? null) === 'plus';
        $activeVenue = $buyer === null ? null : $this->currentVenue();
        ksort($cart, SORT_NATURAL);
        $items = $shops = $requiredPickupLocations = [];
        $allocated = $batchUnits = $offerUnits = $preorderGroups = [];
        foreach ($this->pricingCartLines($cart, $channel, $fulfillment, $preorders) as $id => $line) {
            ['product' => $productId, 'quantity' => $quantity, 'mode' => $mode, 'batch' => $batchId] = $line;
            $product = $this->one("SELECT p.id,p.shop_id,p.sku,p.name,p.price,p.stock,p.reserved,p.release_id,
                r.delivery,r.pickup,r.category_id,r.member_price
                FROM products p JOIN product_releases r ON r.id=p.release_id WHERE p.id=? AND p.status='active'"
                . ($lock ? ' FOR UPDATE' : ''), [$productId]);
            $shop = $product ? $this->one("SELECT id,commission_bps FROM shops WHERE id=? AND status='active'"
                . ($lock ? ' FOR UPDATE' : ''),
                [$product['shop_id']]) : null;
            if (!$shop) {
                throw new RuleViolation('商品已下架或店铺已停业，请更新购物车。');
            }
            if (!$product[$mode === 'web' ? 'delivery' : 'pickup']) {
                throw new RuleViolation('有商品不支持当前履约方式，请调整商品或渠道。');
            }
            if ($batchId === null && (int) $product['stock'] - (int) $product['reserved'] < $quantity) {
                throw new InventoryUnavailable($product['name'] . '可用库存不足，最多可购 ' . max(0, $product['stock'] - $product['reserved']) . ' 件。');
            }
            $shopId = (int) $shop['id'];
            $group = $mixed ? "$shopId:$mode" : $shopId;
            if (!isset($shops[$group])) {
                $shops[$group] = ['warehouses' => [], 'shipping' => 0, 'total' => 0];
                if ($mixed) {
                    $shops[$group] += ['shop_id' => $shopId, 'channel' => $mode];
                }
                if ($mode === 'store') {
                    $location = $pickupLocations[$shopId] ?? null;
                    if (!is_int($location) || $location < 1) {
                        throw new RuleViolation('请为购物车中的每家店铺选择自提门店。');
                    }
                    $shops[$group]['pickup'] = $this->pickupSelection($shopId, $location, $lock);
                    $requiredPickupLocations[$shopId] = $location;
                }
            }
            $price = (int) $product['price'];
            $pickupWarehouse = $shops[$group]['pickup']['warehouse_id'] ?? null;
            $batch = null;
            if ($batchId !== null) {
                $batchUnits[$batchId] = ($batchUnits[$batchId] ?? 0) + $quantity;
                $batch = $this->selectPreorder($productId, $batchId, $batchUnits[$batchId], $lock);
            }
            if ($batch && $pickupWarehouse !== null && $batch['warehouse_id'] !== $pickupWarehouse) {
                throw new RuleViolation('该预售批次无法在所选门店提货，请选择其对应门店。');
            }
            if ($batch) {
                $allocation = [$batch['warehouse_id'] => $quantity];
            } else {
                $alreadyAllocated = $allocated[$productId] ?? [];
                try {
                    $allocation = $this->allocateWarehouses($productId, $quantity, $pickupWarehouse, $lock, $alreadyAllocated);
                } catch (InventoryUnavailable $error) {
                    $methods = $pickupWarehouse === null ? []
                        : $this->pickupStockAlternatives($product, $quantity, $pickupWarehouse, $alreadyAllocated);
                    if (!$methods) {
                        throw $error;
                    }
                    throw new InventoryUnavailable($error->getMessage() . ' 仍可选择' . implode('、', $methods) . '。');
                }
                foreach ($allocation as $warehouse => $units) {
                    $allocated[$productId][$warehouse] = ($allocated[$productId][$warehouse] ?? 0) + $units;
                }
            }
            $items[$id] = [
                'shop' => $shopId, 'sku' => $product['sku'], 'name' => $product['name'], 'release_id' => (int) $product['release_id'],
                'category_id' => $product['category_id'] === null ? null : (int) $product['category_id'],
                'quantity' => $quantity, 'list_price' => $price,
                'unit_price' => $hasMemberPrice ? (int) ($product['member_price'] ?? $price) : $price,
                'fee_bps' => (int) $shop['commission_bps'], 'allocation' => $allocation,
            ];
            if (is_string($id)) {
                $items[$id]['product_id'] = $productId;
            }
            if ($batch) {
                $items[$id]['preorder'] = $batch;
                $preorderGroups[$group] = true;
            }
            if ($activeVenue && !$batch) {
                $offerQuantity = ($offerUnits[$productId] ?? 0) + $quantity;
                $deal = $this->availableVenueOffer((int) $activeVenue['id'], $productId, (int) $product['release_id'], $offerQuantity, $lock);
                if ($deal && (int)$deal['price'] < $items[$id]['unit_price']) {
                    $items[$id]['venue_offer'] = $deal;
                    $items[$id]['unit_price'] = (int)$deal['price'];
                    $offerUnits[$productId] = $offerQuantity;
                }
            }
            if ($mixed) {
                $items[$id]['fulfillment_group'] = $group;
            }
            foreach ($allocation as $warehouse => $units) {
                $shops[$group]['warehouses'][$warehouse] = ($shops[$group]['warehouses'][$warehouse] ?? 0) + $units;
            }
        }
        if (!$mixed && array_diff_key($pickupLocations, $requiredPickupLocations)) {
            throw new RuleViolation('自提门店选择与当前购物车不符，请刷新。');
        }
        if ($mixed) {
            $pickupLocations = $requiredPickupLocations;
        }
        $offer = $buyer === null ? ['promotion' => null, 'prices' => [], 'parts' => []]
            : $this->pricePromotion($buyer, $items, $coupon, $lock);
        $subtotal = $memberSavings = $venueSavings = 0;
        $discount = array_sum($offer['parts']);
        $goods = [];
        foreach ($items as $id => &$item) {
            $item['unit_price'] = $offer['prices'][$id] ?? $item['unit_price'];
            $item['discount'] = $offer['parts'][$id] ?? 0;
            $subtotal += $item['unit_price'] * $item['quantity'];
            $saving = ($item['list_price'] - $item['unit_price']) * $item['quantity'];
            if (isset($item['venue_offer'])) {
                $venueSavings += $saving;
            } else {
                $memberSavings += $saving;
            }
            $net = $item['unit_price'] * $item['quantity'] - $item['discount'];
            $goods[$id] = $net;
            $item['commission'] = intdiv($net * $item['fee_bps'], 10_000);
            $shops[$item['fulfillment_group'] ?? $item['shop']]['total'] += $net;
        }
        unset($item);
        foreach ($shops as $group => &$shop) {
            $shopId = $shop['shop_id'] ?? $group;
            if (!isset($shop['pickup'])) {
                $shop = array_replace($shop, $this->deliveryFreight($shopId, $shop['total'], $shop['warehouses'], $lock, $region,
                    !isset($preorderGroups[$group])));
                $shop['total'] += $shop['shipping'];
            } elseif ($commitment = $this->pickupCommitment($shopId, $lock)) {
                $shop['delivery_commitment'] = $commitment;
            }
        }
        unset($shop);
        $loyalty = $buyer === null ? null : $this->loyaltyQuote($buyer, $points, $goods, $lock);
        if ($loyalty !== null) {
            foreach ($loyalty['parts'] as $id => $spent) {
                $earned = intdiv(($goods[$id] - $spent) * $loyalty['rate'], 100);
                $items[$id]['points_spent'] = $spent;
                $items[$id]['points_earned'] = $earned;
                $shops[$items[$id]['fulfillment_group'] ?? $items[$id]['shop']]['total'] -= $spent;
                $loyalty['earned'] += $earned;
            }
            unset($loyalty['rate'], $loyalty['parts']);
        }
        $shipping = array_sum(array_column($shops, 'shipping'));
        ksort($shops);
        return [
            'cart' => $cart, 'channel' => $channel, 'destination' => $destination, 'coupon' => $coupon, 'promotion' => $offer['promotion'],
            'pickup_locations' => $pickupLocations, 'preorders' => $preorders,
            'items' => $items, 'shops' => $shops, 'subtotal' => $subtotal,
            'member_savings' => $memberSavings, 'discount' => $discount, 'shipping' => $shipping,
            'total' => $subtotal - $discount - $points + $shipping,
        ] + ($venueSavings ? ['venue_savings' => $venueSavings] : [])
            + ($loyalty === null ? [] : ['loyalty' => $loyalty]) + ($mixed ? ['fulfillment' => $fulfillment] : []);
    }

    private function pricingCartLines(array $cart, string $channel, array $fulfillment, array $preorders): array
    {
        $byProduct = [];
        foreach ($cart as $key => $quantity) {
            $product = self::cartLineProduct($key);
            $mode = $channel === 'mixed' ? $fulfillment[$key] : $channel;
            if (!in_array($mode, ['web', 'store'], true) || (is_string($key) && $key !== self::cartLineKey($product, $mode))) {
                throw new RuleViolation('结算方式与购物车偏好不符，请调整履约方式或先在购物车修改偏好。');
            }
            $batch = $preorders[$key] ?? null;
            if (array_key_exists($key, $preorders) && (!is_int($batch) || $batch < 1)) {
                throw new RuleViolation('请选择有效的预售批次。');
            }
            $previous = $byProduct[$product][$mode] ?? null;
            if ($previous && $previous['batch'] !== $batch) {
                throw new RuleViolation('同一规格的现货和不同预售批次需分别结算。');
            }
            if (!is_int($quantity) || $quantity < 1 || $quantity > 99 - ($previous['quantity'] ?? 0)) {
                throw new RuleViolation('同一规格在同一种履约方式下单次最多购买 99 件，请修改购物车数量。');
            }
            $byProduct[$product][$mode] = ['key' => $previous['key'] ?? $key, 'product' => $product, 'mode' => $mode,
                'batch' => $batch, 'quantity' => $quantity + ($previous['quantity'] ?? 0)];
        }
        $lines = [];
        foreach ($byProduct as $modes) {
            // A pickup line has one feasible warehouse. Reserve its share before distributing the delivery line.
            foreach (['store', 'web'] as $mode) {
                if (isset($modes[$mode])) {
                    $lines[$modes[$mode]['key']] = $modes[$mode];
                }
            }
        }
        return $lines;
    }

    public function quote(
        int $buyer, array $cart, string $channel, string $destination, ?int $coupon = null, array $pickupLocations = [], array $preorders = [],
        int $points = 0,
    ): array {
        $this->actor($buyer, 'buyer');
        return $this->recordQuote($buyer, $this->priceCart($buyer, $cart, $channel, $destination, $coupon, false, $pickupLocations,
            $preorders, $points));
    }

    public function quoteCart(
        int $buyer, string $channel, string $destination, ?int $coupon = null, array $pickupLocations = [], int $points = 0,
        array $fulfillment = [], ?array $delivery = null,
    ): array
    {
        $this->actor($buyer, 'buyer');
        return $this->transaction(function () use ($buyer, $channel, $destination, $coupon, $pickupLocations, $points, $fulfillment, $delivery): array {
            $this->lockCart($buyer);
            [$cart, $revisions, $preorders] = $this->selectedCart($buyer);
            if (!$cart) {
                throw new RuleViolation('请先勾选要结算的商品。');
            }
            $fulfillment = array_intersect_key($fulfillment, $cart);
            $shipping = $this->checkoutDeliveryAddress($buyer, $channel, $delivery);
            if ($shipping !== null) {
                $destination = $shipping['region_name'] . ' ' . $shipping['detail'];
            }
            $snapshot = $this->priceCart($buyer, $cart, $channel, $destination, $coupon, false, $pickupLocations, $preorders, $points,
                $fulfillment, $shipping['region_code'] ?? null);
            if ($shipping !== null) {
                $snapshot['shipping_address'] = $shipping;
            }
            $snapshot['cart_revisions'] = $revisions;
            return $this->recordQuote($buyer, $snapshot);
        });
    }

    private function recordQuote(int $buyer, array $snapshot): array
    {
        $token = bin2hex(random_bytes(16));
        $this->query('INSERT INTO quotes (token,buyer_id,snapshot,expires_at)
            VALUES (?,?,?,UTC_TIMESTAMP() + INTERVAL 10 MINUTE)',
            [$token, $buyer, json_encode($snapshot, JSON_THROW_ON_ERROR)]);
        return ['token' => $token] + $snapshot;
    }

    public function place(int $buyer, string $token, bool $requireCartQuote = false): int
    {
        return $this->placeQuote($buyer, $token, $requireCartQuote, false);
    }

    public function confirmCartQuote(int $buyer, string $token): int|array
    {
        return $this->placeQuote($buyer, $token, true, true);
    }

    private function placeQuote(int $buyer, string $token, bool $requireCartQuote, bool $refresh, ?string $directDraft = null): int|array
    {
        $this->actor($buyer, 'buyer');
        $result = $this->transaction(function () use ($buyer, $token, $requireCartQuote, $refresh, $directDraft): int|array|RuleViolation {
            $this->lockCart($buyer);
            $draft = $directDraft !== null ? $this->lockDirectCheckout($buyer, $directDraft) : null;
            if ($draft && $draft['quote_token'] !== $token) {
                throw new RuleViolation('本次购买已有新的报价，请查看后再确认。');
            }
            $quote = $this->one('SELECT *, expires_at <= UTC_TIMESTAMP() AS expired
                FROM quotes WHERE token=? AND buyer_id=? FOR UPDATE', [$token, $buyer]);
            if (!$quote) {
                throw new RuleViolation('报价不存在。');
            }
            $snapshot = json_decode($quote['snapshot'], true, flags: JSON_THROW_ON_ERROR);
            unset($snapshot['previous']);
            if (($snapshot['direct_draft'] ?? null) !== $directDraft) {
                throw new RuleViolation('报价与本次购买不符。');
            }
            if ($quote['order_id']) {
                return (int) $quote['order_id'];
            }
            if ($draft && $draft['expired']) {
                throw new RuleViolation('本次购买已过期，请重新选购。');
            }
            if ($quote['expired'] && !$refresh) {
                throw new RuleViolation('报价已过期，请重新报价。');
            }
            if ($snapshot['channel'] === 'store' && !isset($snapshot['pickup_locations'])) {
                throw new RuleViolation('请选择自提门店并重新计算费用。');
            }
            $snapshot['pickup_locations'] ??= [];
            $snapshot['preorders'] ??= [];
            $cartRevisions = $snapshot['cart_revisions'] ?? null;
            unset($snapshot['cart_revisions']);
            if ($requireCartQuote && $cartRevisions === null) {
                throw new RuleViolation('请重新计算购物车费用。');
            }
            if ($cartRevisions !== null) {
                [, $revisions] = $this->selectedCart($buyer);
                ksort($cartRevisions, SORT_NATURAL);
                if ($cartRevisions !== $revisions) {
                    throw new RuleViolation('购物车内容已变化，请重新计算费用。');
                }
            }
            $shopIds = $snapshot['channel'] === 'mixed' ? array_unique(array_column($snapshot['shops'], 'shop_id')) : array_keys($snapshot['shops']);
            sort($shopIds, SORT_NUMERIC);
            // Match catalog edits and shop suspension: lock shops before inventory.
            foreach ($shopIds as $shop) {
                $currentShop = $this->one('SELECT status FROM shops WHERE id=? FOR UPDATE', [$shop]);
                if (($currentShop['status'] ?? null) !== 'active') {
                    throw new RuleViolation('购物车内有店铺暂停营业，请更新购物车。');
                }
            }
            try {
                $shipping = $snapshot['shipping_address'] ?? null;
                if ($shipping !== null) {
                    $this->deliveryRegionName($shipping['region_code'], true);
                }
                $current = $this->priceCart($buyer, $snapshot['cart'], $snapshot['channel'], $snapshot['destination'],
                    $snapshot['coupon'] ?? null, true, $snapshot['pickup_locations'], $snapshot['preorders'],
                    $snapshot['loyalty']['spent'] ?? 0, $snapshot['fulfillment'] ?? [], $shipping['region_code'] ?? null);
                if ($shipping !== null) {
                    $current['shipping_address'] = $shipping;
                }
            } catch (RuleViolation $error) {
                if ($directDraft !== null && ($error instanceof InventoryUnavailable || $error instanceof FreightUnavailable
                    || $error instanceof DeliveryAddressViolation)) {
                    $this->invalidateDirectQuote($directDraft, $token);
                    return $error;
                }
                if ($snapshot['channel'] !== 'mixed' && !($error instanceof FreightUnavailable)) {
                    throw $error;
                }
                $this->query('UPDATE quotes SET expires_at=UTC_TIMESTAMP() WHERE token=? AND expires_at>UTC_TIMESTAMP()', [$token]);
                return $error;
            }
            if ($directDraft !== null) {
                $current['direct_draft'] = $directDraft;
            }
            // MySQL JSON normalizes object key order.
            if ($quote['expired'] || $snapshot != $current) {
                if ($refresh) {
                    $this->query('UPDATE quotes SET expires_at=UTC_TIMESTAMP() WHERE token=? AND expires_at>UTC_TIMESTAMP()', [$token]);
                    if ($directDraft !== null) {
                        $current['previous'] = $snapshot;
                    } else {
                        $current['cart_revisions'] = $cartRevisions;
                    }
                    $replacement = $this->recordQuote($buyer, $current);
                    if ($directDraft !== null) {
                        $this->query('UPDATE direct_checkout_drafts SET quote_token=?,expires_at=UTC_TIMESTAMP() + INTERVAL 30 MINUTE WHERE id=?',
                            [$replacement['token'], $directDraft]);
                    }
                    return $replacement + ['previous' => $snapshot];
                }
                throw new RuleViolation('商品、价格、运费、积分规则或分仓结果已变化，请重新报价。');
            }
            if ($current['total'] > 0 && $this->paymentChannels->checkoutProvider === null && !demoEnabled()) {
                throw new RuleViolation('结账暂未配置支付渠道，请联系平台。');
            }
            $order = $this->storeOrder($buyer, $current);
            if ($cartRevisions !== null) {
                $placeholders = implode(',', array_fill(0, count($cartRevisions), '?'));
                $this->query("DELETE FROM cart_lines WHERE buyer_id=? AND revision IN ($placeholders)", [$buyer, ...array_values($cartRevisions)]);
            }
            $this->query('UPDATE quotes SET order_id=? WHERE token=?', [$order, $token]);
            $this->audit($buyer, 'order.placed', $order, ['channel' => $current['channel'], 'total' => $current['total']]);
            if ($current['total'] === 0) {
                $this->confirmPayment($order, 'zero-total-' . $order, 0, 'promotion', $buyer);
            }
            return $order;
        });
        if ($result instanceof RuleViolation) {
            throw $result;
        }
        return $result;
    }

    // The calling transaction owns the shop, product and allocation locks.
    private function storeOrder(int $buyer, array $current): int
    {
        $loyalty = $current['loyalty'] ?? null;
        $order = $this->insert('INSERT INTO orders (buyer_id,channel,subtotal,discount,shipping,total,destination,payment_token,
            promotion_revision_id,loyalty_revision_id,points_spent,points_earned,payment_provider,expires_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP() + INTERVAL 15 MINUTE)', [
            $buyer, $current['channel'], $current['subtotal'], $current['discount'], $current['shipping'],
            $current['total'], $current['destination'], bin2hex(random_bytes(16)), $current['promotion']['revision_id'] ?? null,
            $loyalty['revision_id'] ?? null, $loyalty['spent'] ?? 0, $loyalty['earned'] ?? 0,
            $current['total'] > 0 ? $this->paymentChannels->checkoutProvider : null,
        ]);
        if (isset($current['shipping_address'])) {
            $shipping = $current['shipping_address'];
            $this->query('INSERT INTO order_shipping_addresses (order_id,address_id,recipient,phone,region_code,region_name,detail)
                VALUES (?,?,?,?,?,?,?)', [$order, $shipping['address_id'], $shipping['recipient'], $shipping['phone'],
                $shipping['region_code'], $shipping['region_name'], $shipping['detail']]);
        }
        if ($current['coupon'] !== null) {
            $this->query('UPDATE coupon_claims SET order_id=? WHERE buyer_id=? AND promotion_id=?', [$order, $buyer, $current['coupon']]);
        }
        $merchantOrders = [];
        foreach ($current['shops'] as $group => $totals) {
            $shop = $totals['shop_id'] ?? $group;
            $mode = $totals['channel'] ?? $current['channel'];
            $commitment = isset($totals['delivery_commitment'])
                ? json_encode($totals['delivery_commitment'], JSON_THROW_ON_ERROR) : null;
            $merchantOrders[$group] = $this->insert('INSERT INTO merchant_orders
                (order_id,shop_id,total,shipping,placed_at,freight_policy_revision_id,fulfillment_channel,delivery_commitment)
                SELECT id,?,?,?,created_at,?,?,? FROM orders WHERE id=?',
                [$shop, $totals['total'], $totals['shipping'], $totals['freight_policy_revision_id'] ?? null, $mode, $commitment, $order]);
            if (isset($totals['pickup'])) {
                $location = $totals['pickup'];
                $this->query('INSERT INTO order_pickups (merchant_order_id,pickup_location_id,location_name,location_address,opening_hours)
                    VALUES (?,?,?,?,?)', [$merchantOrders[$group], $location['id'], $location['name'], $location['address'],
                    $location['opening_hours'] ?? null]);
            }
        }
        foreach ($current['items'] as $key => $item) {
            $product = $item['product_id'] ?? $key;
            $line = $this->insert('INSERT INTO order_items
                (merchant_order_id,product_id,sku,name,quantity,unit_price,discount,commission,product_release_id,list_price,
                 points_spent,points_earned) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
                [$merchantOrders[$item['fulfillment_group'] ?? $item['shop']], $product, $item['sku'], $item['name'], $item['quantity'],
                    $item['unit_price'], $item['discount'], $item['commission'], $item['release_id'], $item['list_price'],
                    $item['points_spent'] ?? 0, $item['points_earned'] ?? 0]);
            if (isset($item['preorder'])) {
                $this->reservePreorder($line, $item['preorder']['id'], $item['quantity']);
            } else {
                $this->reserveInventory($line, $product, $item['allocation']);
            }
            if (isset($item['venue_offer'])) {
                $offerId = $item['venue_offer']['id'];
                $updated = $this->query('UPDATE venue_offers SET used=used+? WHERE id=? AND quota-used>=?',
                    [$item['quantity'],$offerId,$item['quantity']]);
                if (!$updated->rowCount()) { throw new RuleViolation('活动名额已变化，请重新报价。'); }
                $this->query('INSERT INTO venue_order_allocations (item_id,offer_id,quantity,saving) VALUES (?,?,?,?)',
                    [$line,$offerId,$item['quantity'],($item['list_price']-$item['unit_price'])*$item['quantity']]);
            }
        }
        if ($loyalty !== null) {
            $this->reserveOrderPoints($order, $buyer, $loyalty);
        }
        return $order;
    }

    public function demoPay(int $buyer, int $orderId, string $reference, int $amount): int
    {
        if (!demoEnabled()) {
            throw new RuleViolation('演示支付未启用。');
        }
        $this->actor($buyer, 'buyer');
        if (!preg_match('/^[a-z0-9_-]{1,80}$/iD', $reference)) {
            throw new RuleViolation('支付流水编号无效。');
        }
        return $this->transaction(function () use ($buyer, $orderId, $reference, $amount): int {
            $order = $this->one('SELECT *, expires_at <= UTC_TIMESTAMP() AS expired
                FROM orders WHERE id=? AND buyer_id=? FOR UPDATE', [$orderId, $buyer]);
            if (!$order || $order['payment_provider'] !== null || (int) $order['total'] !== $amount) {
                throw new RuleViolation('订单或支付金额无效。');
            }
            $paid = $this->one('SELECT id,reference,provider FROM payments WHERE order_id=?', [$orderId]);
            if ($paid) {
                if ($paid['provider'] !== 'demo' || $paid['reference'] !== $reference) {
                    throw new RuleViolation('该订单已使用其他流水支付。');
                }
                return (int) $paid['id'];
            }
            if ($order['status'] !== 'unpaid' || $order['expired']) {
                throw new RuleViolation('该订单已失效。');
            }
            return $this->confirmPayment($orderId, $reference, $amount, 'demo', $buyer);
        });
    }

    private function confirmPayment(int $order, string $reference, int $amount, string $provider, ?int $actor): int
    {
        try {
            $payment = $this->insert('INSERT INTO payments (order_id,reference,amount,provider) VALUES (?,?,?,?)',
                [$order, $reference, $amount, $provider]);
        } catch (PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) === 1062) {
                throw new RuleViolation('支付流水已使用。');
            }
            throw $error;
        }
        $this->orderInventory($order, true);
        $this->query("UPDATE orders SET status='paid' WHERE id=?", [$order]);
        $this->query("UPDATE merchant_orders SET status='ready' WHERE order_id=?", [$order]);
        $this->query('UPDATE coupon_claims SET redeemed_at=UTC_TIMESTAMP() WHERE order_id=? AND redeemed_at IS NULL', [$order]);
        $this->settleOrderPoints($order, true);
        $this->attributeVenuePayment($order);
        $this->audit($actor, 'payment.recorded', $order, ['payment_id' => $payment, 'amount' => $amount, 'provider' => $provider]);
        return $payment;
    }

    public static function validSandboxFields(string $token, string $reference, string $currency, int $amount): bool
    {
        return preg_match('/^[a-f0-9]{32}$/D', $token) === 1
            && self::validCaptureDetails($reference, $currency, $amount);
    }

    private static function validPaymentReference(string $reference): bool
    {
        return preg_match('/^[a-z0-9_-]{1,80}$/iD', $reference) === 1;
    }

    private static function validCaptureDetails(string $reference, string $currency, int $amount): bool
    {
        return self::validPaymentReference($reference)
            && preg_match('/^[A-Z]{3}$/D', $currency) === 1
            && $amount >= 1 && $amount <= 1_000_000_000_000;
    }

    public function recordSandboxReceipt(string $token, string $reference, string $currency, int $amount, string $digest): array
    {
        if (!demoEnabled() || !self::validSandboxFields($token, $reference, $currency, $amount)
            || !preg_match('/^[a-f0-9]{64}$/D', $digest)) {
            throw new RuleViolation('支付回执格式无效或沙箱未启用。');
        }
        return $this->recordCapture('sandbox', $token, $reference, $currency, $amount, $digest);
    }

    private function recordCapture(string $provider, string $token, string $reference, string $currency, int $amount, string $digest): array
    {
        return $this->transaction(function () use ($provider, $token, $reference, $currency, $amount, $digest): array {
            $this->query('INSERT INTO payment_receipts (provider,reference,payment_token,currency,amount,payload_sha256)
                VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id=id', [$provider, $reference, $token, $currency, $amount, $digest]);
            $receipt = $this->one('SELECT * FROM payment_receipts WHERE provider=? AND reference=? FOR UPDATE', [$provider, $reference]);
            if (!hash_equals($receipt['payload_sha256'], $digest) || $receipt['payment_token'] !== $token
                || $receipt['currency'] !== $currency || (int) $receipt['amount'] !== $amount) {
                throw new RuleViolation('该渠道流水对应的回执内容已存在。');
            }
            $id = (int) $receipt['id'];
            if ($receipt['status'] !== 'processing') {
                return $this->receiptResult($id, $receipt);
            }

            $order = $this->one('SELECT id,status,total,payment_provider,expires_at<=UTC_TIMESTAMP() AS expired
                FROM orders WHERE payment_token=? FOR UPDATE', [$token]);
            $orderId = $order ? (int) $order['id'] : null;
            $payment = null;
            $reason = null;
            switch (true) {
                case !$order:
                    $status = 'needs_review';
                    $reason = 'unknown_intent';
                    break;
                case $order['payment_provider'] !== ($provider === 'sandbox' ? null : $provider):
                    $status = 'needs_review';
                    $reason = 'channel_mismatch';
                    break;
                case $currency !== 'CNY' || (int) $order['total'] !== $amount:
                    $status = 'needs_review';
                    $reason = 'amount_or_currency_mismatch';
                    break;
                case $order['status'] === 'paid':
                    $status = 'refund_required';
                    $reason = 'duplicate_charge';
                    break;
                case $order['status'] === 'cancelled' || $order['expired']:
                    if ($order['status'] === 'unpaid') {
                        $this->closeUnpaidOrder($orderId, null, true);
                    }
                    $status = 'refund_required';
                    $reason = 'late_capture';
                    break;
                default:
                    $status = 'accepted';
                    $payment = $this->confirmPayment($orderId, $reference, $amount, $provider, null);
                    break;
            }
            $this->query('UPDATE payment_receipts SET status=?,failure_code=?,order_id=?,payment_id=? WHERE id=?',
                [$status, $reason, $orderId, $payment, $id]);
            if ($reason !== null) {
                $this->audit(null, 'payment.receipt_exception', $id,
                    ['reason' => $reason, 'order_id' => $orderId, 'provider' => $provider]);
            }
            return $this->receiptResult($id, ['status' => $status, 'payment_id' => $payment]);
        });
    }

    private function receiptResult(int $id, array $receipt): array
    {
        return ['receipt_id' => $id, 'status' => $receipt['status'],
            'payment_id' => $receipt['payment_id'] === null ? null : (int) $receipt['payment_id']];
    }

    public function recordSandboxRefund(int $finance, int $receipt, string $refundReference): void
    {
        $this->actor($finance, 'finance');
        if (!demoEnabled() || !preg_match('/^[a-z0-9_-]{1,80}$/iD', $refundReference)) {
            throw new RuleViolation('请填写有效的沙箱退款回执号。');
        }
        try {
            $this->transaction(function () use ($finance, $receipt, $refundReference): void {
                $row = $this->one("SELECT status,refund_reference FROM payment_receipts WHERE id=? AND provider='sandbox' FOR UPDATE", [$receipt]);
                if ($row && $row['status'] === 'refunded' && $row['refund_reference'] === $refundReference) {
                    return;
                }
                if (!$row || $row['status'] !== 'refund_required') {
                    throw new RuleViolation('回执不存在或当前无需登记退款。');
                }
                $this->query("UPDATE payment_receipts SET status='refunded',refund_reference=?,resolved_at=UTC_TIMESTAMP(),
                    resolved_by=? WHERE id=?", [$refundReference, $finance, $receipt]);
                $this->audit($finance, 'payment.exception_refunded', $receipt, ['reference' => $refundReference]);
            });
        } catch (PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) === 1062) {
                throw new RuleViolation('沙箱退款回执号已使用。');
            }
            throw $error;
        }
    }

    public function cancel(int $orderId, ?int $buyer = null): bool
    {
        if ($buyer !== null) {
            $this->actor($buyer, 'buyer');
        }
        return $this->transaction(function () use ($orderId, $buyer): bool {
            $order = $this->one('SELECT buyer_id,status,expires_at <= UTC_TIMESTAMP() AS expired
                FROM orders WHERE id=? FOR UPDATE', [$orderId]);
            if (!$order || ($buyer !== null && (int) $order['buyer_id'] !== $buyer)) {
                throw new RuleViolation('订单不存在。');
            }
            if ($order['status'] !== 'unpaid' || ($buyer === null && !$order['expired'])) {
                return false;
            }
            $this->closeUnpaidOrder($orderId, $buyer, (bool) $order['expired']);
            return true;
        });
    }

    private const ORDER_CLOSURE_COLUMNS = "CASE
        WHEN JSON_UNQUOTE(JSON_EXTRACT(closure.details,'$.expired'))='true' THEN 'expired'
        WHEN closure.actor_id IS NOT NULL THEN 'buyer'
        WHEN closure.id IS NOT NULL THEN 'channel' END AS close_reason,
        closure.created_at AS closed_at,
        GREATEST(0,TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(),o.expires_at)) AS seconds_to_pay";

    private const ORDER_CLOSURE_JOIN = "LEFT JOIN audit_log closure ON closure.id=(
        SELECT entry.id FROM audit_log entry WHERE entry.action='order.cancelled' AND entry.entity_id=o.id
        ORDER BY entry.id DESC LIMIT 1) AND o.status='cancelled'";

    private function closeUnpaidOrder(int $order, ?int $actor, bool $expired): void
    {
        $this->orderInventory($order, false);
        $this->releaseVenueQuota($order);
        $this->query("UPDATE orders SET status='cancelled' WHERE id=?", [$order]);
        $this->query("UPDATE merchant_orders SET status='cancelled' WHERE order_id=?", [$order]);
        $this->query('UPDATE coupon_claims SET order_id=NULL WHERE order_id=? AND redeemed_at IS NULL', [$order]);
        $this->settleOrderPoints($order, false);
        $this->audit($actor, 'order.cancelled', $order, ['expired' => $expired]);
    }

    public function expireOrders(): int
    {
        $count = 0;
        foreach ($this->rows("SELECT id FROM orders WHERE status='unpaid' AND expires_at<=UTC_TIMESTAMP()
            ORDER BY expires_at,id LIMIT 200") as $order) {
            $count += (int) $this->cancel((int) $order['id']);
        }
        return $count;
    }

    private function completeMerchantOrder(array $order, ?int $actor): void
    {
        $id = (int) $order['id'];
        $totals = $this->one('SELECT SUM(commission) AS commission,SUM(points_spent) AS points
            FROM order_items WHERE merchant_order_id=?', [$id]);
        $this->query("UPDATE merchant_orders SET status='fulfilled',fulfilled_at=UTC_TIMESTAMP() WHERE id=?", [$id]);
        $this->query("INSERT INTO ledger (shop_id,merchant_order_id,event_key,kind,gross,commission,platform_points)
            VALUES (?,?,?,'sale',?,?,?)", [$order['shop_id'], $id, 'sale-' . $id, $order['total'],
            (int) $totals['commission'], (int) $totals['points']]);
        $this->audit($actor, 'order.fulfilled', $id);
    }
}
