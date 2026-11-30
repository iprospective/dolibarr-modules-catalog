// The Dolibear of the dashboard (RM3946): see templates/home/_dolibear.html.twig for the drawing.
export function initDolibear() {
    const bear = document.getElementById('dolibear');
    if (!bear || matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    // the names come apart from the page (/dolibear.json); until they are there, he only taps
    let words = {};
    fetch(bear.dataset.words).then(r => r.ok ? r.json() : {}).then(w => { words = w; }).catch(() => {});
    const labels = {modules: 'module', editors: 'éditeur', people: 'contributeur', features: 'fonctionnalité', proposals: 'cœur'};
    const W = 72, H = 84;                      // size of the bear on screen
    const rand = (a, b) => a + Math.random() * (b - a);
    const pick = list => list[Math.floor(Math.random() * list.length)];
    const sleep = ms => new Promise(r => setTimeout(r, ms));
    const view = () => ({x: scrollX, y: scrollY, w: document.documentElement.clientWidth, h: innerHeight});
    const page = el => { const r = el.getBoundingClientRect(); return {x: r.left + scrollX, y: r.top + scrollY, w: r.width, h: r.height}; };
    const shown = el => el.offsetParent !== null && el.getClientRects().length > 0;
    const inView = (r, v = view()) => r.x + r.w > v.x && r.x < v.x + v.w && r.y + r.h > v.y + 10 && r.y < v.y + v.h - 10;

    // position in PAGE coordinates (the bear goes with what he climbs on), drawn in a fixed box
    let x = 0, y = 0, pose = '', facing = 1, move = null, run = 0;
    const setPose = p => { if (p !== pose) { bear.classList.remove(pose || 'none'); if (p) bear.classList.add(p); pose = p; } };
    const face = dir => { if (dir && Math.sign(dir) !== facing) { facing = Math.sign(dir); bear.classList.toggle('left', facing < 0); } };
    class Stale extends Error {}
    // every new plan (or a flight from the mouse) makes the previous one stale
    const step = (token, promise) => promise.then(v => { if (token !== run) throw new Stale(); return v; });
    const goTo = (token, tx, ty, speed, p) => {
        if (move) move.reject(new Stale());
        return step(token, new Promise((resolve, reject) => {
            const dx = tx - x, dy = ty - y;
            face(dx);
            setPose(p || (dy < -60 && Math.abs(dy) > Math.abs(dx) ? 'climb' : 'walk'));
            move = {tx, ty, speed, resolve, reject};
        }));
    };
    const wait = (token, ms, p) => { setPose(p); return step(token, sleep(ms)); };

    // the frame loop: moves the bear, keeps him on screen, watches the mouse
    let last = performance.now(), pointer = null;
    const frame = now => {
        const dt = Math.min(.05, (now - last) / 1000);
        last = now;
        if (move) {
            const dx = move.tx - x, dy = move.ty - y, d = Math.hypot(dx, dy), s = move.speed * dt;
            if (d <= s) { x = move.tx; y = move.ty; const m = move; move = null; m.resolve(); } else { x += dx / d * s; y += dy / d * s; }
        }
        bear.style.transform = `translate(${Math.round(x - scrollX)}px, ${Math.round(y - scrollY)}px)`;
        if (pointer && pose !== 'flee' && Math.hypot(pointer.x - (x + W / 2), pointer.y - (y + H / 2)) < pointer.r) flee();
        requestAnimationFrame(frame);
    };
    addEventListener('mousemove', e => { pointer = {x: e.pageX, y: e.pageY, r: 95}; }, {passive: true});
    addEventListener('touchstart', e => { const t = e.touches[0]; pointer = {x: t.pageX, y: t.pageY, r: 120}; }, {passive: true});
    document.documentElement.addEventListener('mouseleave', () => { pointer = null; });

    // the word pulled out of a block: it crosses the screen and fades away
    const conjure = (kind, ox, oy) => {
        const list = words[kind] || [];
        if (!list.length) return;
        const [name, url] = pick(list);
        const v = view(), sx = ox - v.x, sy = oy - v.y;
        const a = document.createElement('a');
        a.className = 'bear-word';
        a.href = url;
        a.tabIndex = -1;
        a.setAttribute('aria-hidden', 'true');
        a.innerHTML = '<small></small>';
        a.firstChild.textContent = labels[kind] || '';
        a.append(name.length > 60 ? name.slice(0, 58) + '…' : name);
        document.body.append(a);
        const w = a.offsetWidth;
        const dx = facing > 0 ? v.w - sx + 40 : -(sx + w + 40), rise = rand(-140, 40);
        a.animate([
            {transform: `translate(${sx - w / 2}px, ${sy}px) scale(.2)`, opacity: 0},
            {transform: `translate(${sx - w / 2 + dx * .08}px, ${sy - 45}px) scale(1.1)`, opacity: 1, offset: .12},
            {transform: `translate(${sx - w / 2 + dx * .5}px, ${sy - 45 + rise / 2}px) scale(1)`, opacity: 1, offset: .55},
            {transform: `translate(${sx - w / 2 + dx}px, ${sy - 45 + rise}px) scale(.9)`, opacity: 0},
        ], {duration: rand(4200, 6000), easing: 'ease-in-out'}).onfinish = () => a.remove();
        for (let i = 0; i < 7; i++) {
            const s = document.createElement('span');
            s.className = 'bear-spark';
            s.textContent = pick(['✦', '✧', '★', '·']);
            document.body.append(s);
            const ang = rand(0, Math.PI * 2), dist = rand(20, 55);
            s.animate([
                {transform: `translate(${sx}px, ${sy}px) scale(.4)`, opacity: 1},
                {transform: `translate(${sx + Math.cos(ang) * dist}px, ${sy + Math.sin(ang) * dist}px) scale(1.3)`, opacity: 0},
            ], {duration: rand(500, 900), easing: 'ease-out'}).onfinish = () => s.remove();
        }
    };

    // the places he likes: the menu (to hang from), the blocks (to tap), the floor of the screen
    const menuTarget = () => {
        const links = [...document.querySelectorAll('header nav a, header .nav-toggle')].filter(shown).map(page).filter(r => inView(r));
        return links.length ? pick(links) : null;
    };
    const blockTarget = () => {
        const blocks = [...document.querySelectorAll('[data-bear]')].filter(shown).filter(el => inView(page(el)));
        return blocks.length ? pick(blocks) : null;
    };
    const clampX = v => Math.max(view().x + 4, Math.min(view().x + view().w - W - 4, v));
    const floorY = () => view().y + view().h - H - 6;
    // back on screen when the page was scrolled away from him: he walks in from the side
    const comeBack = async token => {
        const v = view();
        if (inView({x, y, w: W, h: H}, v)) return;
        const fromLeft = Math.random() < .5;
        x = fromLeft ? v.x - W - 10 : v.x + v.w + 10;
        y = floorY();
        await goTo(token, clampX(fromLeft ? v.x + rand(30, 200) : v.x + v.w - rand(100, 270)), y, 160);
    };

    const hangFromMenu = async token => {
        const r = menuTarget();
        if (!r) return false;
        const tx = clampX(r.x + r.w / 2 - W / 2), hy = r.y + r.h - 14;   // the paws on the bottom of the link
        await goTo(token, tx, Math.max(hy + 70, Math.min(floorY(), y)), 150);  // under the link first
        await goTo(token, tx, hy, 110, 'climb');
        await wait(token, rand(1800, 4200), 'hang');
        await goTo(token, tx, Math.min(floorY(), hy + rand(140, 300)), 420, 'fall');   // let go
        await wait(token, 350, '');
        return true;
    };
    const tapBlock = async token => {
        const el = blockTarget();
        if (!el) return false;
        const r = page(el);
        const tx = clampX(r.x + rand(0, Math.max(0, r.w - W))), ty = r.y - H + 14;   // standing on the block
        await goTo(token, tx, ty, 170);
        for (let i = 0, n = Math.floor(rand(1, 3.99)); i < n; i++) {
            await wait(token, rand(700, 1100), 'tap');
            await wait(token, 500, 'magic');
            conjure(el.dataset.bear, x + W / 2 + facing * 30, y + 14);
            await wait(token, rand(400, 900), '');
            if (Math.random() < .4) face(-facing);
        }
        return true;
    };
    const stroll = async token => {
        const v = view();
        await goTo(token, clampX(v.x + rand(0, v.w)), v.y + rand(v.h * .25, v.h - H - 6), 140);
        await wait(token, rand(600, 1600), '');
    };

    const plan = async () => {
        const token = ++run;
        try {
            await comeBack(token);
            for (;;) {
                if (document.hidden) { await wait(token, 1000, ''); continue; }
                await comeBack(token);
                const roll = Math.random();
                const done = roll < .3 ? await hangFromMenu(token) : roll < .85 ? await tapBlock(token) : false;
                if (!done) await stroll(token);
                await wait(token, rand(400, 1400), '');
            }
        } catch (e) {
            if (!(e instanceof Stale)) throw e;
        }
    };

    // too close: he runs away, sometimes out of the screen, and comes back a little later
    const flee = async () => {
        const token = ++run;
        try {
            const v = view(), cx = x + W / 2, cy = y + H / 2;
            let dx = cx - pointer.x, dy = cy - pointer.y;
            const d = Math.hypot(dx, dy) || 1;
            dx /= d; dy /= d;
            if (Math.random() < .35) {
                const out = dx >= 0 ? v.x + v.w + 20 : v.x - W - 20;
                await goTo(token, out, Math.max(v.y, Math.min(floorY(), y + dy * 80)), 650, 'flee');
                await wait(token, rand(1500, 4000), '');
            } else {
                const dist = rand(220, 340);
                await goTo(token, clampX(x + dx * dist), Math.max(v.y + 4, Math.min(floorY(), y + dy * dist)), 650, 'flee');
                await wait(token, rand(500, 1200), '');
            }
        } catch (e) {
            if (!(e instanceof Stale)) throw e;
            return;
        }
        plan();
    };

    // he starts sitting by the title of the dashboard
    const title = document.querySelector('h1.home-title') || document.querySelector('main h1');
    const t = title ? page(title) : {x: 20, y: 80, w: 0, h: 40};
    const end = title ? title.querySelector('.title-end') : null;
    x = clampX(end ? page(end).x + page(end).w + 14 : t.x + t.w - W);
    y = t.y + t.h - H + 8;
    bear.hidden = false;
    requestAnimationFrame(frame);
    setTimeout(plan, 1800);
}
