// The newsletter editor on the local site: toolbar, live preview, picture line, unsaved note. Screens at desk + phone.
const pw = require('playwright');
(async () => {
  const engine = process.argv[2] || 'chromium';
  const b = await pw[engine].launch(); let bad = 0;
  const check = (c, m) => { console.log((c ? 'OK  ' : 'BAD ') + engine + ' ' + m); if (!c) bad++; };
  for (const [w, h] of [[1440, 900], [390, 844]]) {
    const ctx = await b.newContext({ viewport: { width: w, height: h }, locale: 'hu-HU' }); const p = await ctx.newPage();
    const errs = []; p.on('pageerror', e => errs.push(e.message));
    await p.goto('http://127.0.0.1:8095/wp-login.php'); await p.fill('#user_login', 'olivia'); await p.fill('#user_pass', 'olivia-demo-123');
    await Promise.all([p.waitForNavigation(), p.click('#wp-submit')]);
    await p.goto('http://127.0.0.1:8095/wp-admin/admin.php?page=oys-newsletter&edit=0', { waitUntil: 'load' }); await p.waitForTimeout(1200);
    check(await p.$('[data-nl="image"]') !== null && await p.$('[data-nl-preview]') !== null, w + ' toolbar and preview are there');
    await p.fill('[name="subject"]', 'Decemberi órák');
    const ta = '[data-nl-body]';
    await p.fill(ta, 'Szia {first_name}!\n\n');
    await p.focus(ta); await p.evaluate(() => { const t = document.querySelector('[data-nl-body]'); t.setSelectionRange(t.value.length, t.value.length); });
    await p.click('[data-nl="h2"]'); await p.keyboard.type('Ünnepi menetrend');
    await p.keyboard.press('End'); await p.keyboard.type('\n\n');
    await p.click('[data-nl="list"]'); await p.keyboard.type('december 23.: az utolsó óra');
    await p.keyboard.type('\n\n');
    await p.click('[data-nl="quote"]'); await p.keyboard.type('Ha csak 5 perced van, az is gyakorlás.');
    await p.keyboard.type('\n\n');
    await p.click('[data-nl="hr"]');
    // a picture line as the media window would write it (the library itself is WordPress's own)
    await p.evaluate(() => { const t = document.querySelector('[data-nl-body]'); t.value += '![Olívia a folyóparton](http://127.0.0.1:8095/wp-content/themes/olivia-yoga/assets/img/about-sunset-river-1200.jpg)\n\nÖlelés,\nOlívia'; t.dispatchEvent(new Event('input', { bubbles: true })); });
    await p.waitForTimeout(1800);
    const v = await p.$eval(ta, t => t.value);
    check(/## Ünnepi menetrend/.test(v) && /- december 23/.test(v) && /> Ha csak 5/.test(v) && /\n---\n/.test(v), w + ' the toolbar writes the format');
    const pv = await p.evaluate(() => { const d = document.querySelector('[data-nl-preview]').contentDocument; return { h1: d.querySelector('h1') && d.querySelector('h1').textContent, h2: d.querySelector('h2') && d.querySelector('h2').textContent, li: d.querySelectorAll('li').length, img: !!d.querySelector('img[alt="Olívia a folyóparton"]'), quote: /Ha csak 5 perced/.test(d.body.innerText), kick: !/Hírlevél ·/i.test(d.body.innerText) }; });
    check(pv.h1 === 'Decemberi órák' && /Ünnepi/.test(pv.h2 || '') && pv.li === 1 && pv.img && pv.quote && pv.kick, w + ' the live preview follows: ' + JSON.stringify(pv));
    check(await p.$eval('[data-nl-dirty]', e => !e.hidden), w + ' „Még nincs mentve” shows');
    const sub = await p.textContent('[data-nl-subject]');
    check(/Decemberi órák/.test(sub), w + ' the subject line above the preview');
    await p.screenshot({ path: `${process.argv[3] || '.'}/editor-${engine}-${w}.png`, fullPage: w < 600 ? false : false });
    // bold with a selection
    await p.evaluate(() => { const t = document.querySelector('[data-nl-body]'); const i = t.value.indexOf('az utolsó óra'); t.focus(); t.setSelectionRange(i, i + 'az utolsó óra'.length); });
    await p.click('[data-nl="bold"]');
    check(/\*\*az utolsó óra\*\*/.test(await p.$eval(ta, t => t.value)), w + ' bold wraps the selection');
    // save: no leave warning, the draft is saved and the preview stays
    p.on('dialog', d => d.accept());
    await Promise.all([p.waitForNavigation(), p.click('.oys-nl__save .button-primary')]);
    check(/edit=\d+/.test(p.url()) && /\*\*az utolsó óra\*\*/.test(await p.$eval(ta, t => t.value)), w + ' saved as a draft');
    // 19 December: „A hírlevélnél legyen időzítő!” – the timer under the Save buttons
    const when = await p.evaluate(() => { const x = document.querySelector('[data-nl-when]'), s = document.querySelector('.oys-nl__save'); if (!x) return null; const r = x.getBoundingClientRect(); return { below: r.top >= s.getBoundingClientRect().bottom - 1, inForm: !!x.closest('[data-nl-form]'), right: Math.round(r.right), vw: innerWidth, text: x.innerText.replace(/\s+/g, ' ').slice(0, 90) }; });
    check(when && when.below && when.inForm && when.right <= when.vw && /Időzítés/.test(when.text), w + ' the timer under the Save buttons: ' + JSON.stringify(when));
    const url0 = p.url();
    await p.fill('[data-nl-date]', '');
    await p.click('[data-nl-schedule]'); await p.waitForTimeout(700);
    check(p.url() === url0 && await p.evaluate(() => document.activeElement && document.activeElement.hasAttribute('data-nl-date')), w + ' no day: it stays and asks for the day');
    const day = await p.evaluate(() => { const d = new Date(Date.now() + 3 * 864e5); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); });
    await p.fill('[data-nl-date]', day); await p.fill('[data-nl-when] input[type="time"]', '08:15');
    await Promise.all([p.waitForNavigation(), p.click('[data-nl-schedule]')]);
    const banner = await p.textContent('.oys-nl__sched').catch(() => '');
    check(/Időzítve/.test(banner) && await p.$eval('[data-nl-date]', e => e.value) === day && await p.$eval('[data-nl-when] input[type="time"]', e => e.value) === '08:15', w + ' saved and scheduled: ' + banner.replace(/\s+/g, ' ').slice(0, 80));
    check(/Mentés és új időpont/.test(await p.textContent('[data-nl-schedule]')), w + ' … the button now changes the timing');
    // a plain „Save draft” still works with the timer filled in, and keeps the timing
    await Promise.all([p.waitForNavigation(), p.click('.oys-nl__save .button-primary')]);
    check(/Időzítve/.test(await p.textContent('.oys-nl__sched').catch(() => '')), w + ' „Save draft” keeps the timing');
    await p.screenshot({ path: `${process.argv[3] || '.'}/nl-timer-${w}.png`, fullPage: false });
    // cancel the timing, then the draft goes (the demo stays clean)
    await Promise.all([p.waitForNavigation(), p.click('.oys-nl__sched button')]);
    check(!(await p.$('.oys-nl__sched')), w + ' the timing can be cancelled');
    await Promise.all([p.waitForNavigation(), p.click('.button-link-delete')]);
    check(!errs.length, w + ' no script errors ' + errs.join(' | '));
    await ctx.close();
  }
  await b.close(); console.log(bad ? bad + ' BAD' : 'ALL OK'); process.exit(bad ? 1 : 0);
})();
