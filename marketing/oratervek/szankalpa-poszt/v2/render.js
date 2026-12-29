const { chromium } = require('playwright');
(async () => { const b = await chromium.launch(); const p = await b.newPage({ viewport: { width: 1080, height: 1350 }, deviceScaleFactor: 1 });
  for (const v of (process.argv[2] || 'A,B,C,D').split(',')) { await p.goto('http://127.0.0.1:8124/marketing/oratervek/szankalpa-poszt/v2/post.html?v=' + v); await p.waitForSelector('body[data-ready]'); await p.waitForTimeout(300); await p.screenshot({ path: `szankalpa-szandek-${v}.png` }); }
  await b.close(); })();
