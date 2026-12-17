const pw = require('playwright');
const fs = require('fs');
(async () => {
  const N = 895 - 688, dir = __dirname + '/f3';
  fs.rmSync(dir, { recursive: true, force: true }); fs.mkdirSync(dir);
  const b = await pw.chromium.launch();
  const p = await b.newPage({ viewport: { width: 1080, height: 1920 } });
  await p.goto('file://' + __dirname + '/final3.html', { waitUntil: 'networkidle' });
  await p.evaluate(() => document.fonts.ready);
  await p.evaluate(() => Promise.all(['last.png', 'phone-full.png', 'cut.png'].map(src => { const i = new Image(); i.src = src; return i.decode().catch(() => {}); })));
  for (const t of [0, 1, 3, 0]) { await p.evaluate(t => window.at(t), t); await p.screenshot(); }
  await p.waitForTimeout(400);
  for (let i = 0; i < N; i++) { await p.evaluate(t => window.at(t), i / 30); await p.screenshot({ path: `${dir}/${String(i).padStart(3, '0')}.png` }); }
  await b.close(); console.log(N, 'kocka');
})();
