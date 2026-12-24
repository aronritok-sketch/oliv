const pw = require('playwright');
(async () => {
  const b = await pw.chromium.launch(); const p = await b.newPage({ viewport: { width: 1080, height: 1350 }, deviceScaleFactor: 1 });
  await p.goto('file://' + __dirname + '/post.html'); await p.evaluate(() => document.fonts.ready); await p.waitForTimeout(400);
  const f = await p.evaluate(() => [...document.fonts].filter(x => x.status === 'loaded').map(x => x.family + ' ' + x.weight + ' ' + x.style));
  console.log('fonts', f.join(', '));
  const box = await p.evaluate(() => [...document.querySelectorAll('.t')].map(e => { const r = e.getBoundingClientRect(); return [Math.round(r.left), Math.round(r.top), Math.round(r.right), Math.round(r.bottom)]; }));
  console.log('text boxes', JSON.stringify(box));
  await p.locator('.post').screenshot({ path: __dirname + '/' + (process.argv[2] || 'post.png') });
  await b.close();
})();
