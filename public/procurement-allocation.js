'use strict';

const allocationGrouping = new Intl.NumberFormat('zh-CN');

function allocationMoney(minor) {
    return `¥${allocationGrouping.format(minor / 100n)}.${String(minor % 100n).padStart(2, '0')}`;
}

for (const form of document.querySelectorAll('[data-allocation-balance]')) {
    const balance = BigInt(form.dataset.allocationBalance);
    const lines = [...form.querySelectorAll('[data-allocation-line]')].map(row => ({
        selected: row.querySelector('input[type="checkbox"]'),
        amount: row.querySelector('input[type="number"]'),
    }));
    const totalOutput = form.querySelector('[data-allocation-total]');
    const leftOutput = form.querySelector('[data-allocation-left]');
    const submit = form.querySelector('button');

    function preview() {
        let count = 0;
        let total = 0n;
        let valid = true;
        for (const {selected, amount} of lines) {
            amount.disabled = !selected.checked;
            amount.required = selected.checked;
            if (!selected.checked) continue;
            count++;
            if (amount.validity.valid) total += BigInt(amount.valueAsNumber);
            else valid = false;
        }
        totalOutput.value = valid ? allocationMoney(total) : '请填写选中行的金额';
        leftOutput.value = !valid ? '待计算' : total > balance ? '超过可用来款' : allocationMoney(balance - total);
        submit.disabled = !valid || count === 0 || count > 100 || total > balance;
    }

    form.addEventListener('input', preview);
    window.addEventListener('pageshow', preview);
    preview();
}
