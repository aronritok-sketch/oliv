// node failover.js [minutes] – Áron, 16 December („nem szakadhat meg ez a 90 perc”): the teacher records, a participant is
// in; the participant's connection drops (back in by itself), the video service is down for the teacher (the class
// moves to a new room, the participant follows), the teacher's „New room”, the emergency link on and off. The recording
// must stay one piece all along. With [minutes] it is the long run: the class goes on that long, the participants
// write in the chat, and the drops come at a third and two thirds of the time.
const pw = require('playwright');
const fs = require('fs');
const U = JSON.parse(fs.readFileSync(__dirname + '/urls.json', 'utf8'));
const FAKE = fs.readFileSync(__dirname + '/fake-lk.js', 'utf8');
const minutes = +(process.argv[2] || 0);
const results = [];
const check = (what, ok, info) => { results.push([what, ok, info || '']); console.log((ok ? 'OK  ' : 'HIBA') + ' | ' + what + (info ? ' | ' + info : '')); };
const sleep = ms => new Promise(r => setTimeout(r, ms));
const room = p => p.evaluate(() => { const c = window.__lkConnects || []; const last = c[c.length - 1]; if (!last) return ''; try { return JSON.parse(atob(last.token.split('.')[1].replace(/-/g, '+').replace(/_/g, '/'))).video.room; } catch (e) { return '?'; } });
const state = p => p.evaluate(() => { const b = document.querySelector('.oys-live__back'); return { live: document.querySelector('[data-oys-live]').classList.contains('is-live'), back: !!b && !b.hidden, connects: (window.__lkConnects || []).length, url: ((window.__lkConnects || []).slice(-1)[0] || {}).url || '' }; });
async function until(p, fn, ms, arg) { const end = Date.now() + ms; while (Date.now() < end) { if (await p.evaluate(fn, arg)) return true; await sleep(250); } return false; }

