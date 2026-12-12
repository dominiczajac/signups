(() => {
    'use strict';
    for (const wrapper of document.querySelectorAll('[data-color]')) {
        const input = wrapper.querySelector('input[type=text]');
        const picker = wrapper.querySelector('input[type=color]');
        picker.addEventListener('input', () => {
            input.value = picker.value;
            input.dispatchEvent(new Event('input', {bubbles: true}));
        });
        input.addEventListener('input', () => {
            if (/^#[0-9a-f]{6}$/i.test(input.value)) picker.value = input.value;
        });
    }
    const parent = document.querySelector('.tickloom-signups-admin');
    parent?.addEventListener('click', async event => {
        const copy = event.target.closest('[data-copy]');
        if (!copy) return;
        const section = copy.closest('aside,section');
        const field = section.querySelector('[data-shortcode]');
        const status = section.querySelector('[data-copy-status]');
        field.select();
        try {
            await navigator.clipboard.writeText(field.value);
            status.textContent = status.dataset.copied;
        } catch { field.focus(); }
    });
    const connectionEditor = document.querySelector('[data-credential-editor]');
    if (connectionEditor) {
        const select = connectionEditor.closest('form').querySelector('[name=provider]');
        const refresh = () => {
            for (const section of connectionEditor.querySelectorAll('[data-provider]')) {
                section.hidden = section.dataset.provider !== select.value;
                section.disabled = section.hidden;
            }
        };
        select.addEventListener('change', refresh);
        refresh();
    }
    const editor = document.querySelector('[data-signup-editor]');
    if (editor) {
        const form = editor.querySelector('form');
        const preview = parent.querySelector('[data-preview]');
        const value = name => form.elements.namedItem('config[' + name + ']')?.value || '';
        function render() {
            const email = preview.querySelector('[data-preview-field=email]');
            const name = preview.querySelector('[data-preview-field=name]');
            email.querySelector('label').textContent = value('fields][email][label');
            email.querySelector('input').placeholder = value('fields][email][placeholder');
            name.hidden = !form.elements.namedItem('config[fields][first_name][enabled]').checked;
            name.querySelector('label').textContent = value('fields][first_name][label');
            preview.querySelector('button').textContent = value('button_label');
            preview.classList.toggle('is-inline', value('layout') === 'inline');
            for (const key of ['accent','text','bg']) {
                const color = value('style][' + key);
                if (/^#[0-9a-f]{3}([0-9a-f]{3})?$/i.test(color) || (key === 'bg' && color === 'transparent')) {
                    preview.style.setProperty('--tickloom-admin-' + key, color);
                }
            }
            preview.style.setProperty('--tickloom-admin-radius', Math.min(48, Math.max(0, Number(value('style][radius')) || 0)) + 'px');
            const connection = value('connection_id');
            for (const option of form.querySelectorAll('[data-connection]')) option.disabled = option.dataset.connection !== connection;
        }
        form.addEventListener('input', render);
        form.addEventListener('change', render);
        render();
    }
    const probe = document.querySelector('[data-cache-probe]');
    probe?.addEventListener('click', async () => {
        const output = document.querySelector('[data-cache-result]');
        probe.disabled = true;
        try {
            const res = await fetch(probe.dataset.cacheProbe, {credentials: 'omit', cache: 'no-store', redirect: 'error'});
            if (!res.ok) throw new Error('Probe failed');
            output.textContent = 'Cache-Control — ' + (res.headers.get('cache-control') || '–') + ' · Age — ' + (res.headers.get('age') || '–');
        } catch {
            output.textContent = probe.dataset.failed;
        } finally {
            probe.disabled = false;
        }
    });
    window.addEventListener('pageshow', event => {
        const card = event.persisted && parent?.querySelector('[data-tickloom-review-card]');
        if (card) card.hidden = true;
    });
})();
