// Brochure screenshots of a throwaway local site with made-up data (seed.php). Never point it at the live site.
//   WP_DIR=<local wp> node shots.js desk            (Chromium, laptop 1280×800)
//   WP_DIR=<local wp> PLAYWRIGHT_BROWSERS_PATH=<webkit> node shots.js phone   (WebKit, iPhone 14 Pro)
// Optional: names after the mode take only those shots. Pictures go to $OUT (default: ./shots).
const pw = require('playwright');
const fs = require('fs');
const os = require('os');
const path = require('path');
const { execFileSync } = require('child_process');

const WP = process.env.WP_DIR;
const BASE = 'http://127.0.0.1:8095';
const OUT = process.env.OUT || path.join(__dirname, 'shots');
const mode = process.argv[2] || 'desk';
const only = process.argv.slice(3);
const FAKE = fs.readFileSync(__dirname + '/fake-lk-demo.js', 'utf8');
// the teacher's camera: a still from a real class recording when there is one (TEACHER_VIDEO=<video file>#<seconds>:
// ffmpeg cuts that frame into the local site's uploads), otherwise Olivia's own photo
let TEACHER_IMG = BASE + '/wp-content/themes/olivia-yoga/assets/img/online-yoga-living-room-1200.jpg';
if (process.env.TEACHER_VIDEO) {
  const [file, sec] = process.env.TEACHER_VIDEO.split('#');
  execFileSync('ffmpeg', ['-loglevel', 'error', '-y', '-ss', sec || '0', '-i', file, '-frames:v', '1', '-q:v', '2', path.join(WP, 'wp-content/uploads/teacher-frame.jpg')]);
  TEACHER_IMG = BASE + '/wp-content/uploads/teacher-frame.jpg?' + Date.now();
}
// Áron, 18 December („a bemutatóhoz ezeket a képeket használd inkább”): her own photos – TEACHER_PHOTO=<jpg> is what the
// teacher sees of herself, GUEST_PHOTO=<jpg> what the guests see of her (16:9 stills of her real classes)
const upload = (file, name) => { fs.copyFileSync(file, path.join(WP, 'wp-content/uploads', name)); return BASE + '/wp-content/uploads/' + name + '?' + Date.now(); };
const TEACHER_SELF = process.env.TEACHER_PHOTO ? upload(process.env.TEACHER_PHOTO, 'teacher-self.jpg') : TEACHER_IMG;
if (process.env.GUEST_PHOTO) TEACHER_IMG = upload(process.env.GUEST_PHOTO, 'teacher-guest.jpg');
const HIDE = '#wpadminbar{display:none!important} html{margin-top:0!important} .oys-testbar,.oy-demo-bar,.oye-editbtn,#wpbody .notice,#wpbody .update-nag,#wpfooter{display:none!important}';
fs.mkdirSync(OUT, { recursive: true });

const php = (file, args) => execFileSync('php', [path.join(__dirname, file), ...args], { cwd: WP }).toString().trim().split('\n').pop();
const U = JSON.parse(php('seed.php', [process.env.REPLAY || '']));
const sleep = ms => new Promise(r => setTimeout(r, ms));
const want = n => !only.length || only.includes(n);

