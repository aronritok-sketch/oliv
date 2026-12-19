// 19 December: „Ezt javítsd meg” (the „Írj nekem” card: on a phone the icons sat above their links). On an iPhone-sized
// screen, every list item with an icon and a text beside it: is the icon's middle on the middle of the text's first line
// (or of the whole text, where a pill centres it on purpose)? node align.js [webkit|chromium] [base, default 8095]
const pw = require('playwright');
(async () => {
  const engine = process.argv[2] || 'webkit', base = process.argv[3] || 'http://127.0.0.1:8095';
  const pages = ['/', '/rolam/', '/kapcsolat/', '/online-orak/', '/online-orak/magan-jogaora/', '/bejelentkezes-es-arak/', '/gyakori-kerdesek/', '/ajandekutalvany/', '/jogarol/', '/legzessel-barmit-elerhetsz/'];
  const b = await pw[engine].launch(); const o = { ...pw.devices['iPhone 14 Pro'], locale: 'hu-HU' }; if (engine !== 'webkit') delete o.defaultBrowserType;
  const p = await (await b.newContext(o)).newPage();
  let bad = 0; const seen = {};
  for (const path of pages) {
    await p.goto(base + path, { waitUntil: 'load' });
    const res = await p.evaluate(() => {
      const out = [];
      for (const li of document.querySelectorAll('li')) {
        const svg = [...li.children].find(c => c.tagName.toLowerCase() === 'svg'); if (!svg) continue;
        const t = [...li.children].find(c => c !== svg && (c.textContent || '').trim()); if (!t) continue;
        const sr = svg.getBoundingClientRect(); if (!sr.width) continue;
        const r = document.createRange(); r.selectNodeContents(t); const rects = [...r.getClientRects()].filter(x => x.width > 2); if (!rects.length) continue;
        // a pill that centres its icon on purpose (align-items: center): measured against the whole text, else the first line
        const tr = t.getBoundingClientRect(), centred = getComputedStyle(li).alignItems === 'center' && rects.length > 1;
        const line = centred ? { top: tr.top, height: tr.height } : rects[0];
        const off = Math.round(((sr.top + sr.height / 2) - (line.top + line.height / 2)) * 10) / 10;
        const where = (li.closest('[class]') && li.parentElement.className) + ' > ' + t.tagName.toLowerCase();
        out.push({ where, off, txt: (t.textContent || '').trim().slice(0, 24) });
      }
      return out;
    });
    for (const x of res) { const k = x.where; if (!seen[k] || Math.abs(x.off) > Math.abs(seen[k].off)) seen[k] = { ...x, path }; }
  }
  for (const [k, v] of Object.entries(seen)) { const ok = Math.abs(v.off) <= 2; if (!ok) bad++; console.log((ok ? 'OK  ' : 'BAD ') + engine + ' ' + k + ' off ' + v.off + 'px  „' + v.txt + '” ' + v.path); }
  console.log(bad ? bad + ' BAD' : 'ALL OK'); await b.close(); process.exit(bad ? 1 : 0);
})();
