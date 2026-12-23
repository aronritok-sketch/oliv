# GYIK: lenyitáskor ne ugorjon

2026-12-23: „gyiknél oldd meg a főoldalon, hogy ha lenyitom, ne ugorjon fel”.

Ha lenyitasz egy kérdést, a fölötte nyitott válasz becsukódik. Eddig ezt a böngésző csinálta, és az oldal csak egy
pillanattal később igazodott; egyes böngészők ezt a pillanatot ki is rajzolták, ilyenkor a kérdés felugrott (akár
1000 px-t), majd vissza. Most az oldal szkriptje egy lépésben csuk, nyit és igazít (`site.js`), a böngésző saját
igazítása pedig ki van kapcsolva a GYIK-nél (`overflow-anchor: none`).

A `faq.js` a főoldalon és a GYIK oldalon, gépen (1280, 852) és telefonon (iPhone) lenyit kérdéseket különböző
képernyő-helyzetekből, és már a kattintás előtti képkockától méri, hol van a megnyomott kérdés. Ellenőrzi azt is, hogy
egyszerre egy van nyitva, a nyitottra koppintva becsukódik, Enterrel is nyílik, és az óraoldal árkártyái gépen nyitva
maradnak, telefonon lenyílnak. A régi kódon 6 hibát jelez, az újon 0-t.

```
node faq.js chromium
PLAYWRIGHT_BROWSERS_PATH=<webkit> node faq.js webkit
```
