// The customer card (info panel) in a conversation: scrolled to its end, the X is still on screen and closes it.
const pw = require('playwright');
const BASE = 'http://127.0.0.1:8095';
(async () => {
  const engine = process.argv[2] || 'chromium';
  const b = await pw[engine].launch();
  let bad = 0;
  for (const [w, h, phone] of [[1100, 330, false], [390, 360, true]]) {
    const opts = { viewport: { width: w, height: h }, locale: 'hu-HU', timezoneId: 'Europe/Budapest' };
    if (phone) Object.assign(opts, { isMobile: true, hasTouch: true });
    const ctx = await b.newContext(opts); const p = await ctx.newPage();
    await p.goto(BASE + '/wp-login.php'); await p.fill('#user_login', 'olivia'); await p.fill('#user_pass', 'olivia-demo-123');
    await Promise.all([p.waitForNavigation(), p.click('#wp-submit')]);
    await p.goto(BASE + '/wp-admin/admin.php?page=oys#inbox', { waitUntil: 'load' }); await p.waitForTimeout(1500);
    await p.click('.hub-items [data-key], .hub-items button, .hub-items a', { timeout: 5000 }).catch(() => {});
    await p.waitForTimeout(1200);
    await p.click('[data-info]').catch(e => console.log('no info', e.message.slice(0, 80)));
    await p.waitForTimeout(1200);
    const r = await p.evaluate(() => {
      const c = document.querySelector('[data-ctx]'); c.scrollTop = c.scrollHeight;
      const x = c.querySelector('[data-ctx-close]'); const xr = x.getBoundingClientRect(); const cr = c.getBoundingClientRect();
      const hit = document.elementFromPoint(xr.left + xr.width / 2, xr.top + xr.height / 2);
      return { top: c.scrollTop, max: c.scrollHeight - c.clientHeight, xTop: Math.round(xr.top), cTop: Math.round(cr.top), vis: getComputedStyle(x).display, hit: !!(hit && x.contains(hit)) };
    });
    await p.waitForTimeout(200);
    await p.screenshot({ path: `${process.argv[3] || '.'}/ctx-${engine}-${w}.png` });
    const ok = r.vis !== 'none' && r.hit && r.xTop < r.cTop + 60;
    if (!ok) bad++;
    console.log(ok ? 'OK ' : 'BAD', engine, w + 'x' + h, JSON.stringify(r));
    await ctx.close();
  }
  await b.close(); process.exit(bad ? 1 : 0);
})();
