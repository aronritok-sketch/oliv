// node matrix.js webkit|chromium – the live room, the teacher's page, the account's replays and the replay player on many devices
const pw = require('playwright');
const fs = require('fs');
const engine = process.argv[2];
const U = JSON.parse(fs.readFileSync(__dirname + '/urls.json', 'utf8'));
const FAKE = fs.readFileSync(__dirname + '/fake-lk.js', 'utf8');
const D = pw.devices;
const sets = {
  webkit: [['iPhone SE', D['iPhone SE']], ['iPhone 14 Pro', D['iPhone 14 Pro']], ['iPhone 14 Pro fekvő', D['iPhone 14 Pro landscape']], ['iPhone 15 Pro Max', D['iPhone 15 Pro Max']], ['iPad Mini', D['iPad Mini']], ['iPad Mini fekvő', D['iPad Mini landscape']]],
  chromium: [['Pixel 7', D['Pixel 7']], ['Pixel 7 fekvő', D['Pixel 7 landscape']], ['Galaxy S9+', D['Galaxy S9+']], ['Laptop 1366', { viewport: { width: 1366, height: 768 } }], ['Laptop 1920', { viewport: { width: 1920, height: 1080 } }]],
};
const results = [];
const check = (dev, what, ok, info) => { results.push([dev, what, ok, info || '']); };
async function cookies(p) { await p.evaluate(() => { const c = [...document.querySelectorAll('button')].find(x => /Elfogadom/.test(x.textContent)); if (c) c.click(); }); }
async function login(p, user, pass) {
  await p.goto('http://127.0.0.1:8080/wp-login.php', { waitUntil: 'load' });
  await p.fill('#user_login', user); await p.fill('#user_pass', pass);
  await Promise.all([p.waitForNavigation(), p.click('#wp-submit')]);
}
// how far anything reaches past the right edge – the site header left out (the local test site has the long sample menu)
const overflow = p => p.evaluate(() => { const W = innerWidth; let m = 0; document.querySelectorAll('body *').forEach(e => { if (e.closest('.site-header, header.header, svg') || getComputedStyle(e).position === 'fixed') return; const x = e.getBoundingClientRect(); if (x.width > 0 && x.right - W > m) m = Math.round(x.right - W); }); return Math.min(m, document.documentElement.scrollWidth - W); });
// Áron, 15 December (the new room): the buttons in one row, round and big enough, the panels inside the screen
const inScreen = (p, sel) => p.evaluate(s => { const e = document.querySelector(s); if (!e || e.hidden || !e.offsetParent && getComputedStyle(e).position !== 'fixed') return false; const r = e.getBoundingClientRect(); return r.width > 0 && r.top >= -1 && r.left >= -1 && r.bottom <= innerHeight + 1 && r.right <= innerWidth + 1; }, sel);
const barInfo = p => p.evaluate(() => { const btns = [...document.querySelectorAll('.oys-live__bar .oys-live__btn')].filter(e => e.offsetParent); const ico = btns.map(e => (e.classList.contains('is-end') ? e : e.querySelector('.oys-live__ico') || e).getBoundingClientRect()); const tops = btns.map(e => Math.round(e.getBoundingClientRect().top)); return { n: btns.length, rowSpread: tops.length ? Math.max(...tops) - Math.min(...tops) : 0, minIco: ico.length ? Math.round(Math.min(...ico.map(r => Math.min(r.width, r.height)))) : 0, out: btns.filter(e => { const r = e.getBoundingClientRect(); return r.left < -1 || r.right > innerWidth + 1 || r.bottom > innerHeight + 1; }).map(e => e.getAttribute('aria-label')) }; });
(async () => {
  const b = await pw[engine].launch();
  for (const [name, opt] of sets[engine]) {
    const o = { ...opt, deviceScaleFactor: 1 };
    const phone = !!opt.isMobile;
    const shotName = name.replace(/\W+/g, '-');
    // 1) a guest in the live room
    {
      const ctx = await b.newContext(o); const p = await ctx.newPage();
      const errs = []; p.on('pageerror', e => errs.push(e.message));
      await p.route('**/livekit-client.umd.js*', r => r.fulfill({ contentType: 'application/javascript', body: FAKE }));
      // the screen has to stay on during the class: count the wake lock requests and releases
      await p.addInitScript(() => { window.__wake = { req: 0, rel: 0 }; const lock = { request: () => { window.__wake.req++; return Promise.resolve({ release: () => { window.__wake.rel++; return Promise.resolve(); }, addEventListener() {} }); } }; try { Object.defineProperty(Navigator.prototype, 'wakeLock', { get: () => lock, configurable: true }); } catch (e) {} });
      await p.goto(U.guest, { waitUntil: 'load' }); await cookies(p);
      const jb = await p.$('[data-live-join]'); const jr = jb && await jb.boundingBox();
      check(name, 'váró: belépés gomb látszik, elég nagy', !!jr && jr.height >= 44, jr ? Math.round(jr.height) + 'px' : 'nincs');
      check(name, 'váró: nincs vízszintes kilógás', (await overflow(p)) <= 1, await overflow(p));
      await p.click('[data-live-join]'); await p.waitForTimeout(1500);
      const st = await p.evaluate(() => { const r = el => el.getBoundingClientRect(); const m = r(document.querySelector('[data-live-main]')); return { live: document.querySelector('[data-oys-live]').classList.contains('is-live'), lobby: getComputedStyle(document.querySelector('[data-live-lobby]')).display, mainH: m.height, mainW: m.width, vh: innerHeight, vw: innerWidth, chat: document.querySelector('[data-oys-live]').classList.contains('chat-open') }; });
      const bi = await barInfo(p);
      check(name, 'belépés után: terem, váró eltűnt', st.live && st.lobby === 'none', st.lobby);
      const wk = await p.evaluate(() => window.__wake);
      check(name, 'belépés után: a kijelző ébren marad (wake lock)', wk.req >= 1 && wk.rel === 0, JSON.stringify(wk));
      check(name, 'a tanár képe nagy (≥ 35% magas)', st.mainH >= st.vh * 0.35, Math.round(st.mainH) + '/' + st.vh);
      check(name, 'gombok a képernyőn belül', bi.out.length === 0 && bi.n >= 5, bi.out.join(',') || bi.n + ' gomb');
      check(name, 'gombok egy sorban', bi.rowSpread <= 2, bi.rowSpread + 'px');
      check(name, 'gombok elég nagyok (≥ 40px)', bi.minIco >= 40, bi.minIco + 'px');
      check(name, 'résztvevő: a chat alapból csukva, a kép a fő', !st.chat, '');
      // the chat: opens with its button, inside the screen, the buttons stay reachable; a new message: count + preview
      await p.evaluate(() => window.oysLiveChatNew({ name: 'Kiss Anna', body: 'Sziasztok!' }));
      await p.waitForTimeout(100);
      const nb = await p.evaluate(() => { const c = document.querySelector('.oys-live__btn.is-chat .oys-live__count'); const t = document.querySelector('.oys-live__toast'); return { n: c && !c.hidden ? c.textContent : '', toast: !!t && !t.hidden && t.textContent.includes('Kiss Anna') }; });
      check(name, 'új üzenet: szám a Chat gombon és rövid előnézet', nb.n === '1' && nb.toast, JSON.stringify(nb));
      await p.click('.oys-live__btn.is-chat'); await p.waitForTimeout(350);
      // on a phone the sheet slides up (animation oys-sheet, .22s): measure it where it stops, not mid-way on a busy machine
      await p.waitForFunction(() => { const c = document.querySelector('.oys-live__chat'); return !c || c.getAnimations().every(a => a.playState !== 'running'); }, null, { timeout: 3000 }).catch(() => {});
      const ch = await p.evaluate(() => ({ open: document.querySelector('[data-oys-live]').classList.contains('chat-open'), badge: (document.querySelector('.oys-live__btn.is-chat .oys-live__count') || { hidden: true }).hidden }));
      const chIn = await inScreen(p, '.oys-live__chat');
      const chBtns = await barInfo(p);
      check(name, 'chat: kinyílik, a képernyőn belül, a gombok elérhetők', ch.open && ch.badge && chIn && chBtns.out.length === 0, JSON.stringify(ch) + ' in:' + chIn);
      if (phone) { await p.screenshot({ path: `${__dirname}/shot-${shotName}-chat.png` }); }
      await p.click('.oys-live__chat [data-live-chat-close]'); await p.waitForTimeout(150);
      check(name, 'chat: a ✕ bezárja', !(await p.evaluate(() => document.querySelector('[data-oys-live]').classList.contains('chat-open'))), '');
      // the order: who speaks first, cameras on, the camera off last
      await p.evaluate(() => { const r = window.__lkRoom; const e = r.remoteParticipants.get('b3'); e.isSpeaking = true; r.emit('as', [e]); });
      await p.waitForTimeout(200);
      const ord = await p.evaluate(() => [...document.querySelectorAll('[data-live-tiles] .oys-live__tile')].map(t => [t.querySelector('figcaption').textContent, +getComputedStyle(t).order]).sort((a, b) => a[1] - b[1]).map(x => x[0]));
      const others = ord.filter(x => x !== 'Te');
      check(name, 'sorrend: beszélő elöl, kamera nélküli hátul', others[0] === 'Szabó Éva' && others[others.length - 1] === 'Nagy Péter', ord.join(' > '));
      check(name, 'teljes név a képen', ord.includes('Kiss Anna'), '');
      await p.click('.oys-live__btn.is-more'); await p.waitForTimeout(200);
      check(name, 'Több menü: a képernyőn belül', await inScreen(p, '.oys-live__menu'), '');
      await p.click('.oys-live__mi.is-tv');
      await p.waitForTimeout(200);
      const cast = await p.evaluate(() => { const c = document.querySelector('.oys-cast'); if (!c) return null; const r = c.getBoundingClientRect(); return { t: c.querySelector('.oys-cast__main').textContent.slice(0, 30), in: r.top >= 0 && r.bottom <= innerHeight + 1 && r.left >= 0 && r.right <= innerWidth + 1 }; });
      const want = /iPhone|iPad/.test(name) ? 'iPhone' : (/Pixel|Galaxy/.test(name) ? 'Android' : 'Számítógép');
      check(name, 'Tévére: az eszköznek való útmutató, a képernyőn belül', !!cast && cast.in && cast.t.startsWith(want), cast ? cast.t : 'nincs');
      if (phone) { await p.screenshot({ path: `${__dirname}/shot-${shotName}-tv.png` }); }
      await p.click('.oys-cast .btn');
      await p.click('.oys-live__fs');
      await p.waitForTimeout(300);
      const fu = await p.evaluate(() => { const m = document.querySelector('[data-live-main]').getBoundingClientRect(); const bar = document.querySelector('[data-live-bar]').getBoundingClientRect(); return { full: document.querySelector('[data-oys-live]').classList.contains('is-full') || !!document.fullscreenElement, h: m.height, vh: innerHeight, barIn: bar.bottom <= innerHeight + 1 }; });
      check(name, phone ? 'teljes képernyő: a kép kitölti (≥ 70%)' : 'teljes képernyő: a böngésző teljes képernyője', phone ? fu.full && fu.h >= fu.vh * 0.7 && fu.barIn : fu.full, Math.round(fu.h) + '/' + fu.vh);
      if (phone) { await p.screenshot({ path: `${__dirname}/shot-${shotName}-full.png` }); }
      await p.click('.oys-live__fs'); await p.waitForTimeout(200);
      await p.click('.oys-live__btn.is-leave'); await p.waitForTimeout(500);
      const wk2 = await p.evaluate(() => window.__wake);
      check(name, 'kilépés után: a kijelző újra lezárhat', wk2.rel >= 1, JSON.stringify(wk2));
      check(name, 'résztvevő: nincs JS-hiba', errs.length === 0, errs.join('|'));
      await ctx.close();
    }
    // 2) the teacher (laptop, iPad, one phone)
    if (!phone || name === 'iPhone 14 Pro' || name === 'Pixel 7' || /iPad/.test(name)) {
      const ctx = await b.newContext(o); const p = await ctx.newPage();
      const errs = []; p.on('pageerror', e => errs.push(e.message));
      await p.route('**/livekit-client.umd.js*', r => r.fulfill({ contentType: 'application/javascript', body: FAKE }));
      await login(p, 'hubteszt', 'hub-teszt-123');
      await p.goto(U.teacher, { waitUntil: 'load' }); await cookies(p);
      await p.click('[data-live-join]'); await p.waitForTimeout(1500);
      const t = await p.evaluate(() => ({ go: !!document.querySelector('.oys-live__bar [data-live-rec].is-go'), end: !!document.querySelector('.oys-live__btn.is-end'), step: (document.querySelector('.oys-live__step') || {}).textContent || '', chat: document.querySelector('[data-oys-live]').classList.contains('chat-open'), wide: innerWidth >= 900 }));
      check(name, 'tanár: „Felvétel” lüktet, „Óra befejezése” ott van, mit tegyen most', t.go && t.end && t.step.length > 10, t.step.slice(0, 40));
      check(name, 'tanár: a chat laptopon nyitva, telefonon csukva', t.chat === t.wide, String(t.chat));
      const tb = await barInfo(p);
      check(name, 'tanár: gombok egy sorban, a képernyőn belül, elég nagyok', tb.rowSpread <= 2 && tb.out.length === 0 && tb.minIco >= 40, JSON.stringify(tb));
      await p.click('.oys-live__btn.is-music'); await p.waitForTimeout(200);
      const mu = await inScreen(p, '.oys-live__musicpop');
      await p.click('.oys-live__btn.is-music'); await p.waitForTimeout(150);
      const muClosed = await p.evaluate(() => document.querySelector('.oys-live__musicpop').hidden);
      check(name, 'tanár: Zene gomb – panel nyílik a képernyőn belül, újra megnyomva csukódik', mu && muClosed, mu + '/' + muClosed);
      await p.click('.oys-live__btn.is-more'); await p.waitForTimeout(200);
      await p.click('.oys-live__mi.is-devs'); await p.waitForTimeout(300);
      const dv = await p.evaluate(() => [...document.querySelectorAll('.oys-live__devs .oys-live__field')].filter(e => !e.hidden).length);
      check(name, 'tanár: Több → Kamera és mikrofon: két lista, a képernyőn belül', dv === 2 && await inScreen(p, '.oys-live__devs'), dv);
      await p.keyboard.press('Escape');
      check(name, 'tanár: nincs vízszintes kilógás', (await overflow(p)) <= 1, await overflow(p));
      await p.screenshot({ path: `${__dirname}/shot-${shotName}-tanar.png` });
      check(name, 'tanár: nincs JS-hiba', errs.length === 0, errs.join('|'));
      await ctx.close();
    }
    // 3) the account: „Visszanézés”
    {
      const ctx = await b.newContext(o); const p = await ctx.newPage();
      await login(p, 'fiokteszt', 'fiok-teszt-123');
      await p.goto('http://127.0.0.1:8080/account/?tab=bookings', { waitUntil: 'load' }); await cookies(p);
      const r = await p.evaluate(() => { const s = document.querySelector('.oys-replays'); const btn = s && s.querySelector('.btn'); const x = btn && btn.getBoundingClientRect(); return { has: !!s, h: x ? x.height : 0, txt: s ? s.textContent.replace(/\s+/g, ' ').slice(0, 80) : '' }; });
      check(name, 'fiók: „Visszanézés” rész, nagy gomb', r.has && r.h >= 44, r.txt);
      check(name, 'fiók: nincs vízszintes kilógás', (await overflow(p)) <= 1, await overflow(p));
      if (phone && !/fekvő/.test(name)) { const el = await p.$('.oys-replays'); if (el) { await el.scrollIntoViewIfNeeded(); await p.screenshot({ path: `${__dirname}/shot-${shotName}-fiok.png` }); } }
      await ctx.close();
    }
    // 4) after the class: the replay and „Tévére”
    {
      const ctx = await b.newContext(o); const p = await ctx.newPage();
      await p.goto(U.after, { waitUntil: 'load' }); await cookies(p);
      const btn = await p.$('[data-live-replay]');
      if (btn) { await btn.click(); await p.waitForTimeout(400); }
      const r = await p.evaluate(() => { const v = document.querySelector('.oys-live__player'); const tv = document.querySelector('.oys-live__tv'); return { v: !!v && v.getAttribute('x-webkit-airplay') === 'allow' && !!v.src, tv: !!tv && tv.getBoundingClientRect().height >= 36 }; });
      check(name, 'óra után: lejátszó + Tévére gomb', !!btn && r.v && r.tv, JSON.stringify(r));
      check(name, 'óra után: nincs vízszintes kilógás', (await overflow(p)) <= 1, await overflow(p));
      await ctx.close();
    }
  }
  await b.close();
  const bad = results.filter(x => !x[2]);
  for (const r of results) console.log((r[2] ? 'OK  ' : 'HIBA') + ' | ' + r[0] + ' | ' + r[1] + (r[3] !== '' ? ' | ' + r[3] : ''));
  console.log(`\n${engine}: ${results.length - bad.length}/${results.length} rendben`);
})().catch(e => { console.error(e); process.exit(1); });
