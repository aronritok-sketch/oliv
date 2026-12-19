// 19 December: „ahol ilyen díszítő körök vannak az oldalon, mindenhol használd az alap élénk színeket, amik az oldalon
// vannak, ne a pasztellt” – walks the local demo's pages (gép + telefon) and fails on any decorative circle (element,
// ::before/::after, SVG circle or ellipse) that is mixed with white (color-mix → color(srgb …)), see-through, or the old
// sage. The breathing glow on the home page is a light, not a circle, and stays soft.
// node vivid.js [base, default http://127.0.0.1:8095]
const pw = require('playwright');
const BASE = process.argv[2] || 'http://127.0.0.1:8095';
const PAGES = ['/', '/rolam/', '/online-orak/', '/online-orak/hatha-flow-joga-online/', '/online-orak/magan-jogaora/', '/online-orak/online-kismamatorna/',
  '/online-orak/stretching-mobility/', '/online-orak/relaxacio-es-legzes/', '/bejelentkezes-es-arak/', '/gyakori-kerdesek/', '/kapcsolat/', '/ajandekutalvany/',
  '/jogarol/', '/legzessel-barmit-elerhetsz/', '/mit-ad-a-joga/', '/aszf/'];
const SOFT_OK = /breath__glow/;
(async () => {
  const b = await pw.chromium.launch();
  let bad = 0, seen = 0;
  for (const w of [1280, 390]) {
    const p = await (await b.newContext({ viewport: { width: w, height: 900 } })).newPage();
    for (const path of PAGES) {
      const r = await p.goto(BASE + path, { waitUntil: 'load' });
      if (!r || r.status() !== 200) { console.log('BAD ' + w + ' ' + path + ' → ' + (r && r.status())); bad++; continue; }
      const found = await p.evaluate(() => {
        const out = [];
        const name = (el) => el.tagName.toLowerCase() + (el.classList && el.classList.length ? '.' + [...el.classList].slice(0, 2).join('.') : '') + (el.parentElement && el.parentElement.classList.length ? ' in .' + el.parentElement.classList[0] : '');
        for (const el of document.querySelectorAll('body *')) {
          if (el.closest('#wpadminbar, .oy-consent')) continue;
          for (const ps of [null, '::before', '::after']) {
            const cs = getComputedStyle(el, ps);
            if (ps && (cs.content === 'none' || cs.content === 'normal')) continue;
            if (cs.display === 'none') continue;
            const wd = parseFloat(cs.width), ht = parseFloat(cs.height);
            if (!(wd >= 6 && ht >= 6 && wd <= 700 && ht <= 700) || wd / ht > 1.5 || ht / wd > 1.5) continue;
            const rad = cs.borderTopLeftRadius; const rv = rad.includes('%') ? parseFloat(rad) / 100 * wd : parseFloat(rad);
            if (!((rad.includes('%') && parseFloat(rad) >= 40) || rv >= Math.min(wd, ht) * 0.45)) continue;
            if (!ps && el.children.length > 3) continue;
            const bg = cs.backgroundColor, img = cs.backgroundImage;
            if ((bg === 'rgba(0, 0, 0, 0)' || bg === 'transparent') && !/gradient/.test(img)) continue;
            out.push({ what: name(el) + (ps || ''), col: bg + (/gradient/.test(img) ? ' ' + img : ''), op: parseFloat(cs.opacity) });
          }
        }
        for (const c of document.querySelectorAll('svg circle, svg ellipse')) {
          const cs = getComputedStyle(c); if (cs.fill === 'none' || c.getBoundingClientRect().width < 4) continue;
          out.push({ what: name(c.closest('svg')) + ' ' + c.tagName + '.' + (c.getAttribute('class') || ''), col: cs.fill, op: parseFloat(cs.opacity) * parseFloat(cs.fillOpacity) });
        }
        return out;
      });
      for (const f of found) {
        seen++;
        if (SOFT_OK.test(f.what)) continue;
        const why = /color\(srgb/.test(f.col) ? 'mixed with white' : f.op < 1 ? 'see-through (' + f.op + ')' : /169, 191, 160/.test(f.col) ? 'the old sage' : '';
        if (why) { console.log('BAD ' + w + ' ' + path + ' ' + f.what + ': ' + why + ' – ' + f.col.slice(0, 90)); bad++; }
      }
    }
  }
  console.log((bad ? bad + ' BAD' : 'ALL OK') + ' (' + seen + ' circles looked at)');
  await b.close();
  process.exit(bad ? 1 : 0);
})();
