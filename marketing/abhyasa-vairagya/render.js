// node render.js <kimeneti mappa>  →  abhyasa-vairagya-vilagos.png, -sotet.png (1080×1350)
const { chromium } = require('playwright');
const path = require('path');
(async () => {
  const out = process.argv[2] || '.';
  const b = await chromium.launch();
  const p = await b.newPage({ viewport: { width: 1080, height: 1350 }, deviceScaleFactor: 1 });
  for (const v of ['vilagos', 'sotet']) {
    await p.goto('file://' + path.resolve(__dirname, 'kep.html'));
    await p.evaluate((v) => { if (v === 'sotet') document.body.classList.add('sotet'); }, v);
    await p.evaluate(() => document.fonts.ready);
    await p.waitForTimeout(300);
    await p.screenshot({ path: path.join(out, `abhyasa-vairagya-${v}.png`) });
  }
  await b.close();
})();
