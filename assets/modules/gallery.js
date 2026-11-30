/* RM3989 : carrousel en fenêtre modale. Un conteneur [data-gallery] dont chaque lien pointe vers une
   image en grand (texte : data-caption, sinon le alt de la vignette). Un clic ouvre la fenêtre sur
   cette image ; flèches, ← →, balayage au doigt, vignettes ; Échap, ×, ou un clic à côté ferment.
   Sans JavaScript (ou sans <dialog>), le lien ouvre simplement l'image. */
let dialog, img, caption, counter, strip, items = [], index = 0;

function build() {
    dialog = document.createElement('dialog');
    dialog.className = 'lightbox';
    dialog.setAttribute('aria-label', 'Images');
    dialog.innerHTML = `
        <div class="lightbox-head"><span class="lightbox-count" aria-live="polite"></span><button type="button" class="lightbox-close" aria-label="Fermer">×</button></div>
        <div class="lightbox-stage">
            <button type="button" class="lightbox-nav prev" aria-label="Image précédente">‹</button>
            <figure><img alt=""><figcaption></figcaption></figure>
            <button type="button" class="lightbox-nav next" aria-label="Image suivante">›</button>
        </div>
        <div class="lightbox-strip"></div>`;
    document.body.append(dialog);
    img = dialog.querySelector('img');
    caption = dialog.querySelector('figcaption');
    counter = dialog.querySelector('.lightbox-count');
    strip = dialog.querySelector('.lightbox-strip');
    dialog.querySelector('.lightbox-close').addEventListener('click', () => dialog.close());
    dialog.querySelector('.prev').addEventListener('click', () => show(index - 1));
    dialog.querySelector('.next').addEventListener('click', () => show(index + 1));
    // a click outside the image (on the backdrop or the empty stage) closes
    dialog.addEventListener('click', e => { if (e.target === dialog || e.target.classList.contains('lightbox-stage')) dialog.close(); });
    dialog.addEventListener('keydown', e => {
        if ('ArrowLeft' === e.key) { show(index - 1); e.preventDefault(); }
        if ('ArrowRight' === e.key) { show(index + 1); e.preventDefault(); }
    });
    let x0 = null;
    dialog.addEventListener('touchstart', e => { x0 = e.touches[0].clientX; }, { passive: true });
    dialog.addEventListener('touchend', e => {
        if (null === x0) return;
        const dx = e.changedTouches[0].clientX - x0;
        x0 = null;
        if (Math.abs(dx) > 50) show(index + (dx < 0 ? 1 : -1));
    });
    dialog.addEventListener('close', () => { img.removeAttribute('src'); });
}

function show(i) {
    index = (i + items.length) % items.length;
    const it = items[index];
    img.src = it.href;
    img.alt = it.alt;
    caption.textContent = it.caption;
    counter.textContent = items.length > 1 ? `${index + 1} / ${items.length}` : '';
    dialog.classList.toggle('single', items.length < 2);
    strip.querySelectorAll('button').forEach((b, j) => b.setAttribute('aria-current', j === index ? 'true' : 'false'));
    strip.children[index]?.scrollIntoView({ block: 'nearest', inline: 'center' });
    // the neighbours, so that the next click shows at once
    for (const j of [index + 1, index - 1]) {
        if (items.length > 1) new Image().src = items[(j + items.length) % items.length].href;
    }
}

function open(links, start) {
    if (!dialog) build();
    items = links.map(a => {
        const thumb = a.querySelector('img');
        return { href: a.href, thumb: thumb?.src || a.href, alt: thumb?.alt || '', caption: a.dataset.caption || thumb?.alt || '' };
    });
    strip.replaceChildren(...items.map((it, j) => {
        const b = document.createElement('button');
        b.type = 'button';
        b.setAttribute('aria-label', `Image ${j + 1}`);
        b.innerHTML = '<img alt="">';
        b.firstChild.src = it.thumb;
        b.addEventListener('click', () => show(j));
        return b;
    }));
    show(start);
    dialog.showModal();
}

export function initGalleries() {
    if (!window.HTMLDialogElement) return;
    document.querySelectorAll('[data-gallery]').forEach(g => {
        const links = [...g.querySelectorAll('a[href]')];
        links.forEach((a, i) => a.addEventListener('click', e => {
            if (e.ctrlKey || e.metaKey || e.shiftKey || 0 !== e.button) return; // a new tab when asked
            e.preventDefault();
            open(links, i);
        }));
    });
}
