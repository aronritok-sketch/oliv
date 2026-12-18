// The calendar's small dialog (Cancel class?): fits a short window, the title and the buttons stay in view; Keep = nothing happens.
const pw = require('playwright');
(async () => {
  const engine = process.argv[2] || 'chromium';
  const b = await pw[engine].launch();
  let bad = 0;
  for (const [w, h] of [[1280, 800], [700, 330]]) {
    const ctx = await b.newContext({ viewport: { width: w, height: h }, locale: 'hu-HU', timezoneId: 'Europe/Budapest' }); const p = await ctx.newPage();
    await p.goto('http://127.0.0.1:8095/wp-login.php'); await p.fill('#user_login', 'olivia'); await p.fill('#user_pass', 'olivia-demo-123');
    await Promise.all([p.waitForNavigation(), p.click('#wp-submit')]);
    await p.goto('http://127.0.0.1:8095/wp-admin/admin.php?page=' + process.argv[3], { waitUntil: 'load' }); await p.waitForTimeout(2500);
    const ev = await p.$('.oys-ev:not(.is-past):not(.is-cancelled)');
    if (!ev) { console.log('no future class on the calendar'); bad++; await ctx.close(); continue; }
    await ev.click(); await p.waitForTimeout(800);
    await p.click('.oys-drawer [data-cancel]'); await p.waitForTimeout(500);
    const r = await p.evaluate(() => { const bx = document.querySelector('.oys-modal__box').getBoundingClientRect(); const h2 = document.querySelector('.oys-modal__box h2').getBoundingClientRect(); const a = document.querySelector('.oys-modal__actions').getBoundingClientRect(); return { top: Math.round(bx.top), bottom: Math.round(bx.bottom), vh: innerHeight, h2: Math.round(h2.top), act: Math.round(a.bottom) }; });
    const ok = r.top >= 0 && r.bottom <= r.vh && r.h2 >= r.top && r.act <= r.bottom;
    if (!ok) bad++;
    console.log((ok ? 'OK  ' : 'BAD ') + engine + ' ' + w + 'x' + h + ' ' + JSON.stringify(r));
    await p.screenshot({ path: `${process.argv[4] || '.'}/caldlg-${engine}-${w}x${h}.png` });
    await p.click('.oys-modal [data-v="x"]'); await p.waitForTimeout(300);
    if (await p.$('.oys-modal')) { bad++; console.log('BAD Keep did not close'); }
    await ctx.close();
  }
  await b.close(); process.exit(bad ? 1 : 0);
})();