(async () => {
  const b = await pw.chromium.launch({ args: ['--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream', '--autoplay-policy=no-user-gesture-required'] });
  const page = async (who) => {
    const ctx = await b.newContext({ viewport: { width: 1280, height: 760 } });
    const p = await ctx.newPage();
    p.errs = [];
    p.on('pageerror', e => p.errs.push(e.message));
    p.on('dialog', d => d.accept());
    await p.route('**/livekit-client.umd.js*', r => r.fulfill({ contentType: 'application/javascript', body: FAKE }));
    if (who === 'teacher') {
      await p.goto('http://127.0.0.1:8080/wp-login.php');
      await p.fill('#user_login', 'hubteszt'); await p.fill('#user_pass', 'hub-teszt-123');
      await Promise.all([p.waitForNavigation(), p.click('#wp-submit')]);
    }
    await p.goto(U[who], { waitUntil: 'load' });
    await p.evaluate(() => { const c = [...document.querySelectorAll('button')].find(x => /Elfogadom|Accept/.test(x.textContent)); if (c) c.click(); });
    await p.click('[data-live-join]');
    await until(p, () => document.querySelector('[data-oys-live]').classList.contains('is-live'), 8000);
    return p;
  };
  const t = await page('teacher');
  const g = await page('guest');
  const g2 = minutes ? await page('guest2') : null;
  check('a tanár és a résztvevő bent', (await state(t)).live && (await state(g)).live, await room(t));

  // the teacher records (from copies of her camera and microphone)
  await t.click('.oys-live__btn.is-record');
  const recOn = await until(t, () => document.querySelector('.oys-live__btn.is-record.is-recording'), 6000);
  const recId = await t.evaluate(() => document.querySelector('.oys-live__head .oys-live__rec') && document.querySelector('.oys-live__head .oys-live__rec').textContent);
  check('a felvétel megy', recOn, recId);

  const chatter = async (p, n) => {
    await p.evaluate(() => { if (!document.querySelector('[data-oys-live]').classList.contains('chat-open')) document.querySelector('.oys-live__btn.is-chat').click(); });
    await p.fill('#oys-live-msg', 'Próbaüzenet ' + n + ' – ' + new Date().toLocaleTimeString('hu-HU'));
    await p.keyboard.press('Enter');
  };

  const drops = async (label) => {
    // 1) the participant's connection drops: back in by itself
    const before = (await state(g)).connects;
    await g.evaluate(() => window.__lkDrop(9));
    const sawBack = await until(g, () => { const b = document.querySelector('.oys-live__back'); return b && !b.hidden; }, 3000);
    const backIn = await until(g, (n) => (window.__lkConnects || []).length > n && !(document.querySelector('.oys-live__back') && !document.querySelector('.oys-live__back').hidden), 15000, before);
    check(label + 'résztvevő kiesett → „Megszakadt a kapcsolat”, magától vissza', sawBack && backIn && (await state(g)).live, JSON.stringify(await state(g)));
    // 2) the video service is down for the teacher: two tries fail, the class moves to a new room, the participant follows
    const r0 = await room(t);
    await t.evaluate(() => { window.__lkFail = 2; window.__lkDrop(9); });
    const moved = await until(t, (r) => { const c = window.__lkConnects || []; const l = c[c.length - 1]; if (!l) return false; const v = JSON.parse(atob(l.token.split('.')[1].replace(/-/g, '+').replace(/_/g, '/'))).video.room; return v !== r && !(document.querySelector('.oys-live__back') && !document.querySelector('.oys-live__back').hidden); }, 30000, r0);
    const r1 = await room(t);
    check(label + 'tanárnál a szolgáltatás nem válaszol → új szoba', moved && r1 !== r0, r0 + ' → ' + r1);
    const followed = await until(g, (r) => { const c = window.__lkConnects || []; const l = c[c.length - 1]; if (!l) return false; return JSON.parse(atob(l.token.split('.')[1].replace(/-/g, '+').replace(/_/g, '/'))).video.room === r && !(document.querySelector('.oys-live__back') && !document.querySelector('.oys-live__back').hidden); }, 15000, r1);
    check(label + 'a résztvevő magától átjön az új szobába (4 mp-en belül)', followed, await room(g));
    const still = await t.evaluate(() => !!document.querySelector('.oys-live__btn.is-record.is-recording'));
    check(label + 'a felvétel közben végig megy (nem szakadt meg)', still, '');
  };

  if (!minutes) {
    await chatter(g, 1);
    await drops('');
    // 3) the teacher's „New room”
    const r1 = await room(t);
    await t.click('.oys-live__btn.is-more'); await t.click('.oys-live__mi.is-newroom');
    const r2ok = await until(t, (r) => { const c = window.__lkConnects || []; const l = c[c.length - 1]; return l && JSON.parse(atob(l.token.split('.')[1].replace(/-/g, '+').replace(/_/g, '/'))).video.room !== r; }, 10000, r1);
    const r2 = await room(t);
    const gFollow = await until(g, (r) => { const c = window.__lkConnects || []; const l = c[c.length - 1]; return l && JSON.parse(atob(l.token.split('.')[1].replace(/-/g, '+').replace(/_/g, '/'))).video.room === r; }, 12000, r2);
    check('Több → Új szoba: mindenki átkerül', r2ok && gFollow, r1 + ' → ' + r2);
    // 4) the emergency link
    await t.click('.oys-live__btn.is-more');
    const hasSos = await t.$('.oys-live__mi.is-sos');
    if (hasSos) {
      const popup = t.waitForEvent('popup', { timeout: 5000 }).catch(() => null);
      await t.click('.oys-live__mi.is-sos');
      const pop = await popup;
      const banner = await until(g, () => { const s = document.querySelector('.oys-live__sos'); return s && !s.hidden && s.querySelector('a').href.indexOf('meet.example.test') > 0; }, 12000);
      check('vész-link: a tanárnak megnyílik, a résztvevő nagy gombot lát', !!pop && banner, '');
      await t.click('.oys-live__btn.is-more'); await t.click('.oys-live__mi.is-sos');
      const gone = await until(g, () => { const s = document.querySelector('.oys-live__sos'); return !s || s.hidden; }, 12000);
      check('vész-link ki: a gomb eltűnik', gone, '');
    } else {
      check('vész-link a Több menüben', false, 'nincs');
    }
  } else {
    // the long run: the class goes on, the participants write now and then, the drops at a third and two thirds
    const end = Date.now() + minutes * 60000;
    let n = 0, dropped = 0;
    while (Date.now() < end) {
      await sleep(60000);
      n++;
      await chatter(n % 2 ? g : g2, n).catch(e => check('chat ' + n, false, e.message));
      const left = (end - Date.now()) / 60000;
      if (dropped === 0 && left < minutes * 2 / 3) { dropped++; await drops('[' + n + '. perc] '); }
      if (dropped === 1 && left < minutes / 3) { dropped++; await drops('[' + n + '. perc] '); }
      if (n % 10 === 0) {
        const q = await t.evaluate(() => ({ rec: !!document.querySelector('.oys-live__btn.is-record.is-recording'), mem: performance.memory ? Math.round(performance.memory.usedJSHeapSize / 1048576) : 0 }));
        console.log('[' + n + '. perc] felvétel: ' + (q.rec ? 'megy' : 'NEM') + ', memória: ' + q.mem + ' MB');
      }
    }
    // every message arrived everywhere
    const count = async p => p.evaluate(() => document.querySelectorAll('[data-live-messages] [data-id]').length);
    await sleep(6000);
    const [ct, cg, cg2] = [await count(t), await count(g), await count(g2)];
    check('chat: minden üzenet mindenkinél (' + n + ' üzenet)', ct >= n && cg >= n && cg2 >= n, ct + '/' + cg + '/' + cg2);
  }

  // the recording: stop, everything uploaded, one piece
  await t.click('.oys-live__btn.is-record');
  const done = await until(t, () => !!document.querySelector('.oys-live__saved'), 120000);
  check('felvétel leállítva, feltöltve („Mentés a gépemre”)', done, '');
  for (const p of [t, g, g2].filter(Boolean)) {
    check((p === t ? 'tanár' : 'résztvevő') + ': nincs JS-hiba', p.errs.length === 0, p.errs.join(' | ').slice(0, 300));
  }
  await b.close();
  const bad = results.filter(x => !x[1]);
  console.log('\nfailover' + (minutes ? ' (' + minutes + ' perc)' : '') + ': ' + (results.length - bad.length) + '/' + results.length + ' rendben');
  process.exit(bad.length ? 1 : 0);
})();
