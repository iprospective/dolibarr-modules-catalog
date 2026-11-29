/* Main menu on small screens: the ☰ button opens and closes it. */
export function initNav() {
    const header = document.querySelector('body > header'), toggle = header && header.querySelector('.nav-toggle');
    if (!toggle) return;
    const set = open => { header.classList.toggle('nav-open', open); toggle.setAttribute('aria-expanded', open ? 'true' : 'false'); toggle.textContent = open ? '✕' : '☰'; };
    toggle.addEventListener('click', () => set(!header.classList.contains('nav-open')));
    document.addEventListener('keydown', e => { if (e.key === 'Escape') set(false); });
}
