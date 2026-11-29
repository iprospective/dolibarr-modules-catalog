/* Lists (templates/_list.html.twig): sorting, filtering and paging replace only the list concerned,
   fetched again from the server (the URL of the page is updated, the other lists keep their state). */
import { initColumns } from './columns.js';

export function initLists() {
    // the URL to load: the parameters of THIS list from the link or form, those of the other lists
    // from the current address (their links were built before they changed)
    const merge = (box, target) => {
        const ns = box.dataset.ns || '';
        const others = [...document.querySelectorAll('.list[data-ns]')].map(l => l.dataset.ns).filter(n => n && n !== ns);
        const mine = key => ns ? key.startsWith(ns + '[') : !others.some(o => key.startsWith(o + '['));
        const url = new URL(target, location.href);
        const params = new URLSearchParams();
        for (const [k, v] of new URLSearchParams(location.search)) if (!mine(k)) params.append(k, v);
        for (const [k, v] of url.searchParams) if (mine(k)) params.append(k, v);
        url.search = params.toString();
        return url.toString();
    };
    const load = async (box, target) => {
        const url = merge(box, target);
        box.classList.add('loading');
        try {
            const response = await fetch(url, {headers: {'X-Requested-With': 'XMLHttpRequest'}});
            if (!response.ok) throw new Error(response.status);
            const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
            const fresh = doc.querySelector('.list[data-list="' + box.dataset.list + '"]');
            if (!fresh) throw new Error('liste absente');
            box.replaceWith(fresh);
            fresh.querySelectorAll('table[data-columns]').forEach(initColumns);
            history.replaceState(null, '', url);
        } catch (e) {
            location.href = url;   // fall back to a full page
        }
    };
    document.addEventListener('click', e => {
        const a = e.target.closest('.list[data-list] a[href]');
        if (!a || e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) return;
        if (!a.matches('a.sort, .pagination a, .table-filters a')) return;
        e.preventDefault();
        load(a.closest('.list[data-list]'), a.href);
    });
    document.addEventListener('submit', e => {
        const form = e.target;
        if (!form.matches('.table-filters, .per-page')) return;
        const box = form.closest('.list[data-list]');
        if (!box) return;
        e.preventDefault();
        const url = new URL(form.action || location.href, location.href);
        url.search = new URLSearchParams(new FormData(form)).toString();
        load(box, url.toString());
    });
}
