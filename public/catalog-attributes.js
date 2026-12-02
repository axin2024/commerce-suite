for (const picker of document.querySelectorAll("[data-catalog-category]")) {
    const editor = picker.form.querySelector("[data-catalog-attribute-editor]");
    const showSelected = () => {
        const current = picker.value;
        let sections = editor.querySelectorAll("[data-catalog-attributes]");
        const source = document.getElementById("catalog-category-fields-" + current);
        if (source && !Array.from(sections).some((section) => section.dataset.catalogAttributes === current)) {
            editor.append(source.content.cloneNode(true));
            sections = editor.querySelectorAll("[data-catalog-attributes]");
        }
        for (const section of sections) {
            const active = section.dataset.catalogAttributes === current;
            section.hidden = !active || section.hasAttribute("data-catalog-empty");
            section.disabled = !active;
        }
    };
    showSelected();
    picker.addEventListener("change", showSelected);
}
