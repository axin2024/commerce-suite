function showMediaFallback(picture) {
    picture.querySelector("[data-media-source]").hidden = true;
    picture.querySelector("[data-media-fallback]").hidden = false;
}

for (const picture of document.querySelectorAll("[data-product-picture]")) {
    const image = picture.querySelector("img");
    image.addEventListener("error", () => showMediaFallback(picture));
    if (image.complete && image.naturalWidth === 0 && image.getAttribute("src")) {
        showMediaFallback(picture);
    }
}

const zoom = document.querySelector("[data-product-zoom-dialog]");
if (zoom && typeof zoom.showModal === "function") {
    const enlarged = zoom.querySelector("img");
    const fallback = zoom.querySelector("[data-media-fallback]");
    let openingLink;
    let previousScroll;

    for (const link of document.querySelectorAll("[data-product-zoom]")) {
        link.addEventListener("click", (event) => {
            if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            openingLink = link;
            previousScroll = scrollY;
            enlarged.alt = link.querySelector("img").alt;
            enlarged.hidden = false;
            fallback.hidden = true;
            fallback.textContent = enlarged.alt;
            enlarged.src = link.href;
            zoom.showModal();
        });
    }

    enlarged.addEventListener("error", () => {
        enlarged.hidden = true;
        fallback.hidden = false;
    });

    zoom.addEventListener("close", () => {
        enlarged.removeAttribute("src");
        openingLink?.focus({preventScroll: true});
        window.scrollTo(0, previousScroll);
    });
}
