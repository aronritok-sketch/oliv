const { chromium } = require('playwright');
(async () => {
  const b = await chromium.launch(); const p = await b.newPage({ viewport: { width: 1080, height: 1350 }, deviceScaleFactor: 1 });
  const q = process.argv[3] || '';
  await p.goto('http://127.0.0.1:8123/oratervek/szankalpa-poszt/post.html' + q); await p.waitForSelector('body[data-ready]');
  console.log(JSON.stringify(await p.evaluate(() => window.__info)));
  await p.screenshot({ path: process.argv[2] }); await b.close();
})();
