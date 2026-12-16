// HTML → PDF (A4) and a PNG of every page for checking.
//   node pdf.js <build dir> <page.html> <out.pdf>
// The build dir holds the HTML, brochure.css and img/. Warns when a page's content runs past its footer.
const pw = require('playwright');
const path = require('path');
const fs = require('fs');
(async () => {
  const [dir, html, out] = process.argv.slice(2);
  const b = await pw.chromium.launch();
  const p = await b.newPage({ viewport: { width: 794, height: 1123 } });
  await p.goto('file://' + path.resolve(dir, html), { waitUntil: 'networkidle' });
  await p.evaluate(() => document.fonts.ready);
  const fonts = await p.evaluate(() => [...document.fonts].filter(f => f.status === 'loaded').map(f => f.family + ' ' + f.weight));
  console.log('betűk:', [...new Set(fonts)].join(', ') || 'NINCS');
  // anything that reaches past the page's footer line (or past the page)?
  const over = await p.evaluate(() => [...document.querySelectorAll('.page')].map((pg, i) => {
    const r = pg.getBoundingClientRect(), foot = pg.querySelector('.foot');
    const limit = foot ? foot.getBoundingClientRect().top - 2 : r.bottom;
    let worst = 0;
    pg.querySelectorAll('figure, ul, p, .card, .blk, .who, .tz, .steps, h2').forEach(e => {
      if (e.closest('.foot') || e.closest('.cover-shots')) return;
      const b = e.getBoundingClientRect(); worst = Math.max(worst, b.bottom - limit);
      const cap = e.querySelector(':scope > figcaption'); if (cap) worst = Math.max(worst, cap.getBoundingClientRect().bottom - limit);
    });
    return worst > 0 ? `${i + 1}. oldal: ${Math.round(worst)} px-szel túllóg` : '';
  }).filter(Boolean));
  over.forEach(x => console.log('FIGYELEM', x));
  await p.emulateMedia({ media: 'print' });
  await p.pdf({ path: out, preferCSSPageSize: true, printBackground: true });
  const shots = path.join(dir, 'pages-' + path.basename(html, '.html'));
  fs.mkdirSync(shots, { recursive: true });
  const n = await p.evaluate(() => document.querySelectorAll('.page').length);
  for (let i = 0; i < n; i++) {
    const el = (await p.$$('.page'))[i];
    await el.screenshot({ path: path.join(shots, String(i + 1).padStart(2, '0') + '.png') });
  }
  console.log('PDF:', out, Math.round(fs.statSync(out).size / 1024) + ' KB,', n, 'oldal');
  await b.close();
})();
