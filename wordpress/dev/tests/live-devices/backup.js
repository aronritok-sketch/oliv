// node backup.js – Áron, 30 December („erre legyen mindig valami backup, hogy visszanézhető legyen teljes mértékben egy
// óra … akár duplán is mentsünk”): beside the recording a second recorder runs (the backup), in segments, each from the
// camera of that moment; every piece of both is kept in the browser until the server has it. The connection drops and
// the page is closed before the pieces went up: the next time the teacher opens the page, they go up.
// Chromium (the test WebKit has no MediaRecorder). Needs the local site and urls.json (see README); with WP_DIR (the
// local WordPress) it also checks the files on the server.
const pw = require('playwright');
const fs = require('fs');
const { execFileSync } = require('child_process');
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
  await ctx.addInitScript(() => { window.__oysBakEvery = 12000; }); // segments of 12 seconds instead of 5 minutes
  let offline = false;
  const isChunk = (u) => /\/rec\/[a-z0-9]+\/chunk/.test(decodeURIComponent(u));
  await ctx.route((url) => isChunk(url.href), (r) => (offline ? r.abort('internetdisconnected') : r.continue()));
  await ctx.route('**/livekit-client.umd.js*', r => r.fulfill({ contentType: 'application/javascript', body: FAKE }));
  const starts = [];
  const chunkIds = new Set();
  let okChunks = 0;
  ctx.on('request', (r) => {
    if (r.method() !== 'POST') return;
    const u = decodeURIComponent(r.url());
    if (/\/rec(?:$|[?&])/.test(u)) starts.push(/"role":"backup"/.test(r.postData() || '') ? 'backup' : 'main');
  });
  ctx.on('response', (r) => {
    const u = decodeURIComponent(r.url());
    if (isChunk(u) && r.status() === 200) {
      okChunks++;
      chunkIds.add((u.match(/\/rec\/([a-z0-9]+)\/chunk/) || [])[1]);
    }
  });
  const errs = [];
  const open = async (join) => {
    const p = await ctx.newPage();
    p.on('pageerror', e => errs.push(e.message));
    p.on('dialog', d => d.accept());
    await p.goto(U.teacher, { waitUntil: 'load' });
    if (join) {
      await p.evaluate(() => { const c = [...document.querySelectorAll('button')].find(x => /Elfogadom|Accept/.test(x.textContent)); if (c) c.click(); });
      await p.click('[data-live-join]');
      await until(p, () => document.querySelector('[data-oys-live]').classList.contains('is-live'), 8000);
    }
    return p;
  };
  const login = await ctx.newPage();
  await login.goto('http://127.0.0.1:8080/wp-login.php');
  await login.fill('#user_login', 'hubteszt'); await login.fill('#user_pass', 'hub-teszt-123');
  await Promise.all([login.waitForNavigation(), login.click('#wp-submit')]);
  await login.close();

  const p = await open(true);
  await p.click('.oys-live__btn.is-record');
  check('a felvétel megy', await until(p, () => !!document.querySelector('.oys-live__btn.is-record.is-recording'), 6000));
  check('… és mellette a tartalék is indul (saját felvétel a szerveren)', await waitFor(() => starts.includes('main') && starts.includes('backup'), 6000), starts.join(', '));
  check('a tartalék szakaszokban megy, mindig a pillanatnyi kamerával (12 mp-es szakaszok a tesztben)', await waitFor(() => starts.filter(x => x === 'backup').length >= 3, 45000), starts.filter(x => x === 'backup').length + ' szakasz');
  check('… a felvétel közben egy darabban marad', starts.filter(x => x === 'main').length === 1);
  check('mindkettő darabjai felmennek', await waitFor(() => chunkIds.size >= 3, 10000), chunkIds.size + ' felvétel kapott darabot');
  check('ami felment, nem marad a böngészőben', await until(p, () => window.OYSRecSafe.all().then(x => x.length <= 2), 15000));

  // the connection drops: the pieces are kept in the browser
  offline = true;
  await sleep(25000);
  const kept = await p.evaluate(() => window.OYSRecSafe.all().then(x => x.map(i => i.id + ':' + i.seq)));
  const keptIds = new Set(kept.map(x => x.split(':')[0]));
  check('kiesett a net: a darabok a böngészőben maradnak (felvétel és tartalék)', kept.length >= 4 && keptIds.size >= 2, kept.length + ' darab, ' + keptIds.size + ' felvételből');
  // … and the page is closed before they went up
  await p.close();
  const before = okChunks;
  offline = false;
  const p2 = await open(false);
  check('legközelebb, amikor a tanár megnyitja az oldalt, felmennek', await until(p2, () => window.OYSRecSafe.all().then(x => x.length === 0), 30000), (okChunks - before) + ' darab ment fel');
  check('… mind', okChunks - before >= kept.length, (okChunks - before) + ' / ' + kept.length);

  // the server: every recording's file is as long as the pieces it took, and plays (it can be rewritten)
  if (process.env.WP_DIR) {
    const out = execFileSync('php', ['-r', `require "wp-load.php"; $out = array(); foreach ( OYS_Live::recordings( OYS_Live::row( ${U.test} ) ) as $r ) { $f = OYS_Live::rec_dir() . "/" . $r["file"]; $ok = null; if ( (int) $r["bytes"] > 0 ) { $t = $f . ".check.mp4"; $res = OYS_Live_Fast::remux( $f, $t ); $ok = true === $res || "skip" === $res; @unlink( $t ); } $out[] = array( "role" => $r["role"] ?? "", "bytes" => (int) $r["bytes"], "size" => is_file( $f ) ? filesize( $f ) : 0, "ok" => $ok ); } echo json_encode( $out );`], { cwd: process.env.WP_DIR }).toString();
    const recs = JSON.parse(out.slice(out.indexOf('[')));
    const withData = recs.filter(r => r.bytes > 0);
    check('a szerveren: a felvétel és a tartalék szakaszai', withData.some(r => r.role === 'main') && withData.filter(r => r.role === 'backup').length >= 3, withData.map(r => r.role).join(', '));
    check('… minden fájl annyi bájt, amennyit kapott', withData.every(r => r.bytes === r.size), withData.map(r => r.bytes + '/' + r.size).join(' '));
    check('… és mind lejátszható (a szerver át tudja írni)', withData.every(r => r.ok), withData.map(r => r.ok).join(' '));
  }
  check('nincs JS-hiba', !errs.length, errs.join('; '));
  await b.close();
  const bad = results.filter(x => !x).length;
  console.log('\nbackup: ' + (results.length - bad) + '/' + results.length + ' rendben');
  process.exit(bad ? 1 : 0);
})();
