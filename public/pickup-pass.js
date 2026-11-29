const pickupPass = document.querySelector('[data-pickup-pass]');
const pickupZoom = pickupPass.querySelector('[data-pickup-zoom]');

pickupZoom.hidden = false;
pickupZoom.addEventListener('click', () => {
    const expanded = pickupPass.toggleAttribute('data-zoomed');
    pickupZoom.setAttribute('aria-pressed', String(expanded));
});
