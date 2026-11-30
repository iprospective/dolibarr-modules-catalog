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
        animateFlights(dt);
        if (pointer && pose !== 'flee' && Math.hypot(pointer.x - (x + W / 2), pointer.y - (y + H / 2)) < pointer.r) flee();
        requestAnimationFrame(frame);
    };
    addEventListener('mousemove', e => { pointer = {x: e.pageX, y: e.pageY, r: 95}; }, {passive: true});
    addEventListener('touchstart', e => { const t = e.touches[0]; pointer = {x: t.pageX, y: t.pageY, r: 120}; }, {passive: true});
    document.documentElement.addEventListener('mouseleave', () => { pointer = null; });

    // ---- the spell (RM3991): the word pulled out of a block is steered by the wand ------------------
    // It appears at the tip of the wand and floats, slowly, where the wand points; then the bear
    // winds up and flicks: the word flies off in a straight line, or whirls round him before he lets
    // go, or crashes into the edge of the screen and scrapes along it. Viewport coordinates.
    const S = W / 120;                                         // scale of the drawing (viewBox 120 × 140)
    const G = 1.25;                                            // he grows a little while casting (CSS .wand)
    const pivot = () => ({x: x - scrollX + W / 2 + ((facing > 0 ? 86 : 34) * S - W / 2) * G, y: y - scrollY + H + (84 * S - H) * G});
    const REST = Math.atan2(-18, 27);                          // the wand, arm at rest: pivot → star
    const WAND = Math.hypot(27, 18) * S * 1.25;                       // pivot → star, on screen
    // points the wand toward a direction of the screen (radians, y down)
    const aim = phi => {
        const local = facing > 0 ? phi : Math.PI - phi;        // the drawing is mirrored when he faces left
        bear.style.setProperty('--wand', `${((local - REST) * 180 / Math.PI).toFixed(1)}deg`);
        // the body follows the wand: leans toward it, the other arm up for balance
        bear.style.setProperty('--lean', `${(Math.cos(phi) * facing * 5).toFixed(1)}deg`);
        bear.style.setProperty('--other', `${(25 + 30 * Math.max(0, -Math.sin(phi))).toFixed(0)}deg`);
    };
    const tip = (phi, reach) => { const p = pivot(); return {x: p.x + Math.cos(phi) * reach, y: p.y + Math.sin(phi) * reach}; };
    const spark = (px, py, spread = 40, glyphs = ['✦', '✧', '★', '·']) => {
        const s = document.createElement('span');
        s.className = 'bear-spark';
        s.textContent = pick(glyphs);
        document.body.append(s);
        const ang = rand(0, Math.PI * 2), dist = rand(spread * .4, spread);
        s.animate([
            {transform: `translate(${px}px, ${py}px) scale(.4)`, opacity: 1},
            {transform: `translate(${px + Math.cos(ang) * dist}px, ${py + Math.sin(ang) * dist}px) scale(1.2)`, opacity: 0},
        ], {duration: rand(400, 800), easing: 'ease-out'}).onfinish = () => s.remove();
    };
    const flights = new Set();                                 // the words in the air, moved by frame()
    const makeWord = kind => {
        const list = words[kind] || [];
        if (!list.length) return null;
        const [name, url] = pick(list);
        const a = document.createElement('a');
        a.className = 'bear-word';
        a.href = url;
        a.tabIndex = -1;
        a.setAttribute('aria-hidden', 'true');
        a.innerHTML = '<small></small>';
        a.firstChild.textContent = labels[kind] || '';
        a.append(name.length > 60 ? name.slice(0, 58) + '…' : name);
        document.body.append(a);
        return {el: a, w: a.offsetWidth, h: a.offsetHeight, x: 0, y: 0, vx: 0, vy: 0, scale: .2, alpha: 0, tilt: 0, shake: 0};
    };
    const draw = o => {
        const jx = o.shake ? rand(-o.shake, o.shake) : 0, jy = o.shake ? rand(-o.shake, o.shake) : 0;
        o.el.style.transform = `translate(${(o.x - o.w / 2 + jx).toFixed(1)}px, ${(o.y - o.h / 2 + jy).toFixed(1)}px) rotate(${o.tilt.toFixed(1)}deg) scale(${o.scale.toFixed(3)})`;
        o.el.style.opacity = o.alpha.toFixed(3);
    };
    // once let go: straight on (speeding up), or into the edge of the screen and along it
    const release = (o, mode) => {
        o.mode = mode;
        o.t = 0;
        flights.add(o);
    };
    const fly = (o, dt) => {
        const vw = document.documentElement.clientWidth, vh = innerHeight;
        o.t += dt;
        const speed = Math.hypot(o.vx, o.vy);
        if ('line' === o.mode) {
            const k = Math.min(2600, speed * (1 + dt * 2.2) + 400 * dt) / (speed || 1);
            o.vx *= k; o.vy *= k;
            o.x += o.vx * dt; o.y += o.vy * dt;
            o.tilt += (Math.max(-12, Math.min(12, o.vy / 80)) - o.tilt) * dt * 6;
            if (Math.random() < dt * 30) spark(o.x - o.vx * .03, o.y - o.vy * .03, 18);
            return !(o.x < -o.w - 60 || o.x > vw + o.w + 60 || o.y < -80 || o.y > vh + 80);
        }
        // scratch: flies to the edge, then slides along it, sparks at the contact, slowing down
        if (!o.onEdge) {
            o.vx *= 1 + dt * 1.5; o.vy *= 1 + dt * 1.5;
            o.x += o.vx * dt; o.y += o.vy * dt;
            const half = o.w / 2 * o.scale;
            if (o.x + half >= vw - 2 || o.x - half <= 2) {
                o.onEdge = o.x > vw / 2 ? 1 : -1;
                o.x = o.onEdge > 0 ? vw - half - 2 : half + 2;
                o.vy = (Math.sign(o.vy) || pick([-1, 1])) * Math.max(380, Math.abs(o.vy) + Math.abs(o.vx) * .45);
                o.vx = 0;
                o.tilt = o.onEdge * -8;
                for (let i = 0; i < 10; i++) spark(o.onEdge > 0 ? vw - 4 : 4, o.y, 50, ['✦', '✶', '·', '*']);
            } else if (o.y < -80 || o.y > vh + 80) {
                return false;
            }
            return true;
        }
        o.vy *= Math.max(0, 1 - dt * 1.4);                     // friction against the edge
        o.y += o.vy * dt;
        o.shake = Math.min(3, Math.abs(o.vy) / 160);
        if (Math.random() < dt * Math.abs(o.vy) / 12) spark(o.onEdge > 0 ? vw - 3 : 3, o.y + rand(-o.h / 2, o.h / 2), 30, ['✦', '·', '*', '✶']);
        if (o.y < o.h / 2 || o.y > vh - o.h / 2) { o.y = Math.max(o.h / 2, Math.min(vh - o.h / 2, o.y)); o.vy = -o.vy * .3; }
        if (Math.abs(o.vy) < 35) { o.shake = 0; o.alpha -= dt * 1.4; }
        return o.alpha > 0;
    };
    const animateFlights = dt => {
        for (const o of flights) {
            if (fly(o, dt)) { draw(o); } else { flights.delete(o); o.el.remove(); }
        }
    };

    // the bear's side of the spell: a promise that ends when the wand is lowered again
    const cast = (token, kind) => new Promise(resolve => {
        if (!(words[kind] || []).length) { resolve(); return; }
        face(view().x + view().w / 2 - (x + W / 2));                   // toward the room on the screen
        setPose('wand');
        const fwd = facing > 0 ? 0 : Math.PI;                          // straight ahead
        const up = fwd - facing * Math.PI / 3;                          // up and forward
        const low = fwd + facing * .7;                                  // down and forward: the wand at rest
        const mode = pick(['line', 'line', 'circle', 'circle', 'scratch']);
        const RAISE = .8, guide = rand(2.4, 3.8), WIND = .5, FLICK = .13, FOLLOW = .3, LOWER = .7;
        const turns = rand(1.3, 2.3);
        const throwDir = 'scratch' === mode ? fwd + rand(-.45, .45) : fwd - facing * rand(-.15, .6);
        let o = null, t = 0, phi = low, prev = performance.now(), theta = 0, omega = 0, radius = 0, swept = 0, released = -1, endPhi = 0;
        const ease = k => k < .5 ? 2 * k * k : 1 - (-2 * k + 2) ** 2 / 2;
        const wandTip = () => tip(phi, WAND);
        const follow = (target, k, dt) => { o.x += (target.x - o.x) * Math.min(1, dt * k); o.y += (target.y - o.y) * Math.min(1, dt * k); };
        const letGo = (vx, vy, how) => { o.vx = vx; o.vy = vy; release(o, how); released = t; endPhi = phi; };
        const tick = now => {
            const dt = Math.min(.05, (now - prev) / 1000);
            prev = now;
            t += dt;
            if (token !== run) {                                         // interrupted (he flees): the word just goes
                if (o && released < 0) { const p = pivot(), d = Math.hypot(o.x - p.x, o.y - p.y) || 1; letGo((o.x - p.x) / d * 500, (o.y - p.y) / d * 500, 'line'); }
                resolve();
                return;
            }
            const T = wandTip();
            if (released >= 0) {
                // follow-through past the throw, then the wand comes down slowly
                const k = t - released;
                if (k < FOLLOW) phi = endPhi + ('circle' === mode ? 0 : facing * .6 * ease(k / FOLLOW));
                else if (k < FOLLOW + LOWER) phi += (low - phi) * Math.min(1, dt * 4);
                else { setPose(''); resolve(); return; }
                if (k < FOLLOW && Math.random() < dt * 40) spark(T.x, T.y, 22);
                aim(phi);
                requestAnimationFrame(tick);
                return;
            }
            if (Math.random() < dt * 10) spark(T.x, T.y, 14, ['✦', '·', '✧']);   // the star glitters
            if (t < RAISE) {
                // he raises the wand, with a little flourish at the top
                const k = ease(Math.min(1, t / (RAISE * .7)));
                phi = low + (up - facing * .35 - low) * k + (t > RAISE * .55 ? .35 * Math.sin((t - RAISE * .55) * 22) : 0);
                aim(phi);
                requestAnimationFrame(tick);
                return;
            }
            if (!o) {                                                    // the word comes out of the star
                o = makeWord(kind);
                if (!o) { setPose(''); resolve(); return; }
                o.x = T.x; o.y = T.y;
                for (let i = 0; i < 9; i++) spark(T.x, T.y, 55);
            }
            o.scale += (1 - o.scale) * Math.min(1, dt * 4);
            o.alpha = Math.min(1, o.alpha + dt * 2.5);
            const g = t - RAISE;
            if (g < guide) {
                // slow gestures, a figure of eight: the word follows the wand, lagging behind
                phi = up + .6 * Math.sin(g * 1.2) * facing + .25 * Math.sin(g * 2.4 + .5);
                follow(tip(phi, 80 + 25 * Math.sin(g * .9)), 1.8, dt);
                o.tilt = Math.sin(g * 1.3) * 4;
                // a thread of sparks between the star and the word
                if (Math.random() < dt * 9) { const f = Math.random(); spark(T.x + (o.x - T.x) * f, T.y + (o.y - T.y) * f, 8, ['·', '✧']); }
            } else if ('circle' === mode) {
                // whirls round him, faster and wider, the wand drawing the circle
                const p = pivot(), cx = p.x, cy = p.y - 20;
                if (!omega) { theta = Math.atan2(o.y - cy, o.x - cx); radius = Math.hypot(o.x - cx, o.y - cy); omega = 1.4 * facing; }
                omega += Math.sign(omega) * dt * 6;
                radius += (140 - radius) * dt * 1.5;
                theta += omega * dt;
                swept += Math.abs(omega) * dt;
                phi = theta;
                o.x = cx + Math.cos(theta) * radius; o.y = cy + Math.sin(theta) * radius;
                o.tilt = 0;
                if (Math.random() < dt * 25) spark(o.x, o.y, 15);
                if (swept > turns * Math.PI * 2) {
                    const v = Math.abs(omega) * radius;                  // let go along the tangent
                    letGo(-Math.sin(theta) * v * Math.sign(omega), Math.cos(theta) * v * Math.sign(omega), 'line');
                }
            } else if (g < guide + WIND) {
                // winding up: the wand goes up and back, over his head, the word with it
                const back = fwd - facing * 2.1;
                phi += (back - phi) * Math.min(1, dt * 5);
                follow(tip(phi, 70), 5, dt);
            } else if (g < guide + WIND + FLICK) {
                // the flick: fast, forward
                phi += (throwDir - phi) * Math.min(1, dt * 32);
                follow(tip(phi, 85), 22, dt);
                if (Math.random() < dt * 60) spark(T.x, T.y, 25);
            } else {
                const v = 'scratch' === mode ? 1150 : 780;
                letGo(Math.cos(throwDir) * v, Math.sin(throwDir) * v, mode);
            }
            aim(phi);
            if (released < 0) draw(o);
            requestAnimationFrame(tick);
        };
        requestAnimationFrame(tick);
    });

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
        for (let i = 0, n = Math.floor(rand(1, 2.99)); i < n; i++) {
            await wait(token, rand(700, 1100), 'tap');
            await step(token, cast(token, el.dataset.bear));
            await wait(token, rand(500, 1000), '');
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
