# Élő óra – eszközös próba

Áron, 2026-12-14: „legyen kurva jó az egész iPhone-ra, Androidra, mindenre, tesztelj folyamatosan”.

A helyi teszt-WordPressen az élő óra oldalát nyitja meg sok eszközön (WebKit: iPhone SE, 14 Pro álló és fekvő,
15 Pro Max, iPad Mini álló és fekvő; Chromium: Pixel 7 álló és fekvő, Galaxy S9+, laptop 1366 és 1920). A LiveKit
helyett `fake-lk.js` fut (egy tanár és három résztvevő, rajzolt képpel), így a teljes oldal valósághűen működik.

Mit néz:

- **Résztvevő:** váró → belépés (a váró eltűnik); a kijelző ébren marad; a tanár képe elég nagy; a gombok egy sorban,
  a képernyőn belül, elég nagyok (≥ 40 px); a chat alapból csukva, új üzenetnél szám a Chat gombon és rövid előnézet,
  kinyitva a képernyőn belül, a gombok elérhetők, a ✕ bezárja; a sorrend (beszélő elöl, kamera nélküli hátul); a
  teljes név; a Több menü a képernyőn belül; a „Tévére” útmutató az eszköznek valót mutatja; telefonon a teljes képernyő
  kitölti a kijelzőt; kilépéskor a kijelző újra lezárhat; nincs JS-hiba.
- **Tanár:** a „Felvétel” lüktet, ott az „Óra befejezése” és a mit tegyen most sor; a chat laptopon nyitva, telefonon
  csukva; a gombok egy sorban; a Zene panel nyílik és csukódik; Több → Kamera és mikrofon: két lista; nincs kilógás.
- **Fiók:** a „Visszanézés” rész és gombja.
- **Óra után:** a lejátszó (AirPlay) és a „Tévére” gomb.

**Kiesés, új szoba, vész-link (`failover.js`, Áron, 2026-12-16: „nem szakadhat meg ez a 90 perc”):** a tanár felvesz, a
résztvevő bent van; a résztvevőt kidobja (magától vissza), a tanárnál nem válaszol a szolgáltatás (új szoba, a résztvevő
követi), Több → Új szoba, a vész-link be és ki; a felvétel végig egy darab. `node failover.js 90`: ugyanez 90 percig,
két résztvevővel, percenként chat-üzenettel, a kiesések a harmadánál és kétharmadánál.

Futtatás:

```
cd <wp-ci>
php <ez a mappa>/setup.php "$PWD" > <ez a mappa>/urls.json   # helyi teszt-WP: élő óra be (próbakulcsokkal), tesztszoba, felvett múltbeli óra
php -S 127.0.0.1:8080 router.php &
node <ez a mappa>/matrix.js webkit      # PLAYWRIGHT_BROWSERS_PATH a WebKithez
node <ez a mappa>/matrix.js chromium
node <ez a mappa>/toggle.js chromium   # kamera és mikrofon ki-be (Áron, december 16.)
node <ez a mappa>/toggle.js webkit     # PLAYWRIGHT_BROWSERS_PATH a WebKithez
node <ez a mappa>/music.js chromium    # a tanár zenelejátszója: ▶/⏸ ⏹ ⏮ ⏭, idővonal (december 16.)
node <ez a mappa>/music.js webkit
node <ez a mappa>/names.js            # hosszú nevek a kis csempékben, három iPhone-méret (december 16.)
node <ez a mappa>/recpart.js          # a felvevő magától új részben folytatja, ha a kamerája megáll vagy 35 mp-ig nem ad darabot (december 30.)
WP_DIR=<wp-ci> node <ez a mappa>/backup.js  # a tartalék felvevő szakaszai; kiesett net + bezárt oldal után a böngészőben őrzött darabok felmennek (december 30.)
WP_DIR=<wp-ci> node <ez a mappa>/hubchat.js [chromium|webkit]  # Stúdió, óra chatje telefonon: szimulált billentyűzettel is kitölti a képernyőt (december 31.)
```

A helyi oldal a hu-online kiadás legyen, és legyen `fiokteszt` (fiok-teszt-123) nevű vendég. Utána a PHP-tesztek előtt
állítsd vissza az oldalt (`reset-site.php`).
