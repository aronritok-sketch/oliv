// node music.js [chromium|webkit] – Áron, 16 December: „a zenével kapcsolatban … ott legyen start-stop gomb, meg
// ilyenek, hogy lásson egy timeline-t is, hogy hol tart a zene, meg bele tudjon pörgetni”. The teacher picks two songs
// (made here: tones of 30 and 20 seconds) and uses the player: play / pause, the timeline (time, length, dragging it
// jumps), stop (back to the start), next and previous; the list (Áron, 30 December): more songs added after the others,
// one moved up, one played from the list, songs removed. Needs the local site and urls.json (see README).
const pw = require('playwright');
const fs = require('fs');
const os = require('os');
const path = require('path');
const U = JSON.parse(fs.readFileSync(__dirname + '/urls.json', 'utf8'));
const FAKE = fs.readFileSync(__dirname + '/fake-lk.js', 'utf8');
const results = [];
const check = (what, ok, info) => { results.push(ok); console.log((ok ? 'OK  ' : 'HIBA') + ' | ' + what + (info ? ' | ' + info : '')); };
const sleep = ms => new Promise(r => setTimeout(r, ms));
async function until(p, fn, ms, arg) { const end = Date.now() + ms; while (Date.now() < end) { if (await p.evaluate(fn, arg)) return true; await sleep(150); } return false; }

function wav(file, seconds, hz) { // 16-bit mono 22.05 kHz tone
  const rate = 22050, n = rate * seconds, b = Buffer.alloc(44 + n * 2);
  b.write('RIFF', 0); b.writeUInt32LE(36 + n * 2, 4); b.write('WAVE', 8); b.write('fmt ', 12); b.writeUInt32LE(16, 16);
  b.writeUInt16LE(1, 20); b.writeUInt16LE(1, 22); b.writeUInt32LE(rate, 24); b.writeUInt32LE(rate * 2, 28); b.writeUInt16LE(2, 32);
  b.writeUInt16LE(16, 34); b.write('data', 36); b.writeUInt32LE(n * 2, 40);
  for (let i = 0; i < n; i++) b.writeInt16LE(Math.round(Math.sin(2 * Math.PI * hz * i / rate) * 3000), 44 + i * 2);
  fs.writeFileSync(file, b);
}

