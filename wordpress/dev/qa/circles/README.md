# Díszítő körök – élénk alapszínek

2026-12-19: „ahol ilyen díszítő körök vannak az oldalon, mindenhol használd az alap élénk színeket, amik az oldalon
vannak, ne a pasztellt”.

A `vivid.js` a helyi bemutató oldal (8095-ös port) lapjain, gépes (1280) és telefonos (390) szélességen megnéz minden kört:
elemet, `::before`/`::after`-t, SVG kört és ellipszist. Hibát jelez, ha a kör fehérrel kevert (pasztell), áttetsző, vagy a
régi zsálya (`#A9BFA0`). A főoldali légzőgyakorlat lüktető fénye kivétel, mert az fény, nem kör.

```
node vivid.js            # http://127.0.0.1:8095
```

A színek: Tangerine Dream `#FFAC81`, Magenta Bloom `#E63462`, Bright Gold `#FFDF22`, Evergreen `#002E2C`. Ahol a kör
zöld vagy zsálya volt, ott Evergreen, rajta fehér szám vagy ikon. A szabályok az `olivia-yoga/assets/online.css` végén
vannak, egy blokkban.

## Halvány rózsaszín és sárga felületek

2026-12-19: „Ahol pedig a pasztell rózsaszín van mindenhol cseréld ezekre a színre” – a „Magán jóga” kártya narancsa
(Tangerine Dream `#FFAC81`); a sárgák: „olyan legyen mindenhol mint a vár a matracod háttere” (`#FFF4C2`).

A `tints.js` a `pages.txt` lapjain (gép: 1280, telefon: 390) hibát jelez minden halvány rózsaszín felületre, és minden
olyan világos sárgára, ami nem ez a krém. Kivétel: a légzőgyakorlat fénye és szirmai, és a majdnem fehér „kinek szól”
kártyák.

```
node tints.js pages.txt 1280
node tints.js pages.txt 390
CSS=<online.css> node tints.js <élő URL-ek>   # az élő oldal lapjai, a helyi stíluslappal
```
