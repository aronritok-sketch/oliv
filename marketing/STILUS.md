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

## Szöveg a videón
- Emberközeli, laza, Olívia hangján, tegezve, váltakozó mondathosszal. A videón kevés szó.
  - Minta: „Szeress bele. / A fordított ászanákba, a gyakorlásba, a jógába.”

## Posztszöveg (a LOVE-reel végleges szövege a minta, 2026-12-17)
- **Nyitás:** rögtön az olvasó gondjával, kérdésekkel. Két rövid kérdés, utána egy hosszabb, ami a kezdőt szólítja meg
  („…teljesen el vagy veszve a sok jógatípusban…”).
- **Hang:** Olívia egyes szám első személyben („tőlem”), tegezve, beszélt nyelven, szlenggel is („progi”, „pro tipp”).
  Egy kis poén vagy csavar is belefér („Sőt, még csak el se kell jönni!”, mert online).
- **Tartalom:**
  - Az ajánlat egyszerűen elmondva: a csoportos órák helyett vagy mellett, valódi figyelem és segítség.
  - Utána a közös célmeghatározás.
  - Egy ellentétpár, ami megmutatja, hogy az órát a vendéghez igazítja („vasszigor és fegyelem” vagy „megengedés”).
  - Egy jógafilozófiai mondat a középútról („a jóga nem csak nyújtogatás, de nem is folyamatos fejenállás és
    chaturangák hada, hanem valahol a középpont”).
- **A végén:**
  - kisbetűs „pro tipp:” a páros vagy baráti ajánlatról;
  - utána 👉 és a teljes link.
- **Forma:**
  - rövid bekezdések;
  - váltakozó mondathossz;
  - kevés emoji (csak a 👉);
  - legfeljebb egy felkiáltójel.
- **Hashtagek:** magyarul és angolul, ékezettel és anélkül is: `#yogalife #privateyoga #jóga #joga` + egy
  „privát jóga” címke.
- **Instagram:** a link nem kattintható, ott „link a bióban”.

A végleges szöveg:

> Félsz a fordított ászanáktól? Szeretnél megerősödni hozzá?
> Vagy csak most szeretnél elkezdeni jógázni, de teljesen el vagy veszve a sok jógatípusban és úgy érzed, valódi
> segítségre lenne szükséged az oktatódtól?
> Ide tudsz jönni abban az időpontban, amikor neked jó. Sőt, még csak el se kell jönni!
> A csoportos órák helyett vagy mellett is tudsz egyéni jógázni, ahol valódi figyelmet és segítést kapsz tőlem.
> Beszéljük át a céljaidat, és mérjük fel, hogy mire van inkább szükséged a fejlődéshez: vasszigorra és fegyelemre,
> vagy a megengedésre, hogy ne az lebegjen előtted, most is teljesíteni kell.
> Hiszen a jóga nem csak nyújtogatás, de nem is folyamatos fejenállás és chaturangák hada, hanem valahol a középpont.
> pro tipp: ha barátnővel, tesóval, pároddal jönnél rendszeres közös progiként, akkor még jobban is megéri.
> 👉 https://oliviajoga.online/online-orak/egyeni-online-joga/
> #yogalife #privateyoga #jóga #joga #privatjogja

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
