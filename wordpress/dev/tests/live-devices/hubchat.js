// node hubchat.js – Olívia, 31 December (képernyőkép: „Ez itt szarul néz ki”): in the Studio on her iPhone the class
// chat ended under the message box and the list showed below it – the conversation had kept the keyboard's height. The
// test plays the keyboard with a stand-in visualViewport (what is visible shrinks and grows back) and checks that the
// conversation always fills the screen when the keyboard is closed: also when the field keeps the focus, when a tap on
// the messages closes it, and when the list's search field had the focus before the conversation opened.
// Chromium or WebKit (node hubchat.js webkit), phone size. Needs the local site, urls.json (see README) and WP_DIR (the local WordPress).
const pw = require('playwright');
const fs = require('fs');
const { execFileSync } = require('child_process');
const results = [];
const check = (what, ok, info) => { results.push(ok); console.log((ok ? 'OK  ' : 'HIBA') + ' | ' + what + (info ? ' | ' + info : '')); };
const sleep = ms => new Promise(r => setTimeout(r, ms));
async function until(p, fn, ms, arg) { const end = Date.now() + ms; while (Date.now() < end) { if (await p.evaluate(fn, arg)) return true; await sleep(150); } return false; }

(async () => {
  // a class with a few chat messages (the participants' thanks after the class)
  const sid = parseInt(execFileSync('php', ['-r', `require "wp-load.php"; $id = OYS_Schedule::save( array( "kind" => "group", "class_slug" => "hatha-flow", "title" => "Csoportos online jóga", "format" => "online", "starts_at" => gmdate( "Y-m-d H:i:s", time() - 20 * HOUR_IN_SECONDS ), "ends_at" => gmdate( "Y-m-d H:i:s", time() - 18 * HOUR_IN_SECONDS ), "capacity" => 12, "status" => "scheduled", "price_cents" => 300000 ) ); $s = OYS_Schedule::get( $id ); foreach ( array( "Köszönjük! Boldog Új Évet!", "Köszönöm az órát!", "Boldog új évet!" ) as $i => $t ) { OYS_Live::post_message( $s, array( "owner" => false, "booking" => null, "user_id" => 0, "name" => "Vendég " . ( $i + 1 ) ), $t ); } echo $id;`], { cwd: process.env.WP_DIR }).toString().trim().split('\n').pop(), 10);
  const engine = process.argv[2] === 'webkit' ? 'webkit' : 'chromium'; // webkit: PLAYWRIGHT_BROWSERS_PATH to its build
  const b = await pw[engine].launch();
  const ctx = await b.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 1 });
  // the keyboard: what is visible gets shorter (55 %) and back, like iOS's visualViewport
  await ctx.addInitScript(() => {
    const vv = new EventTarget();
    let h = window.innerHeight;
    Object.defineProperty(vv, 'height', { get: () => h });
    Object.defineProperty(vv, 'width', { get: () => window.innerWidth });
    Object.defineProperty(vv, 'offsetTop', { get: () => 0 });
    Object.defineProperty(vv, 'scale', { get: () => 1 });
    Object.defineProperty(window, 'visualViewport', { get: () => vv, configurable: true });
    window.__kb = (open) => { h = open ? Math.round(window.innerHeight * 0.55) : window.innerHeight; vv.dispatchEvent(new Event('resize')); };
    window.__kbQuiet = (open) => { h = open ? Math.round(window.innerHeight * 0.55) : window.innerHeight; }; // no event (what iOS sometimes does)
  });
  const p = await ctx.newPage();
  const errs = [];
  p.on('pageerror', e => errs.push(e.message));
  await p.goto('http://127.0.0.1:8080/wp-login.php');
  await p.fill('#user_login', 'hubteszt'); await p.fill('#user_pass', 'hub-teszt-123');
  await Promise.all([p.waitForNavigation(), p.click('#wp-submit')]);
  await p.goto('http://127.0.0.1:8080/wp-admin/admin.php?page=oys#c' + sid, { waitUntil: 'load' });
  const layer = () => { const c = document.querySelector('.hub-conv'); const r = c ? c.getBoundingClientRect() : null; return r && getComputedStyle(c).display !== 'none' ? { top: Math.round(r.top), bottom: Math.round(r.bottom), h: Math.round(r.height), vh: innerHeight } : null; };
  const fills = () => { const c = document.querySelector('.hub-conv'); if (!c || getComputedStyle(c).display === 'none') return false; const r = c.getBoundingClientRect(); return r.top <= 1 && r.bottom >= innerHeight - 1; };
  const keyboardHigh = () => { const c = document.querySelector('.hub-conv'); if (!c) return false; const r = c.getBoundingClientRect(); return Math.abs(r.height - Math.round(innerHeight * 0.55)) <= 2; };
  check('az óra chatje megnyílik (Stúdió, telefon)', await until(p, () => !!document.querySelector('.hub.is-conv .hub-msgs li'), 8000));
  check('a beszélgetés kitölti a képernyőt', await until(p, fills, 3000), JSON.stringify(await p.evaluate(layer)));

  // typing: the keyboard opens, the conversation fits above it
  await p.evaluate(() => document.querySelector('.hub-conv textarea').focus());
  await p.evaluate(() => window.__kb(true));
  check('gépelés: a beszélgetés a billentyűzet fölé fér (az üzenetmező látszik)', await until(p, keyboardHigh, 3000), JSON.stringify(await p.evaluate(layer)));
  // the keyboard goes away while the field keeps the focus (what iOS did): the conversation fills the screen again
  await p.evaluate(() => window.__kb(false));
  check('a billentyűzet bezárul, a mező fókuszban marad: újra teljes képernyő (nem látszik alatta a lista)', await until(p, fills, 3000), JSON.stringify(await p.evaluate(layer)));

  // the keyboard open again; a tap on the messages closes it
  await p.evaluate(() => { document.querySelector('.hub-conv textarea').focus(); window.__kb(true); });
  await until(p, keyboardHigh, 3000);
  const box = await p.evaluate(() => { const r = document.querySelector('.hub-msgs').getBoundingClientRect(); return { x: Math.round(r.left + r.width / 2), y: Math.round(r.top + 30) }; });
  await p.touchscreen.tap(box.x, box.y);
  check('koppintás az üzenetekre: a mező elengedi a fókuszt (a billentyűzet bezárul)', await until(p, () => document.activeElement && document.activeElement.tagName !== 'TEXTAREA', 3000));
  await p.evaluate(() => window.__kb(false));
  check('… és a beszélgetés kitölti a képernyőt', await until(p, fills, 3000), JSON.stringify(await p.evaluate(layer)));

  // the list's search field had the focus (keyboard open) when the conversation opened
  await p.evaluate(() => document.querySelector('[data-back]').click());
  await until(p, () => !document.querySelector('.hub.is-conv'), 3000);
  const hasSearch = await p.evaluate(() => { const i = document.querySelector('[data-q]'); if (!i) return false; i.focus(); window.__kb(true); return document.activeElement === i; });
  check('(a lista keresőmezője fókuszban, nyitott billentyűzettel)', hasSearch);
  await sleep(300);
  await p.evaluate((id) => { const a = document.querySelector('.hub-item[data-key="c' + id + '"]'); if (a) a.click(); }, sid);
  check('… a beszélgetés megnyílik', await until(p, () => !!document.querySelector('.hub.is-conv .hub-msgs li'), 5000));
  check('… a keresőmező elengedte a fókuszt', await until(p, () => !document.activeElement || document.activeElement.tagName !== 'INPUT', 3000));
  await p.evaluate(() => window.__kb(false));
  check('… és a beszélgetés teljes képernyő', await until(p, fills, 3000), JSON.stringify(await p.evaluate(layer)));
  // the field with the keyboard disappears (back to the list, another conversation drawn) and the phone does not say the
  // keyboard went away (what is visible stays short, no event): the next conversation still fills the screen
  await p.evaluate(() => { document.querySelector('.hub-conv textarea').focus(); window.__kb(true); });
  await until(p, keyboardHigh, 3000);
  await p.evaluate(() => { window.__kbSilent = true; });
  await p.evaluate(() => document.querySelector('[data-back]').click());
  await until(p, () => !document.querySelector('.hub.is-conv'), 3000);
  await p.evaluate((id) => { const a = document.querySelector('.hub-item[data-key="c' + id + '"]'); if (a) a.click(); }, sid);
  await until(p, () => !!document.querySelector('.hub.is-conv .hub-msgs li'), 5000);
  await p.evaluate(() => window.__kbQuiet(false)); // the keyboard is gone, but nobody was told
  check('a billentyűzetes mező eltűnt, a telefon nem szólt: a következő beszélgetés is teljes képernyő', await until(p, fills, 3000), JSON.stringify(await p.evaluate(layer)));
  check('nincs JS-hiba', !errs.length, errs.join('; '));
  await b.close();
  execFileSync('php', ['-r', `require "wp-load.php"; OYS_Live::wipe( ${sid} ); OYS_Schedule::save( array( "status" => "cancelled" ), ${sid} );`], { cwd: process.env.WP_DIR });
  const bad = results.filter(x => !x).length;
  console.log('\nhubchat: ' + (results.length - bad) + '/' + results.length + ' rendben');
  process.exit(bad ? 1 : 0);
})();
