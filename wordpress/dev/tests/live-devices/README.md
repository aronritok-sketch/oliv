# Élő óra – eszközös próba

Áron, 2026-12-14: „legyen kurva jó az egész iPhone-ra, Androidra, mindenre, tesztelj folyamatosan”.

A helyi teszt-WordPressen az élő óra oldalát nyitja meg sok eszközön (WebKit: iPhone SE, 14 Pro álló és fekvő,
15 Pro Max, iPad Mini álló és fekvő; Chromium: Pixel 7 álló és fekvő, Galaxy S9+, laptop 1366 és 1920). A LiveKit
helyett `fake-lk.js` fut (egy tanár és három résztvevő, rajzolt képpel), így a teljes oldal valósághűen működik.

Mit néz:

- **Résztvevő:** váró → belépés (a váró eltűnik); a tanár képe elég nagy; a gombok a képernyőn belül vannak és elég
  nagyok; a sorrend (beszélő elöl, kamera nélküli hátul); a teljes név; a „Tévére” útmutató az eszköznek valót mutatja;
  telefonon a teljes képernyő kitölti a kijelzőt; nincs JS-hiba.
- **Tanár:** a „Felvétel indítása” lüktet; ott az „Óra befejezése”; a kamera- és mikrofonlista; a Beállítások gomb;
  nincs kilógás.
- **Fiók:** a „Visszanézés” rész és gombja.
- **Óra után:** a lejátszó (AirPlay) és a „Tévére” gomb.

Futtatás:

```
cd <wp-ci>
php <ez a mappa>/setup.php "$PWD" > <ez a mappa>/urls.json   # helyi teszt-WP: élő óra be (próbakulcsokkal), tesztszoba, felvett múltbeli óra
php -S 127.0.0.1:8080 router.php &
node <ez a mappa>/matrix.js webkit      # PLAYWRIGHT_BROWSERS_PATH a WebKithez
node <ez a mappa>/matrix.js chromium
```

A helyi oldal a hu-online kiadás legyen, és legyen `fiokteszt` (fiok-teszt-123) nevű vendég. Utána a PHP-tesztek előtt
állítsd vissza az oldalt (`reset-site.php`).
