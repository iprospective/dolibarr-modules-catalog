/* Column chooser for the lists (<table data-columns="id">, model templates/_list.html.twig): a "Colonnes"
   menu of checkboxes. Columns marked data-optional are hidden until the reader adds them. The choice is
   kept per list in this browser, by column NAME (not position), so that adding a column later keeps it. */
export const initColumns = table => {
    {
        const head = table.tHead && table.tHead.rows[0];
        if (!head) return;
        const key = 'columns:' + table.dataset.columns;
        const names = [...head.cells].map((c, i) => c.textContent.replace(/[▲▼]/g, '').trim() || ('#' + (i + 1)));
        const optional = new Set([...head.cells].filter(c => c.hasAttribute('data-optional')).map(c => names[c.cellIndex]));
        // stored: {hide: [...], show: [...]} (an array = the former format, hidden columns only)
        let hide = new Set(), show = new Set();
        try {
            const saved = JSON.parse(localStorage.getItem(key) || '{}');
            if (Array.isArray(saved)) { hide = new Set(saved); } else { hide = new Set(saved.hide || []); show = new Set(saved.show || []); }
        } catch (e) { /* defaults */ }
        const visible = name => optional.has(name) ? show.has(name) : !hide.has(name);
        const save = () => localStorage.setItem(key, JSON.stringify({hide: [...hide], show: [...show]}));
        const apply = () => {
            for (const row of table.rows) {
                if ([...row.cells].some(c => c.colSpan > 1)) continue;   // "nothing found" rows
                [...row.cells].forEach((c, i) => { c.hidden = !visible(names[i]); });
            }
        };
        const details = document.createElement('details');
        details.className = 'columns';
        details.innerHTML = '<summary>Colonnes ▾</summary><div class="panel"></div>';
        const panel = details.querySelector('.panel');
        const boxes = [];
        const addBox = name => {
            const label = document.createElement('label');
            const box = document.createElement('input');
            box.type = 'checkbox';
            box.checked = visible(name);
            box.addEventListener('change', () => {
                if (optional.has(name)) { box.checked ? show.add(name) : show.delete(name); } else { box.checked ? hide.delete(name) : hide.add(name); }
                save(); apply();
            });
            label.append(box, document.createTextNode(name));
            panel.append(label);
            boxes.push([name, box]);
        };
        names.filter(n => !optional.has(n)).forEach(addBox);
        if (optional.size) {
            const title = document.createElement('div');
            title.className = 'more';
            title.textContent = 'Colonnes à ajouter';
            panel.append(title);
            names.filter(n => optional.has(n)).forEach(addBox);
        }
        const actions = document.createElement('div');
        actions.className = 'actions';
        actions.innerHTML = '<a data-reset>colonnes par défaut</a>';
        actions.querySelector('[data-reset]').addEventListener('click', () => {
            hide.clear(); show.clear(); localStorage.removeItem(key);
            boxes.forEach(([name, box]) => { box.checked = visible(name); }); apply();
        });
        panel.append(actions);
        document.addEventListener('click', e => { if (details.open && !details.contains(e.target)) details.open = false; });
        table.before(details);
        apply();
    }
};

export function initAllColumns(root = document) {
    root.querySelectorAll('table[data-columns]').forEach(initColumns);
}
