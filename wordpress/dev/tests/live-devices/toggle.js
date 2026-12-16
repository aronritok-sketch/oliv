// node toggle.js – Áron, 16 December: „hogyha először rákattintottam a kamera engedélyezésére, meg a mikrofonra, utána
// kikapcsolom, utána nem kapcsol vissza”. The teacher (camera and microphone on from the start, recording) and a
// participant (first time on from the room) turn the camera and the microphone off and on again, twice: one's own
// picture must come back every time, the buttons must say so, and the teacher's recording must go on.
// WebKit (iPhone) and Chromium: node toggle.js [chromium|webkit]. Needs the local site and urls.json (see README).
const pw = require('playwright');
const fs = require('fs');
const U = JSON.parse(fs.readFileSync(__dirname + '/urls.json', 'utf8'));
const FAKE = fs.readFileSync(__dirname + '/fake-lk.js', 'utf8');
const results = [];
const check = (what, ok, info) => { results.push(ok); console.log((ok ? 'OK  ' : 'HIBA') + ' | ' + what + (info ? ' | ' + info : '')); };
const sleep = ms => new Promise(r => setTimeout(r, ms));
async function until(p, fn, ms, arg) { const end = Date.now() + ms; while (Date.now() < end) { if (await p.evaluate(fn, arg)) return true; await sleep(150); } return false; }
const own = () => { const el = document.getElementById('oys-tile-me'); return !!(el && el.querySelector('video')); };
const off = (cls) => { const b = document.querySelector('.oys-live__btn.' + cls); return !!(b && b.classList.contains('is-off')); };

async function run(engine, device) {
  const b = await pw[engine].launch(engine === 'chromium' ? { args: ['--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream', '--autoplay-policy=no-user-gesture-required'] } : {});
  const open = async (who) => {
    const ctx = await b.newContext(device ? { ...pw.devices[device], deviceScaleFactor: 1 } : { viewport: { width: 1280, height: 760 } });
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
  const tap = (p, cls) => p.evaluate((c) => document.querySelector('.oys-live__btn.' + c).click(), cls);
  const tag = '[' + engine + (device ? ' ' + device : '') + '] ';

  const t = await open('teacher');
  check(tag + 'tanár: bent, a saját képe látszik', await until(t, own, 4000));
  // the test WebKit has no MediaRecorder (a real iPhone's Safari has): the recording is checked where it can be
  const canRec = await t.evaluate(() => !!window.MediaRecorder);
  if (canRec) {
    await t.click('.oys-live__btn.is-record');
    check(tag + 'tanár: a felvétel megy', await until(t, () => document.querySelector('.oys-live__btn.is-record.is-recording'), 6000));
  }
  for (let i = 1; i <= 2; i++) {
    await tap(t, 'is-cam');
    check(tag + `tanár: kamera ki (${i}.)`, await until(t, () => !document.getElementById('oys-tile-me').querySelector('video'), 3000) && await t.evaluate(off, 'is-cam'));
    await tap(t, 'is-cam');
    check(tag + `tanár: kamera vissza → a saját képe újra látszik (${i}.)`, await until(t, own, 3000) && !(await t.evaluate(off, 'is-cam')));
    await tap(t, 'is-mic');
    check(tag + `tanár: mikrofon ki (${i}.)`, await until(t, off, 2000, 'is-mic'));
    await tap(t, 'is-mic');
    check(tag + `tanár: mikrofon vissza (${i}.)`, await until(t, (c) => !document.querySelector('.oys-live__btn.' + c).classList.contains('is-off'), 2000, 'is-mic') && await t.evaluate(() => !window.__lkRoom.localParticipant.getTrackPublication('microphone').isMuted));
  }
  if (canRec) {
    check(tag + 'tanár: a felvétel közben végig megy', await t.evaluate(() => !!document.querySelector('.oys-live__btn.is-record.is-recording')));
  }

  const g = await open('guest');
  const hasCam = await g.evaluate(() => !!document.querySelector('.oys-live__btn.is-cam'));
  if (hasCam) {
    check(tag + 'résztvevő: bent, a kamerája még ki van kapcsolva', !(await g.evaluate(own)) && await g.evaluate(off, 'is-cam'));
    await tap(g, 'is-cam');
    check(tag + 'résztvevő: kamera be (először) → látja magát', await until(g, own, 3000) && !(await g.evaluate(off, 'is-cam')));
    for (let i = 1; i <= 2; i++) {
      await tap(g, 'is-cam');
      check(tag + `résztvevő: kamera ki (${i}.)`, await until(g, () => !document.getElementById('oys-tile-me').querySelector('video'), 3000));
      await tap(g, 'is-cam');
      check(tag + `résztvevő: kamera vissza → újra látja magát (${i}.)`, await until(g, own, 3000) && !(await g.evaluate(off, 'is-cam')));
    }
    await tap(g, 'is-mic');
    check(tag + 'résztvevő: mikrofon be (először)', await until(g, (c) => !document.querySelector('.oys-live__btn.' + c).classList.contains('is-off'), 2000, 'is-mic'));
    await tap(g, 'is-mic');
    check(tag + 'résztvevő: mikrofon ki', await until(g, off, 2000, 'is-mic'));
    await tap(g, 'is-mic');
    check(tag + 'résztvevő: mikrofon vissza', await until(g, (c) => !document.querySelector('.oys-live__btn.' + c).classList.contains('is-off'), 2000, 'is-mic'));
  } else {
    check(tag + 'résztvevő: ebben az órában nincs kamera gomb (nagy csoport)', true);
  }
  check(tag + 'nincs JS-hiba', !t.errs.length && !g.errs.length, t.errs.concat(g.errs).join('; '));
  if (canRec) {
    await t.click('.oys-live__btn.is-record').catch(() => {});
  }
  await sleep(800);
  await b.close();
}

(async () => {
  const which = process.argv[2] || 'all'; // „chromium” / „webkit” (each may need its own PLAYWRIGHT_BROWSERS_PATH)
  if (which !== 'webkit') await run('chromium', '');
  if (which !== 'chromium') await run('webkit', 'iPhone 13');
  const bad = results.filter(x => !x).length;
  console.log('\ntoggle: ' + (results.length - bad) + '/' + results.length + ' rendben');
  process.exit(bad ? 1 : 0);
})();
