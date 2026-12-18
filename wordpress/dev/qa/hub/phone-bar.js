// The phone bar with the Recordings tab: every label readable, nothing cut, at 320 / 375 / 393 / 430 wide.
const pw = require('playwright');
(async () => {
  const b = await pw.webkit.launch(); let bad = 0;
  for (const w of [320, 375, 393, 430]) {
    const ctx = await b.newContext({ viewport: { width: w, height: 700 }, isMobile: true, hasTouch: true, deviceScaleFactor: 2 }); const p = await ctx.newPage();
    await p.goto('http://127.0.0.1:8095/wp-login.php'); await p.fill('#user_login', 'olivia'); await p.fill('#user_pass', 'olivia-demo-123');
    await Promise.all([p.waitForNavigation(), p.click('#wp-submit')]);
    await p.goto('http://127.0.0.1:8095/wp-admin/admin.php?page=oys&r=' + w + '#today', { waitUntil: 'load' }); await p.waitForTimeout(2000);
    const r = await p.evaluate(() => [...document.querySelectorAll('.hub-nav__tab')].filter(t => getComputedStyle(t).display !== 'none').map(t => { const s = t.querySelector('span'); return { t: s.textContent, cut: s.scrollWidth > s.clientWidth + 1, w: Math.round(t.getBoundingClientRect().width) }; }));
    const cut = r.filter(x => x.cut);
    if (cut.length || !r.some(x => /Felvételek/.test(x.t))) bad++;
    console.log((cut.length ? 'CUT ' : 'OK  ') + w + ' ' + r.map(x => x.t + (x.cut ? '(…)' : '') + ':' + x.w).join(' '));
    const nav = await p.$('.hub-nav'); await nav.screenshot({ path: `${process.argv[2] || "."}/nav-${w}.png` });
    await ctx.close();
  }
  await b.close(); process.exit(bad ? 1 : 0);
})();
