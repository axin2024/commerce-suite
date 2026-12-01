<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
$db = database();
if (!demoEnabled() || !str_ends_with($db->query('SELECT DATABASE()')->fetchColumn(),'_test')) {
    throw new RuntimeException('Use a disposable seeded demo database ending in _test.');
}
$app = new Commerce($db);
$clock = static function(string $utc) use ($db): void {
    $db->exec('SET timestamp='.(new DateTimeImmutable($utc,new DateTimeZone('UTC')))->getTimestamp());
};
$check = static function(bool $pass,string $case): void { if (!$pass) { throw new RuntimeException($case); } };
$actor = static fn(string $email): int => $app->authenticate("$email@example.test",'CommerceDemo-2026');
$admin = $actor('admin');
$north = $actor('north');
$pond = $actor('pond');
$northShop = (int)$app->profile($north)['shop_id'];
$pondShop = (int)$app->profile($pond)['shop_id'];
$sku = (int)$app->catalog('NORTH-01')[0]['id'];
$other = (int)$app->catalog('POND-01')[0]['id'];
$warehouse = (int)$app->merchantWarehouses($north)[0]['id'];
$app->setWarehouseAddress($north,$warehouse,'会场退货仓');
$app->adjustStock($north,$sku,12,(int)$app->catalogProduct($sku)['version'],$warehouse);
$cat = (int)$app->categories()[0]['id'];
$revision = $app->submitSku($north,0,'FUNNEL-135','替换件',13500,4,$cat,'替换件','绿','L',true,true);
$app->reviewSku($admin,$revision,true);
$replacement = (int)$app->catalog('FUNNEL-135')[0]['id'];
$clock('2027-02-10 09:00');
$stores = [['name'=>'周末精选','products'=>[$sku,$other]]];
$old = $app->createVenue($admin,'早场漏斗','','UTC','2027-02-10T08:00','2027-02-10T16:00',$sku,$stores);
$app->publishVenue($admin,$old);
$visitor = bin2hex(random_bytes(16));
$app->recordVenueVisit($visitor,null,$old,$sku);
$clock('2027-02-10 10:00');
$venue = $app->createVenue($admin,'午场漏斗','','UTC','2027-02-10T10:00','2027-02-12T16:00',$sku,$stores);
$app->publishVenue($admin,$venue);
$accounts = [];
for ($i=0;$i<10;++$i) {
    $token = $i===0 ? $visitor : bin2hex(random_bytes(16));
    $app->recordVenueVisit($token,null,$venue);
    $app->recordVenueVisit($token,null,$venue);
    if ($i>=4) { continue; }
    $app->recordVenueVisit($token,null,$venue,$sku);
    $account = $app->register("funnel-$i@example.test",'Funnel-Test-2026');
    $accounts[] = $account;
    $app->claimVenueVisits($token,$account);
    $app->setCartLine($account,$sku,1,true);
}
$orders = [];
foreach (array_slice($accounts,0,2) as $i=>$buyer) {
    $quote = $app->quote($buyer,$i===0 ? [$sku=>1,$other=>1] : [$sku=>1],'web','测试收件处');
    $order = $app->place($buyer,$quote['token']);
    $orders[] = $order;
    $app->demoPay($buyer,$order,"funnel-$order",$quote['total']);
    $app->demoPay($buyer,$order,"funnel-$order",$quote['total']);
}
$report = static fn(int $actor,?int $shop=null,?int $v=null): array =>
    $app->venueFunnel($actor,'2027-02-10','2027-02-10',$v ?? $venue,$shop);
$result = $report($admin);
$metrics = $result['totals'];
$check([$metrics['visitors'],$metrics['carts'],$metrics['buyers'],$metrics['orders'],$metrics['conversion']] === [10,4,2,2,20.0],
    '10 visitors, four carts, two distinct paying people and orders, 20 percent');
$check(count($result['details'])===3 && $report($admin,null,$old)['totals']['paid']===0,'Last valid venue receives both shops exactly once');
$check(count($report($pond)['details'])===1 && count($report($north)['details'])===2,'Shop scoped suborders');
try { $report($pond,$northShop); throw new RuntimeException('Cross-shop funnel read'); }
catch (RuleViolation $error) { $check($error->getCode()===403,'Cross-shop response status'); }
$detail = $app->rows('SELECT id FROM merchant_orders WHERE order_id=? AND shop_id=?',[$orders[0],$northShop])[0];
$sub = (int)$detail['id'];
$line = $app->unshippedLines($sub)[0];
$key = static fn(): string => bin2hex(random_bytes(16));
$app->dispatchShipment($north,$sub,(int)$line['warehouse_id'],'demo','FUNNEL-EX',[(int)$line['id']=>1],$key());
$app->recordDelivery('demo','FUNNEL-EX','funnel-delivered');
$exchange = $app->requestExchange($accounts[0],(int)$line['id'],$replacement,$key(),13500);
$app->sendExchangeReturn($accounts[0],$exchange,'F-RET');
$app->inspectExchange($north,$exchange,true,'合格');
$app->demoExchangeTransfer($accounts[0],$exchange);
$app->reconcileExchange($accounts[0],$exchange);
$after = $report($admin)['totals'];
$check($after['paid']===$metrics['paid'] && $after['exchanges']===1500 && $after['net']===$metrics['paid']+1500,'Separate cash difference');
$check($report($pond)['totals']['exchanges']===0,'Other shop cannot see difference');
$clock('2027-02-18 10:01');
$quote = $app->quote($accounts[2],[$sku=>1],'web','归因时段外收件处');
$order = $app->place($accounts[2],$quote['token']);
$app->demoPay($accounts[2],$order,"funnel-$order",$quote['total']);
$check($report($admin)['totals']===$after,'Expired click cannot claim new purchase');
echo "10 visitors, 4 carts, 2 paid, 20% conversion, 3 attributed suborders, signed +1500 exchange, scope and 7-day expiry verified.\n";