(async () => {
  const phone = mode === 'phone';
  const b = await (phone ? pw.webkit : pw.chromium).launch(phone ? {} : { args: ['--autoplay-policy=no-user-gesture-required'] });
  const base = phone
    ? { ...pw.devices['iPhone 14 Pro'], viewport: { width: 393, height: 852 }, deviceScaleFactor: 2, locale: 'hu-HU', timezoneId: 'Europe/Budapest' } // the whole screen, as the app or Safari with its bars tucked away
    : { viewport: { width: 1280, height: 800 }, deviceScaleFactor: 2, locale: 'hu-HU', timezoneId: 'Europe/Budapest' };
  const pre = phone ? 'p-' : 'd-';

  async function open(user, extra = {}, imgs = {}) {
    const ctx = await b.newContext({ ...base, ...extra });
    await ctx.addCookies([{ name: 'oy_consent', value: 'denied', url: BASE }]);
    await ctx.addInitScript(i => { window.__lkImgs = i; }, imgs);
    const p = await ctx.newPage();
    p.on('pageerror', e => console.log('  JS-hiba:', e.message));
    p.on('dialog', d => d.accept());
    await p.route('**/livekit-client.umd.js*', r => r.fulfill({ contentType: 'application/javascript', body: FAKE }));
    if (user) {
      await p.goto(BASE + '/wp-login.php');
      await p.fill('#user_login', user);
      await p.fill('#user_pass', user === 'olivia' ? 'olivia-demo-123' : 'demo-guest-123');
      await Promise.all([p.waitForNavigation(), p.click('#wp-submit')]);
    }
    return { ctx, p };
  }
  async function go(p, url, wait = 900) {
    if (url.includes('#')) await p.goto('about:blank'); // the Studio app reads the address only when it starts
    await p.goto(url.startsWith('http') ? url : BASE + url, { waitUntil: 'load' });
    await p.addStyleTag({ content: HIDE });
    await sleep(wait);
  }
  async function shot(p, name, opts = {}) {
    if (!want(name.replace(pre, ''))) return;
    await p.screenshot({ path: path.join(OUT, pre + name + '.png'), ...opts });
    console.log('kép:', pre + name);
  }
  async function videosReady(p) { // WebKit can be slow to show the first frames of the drawn cameras
    for (let i = 0; i < 40; i++) {
      if (await p.evaluate(() => { const v = [...document.querySelectorAll('.oys-live video')]; return v.length > 0 && v.every(x => x.readyState >= 2 && x.videoWidth > 0); })) { await sleep(700); return true; }
      await sleep(250);
    }
    return false;
  }
  async function joinRoom(p, url) { // headless WebKit sometimes never starts the drawn cameras: open the room again
    for (let i = 0; i < 8; i++) {
      if (i) await go(p, url, 1200);
      await p.click('[data-live-join]'); await sleep(1500);
      if (await videosReady(p)) return;
      console.log('  a kamerák nem indultak, újra…');
    }
  }
  async function scrollTo(p, sel, offset = 90) {
    await p.evaluate(([s, o]) => { const e = document.querySelector(s); if (e) window.scrollTo(0, e.getBoundingClientRect().top + scrollY - o); }, [sel, offset]);
    await sleep(500);
  }

  // ---- the website, logged out ----
  if (want('home') || want('cal') || want('tz')) {
    let { ctx, p } = await open('');
    await go(p, '/'); await shot(p, 'home');
    await go(p, '/foglalas/'); await scrollTo(p, '.session__book', phone ? 330 : 260); await shot(p, 'cal');
    await go(p, '/bejelentkezes-es-arak/'); await scrollTo(p, '.price-group--classes', phone ? 70 : 100); await shot(p, 'prices');
    await ctx.close();
    // a guest abroad: the class in Hungarian time and in theirs
    ({ ctx, p } = await open('', { timezoneId: 'America/New_York' }));
    await go(p, '/foglalas/'); await scrollTo(p, '.session__book', phone ? 330 : 260); await shot(p, 'tz');
    await ctx.close();
  }

  // ---- booking and the account ----
  {
    let { ctx, p } = await open('demo-dora');
    await go(p, '/foglalas/?session=' + U.next[1]); await shot(p, 'book');
    await p.evaluate(o => { const h = [...document.querySelectorAll('h2,h3')].find(x => /Hogyan foglal/i.test(x.textContent)); if (h) window.scrollTo(0, h.getBoundingClientRect().top + scrollY - o); }, phone ? 70 : 90);
    await sleep(500); await shot(p, 'book-how');
    await ctx.close();
    ({ ctx, p } = await open('demo-zsofi'));
    await go(p, '/fiokom/'); await shot(p, 'account'); await shot(p, 'account-full', { fullPage: true });
    await ctx.close();
  }

  // ---- after the class: memo, recording, chat ----
  {
    let { ctx, p } = await open('');
    await go(p, U.after, 1500); await shot(p, 'after'); await shot(p, 'after-full', { fullPage: true });
    await ctx.close();
    ({ ctx, p } = await open('olivia'));
    await go(p, U.after_own, 1500); await shot(p, 'after-teacher'); await shot(p, 'after-teacher-full', { fullPage: true });
    await ctx.close();
  }

  // ---- the live room: a class on now ----
  const sid = U.next[0];
  const L = JSON.parse(php('state.php', ['live', sid]));
  try {
    const people = [['teacher-1', 'Kovács Olívia', 330, true], ['b1', 'Fehér Lilla', 200, true], ['b2', 'Balogh Dóra', 40, false], ['b3', 'Varga Noémi', 260, true], ['b4', 'Németh Katalin', 150, false], ['b5', 'Lakatos Júlia', 20, true], ['b6', 'Farkas Bálint', 290, false]];
    const figs = { 'Fehér Lilla': 'figure:0', 'Varga Noémi': 'figure:1', 'Lakatos Júlia': 'figure:2' };
    // the teacher (laptop and phone)
    {
      const { ctx, p } = await open('olivia', {}, { 'Te': TEACHER_SELF, ...figs });
      await p.addInitScript(x => { window.__lkPeople = x.slice(1); window.__lkMe = 'teacher-1'; }, people);
      await go(p, L.teacher, 1200); await shot(p, 'teacher-lobby');
      await joinRoom(p, L.teacher);
      await p.addStyleTag({ content: HIDE });
      await shot(p, 'teacher-room');
      const dir = path.join(OUT, '..', 'music'); fs.mkdirSync(dir, { recursive: true });
      const songs = [path.join(dir, 'Relaxáció – zongora.wav'), path.join(dir, 'Lassú flow – kézipán.wav')];
      songs.forEach((f, i) => execFileSync('ffmpeg', ['-loglevel', 'error', '-y', '-f', 'lavfi', '-i', `sine=frequency=${220 + i * 40}:duration=${245 - i * 45}`, '-af', 'volume=0.05', '-ar', '8000', '-ac', '1', f]));
      await p.click('.oys-live__btn.is-music'); await sleep(300);
      await p.setInputFiles('.oys-live__musicpop [data-live-music-files]', songs.map(f => ({ name: path.basename(f), mimeType: 'audio/wav', buffer: fs.readFileSync(f) })));
      for (let i = 0; i < 40 && await p.evaluate(() => document.querySelector('.oys-live__musicpop [data-live-music-seekrow]').hidden); i++) await sleep(250);
      for (let i = 0; i < 40 && await p.evaluate(() => document.querySelector('.oys-live__musicpop [data-live-music-len]').textContent === '0:00'); i++) await sleep(250);
      await p.evaluate(() => { const r = document.querySelector('.oys-live__musicpop [data-live-music-seek]'); const max = +r.max || 1000; r.value = String(Math.round(max * 83 / 245)); r.dispatchEvent(new Event('input', { bubbles: true })); r.dispatchEvent(new Event('change', { bubbles: true })); });
      await sleep(700);
      console.log('  zene:', JSON.stringify(await p.evaluate(() => document.querySelector('.oys-live__musicpop').innerText)));
      await shot(p, 'teacher-music');
      await ctx.close();
    }
    // a guest: account during the class, lobby, room, chat
    {
      const { ctx, p } = await open('demo-zsofi', {}, { 'Kovács Olívia': TEACHER_IMG, ...figs });
      await p.addInitScript(x => { window.__lkPeople = x; }, people);
      await go(p, '/fiokom/'); await shot(p, 'account-now');
      await go(p, L.guest, 1200); await shot(p, 'lobby');
      await joinRoom(p, L.guest);
      await p.evaluate(() => { const c = document.querySelector('.oys-live__btn.is-cam'); if (c && !c.classList.contains('is-off')) c.click(); });
      await sleep(800);
      await p.addStyleTag({ content: HIDE });
      if (process.env.DEBUG_LIVE) console.log('  videók:', JSON.stringify(await p.evaluate(() => [...document.querySelectorAll('.oys-live video')].map(v => [v.closest('figure') && v.closest('figure').id, v.readyState, v.videoWidth]))));
      await shot(p, 'room');
      await p.evaluate(() => { const c = document.querySelector('.oys-live__btn.is-chat'); if (c && !document.querySelector('[data-oys-live]').classList.contains('chat-open')) c.click(); });
      await sleep(400);
      const f = await p.$('#oys-live-msg');
      if (f) { await f.fill('Sziasztok! Itt vagyok 🙂'); await p.click('.oys-live__send'); await sleep(900); }
      await shot(p, 'room-chat');
      await ctx.close();
    }
  } finally {
    php('state.php', ['restore', sid]);
  }

  // ---- the Studio app and the admin (Olivia) ----
  {
    const { ctx, p } = await open('olivia');
    const hub = '/wp-admin/admin.php?page=oys';
    await go(p, hub + '#today', 1800); await shot(p, 'hub-today'); await shot(p, 'hub-today-full', { fullPage: true });
    await go(p, hub + '#s' + sid, 1800); await shot(p, 'hub-roster');
    const c = await p.$('[data-cancel]');
    if (c) { await c.click(); await sleep(600); await shot(p, 'hub-cancel'); }
    await go(p, hub + '#inbox', 1500); await shot(p, 'hub-inbox');
    const first = await p.$('.hub-item, [data-open]');
    if (first) { await first.click(); await sleep(1500); await shot(p, 'hub-thread'); }
    await go(p, hub + '#calendar', 1500); await shot(p, 'hub-calendar');
    await go(p, hub + '#reports', 1800); await shot(p, 'hub-reports');
    await go(p, hub + '#more', 1200); await shot(p, 'hub-more');
    if (!phone) {
      for (const [n, u] of [['calendar', 'oys-calendar'], ['orders', 'oys-orders'], ['emails', 'oys-emails'], ['rewards', 'oys-rewards'], ['customers', 'oys-customers'], ['products', 'oys-products'], ['private', 'oys-private'], ['settings', 'oys-settings']]) {
        await go(p, '/wp-admin/admin.php?page=' + u, 1500); await shot(p, 'admin-' + n);
      }
    }
    await ctx.close();
  }
  await b.close();
})().catch(e => { console.error(e); try { php('state.php', ['restore', String(JSON.parse(php('seed.php', [''])).next[0])]); } catch (x) {} process.exit(1); });
