// The Hub's recordings: the tab (computer) / the tile under More (phone), the list, the player sheet, Today, the class sheet.
const pw = require('playwright');
const BASE = 'http://127.0.0.1:8095';
const OUT = process.argv[3] || '.';
(async () => {
  const engine = process.argv[2] || 'chromium';
  const b = await pw[engine].launch();
  let bad = 0;
  const check = (c, m) => { console.log((c ? 'OK  ' : 'BAD ') + engine + ' ' + m); if (!c) bad++; };
  for (const phone of [false, true]) {
    const opts = phone ? { ...pw.devices['iPhone 14 Pro'], locale: 'hu-HU', timezoneId: 'Europe/Budapest' } : { viewport: { width: 1280, height: 800 }, locale: 'hu-HU', timezoneId: 'Europe/Budapest' };
    if (engine !== 'webkit' && phone) delete opts.defaultBrowserType;
    const ctx = await b.newContext(opts); const p = await ctx.newPage();
    const errs = []; p.on('pageerror', e => errs.push(e.message));
    const tag = phone ? 'phone' : 'desk';
    await p.goto(BASE + '/wp-login.php'); await p.fill('#user_login', 'olivia'); await p.fill('#user_pass', 'olivia-demo-123');
    await Promise.all([p.waitForNavigation(), p.click('#wp-submit')]);
    await p.goto(BASE + '/wp-admin/admin.php?page=oys&r=' + Date.now() + '#today', { waitUntil: 'load' }); await p.waitForTimeout(2500);
    // Today: the new recordings block
    const todayRec = await p.$('[data-panel="today"] [data-rec]');
    check(!!todayRec, tag + ' Today shows the new recording');
    const tabVisible = await p.evaluate(() => { const t = document.querySelector('.hub-nav__tab--recordings'); return !!t && getComputedStyle(t).display !== 'none'; });
    // Áron, 18 December: „a felvételek telefonon is látszon” – the tab is in the phone's bar too, and a tile under More
    check(tabVisible, tag + (phone ? ' the Recordings tab is in the phone bar' : ' the tab is in the side bar'));
    await p.click('[data-view="more"]'); await p.waitForTimeout(500);
    check(!!(await p.$('[data-panel="more"] [data-goview="recordings"]')), tag + ' … and a tile under More');
    await p.click('.hub-nav__tab--recordings');
    await p.waitForTimeout(1500);
    const list = await p.evaluate(() => [...document.querySelectorAll('[data-panel="recordings"] .hub-rec')].map(li => li.innerText.replace(/\s+/g, ' ').trim()));
    check(list.length >= 1 && /Csoportos flow jóga/.test(list[0]) && /perc/.test(list[0]) && /nézhetik vissza|már nem nézhetik/.test(list[0]), tag + ' list: ' + (list[0] || '—'));
    const help = await p.textContent('.hub-recs__help').catch(() => '');
    check(/napig/.test(help) && /törlődik/.test(help), tag + ' the help line in Hungarian');
    // 19 December: „hol találom a driveon a felvételeket?” / „kösse össze … egy drive fiókkal” – the Drive line under it
    const drive = await p.evaluate(() => { const d = document.querySelector('[data-panel="recordings"] [data-drive]'); if (!d) return null; const r = d.getBoundingClientRect(); return { text: d.innerText.replace(/\s+/g, ' ').trim(), off: d.classList.contains('is-off'), right: Math.round(r.right), vw: innerWidth }; });
    check(drive && (drive.off ? /Még nincs Google Drive bekötve/.test(drive.text) && /nappal törli/.test(drive.text) : /Drive-fiók:|Google Drive/.test(drive.text)) && drive.right <= drive.vw, tag + ' the Drive line: ' + JSON.stringify(drive));
    await p.screenshot({ path: `${OUT}/recs-${engine}-${tag}-list.png` });
    await p.click('[data-panel="recordings"] [data-rec="0"]'); await p.waitForTimeout(1500);
    const sh = await p.evaluate(() => {
      const s = document.querySelector('.hub-sheet--play'); if (!s) return null;
      const v = s.querySelector('video'); const x = s.querySelector('[data-close]'); const xr = x.getBoundingClientRect();
      const hit = document.elementFromPoint(xr.left + xr.width / 2, xr.top + xr.height / 2);
      const dl = s.querySelector('[data-acts] a'); const page = [...s.querySelectorAll('a')].find(a => /oldala/.test(a.textContent));
      return { src: v && v.src, ready: v && v.readyState, err: !!s.querySelector('.hub-player__err'), dl: dl && dl.href, dlText: dl && dl.textContent.trim(), page: page && page.href, xHit: !!(hit && x.contains(hit)), title: s.querySelector('h2').textContent, w: v && Math.round(v.getBoundingClientRect().width), vw: innerWidth };
    });
    check(sh && /oys_replay=\d+&rec=/.test(sh.src) && !/dl=1/.test(sh.src), tag + ' the player plays the recording: ' + JSON.stringify(sh && { ready: sh.ready, err: sh.err, w: sh.w, vw: sh.vw }));
    check(sh && /dl=1/.test(sh.dl) && /Mentés a gépemre/.test(sh.dlText), tag + ' save button: ' + (sh && sh.dlText));
    check(sh && sh.page && /\/elo-ora\/|oys_live|live/.test(sh.page) || (sh && !!sh.page), tag + ' class page link');
    check(sh && sh.xHit, tag + ' the X is on top');
    // the file really comes (a range, as a player asks)
    if (sh) { const r = await p.request.get(sh.src, { headers: { Range: 'bytes=0-99' } }); check([200, 206].includes(r.status()) && /video/.test(r.headers()['content-type'] || ''), tag + ' the address serves the video: ' + r.status() + ' ' + r.headers()['content-type']); }
    await p.waitForTimeout(1200);
    await p.screenshot({ path: `${OUT}/recs-${engine}-${tag}-play.png` });
    await p.click('.hub-sheet--play [data-close]'); await p.waitForTimeout(300);
    check(!(await p.$('.hub-sheet--play')), tag + ' X closes the player');
    // the class sheet: Play the recording
    await p.goto(BASE + '/wp-admin/admin.php?page=oys&r=' + Date.now() + '#s6', { waitUntil: 'load' }); await p.waitForTimeout(2500);
    const btn = await p.$('.hub-sheet--class [data-recplay]');
    check(!!btn, tag + ' the class sheet has „Felvétel lejátszása”');
    if (btn) { await btn.click(); await p.waitForTimeout(1500); check(!!(await p.$('.hub-sheet--play video')) && !(await p.$('.hub-sheet--class')), tag + ' … it opens the player in place of the sheet'); }
    await p.keyboard.press('Escape'); await p.waitForTimeout(300);
    check(!(await p.$('.hub-sheet')), tag + ' Esc closes it');
    check(!errs.length, tag + ' no script errors ' + errs.join(' | '));
    await ctx.close();
  }
  await b.close();
  console.log(bad ? `${bad} BAD` : 'ALL OK'); process.exit(bad ? 1 : 0);
})();
