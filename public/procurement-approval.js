'use strict';

const approvalGrouping = new Intl.NumberFormat('zh-CN');

for (const summary of document.querySelectorAll('[data-approval-budget]')) {
    const form = summary.closest('form');
    const quantities = [...form.querySelectorAll('[data-approval-price]')];
    const reason = form.elements.reason;
    const output = summary.querySelector('output');
    const availableIncludingHold = BigInt(summary.dataset.remaining) + BigInt(summary.dataset.request);
    const freight = BigInt(summary.dataset.freight);

    function preview() {
        if (quantities.some(field => !field.validity.valid)) {
            output.value = '请核对批准数量';
            return;
        }
        const partial = quantities.some(field => field.valueAsNumber < Number(field.max));
        reason.required = partial;
        reason.setCustomValidity(partial && !reason.value.trim() ? '请填写核减或驳回理由。' : '');

        let amount = quantities.some(field => field.valueAsNumber > 0) ? freight : 0n;
        for (const field of quantities) {
            amount += BigInt(field.valueAsNumber) * BigInt(field.dataset.approvalPrice);
        }
        const balance = availableIncludingHold - amount;
        output.value = `¥${approvalGrouping.format(balance / 100n)}.${String(balance % 100n).padStart(2, '0')}`;
    }

    form.addEventListener('input', preview);
    window.addEventListener('pageshow', preview);
    preview();
}
