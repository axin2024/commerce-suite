<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
$db = database();
if (!demoEnabled() || !str_ends_with($db->query('SELECT DATABASE()')->fetchColumn(), '_test')) {
    throw new RuntimeException('Run on a disposable seeded demo database ending in _test.');
}
$app = new Commerce($db);
$actor = static fn(string $name): int => $app->authenticate("$name@example.test", 'CommerceDemo-2026');
$merchant = $actor('north');
$other = $actor('pond');
$buyer = $actor('buyer');
$admin = $actor('admin');
$warehouse = (int)$app->merchantWarehouses($merchant)[0]['id'];
$shop = (int)$app->profile($merchant)['shop_id'];
$app->setWarehouseAddress($merchant,$warehouse,'北区一号收货仓');
$verify = static function(bool $ok,string $message): void { if (!$ok) { throw new RuntimeException($message); } };
$reject = static function(callable $operation): void {
    try { $operation(); } catch (RuleViolation) { return; }
    throw new RuntimeException('Expected rejected operation');
};
$key = static fn(): string => bin2hex(random_bytes(16));
$makeSku = static function(string $sku,int $price) use ($app,$merchant,$admin): int {
    $revision = $app->submitSku($merchant,0,$sku,'换货外套',$price,8,(int)$app->categories()[0]['id'],
        '换货测试','蓝',$sku,true,true);
    $app->reviewSku($admin,$revision,true);
    return (int)$app->catalog($sku)[0]['id'];
};
$original = $makeSku('EX-ORIG',12000);
$app->publishFreightPolicy($merchant,0,'per_warehouse_v1',0,null);
foreach ([13500,10000,12000] as $price) {
    $sku = $makeSku("EX-$price",$price);
    $quote = $app->quote($buyer,[$original=>1],'web','测试收货地址');
    $verify($quote['total']===12000,'Original checkout has no discount or freight');
    $order = $app->place($buyer,$quote['token']);
    $app->demoPay($buyer,$order,"ex-original-$price",12000);
    $suborder = (int)$app->rows('SELECT id FROM merchant_orders WHERE order_id=? AND shop_id=?',[$order,$shop])[0]['id'];
    $unit = $app->unshippedLines($suborder)[0];
    $item = (int)$unit['id'];
    $app->dispatchShipment($merchant,$suborder,(int)$unit['warehouse_id'],'demo',"EX-$price",[$item=>1],$key());
    $app->recordDelivery('demo',"EX-$price","receipt-$price");
    $request = $key();
    $id = $app->requestExchange($buyer,$item,$sku,$request,$price);
    $verify($id === $app->requestExchange($buyer,$item,$sku,$request,$price),'Retry must retain exchange');
    $reject(fn() => $app->requestExchange($buyer,$item,$sku,$request,$price+1));
    $reject(fn() => $app->requestRefund($buyer,$item,1,'重复售后',$key()));
    $reject(fn() => $app->inspectExchange($other,$id,true,''));
    $app->cancelExchange($buyer,$id);
    $app->cancelExchange($buyer,$id);
    $verify((int)$app->catalogProduct($sku)['reserved'] === 0,'Cancellation releases only once');
    $id = $app->requestExchange($buyer,$item,$sku,$key(),$price);
    $verify((int)$app->catalogProduct($sku)['reserved'] === 1,'Replacement held');
    $app->sendExchangeReturn($buyer,$id,"RETURN-$id");
    $app->inspectExchange($merchant,$id,true,'合格');
    $app->inspectExchange($merchant,$id,true,'合格');
    $verify((int)$app->catalogProduct($original)['stock'] === 8,'Original restocked exactly once');
    if ($price !== 12000) {
        $reject(fn() => $app->shipExchange($merchant,$id,'early'));
        $reject(fn() => $app->reconcileExchange($buyer,$id));
        $app->demoExchangeTransfer($buyer,$id);
        $app->demoExchangeTransfer($buyer,$id);
        $transfer = $app->rows('SELECT t.amount,x.state FROM exchange_demo_transfers t JOIN sale_exchanges x ON x.token=t.token WHERE x.id=?',[$id]);
        $verify(count($transfer) === 1 && (int)$transfer[0]['amount'] === $price-12000 && $transfer[0]['state']==='await_payment',
            'One independently committed transfer before lost acknowledgement');
        $app = new Commerce(database());
        $app->reconcileExchange($buyer,$id);
        $app->reconcileExchange($buyer,$id);
    }
    $reject(fn() => $app->shipExchange($other,$id,"OUT-$id"));
    $app->shipExchange($merchant,$id,"OUT-$id");
    $app->shipExchange($merchant,$id,"OUT-$id");
    $ledger = $app->rows('SELECT gross FROM ledger WHERE merchant_order_id=? AND event_key=?',[$suborder,"exchange-$id"]);
    $verify(count($ledger) === 1 && (int)$ledger[0]['gross'] === $price-12000,'Unique signed settlement amount');
    $replacement = $app->catalogProduct($sku);
    $verify((int)$replacement['stock'] === 7 && (int)$replacement['reserved'] === 0,'Replacement ships exactly once');
    $reject(fn() => $app->requestExchange($buyer,$item,$sku,$key(),$price));
}
echo "Exchange markup, markdown and equal price, unit isolation, lost receipt, repeated delivery and settlement verified.\n";
if (in_array('--browser-fixture', $argv, true)) {
    $quote = $app->quote($buyer,[$original=>1],'web','浏览器换货测试地址');
    $order = $app->place($buyer,$quote['token']);
    $app->demoPay($buyer,$order,'ex-browser-paid',12000);
    $suborder = (int)$app->rows('SELECT id FROM merchant_orders WHERE order_id=?',[$order])[0]['id'];
    $unit = $app->unshippedLines($suborder)[0];
    $app->dispatchShipment($merchant,$suborder,(int)$unit['warehouse_id'],'demo','EX-BROWSER',[(int)$unit['id']=>1],$key());
    $app->recordDelivery('demo','EX-BROWSER','receipt-browser');
}
