const pw = require('playwright');
const fs = require('fs');
(async () => {
  const N = 895 - 688; // the black tail: frames 688–894 of LOVE.mp4 (30 fps)
  const b = await pw.chromium.launch();
  const p = await b.newPage({ viewport: { width: 1080, height: 1920 } });
  for (const v of process.argv.slice(2)) {
    const dir = __dirname + '/frames-' + v; fs.rmSync(dir, { recursive: true, force: true }); fs.mkdirSync(dir);
    await p.goto('about:blank'); await p.goto('file://' + __dirname + '/tail.html#v' + v, { waitUntil: 'networkidle' });
    await p.evaluate(() => document.fonts.ready);
    // warm-up: let every background picture decode and paint before the first real frame
    await p.evaluate(() => Promise.all(['last.png', 'class-crop.png'].map(src => { const i = new Image(); i.src = src; return i.decode().catch(() => {}); })));
    for (const t of [0, 1, 2, 3, 0]) { await p.evaluate(t => window.at(t), t); await p.screenshot(); }
    await p.waitForTimeout(400);
    for (let i = 0; i < N; i++) {
      await p.evaluate(t => window.at(t), i / 30);
      await p.screenshot({ path: `${dir}/${String(i).padStart(3, '0')}.png` });
    }
    console.log('v' + v, N, 'kocka');
  }
  await b.close();
})();
