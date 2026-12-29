# Szankalpa-poszt képe (2026-12-29)

- **Kérés a chatből:** „A szankalpa poszthoz készíts képet is” – a csoportba szánt poszthoz (`../szankalpa-2026-12-30.md`,
  „Szándék a fogadalom helyett”).
- **Stílus:** 2. stílus, retró hullám (`../../STILUS.md`), Olívia színeivel: orchidea mező, barack, napsárga, rózsaszín,
  krém; halványpink betű.
- **Szöveg a képen:** „SZÁNDÉK / a ~~fogadalom~~ / helyett”, lent balra „SZERDA 18:30 · online szankalpa-óra”.
  - A „fogadalom” sárga hullámmal áthúzva (a poszt gondolata: szándék a fogadalom helyett).
  - A „helyett” y betűjének farka szalagként fut tovább, és egy kunkorral körbeöleli a sárga félholdat (a csúcspóz a
    félhold; „a holdnak sem kell teljesnek lennie ahhoz, hogy világítson”).
- **Megvalósítás:** a y a Shrikhand betűkontúrjából (`yglyph.json`, fontTools), a golyós farka levágva; a szalag ott
  indul, ahol a farok a legvékonyabb (x = 150 betűegység: felső él −84, alsó −185), azzal az iránnyal, varrat nélkül
  (4× nagyítva ellenőrizve). A szalag kitöltött alakzat, a vége felé vastagodik.
- **Kép:** `szankalpa-szandek-a-fogadalom-helyett.png`, 1080×1350. Fotó nincs rajta.
- **Újrarenderelés:** a `marketing/` mappából `python3 -m http.server 8123 --bind 127.0.0.1`, majd
  `node oratervek/szankalpa-poszt/render.js ki.png`.
