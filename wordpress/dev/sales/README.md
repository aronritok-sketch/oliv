# Eladási anyag: HathaFlow-bemutató (PDF)

Olívia jógastúdióknak ajánlja a rendszert (Áron, 2026-12-16). Két PDF: `kesz/HathaFlow-bemutato.pdf` (12 oldal) és
`kesz/HathaFlow-roviden.pdf` (1 oldal, első megkereséshez). Tegező, magyar; ár és kitalált szám nincs benne.

A képek egy **eldobható helyi** WordPressről készülnek, kitalált vendégekkel (example.com) – élő oldalra soha:

```
# helyi hu-online oldal a 8095-ös porton (OY_EDITION 'hu-online', Europe/Budapest, mint az élő)
PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8095 router.php &
WP_DIR=<wp> REPLAY=<rövid mp4> OUT=<képek> node shots.js desk          # Chromium, laptop
WP_DIR=<wp> OUT=<képek> PLAYWRIGHT_BROWSERS_PATH=<webkit> node shots.js phone   # WebKit, iPhone 14 Pro, teljes kijelző
python3 img.py <képek> <build>/img                                       # JPEG, kivágások
cp brochure.html brochure.css egyoldalas.html <build>/
node pdf.js <build> brochure.html kesz/HathaFlow-bemutato.pdf
node pdf.js <build> egyoldalas.html kesz/HathaFlow-roviden.pdf
```

- `seed.php`: vendégek, bérletek, befizetések, három korábbi óra jelenléttel, a mai felvett óra memóval és chattel,
  üzenetek, egyéni kérés. Újrafuttatható.
- `state.php live|restore <óra>`: egy órát „most zajlik” állapotba tesz az élő terem képeihez, majd visszaállítja.
- Valódi órából: `TEACHER_VIDEO=<mp4>#<másodperc>` – az ffmpeg kivágja azt a kockát, és az lesz a tanár kamerája (a
  résztvevők maradnak rajzoltak: valódi vendég arca, neve nem mehet eladási anyagba).
- Olívia saját fotói (Áron, 2026-12-18: „a bemutatóhoz ezeket a képeket használd inkább”), a `foto/` mappában:
  - `TEACHER_PHOTO=foto/teacher-standing.jpg`: amit a tanár lát magáról a teremben (álló fotó, 16:9-re vágva);
  - `GUEST_PHOTO=foto/warrior-arm.jpg`: amit a vendégek látnak belőle (egy valódi óra kockája, a lejátszó vezérlői
    nélkül);
  - `REPLAY=foto/replay.mp4`: a visszanézés videója (három kocka ugyanabból az óráról).
- Címek: az Anton ékezetei (Á, É, Ó: 1,10 em; Ő, Ű: 1,17 em) a sor fölé nyúlnak, ezért minden cím sorköze 1,24 – így
  egyik ékezet sem ér bele a fölötte lévő sorba (Áron, 2026-12-18). Új címnél is ennyi kell.
- Linkek (Áron, 2026-12-18: „a linkek a pdf-ben mind legyenek kattinthatók”): minden webcím valódi `<a href>`, a PDF
  kattintható linkként őrzi meg. Most az oliviajoga.online kétszer (borító, hátoldal) és egyszer (egyoldalas), a
  HelloProVision a hátoldalon. Új webcím is csak linkként kerülhet be. Ellenőrzés: a PDF-ben a `/URI` és `/Rect` párok.
- `fake-lk-demo.js`: a `tests/live-devices/fake-lk.js` másolata; a tanár kamerája Olívia saját fotója
  (`online-yoga-living-room`), a résztvevőké rajzolt sziluett – valódi ember fotója nem kerül a képekre.
- `pdf.js` szól, ha valami túllóg az oldal láblécén. PDF-ben nincs árnyék, szűrő, áttetszés (az iPhone fekete
  téglalapnak rajzolja).
