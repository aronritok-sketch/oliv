# Olívia közösségi posztjai – a stílus (Áron, 2026-12-17)

Áron: „szuper, hasonló szerkesztéseket végezz legközelebb Oliviának social postokhoz. Jegyezd meg ezt a stílust, mint
amilyen a vágókép!” A minta: a LOVE-reel vége (`love-vege/`, `final3.html`, kész videó: `LOVE-szeress-bele-v3.mp4`).

## Kép
- **Formátum:** Reels/Story, 1080×1920, 30 fps.
- **Fotó:** Olívia saját fotója vagy kockája, teljes képernyőn.
  - Ha fekvő a kép, álló lesz belőle: a fal felfelé, a padló lefelé a kép saját szélső soraiból nyúlik (`kep.py`).
  - Olívia testét soha nem generáljuk, nem rajzoljuk át.
- **Színezés:** kicsit sötétebb és melegebb (`brightness(.74) contrast(1.06) saturate(1.04)`), hogy a fehér betű a
  világos falon is olvasható legyen.
- **Biztonságos zóna:** fent kb. 250 px, lent kb. 400 px, jobbra kb. 130 px szöveg nélkül maradjon (a Reels felülete
  ott van).

## Betű és elrendezés (nem középre!)
- **Csak fehér betű.** Árnyék legfeljebb alig látható.
- **Cím:** Anton, nagybetűs, óriási (250–300 px), két sorban, balra zárva, bal fent. Ugyanaz a betű, mint az
  oliviajoga.online címeié.
- **Kiegészítő sorok:** Inter Tight 500–700, szűk betűköz (−0,035em).
  - A második gondolat jobbra zárva, Olívia mellett.
  - A CTA-blokk lent balra: félkövér címke („Egyéni jóga”), alatta egy sor, végül a cím (oliviajoga.online).
- **Mélység:** a cím Olívia mögé bújik (a keze, a feje mögé).
  - Kivágás: rembg BiRefNet (`birefnet-general`), utána `kivagas.py` (élkezelés, nincs sötét szegély).
  - A feliratot úgy kell tolni, hogy a kar egy betű tömör, függőleges szára előtt menjen fel, ne vízszintes szár
    vágja ketté az ujjakat.
- **Ihlet:** a @visnyeibarbi elegáns, talpas, összecsúszó sorai és a @sziszi.yoga laza, szűk betűs, kézzel rajzolt
  ellipszises kiemelése.

## Mozgás
- Az előző felvételből 0,5 mp áttűnés.
- A kép alatt lassú, 4%-os közelítés.
- A cím szavai két oldalról csúsznak be, a zene ütemére. A „BELE.” a kéz mögé csúszik.
- A kisebb sorok felúsznak (0,5 mp). Kb. 3,5 mp-re minden kint van, utána áll.
- Az ütemet a hangból mérjük.

## Szöveg
- Emberközeli, laza, Olívia hangján, tegezve, váltakozó mondathosszal. A videón kevés szó.
  - Minta: „Szeress bele. / A fordított ászanákba, a gyakorlásba, a jógába.”
- **Posztszöveg:** ugyanígy, emberközeli.
  - Facebookon a link a szövegben.
  - Instagramon: „link a bióban”.

## Menet
1. Több állókép-vázlat, nem középre rendezve. Áron és Olívia választ.
2. A választottból videó: kockánként renderelve (Playwright), ffmpeg-gel fűzve az eredeti elé vagy mögé.
   - A hangot bitre azonosan átmásoljuk.
   - Az eredeti részt CRF 15-tel kódoljuk.
3. Ellenőrzés kiadás előtt:
   - kockaszám és hossz;
   - nincs fekete vagy félig betöltött kocka;
   - a varrat zökkenőmentes;
   - a hang azonos az eredetivel.
