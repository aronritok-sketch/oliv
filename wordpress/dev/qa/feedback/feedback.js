// The testers' Help button (kérés a chatből, 2026-12-23: „Legyen ott helyben majd az oldalon interaktívan, ahova
// írogathatja az észrevételeit”). On a local test site with the button turned on (a must-use plugin adding
// add_filter( 'oys_feedback_on', '__return_true' )):
//  - a guest of the studio sees no button;
//  - the studio's person (a tester) sees it on the site and in the Studio app, inside the screen and clear of the bottom
//    bars; it opens the panel, takes a kind, a text, a screenshot file and a call request, sends, and lists the note;
//  - the team sees it in Studio → Help and feedback and answers; the tester sees the answer and „Done” in the panel;
//  - on a phone: the panel is a sheet that fits the screen, its close button is reachable, nothing scrolls sideways.
// BASE=<site> TESTER=user:pass GUEST=user:pass TEAM=user:pass OUT=<dir> node feedback.js [chromium|webkit]
const pw = require('playwright'); const fs = require('fs'); const path = require('path');
const BASE = process.env.BASE || 'http://127.0.0.1:8080';
const [TU, TP] = (process.env.TESTER || 'qatester:qa-tester-123').split(':');
const [GU, GP] = (process.env.GUEST || 'fiokteszt:fiok-teszt-123').split(':');
const [AU, AP] = (process.env.TEAM || 'qateam:qa-team-123').split(':');
const OUT = process.env.OUT || path.join(__dirname, 'out'); fs.mkdirSync(OUT, { recursive: true });
const engine = process.argv[2] || 'chromium';
const res = []; const ok = (w, c, i) => { res.push([w, !!c]); console.log((c ? 'OK   | ' : 'FAIL | ') + w + (i ? ' | ' + i : '')); };
const PNG = path.join(OUT, 'shot.png');
fs.writeFileSync(PNG, Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAoAAAAKCAYAAACNMs+9AAAAFklEQVR42mNk+M9Qz0AEYBxVSF+FAP0UCgHq1TjVAAAAAElFTkSuQmCC', 'base64'));
(async () => {
  const b = await pw[engine].launch();
  const phone = engine === 'webkit';
  const ctxOpts = phone ? { ...pw.devices['iPhone 13'], deviceScaleFactor: 1, locale: 'hu-HU' } : { viewport: { width: 1280, height: 860 }, locale: 'hu-HU' };
  const open = async (u, p) => {
    const ctx = await b.newContext(ctxOpts);
    await ctx.addCookies([{ name: 'oy_consent', value: 'denied', url: BASE }]);
    const pg = await ctx.newPage();
    await pg.goto(BASE + '/wp-login.php');
    await pg.fill('#user_login', u); await pg.fill('#user_pass', p);
    await Promise.all([pg.waitForURL(x => !/wp-login\.php/.test(String(x)), { timeout: 30000 }), pg.press('#user_pass', 'Enter')]);
    await pg.waitForLoadState('load');
    // our pages only: WordPress's own landing page (profile.php) can throw while it is left at once
    const errs = []; pg.on('pageerror', e => { if (!/\/wp-admin\/profile\.php/.test(pg.url())) errs.push(pg.url() + ': ' + e.message); });
    return { ctx, pg, errs };
  };
  const geo = pg => pg.evaluate(() => {
    const b = document.querySelector('.oys-fb__btn'); if (!b) return null;
    const r = b.getBoundingClientRect();
    const bars = [...document.querySelectorAll('.tabbar, .hub-nav')].filter(x => getComputedStyle(x).display !== 'none' && x.getBoundingClientRect().height > 0).map(x => x.getBoundingClientRect());
    const hit = bars.some(q => r.bottom > q.top + 1 && r.top < q.bottom && r.right > q.left && r.left < q.right);
    return { top: r.top, bottom: r.bottom, left: r.left, right: r.right, w: innerWidth, h: innerHeight, hit, h44: r.height >= 44 };
  });
  const tag = Date.now().toString(36);

  // a guest: nothing
  { const { ctx, pg } = await open(GU, GP); await pg.goto(BASE + '/'); await pg.waitForTimeout(600);
    ok(`[${engine}] a vendég nem látja a gombot`, !(await pg.$('.oys-fb__btn'))); await ctx.close(); }

  // the tester: on the site and in the Studio app
  const T = await open(TU, TP);
  for (const [name, url] of [['oldal', '/'], ['Stúdió app', '/wp-admin/admin.php?page=oys']]) {
    await T.pg.goto(BASE + url, { waitUntil: 'load' }); await T.pg.waitForTimeout(900);
    const g = await geo(T.pg);
    ok(`[${engine}] ${name}: ott a Segítség gomb, a képernyőn belül, legalább 44 px`, g && g.top >= 0 && g.bottom <= g.h && g.left >= 0 && g.right <= g.w && g.h44, JSON.stringify(g));
    ok(`[${engine}] ${name}: nem takarja az alsó sávot`, g && !g.hit);
    await T.pg.screenshot({ path: path.join(OUT, `${engine}-${name.replace(/\W+/g, '')}-gomb.png`) });
  }
  await T.pg.goto(BASE + '/', { waitUntil: 'load' }); await T.pg.waitForTimeout(700);
  await T.pg.click('.oys-fb__btn');
  await T.pg.waitForSelector('.oys-fb__panel:not([hidden])');
  const pr = await T.pg.evaluate(() => { const p = document.querySelector('.oys-fb__panel').getBoundingClientRect(); const x = document.querySelector('.oys-fb__x').getBoundingClientRect(); return { p: [p.left, p.top, p.right, p.bottom], x: [x.top, x.bottom, x.width], w: innerWidth, h: innerHeight, side: document.documentElement.scrollWidth - innerWidth, focus: document.activeElement && document.activeElement.id }; });
  ok(`[${engine}] a panel kinyílik, a képernyőn belül, a bezárás elérhető`, pr.p[0] >= 0 && pr.p[2] <= pr.w + 0.5 && pr.p[1] >= 0 && pr.p[3] <= pr.h + 0.5 && pr.x[0] >= pr.p[1] && pr.x[2] >= 44, JSON.stringify(pr));
  ok(`[${engine}] nincs vízszintes görgetés, a szövegmező kapja a fókuszt`, pr.side <= 1 && pr.focus === 'oys-fb-text', JSON.stringify(pr));
  await T.pg.click('.oys-fb__kind:has(input[value=bug]) span');
  await T.pg.fill('#oys-fb-text', 'QA ' + tag + ': a naptárban nem látom a hétfőt');
  await T.pg.setInputFiles('.oys-fb__file input', PNG);
  await T.pg.waitForSelector('.oys-fb__preview:not([hidden]) img[src^="data:image/jpeg"]', { timeout: 5000 }).catch(() => {});
  ok(`[${engine}] a képernyőkép előnézete megjelenik`, await T.pg.$('.oys-fb__preview:not([hidden]) img[src^="data:image/jpeg"]'));
  await T.pg.check('.oys-fb__callbox');
  ok(`[${engine}] a hívás kérésénél megjelenik a telefonszám mezője`, await T.pg.isVisible('.oys-fb__phone'));
  await T.pg.fill('.oys-fb__phone', '+36 30 123 4567');
  await T.pg.screenshot({ path: path.join(OUT, `${engine}-panel.png`) });
  await T.pg.click('.oys-fb__send');
  await T.pg.waitForFunction(() => /Köszönjük|Thank you/.test(document.querySelector('.oys-fb__msg').textContent), null, { timeout: 15000 }).catch(() => {});
  const after = await T.pg.evaluate(t => ({ msg: document.querySelector('.oys-fb__msg').textContent, item: [...document.querySelectorAll('.oys-fb__item')].some(i => i.textContent.includes(t)), text: document.querySelector('#oys-fb-text').value }), tag);
  ok(`[${engine}] elküldve: „Köszönjük, megkaptuk!”, a lista elején ott van`, /Köszönjük|Thank you/.test(after.msg) && after.item && after.text === '', JSON.stringify(after));
  await T.pg.screenshot({ path: path.join(OUT, `${engine}-elkuldve.png`) });
  await T.pg.keyboard.press('Escape');
  ok(`[${engine}] Esc bezárja`, await T.pg.$eval('.oys-fb__panel', p => p.hidden));
  ok(`[${engine}] nincs JS-hiba (tesztelő)`, !T.errs.length, T.errs.join(' | '));

  // the team answers
  const A = await open(AU, AP);
  await A.pg.goto(BASE + '/wp-admin/admin.php?page=oys-feedback', { waitUntil: 'load' });
  const item = A.pg.locator('.oys-fbadmin__item', { hasText: tag }).first();
  ok(`[${engine}] a csapat látja: szöveg, hívás, képernyőkép`, (await item.count()) && (await item.locator('a[href^="tel:"]').count()) && (await item.locator('img.oys-fbadmin__shot').count()));
  await item.locator('textarea[name=answer]').fill('Javítottuk ' + tag);
  await item.locator('select[name=status]').selectOption('done');
  await Promise.all([A.pg.waitForNavigation(), item.locator('button').click()]);
  ok(`[${engine}] a válasz elmentve`, await A.pg.locator('.notice-success').count());
  await A.ctx.close();

  await T.pg.reload({ waitUntil: 'load' }); await T.pg.waitForTimeout(600);
  await T.pg.click('.oys-fb__btn');
  await T.pg.waitForFunction(t => [...document.querySelectorAll('.oys-fb__item')].some(i => i.textContent.includes('Javítottuk ' + t)), tag, { timeout: 10000 }).catch(() => {});
  const ans = await T.pg.evaluate(t => { const i = [...document.querySelectorAll('.oys-fb__item')].find(x => x.textContent.includes('QA ' + t)); return i ? { answer: !!i.querySelector('.oys-fb__answer'), state: (i.querySelector('.oys-fb__state') || {}).className } : null; }, tag);
  ok(`[${engine}] a tesztelő a panelen látja a választ és a „Kész” állapotot`, ans && ans.answer && /is-done/.test(ans.state), JSON.stringify(ans));
  await T.pg.screenshot({ path: path.join(OUT, `${engine}-valasz.png`) });
  await T.ctx.close();
  await b.close();
  const f = res.filter(r => !r[1]).length;
  console.log(`feedback ${engine}: ${res.length - f}/${res.length}`);
  process.exit(f ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
