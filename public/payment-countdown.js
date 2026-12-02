const countdowns = Array.from(document.querySelectorAll('[data-payment-countdown]'), element => ({
    element,
    deadline: performance.now() + Number(element.dataset.paymentCountdown) * 1000,
}));

if (countdowns.length) {
    const timer = window.setInterval(() => {
        const now = performance.now();
        for (let index = countdowns.length - 1; index >= 0; index--) {
            const {element, deadline} = countdowns[index];
            const seconds = Math.ceil((deadline - now) / 1000);
            if (seconds <= 0) {
                element.textContent = '付款时间已到，请刷新查看订单状态。';
                for (const action of element.closest('[data-payment-scope]').querySelectorAll('[data-payment-before-deadline]')) {
                    if (action instanceof HTMLButtonElement) {
                        action.disabled = true;
                    } else {
                        action.removeAttribute('href');
                        action.setAttribute('aria-disabled', 'true');
                    }
                }
                countdowns.splice(index, 1);
                continue;
            }
            const minutes = String(Math.floor(seconds / 60)).padStart(2, '0');
            const remainder = String(seconds % 60).padStart(2, '0');
            element.textContent = `付款剩余 ${minutes}:${remainder}`;
        }
        if (!countdowns.length) window.clearInterval(timer);
    }, 1000);
}
