// Sheets in the Studio hub: after scrolling to the bottom the X is still on screen and clickable; the page behind never moves.
const pw = require('playwright');
const BASE = 'http://127.0.0.1:8095';
const OUT = process.argv[3] || '.';
(async () => {
  const engine = process.argv[2] || 'chromium';
  const b = await pw[engine].launch();
  let bad = 0;
  const sizes = [[1366, 560, false], [1280, 800, false], [700, 540, false], [390, 664, true], [320, 568, true]];
  for (const [w, h, phone] of sizes) {
    const opts = { viewport: { width: w, height: h }, locale: 'hu-HU', timezoneId: 'Europe/Budapest' };
    if (phone) Object.assign(opts, { isMobile: engine !== 'firefox', hasTouch: true, deviceScaleFactor: 1 });
    const ctx = await b.newContext(opts);
    const p = await ctx.newPage();
    await p.goto(BASE + '/wp-login.php'); await p.fill('#user_login', 'olivia'); await p.fill('#user_pass', 'olivia-demo-123');
    await Promise.all([p.waitForNavigation(), p.click('#wp-submit')]);
    for (const kind of ['class', 'new']) {
      if (kind === 'class') { await p.goto(BASE + '/wp-admin/admin.php?page=oys#s2', { waitUntil: 'load' }); await p.waitForTimeout(2500); }
      else {
        await p.goto(BASE + '/wp-admin/admin.php?page=oys&r=' + Date.now() + '#inbox', { waitUntil: 'load' }); await p.waitForTimeout(1500);
        const nb = await p.$('[data-new]'); if (!nb) { console.log(w, h, 'no new-message button'); continue; }
        await nb.click(); await p.waitForTimeout(400);
        await p.focus('[data-find]'); await p.keyboard.type('a'); await p.waitForTimeout(1200);
      }
      const box = await p.$('.hub-sheet__box'); if (!box) { console.log(w, h, kind, 'no sheet'); bad++; continue; }
      const st = async () => p.evaluate(() => {
        const x = document.querySelector('.hub-sheet__box'); const c = document.querySelector('.hub-sheet [data-close], .hub-sheet [data-x]');
        const r = c.getBoundingClientRect(); const br = x.getBoundingClientRect();
        const hit = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
        return { top: Math.round(x.scrollTop), max: x.scrollHeight - x.clientHeight, xTop: Math.round(r.top), boxTop: Math.round(br.top), boxBottom: Math.round(br.bottom), vh: innerHeight, xHit: !!(hit && c.contains(hit)), shadow: x.classList.contains('is-scrolled'), doc: document.scrollingElement.scrollTop };
      });
      const doc0 = await p.evaluate(() => document.scrollingElement.scrollTop);
      const bb = await box.boundingBox();
      let down;
      if (!phone) {
        await p.mouse.move(bb.x + bb.width / 2, bb.y + bb.height / 2);
        for (let i = 0; i < 15; i++) { await p.mouse.wheel(0, 400); await p.waitForTimeout(40); }
        await p.waitForTimeout(200);
        down = await st();
        // a wheel over the dimmed part scrolls the list back up, not the page
        await p.mouse.move(Math.max(4, bb.x - 30) < 4 ? 4 : 6, h - 6);
        for (let i = 0; i < 15; i++) { await p.mouse.wheel(0, -400); await p.waitForTimeout(40); }
        await p.waitForTimeout(200);
      } else {
        await p.evaluate(() => { const x = document.querySelector('.hub-sheet__box'); x.scrollTop = x.scrollHeight; x.dispatchEvent(new Event('scroll')); });
        await p.waitForTimeout(250);
        down = await st();
      }
      const back = await st();
      await p.screenshot({ path: `${OUT}/m2-${engine}-${w}x${h}-${kind}.png` });
      const ok = down.xHit && down.xTop >= Math.max(0, down.boxTop) - 1 && down.xTop < down.boxTop + 40 && down.boxBottom <= down.vh + 1 && down.boxTop >= 0 && down.doc === doc0 && (down.max <= 0 || down.shadow) && (phone || back.top === 0 || down.max <= 0);
      if (!ok) bad++;
      console.log(ok ? 'OK ' : 'BAD', engine, w + 'x' + h, kind, 'down', JSON.stringify(down), phone ? '' : 'backdrop-up ' + back.top + ' doc ' + back.doc);
      // the X closes it
      await p.click('.hub-sheet [data-close], .hub-sheet [data-x]');
      await p.waitForTimeout(300);
      const gone = await p.$('.hub-sheet') === null;
      if (!gone) { bad++; console.log('BAD X did not close', w, h, kind); }
    }
    await ctx.close();
  }
  await b.close();
  console.log(bad ? `${bad} BAD` : 'ALL OK');
  process.exit(bad ? 1 : 0);
})();
