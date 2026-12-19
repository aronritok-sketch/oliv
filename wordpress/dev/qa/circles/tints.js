// 19 December: „Ahol pedig a pasztell rózsaszín van mindenhol cseréld ezekre a színre” (the card's Tangerine Dream) and
// the light yellows „olyan legyen mindenhol mint a vár a matracod háttere” (#FFF4C2). Walks the pages and fails on any
// pastel pink surface, and on any light yellow other than that cream. Left on purpose: the breathing glow and petals (a
// light, not a surface) and the near-white „who is it for” cards (only a hint of colour).
// node tints.js <urls file> [width]   (CSS=<online.css> swaps the theme stylesheet, for pages only the live site has)
const pw = require('playwright'); const fs = require('fs');
(async () => {
  const urls = fs.readFileSync(process.argv[2], 'utf8').trim().split('\n'); const w = +(process.argv[3] || 1280);
  const b = await pw.chromium.launch(); const ctx = await b.newContext({ viewport: { width: w, height: 900 } }); const p = await ctx.newPage();
  if (process.env.CSS) { const css = fs.readFileSync(process.env.CSS, 'utf8'); await p.route(/\/assets\/online\.css/, r => r.fulfill({ status: 200, contentType: 'text/css', body: css })); }
  const all = {};
  for (const u of urls) {
    try { await p.goto(u, { waitUntil: 'load', timeout: 45000 }); } catch (e) { continue; }
    const found = await p.evaluate(() => {
      const cv = document.createElement('canvas').getContext('2d');
      const rgb = (c) => { const m = c.match(/rgba?\(([^)]+)\)/); if (m) { const a = m[1].split(',').map(Number); return a; } const n = c.match(/color\(srgb ([\d.]+) ([\d.]+) ([\d.]+)(?: \/ ([\d.]+))?\)/); if (n) return [n[1] * 255, n[2] * 255, n[3] * 255, n[4] === undefined ? 1 : +n[4]]; return null; };
      const kind = (a) => {
        if (!a) return '';
        let [r, g, b, al] = a; al = al === undefined ? 1 : al; if (al < .05) return '';
        // over white when see-through
        r = r * al + 255 * (1 - al); g = g * al + 255 * (1 - al); b = b * al + 255 * (1 - al);
        const mx = Math.max(r, g, b), mn = Math.min(r, g, b), l = (mx + mn) / 510, d = mx - mn; if (d < 12) return '';
        let h = mx === r ? ((g - b) / d) % 6 : mx === g ? (b - r) / d + 2 : (r - g) / d + 4; h = (h * 60 + 360) % 360;
        const hex = '#' + [r, g, b].map(x => Math.round(x).toString(16).padStart(2, '0')).join('').toUpperCase();
        if ((h >= 320 || h < 12) && l > .8) return 'pink ' + hex;
        if (h >= 40 && h < 65 && l > .7 && hex !== '#FFF4C2') return 'yellow ' + hex;
        return '';
      };
      const desc = (el) => { let d = el.tagName.toLowerCase() + (el.classList && el.classList.length ? '.' + [...el.classList].slice(0, 3).join('.') : ''); const pa = el.parentElement; if (pa && pa.classList.length) d = pa.tagName.toLowerCase() + '.' + [...pa.classList].slice(0, 2).join('.') + ' > ' + d; return d; };
      const out = [];
      for (const el of document.querySelectorAll('body *')) {
        if (el.closest('#wpadminbar')) continue;
        for (const ps of [null, '::before', '::after']) {
          const cs = getComputedStyle(el, ps);
          if (ps && (cs.content === 'none' || cs.content === 'normal')) continue;
          if (cs.display === 'none' || cs.visibility === 'hidden') continue;
          const k = kind(rgb(cs.backgroundColor)); if (k) out.push({ w: desc(el) + (ps || ''), k, how: 'bg' });
          if (/gradient/.test(cs.backgroundImage)) for (const m of cs.backgroundImage.match(/(rgba?\([^)]+\)|color\(srgb[^)]+\))/g) || []) { const k2 = kind(rgb(m)); if (k2) out.push({ w: desc(el) + (ps || ''), k: k2, how: 'gradient' }); }
        }
      }
      for (const s of document.querySelectorAll('svg *')) { const cs = getComputedStyle(s); const k = kind(rgb(cs.fill)); if (k && s.getBoundingClientRect().width > 3) out.push({ w: desc(s.closest('svg')) + ' ' + s.tagName + '.' + (s.getAttribute('class') || ''), k: k + (cs.opacity < 1 ? ' op' + cs.opacity : ''), how: 'svg' }); }
      return out;
    });
    for (const f of found) { const key = f.k.split(' ')[0] + ' | ' + f.w + ' | ' + f.how + ' ' + f.k.split(' ').slice(1).join(' '); (all[key] = all[key] || new Set()).add(u.replace(/^https?:\/\/[^/]+/, '')); }
  }
  const ok = /breath__glow|breath__petal|oj-fit__item/;
  let bad = 0;
  for (const [k, v] of Object.entries(all).sort()) { const fine = ok.test(k); if (!fine) bad++; console.log((fine ? 'ok  ' : 'BAD ') + k + ' | ' + [...v].slice(0, 3).join(' ') + (v.size > 3 ? ' +' + (v.size - 3) : '')); }
  console.log(bad ? bad + ' BAD' : 'ALL OK');
  await b.close();
  process.exit(bad ? 1 : 0);
})();
