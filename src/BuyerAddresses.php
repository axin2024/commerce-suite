<?php

declare(strict_types=1);

trait BuyerAddresses
{
    public function deliveryRegions(): array
    {
        return $this->rows('SELECT code,name FROM delivery_regions WHERE enabled=1 ORDER BY code');
    }

    public function buyerAddresses(int $buyer): array
    {
        $this->actor($buyer, 'buyer');
        return $this->rows('SELECT a.id,a.recipient,a.phone,a.region_code,a.detail,a.is_default,r.name AS region_name,r.enabled
            FROM buyer_addresses a JOIN delivery_regions r ON r.code=a.region_code
            WHERE a.buyer_id=? ORDER BY a.is_default DESC,a.id', [$buyer]);
    }

    public function saveBuyerAddress(int $buyer, ?int $address, array $fields, bool $makeDefault): int
    {
        $this->actor($buyer, 'buyer');
        return $this->transaction(function () use ($buyer, $address, $fields, $makeDefault): int {
            $this->one('SELECT id FROM users WHERE id=? FOR UPDATE', [$buyer]);
            $record = $this->ownedBuyerAddress($buyer, $address);
            $details = $this->deliveryAddressFields($fields);
            $hasDefault = $this->one('SELECT id FROM buyer_addresses WHERE default_buyer=?', [$buyer]);
            $default = $makeDefault || !$hasDefault || ($record['is_default'] ?? false);
            if ($default) {
                $this->query('UPDATE buyer_addresses SET is_default=0 WHERE default_buyer=?', [$buyer]);
            }
            $values = [$details['recipient'], $details['phone'], $details['region_code'], $details['detail'], (int) $default];
            if ($address === null) {
                return $this->insert('INSERT INTO buyer_addresses (recipient,phone,region_code,detail,is_default,buyer_id)
                    VALUES (?,?,?,?,?,?)', [...$values, $buyer]);
            }
            $this->query('UPDATE buyer_addresses SET recipient=?,phone=?,region_code=?,detail=?,is_default=?
                WHERE id=? AND buyer_id=?', [...$values, $address, $buyer]);
            return $address;
        });
    }

    public function deleteBuyerAddress(int $buyer, int $address): void
    {
        $this->actor($buyer, 'buyer');
        $this->transaction(function () use ($buyer, $address): void {
            $this->one('SELECT id FROM users WHERE id=? FOR UPDATE', [$buyer]);
            $record = $this->ownedBuyerAddress($buyer, $address);
            $this->query('DELETE FROM buyer_addresses WHERE id=? AND buyer_id=?', [$address, $buyer]);
            if ($record['is_default']) {
                $this->query('UPDATE buyer_addresses SET is_default=1 WHERE buyer_id=? ORDER BY id LIMIT 1', [$buyer]);
            }
        });
    }

    private function ownedBuyerAddress(int $buyer, ?int $address): ?array
    {
        if ($address === null) {
            return null;
        }
        $record = $this->one('SELECT id,recipient,phone,region_code,detail,is_default FROM buyer_addresses
            WHERE id=? AND buyer_id=?', [$address, $buyer]);
        if (!$record) {
            throw new RuleViolation('该配送地址不可用，请重新选择。');
        }
        return $record;
    }

    private function deliveryRegionName(string $code, bool $lock = false): string
    {
        $region = $this->one('SELECT name FROM delivery_regions WHERE code=? AND enabled=1' . ($lock ? ' FOR SHARE' : ''), [$code]);
        if (!$region) {
            throw new DeliveryAddressViolation('region_code', '配送地区不可用，请重新选择收件地区。');
        }
        return $region['name'];
    }

    private function deliveryAddressFields(array $fields): array
    {
        $recipient = trim($fields['recipient'] ?? '');
        $phone = preg_replace('/[ -]/', '', trim($fields['phone'] ?? ''));
        $region = trim($fields['region_code'] ?? '');
        $detail = trim($fields['detail'] ?? '');
        if (!preg_match('/^\+?[0-9]{6,18}$/D', $phone)) {
            throw new DeliveryAddressViolation('phone', '请填写有效的配送联系电话。');
        }
        if (!preg_match('/^[^\p{C}]{1,40}$/uD', $recipient)) {
            throw new DeliveryAddressViolation('recipient', '请填写收件人姓名。');
        }
        $regionName = $this->deliveryRegionName($region);
        if (!preg_match('/^[^\p{C}]{1,75}$/uD', $detail) || strlen("$regionName $detail") > 250) {
            throw new DeliveryAddressViolation('detail', '请填写完整的配送详细地址。');
        }
        return ['recipient' => $recipient, 'phone' => $phone, 'region_code' => $region, 'region_name' => $regionName, 'detail' => $detail];
    }

    private function checkoutDeliveryAddress(int $buyer, string $channel, ?array $delivery): ?array
    {
        if ($delivery === null || $channel === 'store') {
            return null;
        }
        $address = $delivery['id'] ?? null;
        if ($address === null) {
            $default = $this->one('SELECT id FROM buyer_addresses WHERE default_buyer=?', [$buyer]);
            $address = isset($default['id']) ? (int) $default['id'] : 0;
        }
        $fields = $address === 0 ? $delivery : $this->ownedBuyerAddress($buyer, $address);
        return ['address_id' => $address ?: null] + $this->deliveryAddressFields($fields);
    }
}
