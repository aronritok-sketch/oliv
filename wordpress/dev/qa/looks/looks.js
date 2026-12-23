// The studio's looks (kérés a chatből, 2026-12-23: „Lehessen választani 1-2 féle arculatot … bézs és minimalista
// földszínek”). For each look ('', sand, earth) on a throwaway local site: every page loads the look's stylesheets, the
// <html> carries data-look and the browser bar its colour, no colour of the vivid palette is left anywhere (text,
// surfaces, borders, SVG fill and stroke, shadows, gradients, data-URI pictures, ::before/::after), and the layout is the
// same to the pixel as in the vivid look (page heights). Guest pages logged out and logged in, the Studio app (Hub) as
// the teacher. Screenshots of every page's first screen go to $OUT.
//   WP_DIR=<local wp> OUT=<dir> node looks.js <urls file> [width]     (site on 127.0.0.1:8095, users from dev/sales/seed.php)
const pw = require('playwright'); const fs = require('fs'); const path = require('path'); const { execFileSync } = require('child_process');
const BASE = 'http://127.0.0.1:8095';
const VIVID = ['DB2E5C', 'E63462', 'FFDF22', 'FFAC81', '002E2C', 'D92B86', 'FFF4C2', 'FFE2CC', 'F0EDEE', '072624', 'B5214A', '2E9E74', 'C9A400', 'F7934C', 'FF72B6', 'C6A3EE', '2B5036', 'FFC94A', '0D4441', '12231A', 'F7F3EE', '1E3432', 'FCE4EA'];
const BAR = { '': '#002E2C', sand: '#3B3129', earth: '#3A4430' };
const urls = fs.readFileSync(process.argv[2], 'utf8').trim().split('\n').filter(Boolean);
const width = +(process.argv[3] || 1280);
const OUT = process.env.OUT || path.join(__dirname, 'out'); fs.mkdirSync(OUT, { recursive: true });
const setLook = l => execFileSync('php', [path.join(__dirname, 'set-look.php'), l], { env: process.env }).toString().trim();
let fails = 0; const fail = m => { fails++; console.log('  HIBA: ' + m); };
(async () => {
  const b = await pw.chromium.launch();
  const heights = {};
  try {
    for (const look of ['', 'sand', 'earth']) {
      console.log('== ' + (look || 'vivid') + ': ' + setLook(look));
      const runs = [['', urls], ['demo-zsofi', ['/fiokom/']], ['olivia', ['/wp-admin/admin.php?page=oys']]];
      for (const [user, list] of runs) {
        const ctx = await b.newContext({ viewport: { width, height: 900 } });
        await ctx.addCookies([{ name: 'oy_consent', value: 'denied', url: BASE }]);
        const p = await ctx.newPage();
        if (user) {
          await p.goto(BASE + '/wp-login.php');
          await p.fill('#user_login', user); await p.fill('#user_pass', user === 'olivia' ? 'olivia-demo-123' : 'demo-guest-123');
          await Promise.all([p.waitForNavigation(), p.click('#wp-submit')]);
        }
        for (const u0 of list) {
          const u = u0.startsWith('http') ? u0 : BASE + u0;
          try { await p.goto(u, { waitUntil: 'load', timeout: 45000 }); } catch (e) { fail(u + ' nem tölt be'); continue; }
          await p.waitForTimeout(700);
          const r = await p.evaluate(({ VIVID, look }) => {
            const out = { css: [], left: [], h: document.documentElement.scrollHeight, attr: document.documentElement.getAttribute('data-look') || '', bar: (document.querySelector('meta[name=theme-color]') || {}).content || '' };
            for (const l of document.querySelectorAll('link[rel=stylesheet]')) {
              const m = l.href.match(/\/(olivia-yoga|olivia-studio)\/assets\/(looks\/)?([a-z]+)(-[a-z]+)?\.css/);
              if (m && ['site', 'online', 'wp', 'oys', 'hub'].includes(m[3])) out.css.push((m[2] || '') + m[3] + (m[4] || ''));
            }
            if (!look) return out;
            const rgbs = VIVID.map(h => [h, [0, 2, 4].map(i => parseInt(h.substr(i, 2), 16)).join(', ')]);
            const props = ['color', 'background-color', 'border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color', 'outline-color', 'fill', 'stroke', 'box-shadow', 'background-image', 'text-decoration-color', 'text-shadow', 'stop-color', 'caret-color', 'accent-color'];
            const desc = el => el.tagName.toLowerCase() + (el.id ? '#' + el.id : '') + (typeof el.className === 'string' && el.className ? '.' + el.className.trim().split(/\s+/).slice(0, 3).join('.') : '');
            const seen = new Set();
            for (const el of [document.documentElement, document.body, ...document.querySelectorAll('body *')]) {
              if (el.closest && el.closest('#wpadminbar')) continue;
              for (const ps of [null, '::before', '::after', '::marker', '::placeholder']) {
                const cs = getComputedStyle(el, ps);
                if (ps && ps !== '::marker' && ps !== '::placeholder' && (cs.content === 'none' || cs.content === 'normal')) continue;
                for (const pr of props) {
                  const v = cs.getPropertyValue(pr); if (!v || v === 'none') continue;
                  for (const [h, rgb] of rgbs) {
                    if (v.includes('(' + rgb) || v.toUpperCase().includes('%23' + h) || v.toUpperCase().includes('#' + h)) {
                      const k = desc(el) + (ps || '') + ' ' + pr + ' #' + h;
                      if (!seen.has(k)) { seen.add(k); out.left.push(k); }
                    }
                  }
                }
              }
              for (const at of ['fill', 'stroke', 'stop-color', 'style']) {
                const v = el.getAttribute && el.getAttribute(at);
                if (v) for (const [h] of rgbs) if (v.toUpperCase().includes('#' + h)) { const k = desc(el) + ' [' + at + '] #' + h; if (!seen.has(k)) { seen.add(k); out.left.push(k + ' (attribútum – a CSS felülírja?)'); } }
              }
            }
            return out;
          }, { VIVID, look });
          const name = (user || 'guest') + ' ' + u.replace(BASE, '');
          const want = look ? ['site', 'online', 'wp', 'oys', 'hub'].map(n => 'looks/' + n + '-' + look) : ['site', 'online', 'wp', 'oys', 'hub'];
          for (const c of r.css) if (!want.includes(c)) fail(name + ': stíluslap ' + c);
          if (!u.includes('/wp-admin/') && r.attr !== look) fail(name + ': data-look="' + r.attr + '"'); // the admin's <html> is WordPress's own
          if (r.bar && r.bar.toUpperCase() !== BAR[look]) fail(name + ': theme-color ' + r.bar);
          // an SVG attribute colour that CSS repaints is fine; the computed value decides
          const real = r.left.filter(x => !/attribútum/.test(x));
          if (real.length) fail(name + ': élénk szín maradt (' + real.length + '): ' + real.slice(0, 12).join(' | '));
          const key = name;
          if (!look) heights[key] = r.h; else if (heights[key] !== undefined && Math.abs(heights[key] - r.h) > 2) fail(name + ': más a magasság (' + heights[key] + ' → ' + r.h + ')');
          await p.screenshot({ path: path.join(OUT, (look || 'vivid') + '-' + width + '-' + key.replace(/[^a-z0-9]+/gi, '_').replace(/^_|_$/g, '') + '.png') });
          console.log('  ok? ' + name + ' – ' + r.css.join(',') + (r.left.length ? ' (' + r.left.length + ' jelölt)' : ''));
        }
        await ctx.close();
      }
    }
  } finally {
    console.log(setLook(''));
    await b.close();
  }
  console.log(fails ? fails + ' HIBA' : 'minden rendben');
  process.exit(fails ? 1 : 0);
})();
