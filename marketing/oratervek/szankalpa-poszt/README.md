# Szankalpa-poszt képe (2026-12-29)

> **Az 1. változat (retró hullám, lent) nem tetszett.** Olívia: „Ez a szándék fogadalom helyett kép nem nagyon tetszik,
> dolgozz ki új verziókat. A fogadalom ne legyen áthúzva, legyen textúra megint, ne legyen gagyi.” Az új változatok a
> `v2/` mappában vannak (lent).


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

## 2. kör: négy új változat (`v2/`)

- **Közös:** 1080×1350; textúrás háttér, mint az évösszefoglalón: fény bal fent (fehér sugaras átmenet), felhős
  papírtextúra (SVG zaj, soft-light), finom rost és szemcse; a textúra a szöveg és a fotó mögött van, a tetején csak
  halvány szemcse. Betű: Gloock (cím), Instrument Serif dőlt (a „fogadalom helyett”), Cabin ritkított nagybetűk (apró
  sorok). Áthúzás nincs.
- **A – sötétzöld holdfény:** `#06322F` alap, krém „Szándék”, barackszínű dőlt sor, krém félhold enyhe fénnyel jobb
  fent; „Nem cél, hanem irány. Egy rövid mondat, a saját szavaiddal.”; lent vékony vonal, „Szerda 18:30 · online” és a
  webcím.
- **B – orchidea a fotóval:** Olívia imakézzel, törökülésben (`journal-05`), mögötte eltolt barack blokk, a másik
  irányba eltolt vékony krém keret, sárga pötty a sarkon (az évösszefoglaló kerete).
- **C – krém, nagy félhold:** barack félhold a „Szándék” mögött, sötétzöld cím, orchidea dőlt sor, alatta „A holdnak sem
  kell teljesnek lennie ahhoz, hogy világítson.”
- **D – szerkesztőségi (6. stílus):** törtfehér papír, szoros groteszk „SZÁNDÉK”, dőlt szerif sor, jobbra dőlt
  nagybetűs hasáb, két fakó fotó (Olívia imakézzel; záró relaxáció a teremben), fehér „FOGLALJ HELYET” pirula.
- **Fájlok:** `v2/post.html` (`?v=A|B|C|D`), `v2/render.js` (a repó gyökeréből `python3 -m http.server 8124 --bind
  127.0.0.1`, majd `node marketing/oratervek/szankalpa-poszt/v2/render.js A,B,C,D`). A repóban csak a fotó nélküli A és
  C kép van; a B és a D Olívia fotóival készül, ezek nem kerülnek be.

## Olívia választása: B, finomítva (2026-12-29)

- Olívia: „Kezded eltalálni, szépek lettek. A B tetszik a legjobban, egy kicsit nagyíts rá és középen legyek” (a fotón
  belül: „mármint a fotóra nagyíts rá”). „A szankalpa felirat legyen jobban kiemelve, és a szerda 18:30 felirat az
  online évzáró órával legyen hierarchiában. Az oliviajoga.online nem is kell a képre.”
- Változások: a fotó 150%-ra nagyítva, Olívia a keret közepén (a forrás 1200 px, így 1,4× felbontással éles marad);
  „SZANKALPA” nagy, ritkított, félkövér napsárga felirat sárga pöttyel; lent balra „Szerda / 18:30” Gloockkal nagyban,
  alatta dőlt, barackszínű „online / évzáró óra”; a webcím lekerült.
- A kép (`szankalpa-szandek-B2.png`) Olívia fotójával készül, ezért nincs a repóban; újrarenderelés:
  `v2/post.html?v=B`.
- **Jóváhagyva:** Olívia: „A B király.” A végleges kép a finomított B (`szankalpa-B-finomitott-v2.png`, a fotó miatt nincs a repóban).