(async () => {
  const engine = process.argv[2] || 'chromium';
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'oys-music-'));
  const songs = [path.join(dir, 'Elso dal.wav'), path.join(dir, 'Masodik dal.wav'), path.join(dir, 'Harmadik dal.wav')];
  wav(songs[0], 30, 330); wav(songs[1], 20, 440); wav(songs[2], 12, 550);
  const b = await pw[engine].launch(engine === 'chromium' ? { args: ['--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream', '--autoplay-policy=no-user-gesture-required'] } : {});
  const ctx = await b.newContext(engine === 'webkit' ? { ...pw.devices['iPhone 13'], deviceScaleFactor: 1 } : { viewport: { width: 1280, height: 760 } });
  const p = await ctx.newPage();
  const errs = [];
  p.on('pageerror', e => errs.push(e.message));
  p.on('dialog', d => d.accept());
  await p.route('**/livekit-client.umd.js*', r => r.fulfill({ contentType: 'application/javascript', body: FAKE }));
  await p.goto('http://127.0.0.1:8080/wp-login.php');
  await p.fill('#user_login', 'hubteszt'); await p.fill('#user_pass', 'hub-teszt-123');
  await Promise.all([p.waitForNavigation(), p.click('#wp-submit')]);
  await p.goto(U.teacher, { waitUntil: 'load' });
  await p.evaluate(() => { const c = [...document.querySelectorAll('button')].find(x => /Elfogadom|Accept/.test(x.textContent)); if (c) c.click(); });
  await p.click('[data-live-join]');
  await until(p, () => document.querySelector('[data-oys-live]').classList.contains('is-live'), 8000);
  const tag = '[' + engine + '] ';

  await p.click('.oys-live__btn.is-music');
  const pop = '.oys-live__musicpop';
  check(tag + 'a zene panelje nyílik, még nincs idővonal (nincs zene kiválasztva)', await p.evaluate((s) => { const m = document.querySelector(s); return !m.hidden && m.querySelector('[data-live-music-seekrow]').hidden && m.querySelector('[data-live-music-ctl]').hidden; }, pop));
  await p.setInputFiles(pop + ' [data-live-music-files]', songs.slice(0, 2));
  const shown = await until(p, () => { const m = document.querySelector('.oys-live__musicpop'); return !m.querySelector('[data-live-music-seekrow]').hidden && m.querySelector('[data-live-music-len]').textContent === '0:30'; }, 4000);
  check(tag + 'két szám kiválasztva: idővonal, hossz 0:30, ⏮ ▶ ⏹ ⏭', shown, await p.textContent(pop + ' [data-live-music-now]'));
  check(tag + 'egy gomb = egy jel (ikon + felirat a felolvasónak)', await p.evaluate((s) => ['prev', 'play', 'stop', 'next'].every(k => { const x = document.querySelector(s + ' [data-live-music-' + k + ']'); return x.querySelector('svg') && x.getAttribute('aria-label'); }), pop));
  // Áron, 30 December („lehessen többet berakni / törölni és léptetni őket”): the list of the songs
  const names = () => [...document.querySelectorAll('.oys-live__musicpop [data-live-music-list] .oys-live__mtrack')].map(x => x.textContent);
  check(tag + 'a számok listája látszik (1. Elso dal, 2. Masodik dal), mindegyiknél ↑ ↓ ✕', await until(p, () => { const l = document.querySelectorAll('.oys-live__musicpop [data-live-music-list] li'); return l.length === 2 && [...l].every(li => li.querySelectorAll('button').length === 4); }, 3000), JSON.stringify(await p.evaluate(names)));
  check(tag + 'a gombok elég nagyok (≥ 38 px)', await p.evaluate(() => [...document.querySelectorAll('.oys-live__musicpop [data-live-music-list] button')].every(b => { const r = b.getBoundingClientRect(); return r.height >= 37; })));
  await p.screenshot({ path: __dirname + '/shot-music-' + engine + '.png' });

  const canPlay = engine === 'chromium';
  if (canPlay) {
    await p.click(pop + ' [data-live-music-play]');
    check(tag + 'Lejátszás → szól, a gomb szünetre vált', await until(p, () => { const a = document.querySelector('.oys-live__musicpop [data-live-music-play]'); return a.classList.contains('is-on') && /szünet|Pause/i.test(a.getAttribute('aria-label')); }, 3000));
    check(tag + 'az idővonal halad', await until(p, () => document.querySelector('.oys-live__musicpop [data-live-music-at]').textContent !== '0:00', 4000), await p.textContent(pop + ' [data-live-music-at]'));
    await p.evaluate((s) => { const r = document.querySelector(s + ' [data-live-music-seek]'); r.value = '20'; r.dispatchEvent(new Event('input', { bubbles: true })); r.dispatchEvent(new Event('change', { bubbles: true })); }, pop);
    check(tag + 'beleugrás a 20. másodpercbe', await until(p, () => /^0:2\d$/.test(document.querySelector('.oys-live__musicpop [data-live-music-at]').textContent), 3000), await p.textContent(pop + ' [data-live-music-at]'));
    await p.click(pop + ' [data-live-music-play]');
    check(tag + 'Szünet → megáll, ott marad', await until(p, () => !document.querySelector('.oys-live__musicpop [data-live-music-play]').classList.contains('is-on'), 2000) && /^0:2\d$/.test(await p.textContent(pop + ' [data-live-music-at]')));
    await p.click(pop + ' [data-live-music-play]');
    await sleep(600);
    await p.click(pop + ' [data-live-music-stop]');
    check(tag + 'Leállítás → megáll, vissza az elejére (0:00)', await until(p, () => !document.querySelector('.oys-live__musicpop [data-live-music-play]').classList.contains('is-on') && document.querySelector('.oys-live__musicpop [data-live-music-at]').textContent === '0:00', 2000));
    await p.click(pop + ' [data-live-music-next]');
    check(tag + 'Következő szám → 2/2, hossz 0:20', await until(p, () => /^2\/2/.test(document.querySelector('.oys-live__musicpop [data-live-music-now]').textContent) && document.querySelector('.oys-live__musicpop [data-live-music-len]').textContent === '0:20', 3000));
    await p.click(pop + ' [data-live-music-prev]');
    check(tag + 'Előző szám (az elején) → 1/2', await until(p, () => /^1\/2/.test(document.querySelector('.oys-live__musicpop [data-live-music-now]').textContent), 3000));
    await p.click(pop + ' [data-live-music-play]');
    await until(p, () => document.querySelector('.oys-live__musicpop [data-live-music-play]').classList.contains('is-on'), 2000);
    await p.evaluate((s) => { const r = document.querySelector(s + ' [data-live-music-seek]'); r.value = '12'; r.dispatchEvent(new Event('change', { bubbles: true })); }, pop);
    await sleep(300);
    await p.click(pop + ' [data-live-music-prev]');
    check(tag + 'Előző (a szám közepén) → ugyanez a szám elölről, tovább szól', await until(p, () => /^1\/2/.test(document.querySelector('.oys-live__musicpop [data-live-music-now]').textContent) && /^0:0[0-3]$/.test(document.querySelector('.oys-live__musicpop [data-live-music-at]').textContent) && document.querySelector('.oys-live__musicpop [data-live-music-play]').classList.contains('is-on'), 3000));
    check(tag + 'a dokk zene gombja jelzi, hogy szól', await p.evaluate(() => document.querySelector('.oys-live__btn.is-music').classList.contains('is-on')));
    // Áron, 16 December (the first class): the relaxation music started again when it ended – after the last song: silence
    await p.click(pop + ' [data-live-music-next]');
    await until(p, () => /^2\/2/.test(document.querySelector('.oys-live__musicpop [data-live-music-now]').textContent) && document.querySelector('.oys-live__musicpop [data-live-music-len]').textContent === '0:20', 4000);
    await p.evaluate((s) => { const r = document.querySelector(s + ' [data-live-music-seek]'); r.value = '18.5'; r.dispatchEvent(new Event('change', { bubbles: true })); }, pop);
    const stopped = await until(p, () => !document.querySelector('.oys-live__musicpop [data-live-music-play]').classList.contains('is-on'), 6000);
    await sleep(1500);
    const silent = await p.evaluate(() => !document.querySelector('.oys-live__musicpop [data-live-music-play]').classList.contains('is-on') && !document.querySelector('.oys-live__btn.is-music').classList.contains('is-on'));
    check(tag + 'az utolsó szám végén megáll, és nem indul újra', stopped && silent, await p.textContent(pop + ' [data-live-music-now]'));
    // more songs: added after the ones on the list (not instead of them), the same file only once
    await p.setInputFiles(pop + ' [data-live-music-files]', [songs[2], songs[0]]);
    check(tag + 'új zene hozzáadva: a lista végére kerül (3 szám), a régiek megmaradnak', await until(p, () => document.querySelectorAll('.oys-live__musicpop [data-live-music-list] li').length === 3, 3000), JSON.stringify(await p.evaluate(names)));
    check(tag + '… a választó gomb már „Zene hozzáadása”', await p.evaluate(() => /hozzáadása|Add music/.test(document.querySelector('.oys-live__musicpop .oys-live__music-pick').textContent)));
    // up: the third song becomes the second
    await p.click(pop + ' [data-live-music-list] li:nth-child(3) [data-act="up"]');
    check(tag + '↑ léptetés: a 3. szám a 2. helyre kerül', await until(p, () => /Harmadik/.test((document.querySelectorAll('.oys-live__musicpop [data-live-music-list] .oys-live__mtrack')[1] || {}).textContent || ''), 2000), JSON.stringify(await p.evaluate(names)));
    // a song from the list: it plays
    await p.screenshot({ path: __dirname + '/shot-music-list-' + engine + '.png' });
    await p.click(pop + ' [data-live-music-list] li:nth-child(2) .oys-live__mtrack');
    check(tag + 'egy számra koppintva az szól (2/3 · Harmadik dal)', await until(p, () => /^2\/3 · Harmadik/.test(document.querySelector('.oys-live__musicpop [data-live-music-now]').textContent) && document.querySelector('.oys-live__musicpop [data-live-music-play]').classList.contains('is-on'), 3000), await p.textContent(pop + ' [data-live-music-now]'));
    // off the list: one before the playing song – the playing one goes on
    await p.click(pop + ' [data-live-music-list] li:nth-child(1) [data-act="del"]');
    check(tag + '✕ törlés (egy másik számot): a szóló szám szól tovább (1/2 · Harmadik dal)', await until(p, () => /^1\/2 · Harmadik/.test(document.querySelector('.oys-live__musicpop [data-live-music-now]').textContent) && document.querySelector('.oys-live__musicpop [data-live-music-play]').classList.contains('is-on'), 2000), await p.textContent(pop + ' [data-live-music-now]'));
    // the playing song off the list: the next one goes on
    await p.click(pop + ' [data-live-music-list] li:nth-child(1) [data-act="del"]');
    check(tag + '✕ a szóló számot: a következő szól (1/1 · Masodik dal)', await until(p, () => /^1\/1 · Masodik/.test(document.querySelector('.oys-live__musicpop [data-live-music-now]').textContent) && document.querySelector('.oys-live__musicpop [data-live-music-play]').classList.contains('is-on'), 3000), await p.textContent(pop + ' [data-live-music-now]'));
    await p.click(pop + ' [data-live-music-stop]');
    // one song only: at its end it stops too
    await until(p, () => document.querySelector('.oys-live__musicpop [data-live-music-len]').textContent === '0:20', 3000);
    await p.click(pop + ' [data-live-music-play]');
    await until(p, () => document.querySelector('.oys-live__musicpop [data-live-music-play]').classList.contains('is-on'), 2000);
    await p.evaluate((s) => { const r = document.querySelector(s + ' [data-live-music-seek]'); r.value = '18.5'; r.dispatchEvent(new Event('change', { bubbles: true })); }, pop);
    const stopped1 = await until(p, () => !document.querySelector('.oys-live__musicpop [data-live-music-play]').classList.contains('is-on'), 6000);
    await sleep(1500);
    check(tag + 'egy szám: a végén megáll, nem kezdi újra', stopped1 && await p.evaluate(() => !document.querySelector('.oys-live__musicpop [data-live-music-play]').classList.contains('is-on')));
    await p.click(pop + ' [data-live-music-play]');
    check(tag + '… ▶ újra elindítja, ha kell', await until(p, () => document.querySelector('.oys-live__musicpop [data-live-music-play]').classList.contains('is-on'), 2000));
    await p.click(pop + ' [data-live-music-stop]');
    // the last song off the list: the player is empty again
    await p.click(pop + ' [data-live-music-list] li:nth-child(1) [data-act="del"]');
    check(tag + 'az utolsó számot is törölve: üres lista, nincs idővonal, nem szól', await until(p, () => { const m = document.querySelector('.oys-live__musicpop'); return m.querySelector('[data-live-music-list]').hidden && m.querySelector('[data-live-music-seekrow]').hidden && !m.querySelector('[data-live-music-play]').classList.contains('is-on'); }, 2000));
  }
  const fits = await p.evaluate((s) => { const m = document.querySelector(s).getBoundingClientRect(); return m.left >= 0 && m.right <= window.innerWidth + 1 && document.documentElement.scrollWidth <= window.innerWidth; }, pop);
  check(tag + 'a panel kifér a képernyőre, nincs vízszintes görgetés', fits);
  check(tag + 'nincs JS-hiba', !errs.length, errs.join('; '));
  await b.close();
  fs.rmSync(dir, { recursive: true, force: true });
  const bad = results.filter(x => !x).length;
  console.log('\nmusic: ' + (results.length - bad) + '/' + results.length + ' rendben');
  process.exit(bad ? 1 : 0);
})();
