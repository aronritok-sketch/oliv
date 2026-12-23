// 23 December: „gyiknél oldd meg a főoldalon, hogy ha lenyitom, ne ugorjon fel”. Opening a question closes the open one
// above it; the tapped title must stay where it was in every frame, from the first one on (measured from before the
// click, so even a moment the browser would show in between counts). And the folding still works: one open at a time,
// a tap on the open one closes it, the keyboard opens it, the FAQ page the same, the class page's price cards (open and
// fixed on a computer, folding on a phone).
// node faq.js chromium|webkit [base, default http://127.0.0.1:8095]   (WebKit: PLAYWRIGHT_BROWSERS_PATH=<webkit>)
const pw = require('playwright');
(async () => {
  const engine = process.argv[2] || 'chromium', base = process.argv[3] || 'http://127.0.0.1:8095';
  const b = await pw[engine].launch();
  let bad = 0;
  const check = (c, m) => { console.log((c ? 'OK  ' : 'BAD ') + engine + ' ' + m); if (!c) bad++; };
  const open = async (w) => { const o = w < 600 ? { ...pw.devices['iPhone 14 Pro'] } : { viewport: { width: w, height: 760 } }; if (engine !== 'webkit') delete o.defaultBrowserType; const ctx = await b.newContext({ ...o, locale: 'hu-HU' }); const p = await ctx.newPage(); return [ctx, p]; };
  const states = (p, sel) => p.$$eval(sel, ds => ds.map(d => d.open ? 1 : 0).join(''));
  for (const w of [1280, 852, 390]) {
    for (const path of ['/', '/gyakori-kerdesek/']) {
      let worst = 0, tried = 0;
      for (const where of (w < 600 ? ['start', 'center'] : ['start', 'center', 'end'])) {
        for (const seq of [[1], [1, 2], [3, 1], [2, 0]]) {
          const [ctx, p] = await open(w);
          await p.goto(base + path, { waitUntil: 'load' }); await p.addStyleTag({ content: '.oy-consent{display:none!important}' });
          for (const i of seq) {
            const s = (await p.$$('.faq > details > summary'))[i]; if (!s) continue;
            await s.evaluate((e, where) => { const r = e.getBoundingClientRect(); const pad = where === 'start' ? 90 : where === 'end' ? innerHeight - 120 : innerHeight / 2; window.scrollTo({ top: scrollY + r.top - pad, behavior: 'instant' }); }, where);
            await p.waitForTimeout(350);
            const before = await s.evaluate(e => e.getBoundingClientRect().top);
            await p.evaluate((i) => { const el = document.querySelectorAll('.faq > details > summary')[i]; window.__tr = []; const t0 = performance.now(); const f = () => { window.__tr.push(el.getBoundingClientRect().top); if (performance.now() - t0 < 900) requestAnimationFrame(f); }; requestAnimationFrame(f); }, i);
            const bb = await s.boundingBox();
            if (w < 600) await p.touchscreen.tap(bb.x + 40, bb.y + bb.height / 2); else await p.mouse.click(bb.x + 40, bb.y + bb.height / 2);
            await p.waitForTimeout(1000);
            const tr = await p.evaluate(() => window.__tr);
            worst = Math.max(worst, ...tr.map(t => Math.abs(t - before))); tried++;
            const st = await states(p, '.faq > details');
            if (st.split('').filter(x => x === '1').length !== 1 || st[i] !== '1') check(false, `w${w} ${path} after q${i}: open ${st}`);
          }
          await ctx.close();
        }
      }
      check(worst <= 2, `w${w} ${path}: the tapped question stays put in every frame (${tried} taps, worst ${Math.round(worst)}px)`);
    }
    // the open one closes on a tap; the keyboard opens one
    const [ctx, p] = await open(w);
    await p.goto(base + '/', { waitUntil: 'load' }); await p.addStyleTag({ content: '.oy-consent{display:none!important}' });
    const s0 = (await p.$$('.faq > details > summary'))[0];
    await s0.evaluate(e => e.scrollIntoView({ block: 'center', behavior: 'instant' })); await p.waitForTimeout(200);
    const b0 = await s0.boundingBox();
    if (w < 600) await p.touchscreen.tap(b0.x + 40, b0.y + b0.height / 2); else await p.mouse.click(b0.x + 40, b0.y + b0.height / 2);
    await p.waitForTimeout(300);
    check(!/1/.test(await states(p, '.faq > details')), `w${w} a tap on the open question closes it`);
    if (w >= 600) {
      await p.focus('.faq > details:nth-child(2) > summary'); await p.keyboard.press('Enter'); await p.waitForTimeout(300);
      check((await states(p, '.faq > details'))[1] === '1', `w${w} Enter on a question opens it`);
    }
    await ctx.close();
    // the price cards of a class page: fixed open on a computer, folding on a phone
    const [c2, q] = await open(w);
    await q.goto(base + '/online-orak/magan-jogaora/', { waitUntil: 'load' }); await q.addStyleTag({ content: '.oy-consent{display:none!important}' });
    const pairs = await q.$$('details.oj-price--pair > summary');
    if (pairs.length) {
      const before = await states(q, 'details.oj-price--pair');
      await pairs[0].evaluate(e => e.scrollIntoView({ block: 'center', behavior: 'instant' })); await q.waitForTimeout(200);
      const pb = await pairs[0].boundingBox();
      if (w < 600) await q.touchscreen.tap(pb.x + 20, pb.y + pb.height / 2); else await q.mouse.click(pb.x + 20, pb.y + pb.height / 2);
      await q.waitForTimeout(300);
      const after = await states(q, 'details.oj-price--pair');
      if (w >= 700) check(/^1+$/.test(before) && before === after, `w${w} the pair price cards stay open on a computer (${before} → ${after})`);
      else check(after[0] !== before[0], `w${w} a pair price card folds on a phone (${before} → ${after})`);
    }
    await c2.close();
  }
  console.log(bad ? bad + ' BAD' : 'ALL OK');
  await b.close(); process.exit(bad ? 1 : 0);
})();
