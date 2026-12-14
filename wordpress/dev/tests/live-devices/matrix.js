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
      const st = await p.evaluate(() => { const r = el => el.getBoundingClientRect(); const m = r(document.querySelector('[data-live-main]')); const bar = [...document.querySelectorAll('.oys-live__bar .oys-live__btn, .oys-live__bar select')].filter(e => e.offsetParent); return { live: document.querySelector('[data-oys-live]').classList.contains('is-live'), lobby: getComputedStyle(document.querySelector('[data-live-lobby]')).display, mainH: m.height, mainW: m.width, vh: innerHeight, vw: innerWidth, bar: bar.map(e => { const x = r(e); return [e.textContent.trim(), Math.round(x.top), Math.round(x.bottom), Math.round(x.height), Math.round(x.left), Math.round(x.right)]; }) }; });
      check(name, 'belépés után: terem, váró eltűnt', st.live && st.lobby === 'none', st.lobby);
      const wk = await p.evaluate(() => window.__wake);
      check(name, 'belépés után: a kijelző ébren marad (wake lock)', wk.req >= 1 && wk.rel === 0, JSON.stringify(wk));
      check(name, 'a tanár képe nagy (≥ 35% magas)', st.mainH >= st.vh * 0.35, Math.round(st.mainH) + '/' + st.vh);
      const out = st.bar.filter(x => x[2] > st.vh + 1 || x[1] < 0 || x[4] < 0 || x[5] > st.vw + 1);
      check(name, 'gombok a képernyőn belül', out.length === 0, out.map(x => x[0]).join(',') || st.bar.length + ' gomb');
      const small = st.bar.filter(x => x[3] < 36);
      check(name, 'gombok elég nagyok (≥ 36px)', small.length === 0, small.map(x => x[0] + ':' + x[3]).join(',') || 'ok');
      // the order: who speaks first, cameras on, the camera off last
      await p.evaluate(() => { const r = window.__lkRoom; const e = r.remoteParticipants.get('b3'); e.isSpeaking = true; r.emit('as', [e]); });
      await p.waitForTimeout(200);
      const ord = await p.evaluate(() => [...document.querySelectorAll('[data-live-tiles] .oys-live__tile')].map(t => [t.querySelector('figcaption').textContent, +getComputedStyle(t).order]).sort((a, b) => a[1] - b[1]).map(x => x[0]));
      const others = ord.filter(x => x !== 'Te');
      check(name, 'sorrend: beszélő elöl, kamera nélküli hátul', others[0] === 'Szabó Éva' && others[others.length - 1] === 'Nagy Péter', ord.join(' > '));
      check(name, 'teljes név a képen', ord.includes('Kiss Anna'), '');
      await p.click('.oys-live__btn.is-tv');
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
      const t = await p.evaluate(() => ({ go: !!document.querySelector('[data-live-rec].is-go'), end: !!document.querySelector('.oys-live__btn.is-end'), devs: [...document.querySelectorAll('.oys-live__dev')].filter(e => !e.hidden).length, step: (document.querySelector('.oys-live__step') || {}).textContent || '', fold: !!document.querySelector('.oys-live__fold') }));
      check(name, 'tanár: „Felvétel indítása” lüktet, „Óra befejezése” ott van', t.go && t.end, t.step.slice(0, 40));
      check(name, 'tanár: kamera- és mikrofonlista', t.devs === 2, t.devs);
      const fs0 = await p.evaluate(() => getComputedStyle(document.querySelector('.oys-live__music')).display);
      const narrow = await p.evaluate(() => innerWidth <= 820);
      check(name, 'tanár: keskeny kijelzőn a beállítások alapból rejtve, szélesen látszanak', narrow ? fs0 === 'none' : fs0 !== 'none', fs0);
      await p.click('.oys-live__fold'); await p.waitForTimeout(150);
      const f = await p.evaluate(() => ({ music: getComputedStyle(document.querySelector('.oys-live__music')).display, devs: [...document.querySelectorAll('.oys-live__dev')].map(e => getComputedStyle(e).display) }));
      check(name, 'tanár: Beállítások gomb ki-be kapcsol', (f.music === 'none') !== (fs0 === 'none'), fs0 + ' → ' + f.music);
      check(name, 'tanár: nincs vízszintes kilógás', (await overflow(p)) <= 1, await overflow(p));
      await p.screenshot({ path: `${__dirname}/shot-${shotName}-tanar.png` });
      await p.click('.oys-live__fold');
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
