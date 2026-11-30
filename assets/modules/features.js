/* Feature picker of the module search (RM3994): suggestions of classes of features as you type (each
   class counts its equivalent formulations); picking one adds it to the search. Without JavaScript the
   typed text is sent as is and the server keeps the class that matches best. */
export function initFeaturePickers() {
    document.querySelectorAll('[data-feature-picker]').forEach(picker => {
        const input = picker.querySelector('input[name="feat_q"]');
        const form = picker.closest('form');
        if (!input || !form) return;
        const list = document.createElement('ul');
        list.className = 'feature-suggest';
        list.setAttribute('role', 'listbox');
        list.hidden = true;
        picker.appendChild(list);
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-autocomplete', 'list');
        let timer = null, active = -1, items = [], seq = 0;

        const pick = item => {
            const hidden = document.createElement('input');
            hidden.type = 'hidden'; hidden.name = 'feat[]'; hidden.value = item.ref;
            form.appendChild(hidden);
            input.value = '';
            input.disabled = true;          // not sent: the class is already chosen
            form.querySelectorAll('input[name="page"]').forEach(p => p.remove());
            form.submit();
        };
        const highlight = i => {
            active = i;
            [...list.children].forEach((li, k) => li.setAttribute('aria-selected', k === i ? 'true' : 'false'));
        };
        const render = () => {
            list.replaceChildren(...items.map((item, i) => {
                const li = document.createElement('li');
                li.setAttribute('role', 'option');
                const label = document.createElement('strong');
                label.textContent = item.label;
                const meta = document.createElement('small');
                meta.textContent = [item.modules + ' module' + (item.modules > 1 ? 's' : ''),
                    item.members ? '+ ' + item.members + ' formulation' + (item.members > 1 ? 's' : '') + ' équivalente' + (item.members > 1 ? 's' : '') : null,
                    item.domain].filter(Boolean).join(' · ');
                li.append(label, meta);
                li.addEventListener('mousedown', e => { e.preventDefault(); pick(item); });
                li.addEventListener('mouseenter', () => highlight(i));
                return li;
            }));
            list.hidden = items.length === 0;
            highlight(items.length ? 0 : -1);
        };
        const load = async () => {
            const q = input.value.trim();
            const mine = ++seq;
            if (q.length < 2) { items = []; render(); return; }
            try {
                const r = await fetch(picker.dataset.suggest + '?q=' + encodeURIComponent(q), { headers: { Accept: 'application/json' } });
                if (!r.ok || mine !== seq) return;
                items = await r.json();
                render();
            } catch { /* offline: the form still works */ }
        };
        input.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(load, 200); });
        input.addEventListener('keydown', e => {
            if (list.hidden) return;
            if (e.key === 'ArrowDown') { e.preventDefault(); highlight((active + 1) % items.length); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); highlight((active - 1 + items.length) % items.length); }
            else if (e.key === 'Enter' && active >= 0) { e.preventDefault(); pick(items[active]); }
            else if (e.key === 'Escape') { list.hidden = true; }
        });
        input.addEventListener('blur', () => { list.hidden = true; });
        input.addEventListener('focus', () => { if (items.length) list.hidden = false; });
    });
}
