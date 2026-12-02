for (const editor of document.querySelectorAll("[data-detail-editor]")) {
    const list = editor.querySelector("[data-detail-list]");
    const template = editor.querySelector("[data-detail-template]");
    const add = editor.querySelector("[data-detail-add]");
    const status = editor.querySelector("[data-detail-status]");
    const limit = Number(editor.dataset.detailLimit);
    let dragged = null;
    let target = null;
    let insertBefore = false;

    function update(message = "") {
        const blocks = Array.from(list.children);
        blocks.forEach((block, index) => {
            block.querySelector("[data-detail-legend]").textContent = `正文内容 ${index + 1}`;
            block.querySelector("[data-detail-controls]").hidden = false;
            block.querySelector('[data-detail-move="up"]').disabled = index === 0;
            block.querySelector('[data-detail-move="down"]').disabled = index === blocks.length - 1;
            for (const input of block.querySelectorAll("[name]")) {
                input.name = input.name.replace(/detail_blocks\[[^\]]+\]/, `detail_blocks[${index}]`);
            }
        });
        add.disabled = blocks.length >= limit;
        status.textContent = message;
    }

    add.hidden = false;
    update();

    add.addEventListener("click", () => {
        if (list.children.length >= limit) return;
        list.append(template.content.cloneNode(true));
        update("已添加图文内容");
        list.lastElementChild.querySelector("select").focus();
    });

    list.addEventListener("click", (event) => {
        const button = event.target.closest("button");
        const block = button?.closest("[data-detail-block]");
        if (!block) return;
        if (button.hasAttribute("data-detail-remove")) {
            const neighbor = block.nextElementSibling || block.previousElementSibling;
            block.remove();
            update("已移除图文内容");
            (neighbor?.querySelector("select") || add).focus();
        } else if (button.dataset.detailMove === "up" && block.previousElementSibling) {
            block.previousElementSibling.before(block);
            update("图文内容已上移");
            (button.disabled ? block.querySelector("select") : button).focus();
        } else if (button.dataset.detailMove === "down" && block.nextElementSibling) {
            block.nextElementSibling.after(block);
            update("图文内容已下移");
            (button.disabled ? block.querySelector("select") : button).focus();
        }
    });

    list.addEventListener("dragstart", (event) => {
        if (!event.target.closest("[data-detail-drag]")) return;
        dragged = event.target.closest("[data-detail-block]");
        dragged.classList.add("dragging");
        event.dataTransfer.setData("text/plain", "reorder");
        event.dataTransfer.effectAllowed = "move";
    });

    list.addEventListener("dragover", (event) => {
        const hovered = event.target.closest("[data-detail-block]");
        if (!dragged || !hovered) return;
        event.preventDefault();
        event.dataTransfer.dropEffect = "move";
        target?.classList.remove("drop-before", "drop-after");
        target = hovered === dragged ? null : hovered;
        if (!target) return;
        const bounds = target.getBoundingClientRect();
        insertBefore = event.clientY < bounds.top + bounds.height / 2;
        target.classList.add(insertBefore ? "drop-before" : "drop-after");
    });

    function clearDrag() {
        dragged?.classList.remove("dragging");
        target?.classList.remove("drop-before", "drop-after");
        dragged = null;
        target = null;
    }

    list.addEventListener("drop", (event) => {
        if (!dragged) return;
        event.preventDefault();
        if (target) {
            if (insertBefore) target.before(dragged);
            else target.after(dragged);
            update("图文顺序已更新");
        }
        clearDrag();
    });
    list.addEventListener("dragend", clearDrag);
}
