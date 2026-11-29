/* <dialog data-modal> opened as a modal on load (backdrop, focus kept inside, Esc closes); leaving it
   follows its .modal-close link. An old browser simply shows the dialog in the page. */
export function initModals() {
    document.querySelectorAll('dialog[data-modal]').forEach(d => {
        if (!d.showModal) return;
        d.close(); d.showModal();
        const leave = () => { location.href = d.querySelector('.modal-close').href; };
        d.addEventListener('cancel', e => { e.preventDefault(); leave(); });
        d.addEventListener('click', e => { if (e.target === d) leave(); });   // click on the backdrop
    });
}
