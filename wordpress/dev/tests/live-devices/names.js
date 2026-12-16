// node names.js – Áron, 16 December (photo from the first class): „ott elcsúsznak alul a nevek”. A participant on a
// phone sees the others' small tiles; for people without a camera the name was pushed out of the tile on the left. Here
// two people with long names and no camera, on three iPhone sizes: every name inside its tile, no sideways scrolling.
// WebKit (PLAYWRIGHT_BROWSERS_PATH). Needs the local site and urls.json (see README).
const pw = require('playwright');
const fs = require('fs');
const U = JSON.parse(fs.readFileSync(__dirname + '/urls.json', 'utf8'));
const FAKE = fs.readFileSync(__dirname + '/fake-lk.js', 'utf8');
const results = [];
const check = (what, ok, info) => { results.push(ok); console.log((ok ? 'OK  ' : 'HIBA') + ' | ' + what + (info ? ' | ' + info : '')); };

(async () => {
  const b = await pw.webkit.launch();
  for (const dev of ['iPhone SE', 'iPhone 13', 'iPhone 15 Pro Max']) {
    const ctx = await b.newContext({ ...pw.devices[dev], deviceScaleFactor: 1 });
    const p = await ctx.newPage();
    const errs = [];
    p.on('pageerror', e => errs.push(e.message));
    await p.addInitScript(() => { window.__lkPeople = [['teacher-1', 'Kovács Olívia', 330, true], ['b1', 'Szilágyi-Kovács Dorottya', 200, false], ['b2', 'Nyári Angéla', 40, false], ['b3', 'Gábor Andrea', 260, true]]; });
    await p.route('**/livekit-client.umd.js*', r => r.fulfill({ contentType: 'application/javascript', body: FAKE }));
    await p.goto(U.guest, { waitUntil: 'load' });
    await p.evaluate(() => { const c = [...document.querySelectorAll('button')].find(x => /Elfogadom|Accept/.test(x.textContent)); if (c) c.click(); });
    await p.click('[data-live-join]');
    await p.waitForTimeout(2500);
    const m = await p.evaluate(() => ({
      vw: window.innerWidth,
      sw: document.documentElement.scrollWidth,
      tiles: [...document.querySelectorAll('.oys-live__tiles .oys-live__tile')].map(t => {
        const r = t.getBoundingClientRect(), c = t.querySelector('figcaption').getBoundingClientRect();
        return { name: t.querySelector('figcaption').textContent, inside: c.left >= r.left - 0.5 && c.right <= r.right + 0.5 && c.top >= r.top - 0.5 && c.bottom <= r.bottom + 0.5, video: t.classList.contains('has-video') };
      }),
    }));
    const tag = '[' + dev + '] ';
    if (!m.tiles.length) {
      check(tag + 'ebben az órában a résztvevő nem látja a többieket (nagy csoport)', true);
    } else {
      check(tag + 'minden név a csempén belül (kamerával és anélkül is)', m.tiles.every(x => x.inside), m.tiles.map(x => x.name + (x.inside ? '' : ' KILÓG')).join(', '));
    }
    check(tag + 'nincs vízszintes görgetés', m.sw <= m.vw, m.sw + ' / ' + m.vw);
    check(tag + 'nincs JS-hiba', !errs.length, errs.join('; '));
    await ctx.close();
  }
  await b.close();
  const bad = results.filter(x => !x).length;
  console.log('\nnames: ' + (results.length - bad) + '/' + results.length + ' rendben');
  process.exit(bad ? 1 : 0);
})();
