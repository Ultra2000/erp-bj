{{-- Styles et confettis des annonces, écrits ici pour ne dépendre d'aucune compilation --}}
<style>
    .fr-ann { position: relative; overflow: hidden; display: flex; align-items: center; gap: 1.25rem; padding: 1.25rem 1.5rem; border-radius: 1rem; border: 1px solid; }
    .fr-ann-icon { flex: none; font-size: 1.75rem; line-height: 1; }
    .fr-ann-body { flex: 1; min-width: 0; position: relative; }
    .fr-ann-title { margin: 0; font-size: 1.125rem; line-height: 1.4; font-weight: 700; overflow-wrap: anywhere; }
    .fr-ann-text { margin: .25rem 0 0; font-size: .925rem; line-height: 1.55; white-space: pre-line; overflow-wrap: anywhere; }
    .fr-ann-btn { flex: none; position: relative; padding: .6rem 1.2rem; border-radius: .7rem; font-size: .875rem; font-weight: 700; white-space: nowrap; transition: filter .15s; }
    .fr-ann-btn:hover { filter: brightness(1.08); }
    .fr-ann-btn:focus-visible { outline: 3px solid #818cf8; outline-offset: 2px; }
    .fr-ann-info { background: #eff6ff; border-color: #bfdbfe; color: #1e3a8a; }
    .fr-ann-info .fr-ann-btn { background: #1d4ed8; color: #fff; }
    .fr-ann-alerte { background: #fffbeb; border-color: #fcd34d; color: #78350f; }
    .fr-ann-alerte .fr-ann-btn { background: #b45309; color: #fff; }
    .fr-ann-fete { padding: 1.9rem 2rem; border-color: #d4a72c; color: #f8f1dc; background: radial-gradient(90% 160% at 85% 0%, #3b2f7e 0%, transparent 60%), linear-gradient(120deg, #0b1030, #1a1650); box-shadow: 0 12px 32px -12px rgba(11, 16, 48, .55); }
    .fr-ann-fete .fr-ann-icon { font-size: 2.75rem; }
    .fr-ann-fete .fr-ann-title { font-size: clamp(1.4rem, 3vw, 2.1rem); line-height: 1.2; font-weight: 800; letter-spacing: -.01em; color: #f6d365; }
    .fr-ann-fete .fr-ann-text { font-size: 1rem; color: #e8e3f5; }
    .fr-ann-fete .fr-ann-btn { background: linear-gradient(180deg, #fbe08a, #d9a520); color: #1b1440; }
    /* Le reflet est une copie du titre où seules les lettres se colorent : les émojis gardent leurs couleurs */
    .fr-ann-fete .fr-ann-title { position: relative; }
    @supports ((-webkit-background-clip: text) or (background-clip: text)) {
        .fr-ann-fete .fr-ann-title::after { content: attr(data-text); position: absolute; inset: 0; color: transparent; background: linear-gradient(100deg, transparent 42%, #fffdf2 50%, transparent 58%) 100% 0 / 300% 100% no-repeat; -webkit-background-clip: text; background-clip: text; animation: fr-ann-shine 5s ease-in-out infinite; pointer-events: none; }
    }
    .fr-ann-stars i { position: absolute; width: 5px; height: 5px; border-radius: 50%; background: #ffe9a3; box-shadow: 0 0 8px 2px rgba(255, 220, 120, .55); animation: fr-ann-twinkle 2.6s ease-in-out infinite; }
    @keyframes fr-ann-shine { 0%, 30% { background-position: 100% 0; } 75%, 100% { background-position: 0 0; } }
    @keyframes fr-ann-twinkle { 0%, 100% { opacity: .15; transform: scale(.6); } 50% { opacity: 1; transform: scale(1); } }
    @media (max-width: 640px) {
        .fr-ann { flex-wrap: wrap; gap: .75rem 1rem; padding: 1.1rem; }
        .fr-ann-fete { padding: 1.4rem 1.1rem; }
        .fr-ann-fete .fr-ann-icon { font-size: 2rem; }
        .fr-ann-body { flex-basis: calc(100% - 4rem); }
        .fr-ann-btn { width: 100%; }
    }
    @media (prefers-reduced-motion: reduce) {
        .fr-ann-title::after, .fr-ann-stars i { animation: none !important; }
    }
</style>
<script>
    // Confettis dorés et trois petits feux d'artifice, quatre secondes et demie, sans bloquer les clics
    window.frecorpParty = function () {
        if (document.getElementById('fr-party') || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
        const canvas = document.createElement('canvas'), ctx = canvas.getContext('2d');
        canvas.id = 'fr-party';
        canvas.setAttribute('aria-hidden', 'true');
        canvas.style.cssText = 'position:fixed;inset:0;width:100%;height:100%;pointer-events:none;z-index:60';
        document.body.appendChild(canvas);
        const ratio = Math.min(window.devicePixelRatio || 1, 2), w = canvas.width = innerWidth * ratio, h = canvas.height = innerHeight * ratio;
        const colors = ['#f6c945', '#ffe9a3', '#d99a1c', '#7c6cf0', '#10b981', '#f43f5e'], pick = () => colors[Math.random() * colors.length | 0];
        const small = innerWidth < 640, bits = [], LIFE = 4500;
        for (let i = 0; i < (small ? 60 : 130); i++) {
            bits.push({ x: Math.random() * w, y: -Math.random() * h * .9, vx: (Math.random() - .5) * 90 * ratio, vy: (190 + Math.random() * 210) * ratio, s: (5 + Math.random() * 6) * ratio, a: Math.random() * 6, r: (Math.random() - .5) * 9, c: pick(), from: 0 });
        }
        [[.22, .3, 150], [.78, .26, 750], [.5, .18, 1400]].forEach(([x, y, from]) => {
            const c = pick();
            for (let i = 0; i < (small ? 26 : 46); i++) {
                const angle = Math.random() * 6.283, speed = (90 + Math.random() * 230) * ratio;
                bits.push({ x: x * w, y: y * h, vx: Math.cos(angle) * speed, vy: Math.sin(angle) * speed, s: 2.6 * ratio, c: i % 3 ? c : '#fff6d0', from, spark: true });
            }
        });
        let start = null, last = null;
        const draw = (now) => {
            start = start ?? now;
            const t = now - start, dt = Math.min((now - (last ?? now)) / 1000, .05);
            last = now;
            ctx.clearRect(0, 0, w, h);
            for (const b of bits) {
                if (t < b.from) continue;
                const age = (t - b.from) / (b.spark ? 1500 : LIFE);
                if (age >= 1) continue;
                b.x += b.vx * dt;
                b.y += b.vy * dt;
                ctx.fillStyle = b.c;
                if (b.spark) {
                    b.vx *= 1 - 1.4 * dt;
                    b.vy += 130 * ratio * dt;
                    ctx.globalAlpha = 1 - age;
                    ctx.beginPath();
                    ctx.arc(b.x, b.y, b.s, 0, 6.283);
                    ctx.fill();
                } else {
                    b.a += b.r * dt;
                    ctx.globalAlpha = Math.min(1, (1 - age) * 4);
                    ctx.save();
                    ctx.translate(b.x, b.y);
                    ctx.rotate(b.a);
                    ctx.fillRect(-b.s / 2, -b.s / 4 * Math.abs(Math.cos(b.a * 1.7)), b.s, b.s / 2);
                    ctx.restore();
                }
            }
            t < LIFE ? requestAnimationFrame(draw) : canvas.remove();
        };
        requestAnimationFrame(draw);
    };
</script>
