<?php
declare(strict_types=1);

trait ExchangeOperations
{
    public static function exchangeUnitCredit(array $line, int $index): array
    {
        $quantity = (int)$line['quantity'];
        $share = static fn(int $total): int => intdiv($total*$index,$quantity) - intdiv($total*($index-1),$quantity);
        return [
            'points' => $share((int)$line['points_spent']),
            'cash' => $share($quantity*(int)$line['unit_price'] - (int)$line['discount'] - (int)$line['points_spent']),
            'commission' => $share((int)$line['commission']),
        ];
    }

    private function activeExchanges(int $item): array
    {
        return $this->rows("SELECT id,state FROM sale_exchanges WHERE item_id=?
            AND state NOT IN ('cancelled','rejected') ORDER BY id FOR UPDATE", [$item]);
    }

    public function requestExchange(
        int $buyer, int $item, int $replacement, string $key, int $expectedPrice, string $reason = '', array $images = [],
    ): int
    {
        $this->actor($buyer, 'buyer');
        if (!preg_match('/^[a-f0-9]{32}$/D', $key)) { throw new RuleViolation('换货申请号无效。'); }
        $reason = trim($reason);
        if (strlen($reason) > 250 || !preg_match('//u', $reason)) {
            throw new RuleViolation('请核对换货原因。');
        }
        $reason = $reason === '' ? null : $reason;
        $digest = self::evidenceDigest($images);
        return $this->transaction(function () use ($buyer, $item, $replacement, $key, $expectedPrice, $reason, $images, $digest): int {
            $this->one('SELECT id FROM users WHERE id=? FOR UPDATE', [$buyer]);
            $old = $this->one('SELECT * FROM sale_exchanges WHERE buyer_id=? AND request_key=? FOR UPDATE', [$buyer,$key]);
            if ($old) {
                if ((int)$old['item_id'] !== $item || (int)$old['replacement_id'] !== $replacement || (int)$old['replacement_price'] !== $expectedPrice
                    || $old['reason'] !== $reason || $old['evidence_digest'] !== $digest) {
                    throw new RuleViolation('申请编号已用于其他换货条件。');
                }
                return (int)$old['id'];
            }
            $line = $this->one("SELECT i.*,m.shop_id,m.order_id,pay.reference,pay.provider,lr.return_spent
                FROM order_items i JOIN merchant_orders m ON m.id=i.merchant_order_id
                JOIN orders o ON o.id=m.order_id JOIN payments pay ON pay.order_id=o.id
                LEFT JOIN loyalty_revisions lr ON lr.id=o.loyalty_revision_id
                WHERE i.id=? AND o.buyer_id=? AND m.status='fulfilled' FOR UPDATE OF i", [$item,$buyer]);
            if (!$line || (int)$line['product_id'] === $replacement) { throw new RuleViolation('请选择已履约订单及不同的替换规格。'); }
            $exchanges = $this->activeExchanges($item);
            foreach ($exchanges as $exchange) {
                if ($exchange['state'] !== 'shipped') { throw new RuleViolation('请先完成该订单行的在途换货。'); }
            }
            $claims = $this->rows('SELECT ' . self::OPEN_RETURN_QUANTITY . ' AS units FROM refunds r WHERE r.item_id=? FOR UPDATE', [$item]);
            $q = (int)$line['quantity'];
            $index = $q - count($exchanges);
            if ($index <= (int)$line['refunded_quantity'] + array_sum(array_column($claims, 'units'))) {
                throw new RuleViolation('可换数量不足。');
            }
            $sku = $this->one("SELECT p.*,s.commission_bps FROM products p JOIN shops s ON s.id=p.shop_id
                WHERE p.id=? AND p.shop_id=? AND p.status='active' AND s.status='active' FOR UPDATE OF p", [$replacement,$line['shop_id']]);
            if (!$sku || (int)$sku['price'] !== $expectedPrice) { throw new RuleViolation('替换规格不可用或价格已变，请重新选择。'); }
            $warehouse = array_key_first($this->allocateWarehouses($replacement, 1, null, true));
            $address = $this->one('SELECT address FROM warehouses WHERE id=?', [$warehouse])['address'];
            if (!trim((string)$address)) { throw new RuleViolation('请商家先配置寄回仓库地址。'); }
            // Refunds allocate units from the front; each completed exchange claims a unit from the back.
            $credit = self::exchangeUnitCredit($line,$index);
            $points = $credit['points'];
            $cash = $credit['cash'];
            $unusedPoints = max(0,$points-$expectedPrice);
            $delta = max(0,$expectedPrice-$points)-$cash;
            $provider = $line['provider'];
            if ($provider === 'promotion' && $delta > 0) {
                $provider = $this->paymentChannels->checkoutProvider ?? (demoEnabled() ? 'demo' : null);
                if ($provider === null) { throw new RuleViolation('原单为零现金支付，请商家配置补款渠道。'); }
            }
            $feeDelta = intdiv($expectedPrice*(int)$sku['commission_bps'],10000)-$credit['commission'];
            $id = $this->insert("INSERT INTO sale_exchanges (buyer_id,shop_id,item_id,replacement_id,release_id,warehouse_id,
                return_address,request_key,token,original_credit,replacement_price,cash_delta,point_credit,point_restore,commission_delta,
                provider,payment_reference,reason,evidence_digest,state) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'await_return')",
                [$buyer,$line['shop_id'],$item,$replacement,$sku['release_id'],$warehouse,$address,$key,bin2hex(random_bytes(16)),
                 $cash+$points,$expectedPrice,$delta,$unusedPoints,$line['return_spent'] ? $unusedPoints : 0,$feeDelta,
                 $provider,$line['reference'],$reason,$digest]);
            $this->saveAfterSalesEvidence(null, $id, $images);
            $this->query('UPDATE products SET reserved=reserved+1,version=version+1 WHERE id=?', [$replacement]);
            $this->query('UPDATE warehouse_stock SET reserved=reserved+1 WHERE product_id=? AND warehouse_id=?', [$replacement,$warehouse]);
            $this->audit($buyer,'exchange.reserved',$id,['warehouse'=>$warehouse,'difference'=>$delta]);
            return $id;
        });
    }

    private function exchangeForBuyer(int $buyer, int $id, bool $lock = false): array
    {
        $this->actor($buyer,'buyer');
        return $this->one('SELECT * FROM sale_exchanges WHERE id=? AND buyer_id=?' . ($lock ? ' FOR UPDATE' : ''), [$id,$buyer])
            ?? throw new RuleViolation('换货单不存在。');
    }

    private function exchangeForShop(int $merchant, int $id): array
    {
        $shop = $this->shopActor($merchant,'fulfillment')['shop_id'];
        return $this->one('SELECT * FROM sale_exchanges WHERE id=? AND shop_id=? FOR UPDATE', [$id,$shop])
            ?? throw new RuleViolation('本店换货单不存在。');
    }

    private function releaseExchangeUnit(array $row, bool $ship): void
    {
        $product = (int)$row['replacement_id'];
        $warehouse = (int)$row['warehouse_id'];
        $qty = (int)$ship;
        $this->query('UPDATE products SET reserved=reserved-1,stock=stock-?,version=version+1 WHERE id=?', [$qty,$product]);
        $this->query('UPDATE warehouse_stock SET reserved=reserved-1,stock=stock-? WHERE product_id=? AND warehouse_id=?',
            [$qty,$product,$warehouse]);
        if (!$ship) { $this->notifyRestock($product, [$warehouse => 1]); }
    }

    public function sendExchangeReturn(int $buyer, int $id, string $tracking): void
    {
        $tracking = trim($tracking);
        if ($tracking === '' || strlen($tracking)>100) { throw new RuleViolation('请填写寄回承运商和运单号。'); }
        $this->transaction(function () use ($buyer,$id,$tracking): void {
            $row = $this->exchangeForBuyer($buyer,$id,true);
            if ($row['return_tracking'] === $tracking) { return; }
            if ($row['state'] !== 'await_return') { throw new RuleViolation('该换货单不能再登记寄回。'); }
            $this->query("UPDATE sale_exchanges SET state='in_transit',return_tracking=? WHERE id=?", [$tracking,$id]);
        });
    }

    public function cancelExchange(int $buyer, int $id): void
    {
        $this->transaction(function () use ($buyer,$id): void {
            $row = $this->exchangeForBuyer($buyer,$id,true);
            if ($row['state'] === 'cancelled') { return; }
            if ($row['state'] !== 'await_return') { throw new RuleViolation('只有尚未寄回的换货可以取消。'); }
            $this->releaseExchangeUnit($row,false);
            $this->query("UPDATE sale_exchanges SET state='cancelled' WHERE id=?", [$id]);
        });
    }

    public function inspectExchange(int $merchant, int $id, bool $accepted, string $note): void
    {
        $note = trim($note);
        if (strlen($note)>250 || (!$accepted && $note==='')) { throw new RuleViolation('请核对验收说明。'); }
        $this->transaction(function () use ($merchant,$id,$accepted,$note): void {
            $row = $this->exchangeForShop($merchant,$id);
            if ($row['inspected_at'] && ($row['state']!=='rejected') === $accepted && $row['inspection'] === $note) { return; }
            if ($row['state'] !== 'in_transit') { throw new RuleViolation('请先核对买家寄回的包裹。'); }
            if (!$accepted) {
                $this->releaseExchangeUnit($row,false);
                $state = 'rejected';
            } else {
                $line = $this->one('SELECT product_id FROM order_items WHERE id=?', [$row['item_id']]);
                $this->restockReturn((int)$line['product_id'],(int)$row['warehouse_id'],1);
                $state = (int)$row['cash_delta'] === 0 ? 'ready' : 'await_payment';
            }
            $this->query('UPDATE sale_exchanges SET state=?,inspection=?,inspected_at=UTC_TIMESTAMP() WHERE id=?', [$state,$note,$id]);
            if ($state === 'ready') { $this->postExchangeLedger($row); }
            $this->audit($merchant,'exchange.inspected',$id,['accepted'=>$accepted,'warehouse'=>$row['warehouse_id']]);
        });
    }

    private function postExchangeLedger(array $row): void
    {
        $line = $this->one('SELECT i.merchant_order_id,m.order_id FROM order_items i JOIN merchant_orders m ON m.id=i.merchant_order_id WHERE i.id=?',
            [$row['item_id']]);
        $cash = (int)$row['cash_delta'];
        $this->query('INSERT INTO ledger(shop_id,merchant_order_id,event_key,kind,gross,commission,platform_points)
            VALUES(?,?,?,?,?,?,?)', [$row['shop_id'],$line['merchant_order_id'],'exchange-'.$row['id'],$cash<0?'refund':'sale',
            $cash,$row['commission_delta'],-(int)$row['point_credit']]);
        if ((int)$row['point_restore']) {
            $this->query('UPDATE loyalty_accounts SET balance=balance+? WHERE buyer_id=?', [$row['point_restore'],$row['buyer_id']]);
            $this->query("INSERT INTO loyalty_entries(event_key,order_id,kind,balance_delta,held_delta) VALUES(?,?,'restore',?,0)",
                ['exchange-'.$row['id'],$line['order_id'],$row['point_restore']]);
        }
        $this->query('UPDATE sale_exchanges SET settled_at=UTC_TIMESTAMP() WHERE id=?', [$row['id']]);
    }

