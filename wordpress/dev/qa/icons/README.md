# Ikon és szöveg egy vonalban – telefonon

2026-12-19: „Ezt javítsd meg” – az „Írj nekem” kártyán telefonon az ikonok (levél, Instagram, Facebook, csoport) a link
szövege fölött ültek. Ok: telefonon minden listalink 44 px magas (bökhető), a szövege középen, az ikon viszont felül volt.

Az `align.js` iPhone-méretű képernyőn (iPhone 14 Pro) a helyi bemutató oldal (8095) lapjain minden olyan listaelemet
megnéz, amelyben egy ikon és mellette szöveg van: az ikon közepe a szöveg első sorának közepére esik-e (2 px-en belül).
Ahol egy címke szándékosan középre teszi az ikont (például a kétsoros címkéknél az árak oldalon), ott a teljes szöveg
közepéhez méri.

```
PLAYWRIGHT_BROWSERS_PATH=<webkit> node align.js webkit
node align.js chromium
```
