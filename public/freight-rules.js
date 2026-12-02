document.querySelectorAll('[data-freight-rules]').forEach((editor) => {
    const list = editor.querySelector('[data-rule-list]');
    const template = editor.querySelector('[data-rule-template]');
    const add = editor.querySelector('[data-add-rule]');
    let nextSlot = list.children.length;

    const updateRates = (row) => {
        const blocked = row.querySelector('[data-rule-kind]').value === 'blocked';
        row.querySelectorAll('[data-rate]').forEach((input) => { input.disabled = blocked; });
    };
    [...list.children].forEach(updateRates);
    add.disabled = list.children.length >= Number(editor.dataset.maxRules);

    list.addEventListener('change', (event) => {
        if (event.target.matches('[data-rule-kind]')) {
            updateRates(event.target.closest('[data-rule]'));
        }
    });
    list.addEventListener('click', (event) => {
        const remove = event.target.closest('[data-remove-rule]');
        if (remove) {
            remove.closest('[data-rule]').remove();
            add.disabled = false;
            add.focus();
        }
    });
    add.addEventListener('click', () => {
        const row = template.content.firstElementChild.cloneNode(true);
        const slot = String(nextSlot++);
        row.querySelectorAll('[name]').forEach((control) => {
            control.name = control.name.replace('SLOT', slot);
            if (control.value === 'SLOT') control.value = slot;
        });
        list.append(row);
        add.disabled = list.children.length >= Number(editor.dataset.maxRules);
        row.querySelector('select').focus();
    });
});