    private function exchangeIntent(array $row): array
    {
        return ['type'=>(int)$row['cash_delta']>0 ? 'exchange_capture' : 'exchange_refund','token'=>$row['token'],
            'payment_reference'=>$row['payment_reference'],'amount'=>abs((int)$row['cash_delta']),'currency'=>'CNY'];
    }

    public function exchangeCheckout(int $buyer, int $id): string
    {
        $row = $this->exchangeForBuyer($buyer,$id);
        if ($row['state']!=='await_payment') { throw new RuleViolation('当前换货单没有待处理的差价。'); }
        return $this->paymentChannels->checkout($row['provider'],$this->exchangeIntent($row));
    }

    public function demoExchangeTransfer(int $buyer, int $id): void
    {
        if (!demoEnabled()) { throw new RuleViolation('演示渠道未启用。'); }
        $row = $this->exchangeForBuyer($buyer,$id);
        if ($row['state']!=='await_payment' || $row['provider'] !== 'demo') {
            throw new RuleViolation('当前换货单不适用演示差价渠道。');
        }
        // The demo channel commits independently. Reconciliation can recover after a lost response.
        $this->query('INSERT INTO exchange_demo_transfers(token,reference,amount) VALUES(?,?,?)
            ON DUPLICATE KEY UPDATE token=exchange_demo_transfers.token', [$row['token'],'EX-'.$row['token'],$row['cash_delta']]);
    }

    public function reconcileExchange(int $buyer, int $id): array
    {
        $row = $this->exchangeForBuyer($buyer,$id);
        if ($row['settled_at']) { return ['exchange_id'=>$id,'status'=>'settled']; }
        if ($row['state']!=='await_payment') { throw new RuleViolation('尚未完成退件验收。'); }
        $intent = $this->exchangeIntent($row);
        if (demoEnabled() && $row['provider'] === 'demo') {
            $result = $this->one('SELECT reference,amount FROM exchange_demo_transfers WHERE token=?', [$row['token']]);
            $event = $result && (int)$result['amount'] === (int)$row['cash_delta'] ? $intent + ['reference'=>$result['reference']] : null;
        } else {
            $event = $this->paymentChannels->lookupExchange($row['provider'],$intent);
        }
        if ($event === null) { throw new RuleViolation('渠道尚未确认这笔差价，请稍后查单。'); }
        foreach ($intent as $key=>$value) {
            if (($event[$key] ?? null) !== $value) { throw new RuleViolation('渠道回执与差价单不匹配。'); }
        }
        return $this->confirmExchangeTransfer($row['provider'],$intent['type'],$intent['token'],$intent['payment_reference'],
            $event['reference'] ?? '',$intent['currency'],$intent['amount']);
    }

    public function recordSandboxExchange(array $event): array
    {
        if (!demoEnabled() || !in_array($event['type'] ?? null,['exchange_capture','exchange_refund'],true)
            || !is_string($event['token'] ?? null) || !is_string($event['payment_reference'] ?? null)
            || !is_string($event['reference'] ?? null) || !is_string($event['currency'] ?? null) || !is_int($event['amount'] ?? null)) {
            throw new RuleViolation('沙箱差价回执格式无效。');
        }
        return $this->confirmExchangeTransfer('sandbox',$event['type'],$event['token'],$event['payment_reference'],
            $event['reference'],$event['currency'],$event['amount']);
    }

    private function confirmExchangeTransfer(string $provider, string $type, string $token, string $original,
        string $reference, string $currency, int $amount): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$token) || $currency !== 'CNY' || $original === $reference
            || !self::validPaymentReference($reference) || $amount<1) {
            throw new RuleViolation('渠道差价回执字段无效。');
        }
        return $this->transaction(function () use ($provider,$type,$token,$original,$reference,$amount): array {
            $row = $this->one('SELECT * FROM sale_exchanges WHERE token=? FOR UPDATE', [$token]);
            if (!$row || $row['provider']!==$provider || $row['payment_reference']!==$original
                || ($type==='exchange_capture' ? $amount : -$amount)!==(int)$row['cash_delta']) {
                throw new RuleViolation('渠道、原流水或差价不匹配。');
            }
            if ($row['state']==='await_payment') {
                if ($type === 'exchange_refund') {
                    $digest = hash('sha256',json_encode([$type,$token,$reference,$original,'CNY',$amount],JSON_THROW_ON_ERROR));
                    $this->rememberExternalRefund($provider,$reference,$digest);
                }
                try {
                    $this->query("UPDATE sale_exchanges SET receipt_reference=?,state='ready' WHERE id=?", [$reference,$row['id']]);
                } catch (PDOException $error) {
                    if ((int)($error->errorInfo[1] ?? 0)===1062) { throw new RuleViolation('差价流水已登记在其他换货单。'); }
                    throw $error;
                }
                $this->postExchangeLedger($row);
            } elseif (!$row['settled_at'] || $row['receipt_reference']!==$reference) {
                throw new RuleViolation('差价状态或流水冲突。');
            }
            return ['exchange_id'=>(int)$row['id'],'status'=>'settled'];
        });
    }

    public function shipExchange(int $merchant, int $id, string $tracking): void
    {
        $tracking = trim($tracking);
        if ($tracking === '' || strlen($tracking)>100) { throw new RuleViolation('请填写替换件承运商和运单号。'); }
        $this->transaction(function () use ($merchant,$id,$tracking): void {
            $row = $this->exchangeForShop($merchant,$id);
            if ($row['state']==='shipped' && $row['ship_tracking']===$tracking) { return; }
            if ($row['state']!=='ready' || !$row['settled_at']) { throw new RuleViolation('请先完成验收并核对差价流水。'); }
            $this->releaseExchangeUnit($row,true);
            $this->query("UPDATE sale_exchanges SET state='shipped',ship_tracking=?,shipped_at=UTC_TIMESTAMP() WHERE id=?", [$tracking,$id]);
            $this->audit($merchant,'exchange.shipped',$id,['warehouse'=>$row['warehouse_id'],'tracking'=>$tracking]);
        });
    }
}
