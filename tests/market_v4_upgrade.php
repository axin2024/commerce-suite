<?php
declare(strict_types=1);

// Run with the V4 checkout for "seed" and "restored", and the upgraded checkout for "resume".
[$script,$phase,$checkout,$manifest] = $argv;
require $checkout . '/src/bootstrap.php';
$db = database();
if (!demoEnabled() || !str_ends_with($db->query('SELECT DATABASE()')->fetchColumn(),'_test')) {
    throw new RuntimeException('Use a disposable seeded demo database.');
}
$app = new Commerce($db);
$buyer = $app->authenticate('buyer@example.test','CommerceDemo-2026');
$north = $app->authenticate('north@example.test','CommerceDemo-2026');
$pond = $app->authenticate('pond@example.test','CommerceDemo-2026');
$sku = (int)$app->catalog('NORTH-01')[0]['id'];
$other = (int)$app->catalog('POND-01')[0]['id'];
$shop = (int)$app->profile($pond)['shop_id'];
$pickup = (int)$app->merchantPickupLocations($pond)[0]['id'];
function fingerprint(PDO $db,string $table,array $columns): string
{
    foreach ([$table,...$columns] as $name) {
        if (!preg_match('/^\w+$/D',$name)) { throw new RuntimeException('Invalid fixture identifier'); }
    }
    $hashes = [];
    foreach ($db->query('SELECT `'.implode('`,`',$columns)."` FROM `$table`") as $row) { $hashes[] = hash('sha256',serialize($row)); }
    sort($hashes,SORT_STRING);
    return hash('sha256',implode('',$hashes));
}
if ($phase === 'seed') {
    $app->setCartLine($buyer,$sku,1,true);
    $app->setCartLine($buyer,$other,1,true);
    $quote = $app->quoteCart($buyer,'mixed','V4 历史收件地址',pickupLocations:[$shop=>$pickup],
        fulfillment:[$sku=>'web',$other=>'store']);
    $paid = $app->place($buyer,$quote['token']);
    $app->demoPay($buyer,$paid,'legacy-mixed',$quote['total']);
    $quote = $app->quote($buyer,[$sku=>1],'web','V4 未付款');
    $pending = $app->place($buyer,$quote['token']);
    $app->setCartLine($buyer,$other,2,false);
    $tables = [];
    foreach ($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        if ($table !== 'schema_migrations') {
            $columns = $db->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN);
            $tables[$table] = ['columns'=>$columns,'digest'=>fingerprint($db,$table,$columns)];
        }
    }
    file_put_contents($manifest,json_encode(['tables'=>$tables,'paid'=>$paid,'pending'=>$pending,'amount'=>$quote['total']],JSON_THROW_ON_ERROR));
    echo 'V4 paid order, unpaid reservation and saved cart captured in '.count($tables)." table digests.\n";
    exit;
}
if (!in_array($phase,['resume','restored'],true)) { throw new RuntimeException('Unknown phase'); }
$before = json_decode(file_get_contents($manifest),true,flags:JSON_THROW_ON_ERROR);
foreach ($before['tables'] as $table=>$snapshot) {
    if (fingerprint($db,$table,$snapshot['columns']) !== $snapshot['digest']) {
        throw new RuntimeException("Legacy records changed: $table");
    }
}
assertSchemaReady($db);
$cart = $app->cartLines($buyer);
if (count($cart) !== 1 || (int)$cart[0]['product_id'] !== $other || (int)$cart[0]['quantity'] !== 2 || $cart[0]['selected']) {
    throw new RuntimeException('Historic cart quantities or selection changed');
}
if ($phase === 'resume' && $cart[0]['fulfillment_preference'] !== 'auto') {
    throw new RuntimeException('Historic cart did not retain automatic fulfillment');
}
$sub = $app->rows("SELECT id FROM merchant_orders WHERE order_id=? AND fulfillment_channel='store'",[$before['paid']])[0]['id'];
$app->preparePickup($pond,$sub,$pickup);
$code = $app->issuePickupCode($buyer,$sub);
if (!$app->redeemPickup($pond,$sub,$pickup,$code)) { throw new RuntimeException('Historic pickup could not be resumed'); }
$app->demoPay($buyer,$before['pending'],"historic-$phase",$before['amount']);
$receipts = $app->rows('SELECT amount FROM payments WHERE order_id=?',[$before['pending']]);
if (count($receipts)!==1 || (int)$receipts[0]['amount']!==$before['amount']) { throw new RuntimeException('Missing payment'); }
echo "$phase: ".count($before['tables'])." matching table digests, historic cart readable, original pickup redeemed and pending order paid.\n";
