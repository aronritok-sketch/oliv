// node recpart.js – Áron, 30 December („Azt írja, hogy 100 perc videó, de amúgy csak 15. Valamiért kifagyott”): the
// teacher's recorder stood still after a few minutes and the rest of the class never reached the file. Now it goes on in
// a new part by itself:
//  1. the copy of the camera it records from stops while the room has a new, live camera (Safari silences the old
//     capture when the camera is started again) → a new part with the camera of now;
//  2. no piece for 35 seconds (it stands still and waits for a silent source) → a new part.
// Chromium (the test WebKit has no MediaRecorder). Needs the local site and urls.json (see README).
const pw = require('playwright');
const fs = require('fs');
const U = JSON.parse(fs.readFileSync(__dirname + '/urls.json', 'utf8'));
const FAKE = fs.readFileSync(__dirname + '/fake-lk.js', 'utf8');
const results = [];
const check = (what, ok, info) => { results.push(ok); console.log((ok ? 'OK  ' : 'HIBA') + ' | ' + what + (info ? ' | ' + info : '')); };
const sleep = ms => new Promise(r => setTimeout(r, ms));
async function until(p, fn, ms, arg) { const end = Date.now() + ms; while (Date.now() < end) { if (await p.evaluate(fn, arg)) return true; await sleep(250); } return false; }
async function waitFor(cond, ms) { const end = Date.now() + ms; while (Date.now() < end) { if (cond()) return true; await sleep(250); } return false; }

(async () => {
  const b = await pw.chromium.launch({ args: ['--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream', '--autoplay-policy=no-user-gesture-required'] });
  const ctx = await b.newContext({ viewport: { width: 1280, height: 760 } });
  // the copies the recorder makes and the recorders themselves, so the test can stop a copy or make a recorder stand still
  await ctx.addInitScript(() => {
    const clone = MediaStreamTrack.prototype.clone;
    MediaStreamTrack.prototype.clone = function () { const c = clone.call(this); (window.__clones = window.__clones || []).push(c); return c; };
    const R = window.MediaRecorder;
    if (R) {
      window.MediaRecorder = class extends R { constructor(...a) { super(...a); this.__opts = a[1] || {}; (window.__recs = window.__recs || []).push(this); } };
    }
  });
  const p = await ctx.newPage();
  const errs = [];
  p.on('pageerror', e => errs.push(e.message));
  p.on('dialog', d => d.accept());
  const starts = [];
  const chunks = [];
  p.on('request', (r) => {
    if (r.method() !== 'POST') return;
    const u = decodeURIComponent(r.url());
    // the recording's parts (the backup recorder beside it starts its own segments: not counted here, see backup.js)
    if (/\/rec(?:$|[?&])/.test(u) && !/"role":"backup"/.test(r.postData() || '')) starts.push(Date.now());
    if (/\/rec\/[a-z0-9]+\/chunk/.test(u)) chunks.push(Date.now());
  });
  await p.route('**/livekit-client.umd.js*', r => r.fulfill({ contentType: 'application/javascript', body: FAKE }));
  await p.goto('http://127.0.0.1:8080/wp-login.php');
  await p.fill('#user_login', 'hubteszt'); await p.fill('#user_pass', 'hub-teszt-123');
  await Promise.all([p.waitForNavigation(), p.click('#wp-submit')]);
  await p.goto(U.teacher, { waitUntil: 'load' });
  await p.evaluate(() => { const c = [...document.querySelectorAll('button')].find(x => /Elfogadom|Accept/.test(x.textContent)); if (c) c.click(); });
  await p.click('[data-live-join]');
  check('tanár: bent', await until(p, () => document.querySelector('[data-oys-live]').classList.contains('is-live'), 8000));
  await p.click('.oys-live__btn.is-record');
  check('a felvétel megy (1. rész)', await until(p, () => !!document.querySelector('.oys-live__btn.is-record.is-recording'), 6000) && await waitFor(() => starts.length === 1, 4000));
  check('… darabok jönnek', await waitFor(() => chunks.length >= 1, 15000), chunks.length + ' darab');

  // 1. the camera is started again (a new capture); the copy the recorder holds stops
  await p.evaluate(() => document.querySelector('.oys-live__btn.is-cam').click());
  await sleep(600);
  await p.evaluate(() => document.querySelector('.oys-live__btn.is-cam').click());
  await sleep(600);
  const stopped = await p.evaluate(() => {
    const now = window.__lkRoom.localParticipant.getTrackPublication('camera').track.mediaStreamTrack;
    let n = 0;
    (window.__clones || []).forEach((c) => { if (c.kind === 'video' && c.readyState === 'live' && c !== now) { c.stop(); n++; } });
    return n;
  });
  check('a felvevő kameramásolata megállt (a teszt állítja meg)', stopped >= 1, stopped + ' másolat');
  check('→ új rész indul a mostani kamerával (2. rész)', await waitFor(() => starts.length === 2, 20000), starts.length + ' rész');
  check('… és megy tovább', await until(p, () => !!document.querySelector('.oys-live__btn.is-record.is-recording'), 6000));
  const before = chunks.length;
  check('… a 2. rész darabjai is jönnek', await waitFor(() => chunks.length > before, 15000), (chunks.length - before) + ' új darab');

  // 2. the recorder stands still (no piece comes): after 35 seconds a new part
  // (the recording's own recorder – not the backup's, which is smaller: 450 kbit/s)
  const paused = await p.evaluate(() => { const r = (window.__recs || []).filter(x => x.state === 'recording' && x.__opts.videoBitsPerSecond === 1200000).pop(); if (!r) return false; r.pause(); return true; });
  check('a felvevő megállt (a teszt szünetelteti)', paused);
  const t0 = Date.now();
  check('→ 35 mp után új rész (3. rész)', await waitFor(() => starts.length === 3, 70000), Math.round((Date.now() - t0) / 1000) + ' mp, ' + starts.length + ' rész');
  check('… a felvétel megy', await until(p, () => !!document.querySelector('.oys-live__btn.is-record.is-recording'), 6000));
  const before3 = chunks.length;
  check('… a 3. rész darabjai is jönnek', await waitFor(() => chunks.length > before3, 15000), (chunks.length - before3) + ' új darab');
  // a working recorder is left alone: no new part for 30 seconds
  const n3 = starts.length;
  await sleep(30000);
  check('ami megy, azt nem bontja részekre (30 mp alatt nincs új rész)', starts.length === n3, starts.length + ' rész');

  check('nincs JS-hiba', !errs.length, errs.join('; '));
  await p.click('.oys-live__btn.is-record').catch(() => {});
  await sleep(1500);
  await b.close();
  const bad = results.filter(x => !x).length;
  console.log('\nrecpart: ' + (results.length - bad) + '/' + results.length + ' rendben');
  process.exit(bad ? 1 : 0);
})();
