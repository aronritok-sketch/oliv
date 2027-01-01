# Olívia közösségi posztjai – a stílusok (Áron, 2026-12-17, 2026-12-18; kérés a chatből, 2026-12-28)

- **1. stílus: fotós vágókép** (alább, a LOVE-reel vége): Olívia fotója, fehér betű, Reels és Story.
- **2. stílus: retró hullám** (lent): tipográfiai posztok hullámzó színmezőkkel, pattogós retró betűvel.
- **3. stílus: lapozós fotós poszt** (a végén): több kockás karusszel fotókra írt, vastag, lekerekített betűkkel, kézzel
  rajzolt hullámos nyilakkal. Olívia is szeret ilyet csinálni.
- **4. stílus: analóg filmfotós karusszel** (elvonulás, esemény): szemcsés, meleg, fakó dokumentarista fotók, krém
  színű, nagy kontrasztú szerif cím, apró címkék a fotón. Változata a tájképes borító, jobbra zárt címmel.
- **5. stílus: meleg, körös info-poszt** (egyszeri esemény): elmosott helyszínfotó, középen fotókártya, krém körökben az
  infó, a második kockán program-táblázat ikonokkal.
- **6. stílus: minimalista szerkesztőségi hirdetés** (workshop, feliratkozás): törtfehér háttér, szoros nagybetűs
  kérdés, dőlt szerif hasáb, két fakó fotó, pirula alakú gomb.

**Minden posztképre (Olívia, 2026-12-29, a szankalpa-poszt első változatára):** „nem nagyon tetszik … A fogadalom ne
legyen áthúzva, legyen textúra megint, ne legyen gagyi.”
- A színes hátterek mindig textúrásak: fény bal fent, felhős papír, finom szemcse (mint az évösszefoglalón), a szöveg és
  a fotó mögött.
- Áthúzott szó nincs a képen; a gondolatot a szöveg mondja el.
- Igényes tipográfia: nagy kontrasztú szerif cím (Gloock), dőlt szerif kiegészítő sor, ritkított apró nagybetűk. A
  pattogós retró betű (Gluten, Shrikhand), a hullámos áthúzás és a lelógó szalag Olíviának gagyi volt; a retró hullám
  (2. stílus) csak akkor, ha kifejezetten azt kérik.
- Minta: `oratervek/szankalpa-poszt/v2/` (négy változat).

**Szavak minden posztban és szövegben (Olívia, 2027-01-01):** „Sose használd a póz szót, ászana legyen. … Ha a
csoportosat írjuk, általában írd bele hogy flow.”
- Soha nem „póz”, „pózok”, „pózban”: mindig ászana („segítek az ászanákban”, „fa ászanában”).
- A csoportos óra neve a szövegben általában „csoportos flow” (az oldalon: „Csoportos flow jóga”).
- Egy online óráról szóló poszt ne csak a csoportos órára szóljon: az egyéni órák is kerüljenek bele (magán jóga,
  kismamatorna, stretching és mobilizáció, relaxáció és légzés).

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
- **Instagram:** a link nem kattintható, ott „link a bioban”. **Mindig rövid o-val: „bioban”**, soha nem „bióban”
  („úgy írd: link a bioban, rövid o-val. Mindig így írd” – kérés a chatből, 2026-12-28).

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

---

# 2. stílus: retró hullám (Áron, 2026-12-18)

Áron (egy könyvborító fotójával): „ezt a designt mindenképp mentsd el az Olivia jógás postokhoz, csinálj majd ilyet!”

- **A minta:** Florence Given: *Women Don't Owe You Pretty* borítója (`retro-hullam/minta/`).
  - Amit átveszünk: **az elrendezés ötletét, főleg a lelógó Y-t** (Áron: „pont hogy az elrendezést, hogy az y lelóg,
    jegyezd meg. nem kell pontosan ugyanilyet csinálni de ezt a kreativitást használjuk majd később”), a hangulatot, a
    formákat és a betű jellegét.
  - Amit nem: a borítót egy az egyben, a szövegét, a pontos formáit. Minden posztnál új, Olívia szövegére szabott
    megoldás kell, ugyanezzel a játékossággal.
- **Mikor:** tipográfiai posztokhoz. Ilyen egy idézet, egy gondolat, egy bejelentés (új időpont, ünnepi szünet), egy
  ajánlat vagy egy kérdés. A fotós Reels-hez az 1. stílus való (fent).

## Kép
- **Formátum:** IG-poszt 1080×1350 (4:5), Story/Reels 1080×1920.
- **Háttér:** lapos, hullámzó színmezők, a 70-es évek „lávalámpás” formái.
  - Nagy, lágy S-ívek és foltok nyúlnak be a sarkokból és a szélekről.
  - A mezők egymásra rétegződnek.
  - Nincs színátmenet, árnyék, textúra vagy körvonal.
- **Szín** (a borító fotójából, a fényképezés okozta fakulást visszaigazítva):

  | Szerep | Szín |
  |---|---|
  | Fő mező (paradicsompiros) | `#E2482C` |
  | Narancs | `#EE7A1F` |
  | Rágógumi-pink | `#EE99C6` |
  | Citromsárga | `#F4DD1B` |
  | Krémfehér | `#F5F2EA` |
  | Betű (halványpink) | `#F7C3DA` |

  - Olívia színeivel is működik: orchidea `#DB2E5C` (a piros helyett), barack `#FFAC81` (a narancs helyett), napsárga
    `#FFDF22`, rózsaszín `#FF72B6`; a betű halványpink vagy krém.
- **Fotó:** alapból nincs. Ha mégis kell, Olívia kivágott alakja egy színmezőn ülhet, a betű mögé bújva (1. stílus,
  kivágás).

## A lényeg: a betű, ami lelóg és a kép része lesz
A borítón a „PRETTY” Y-jának szára nem áll meg a sor alatt. Hosszú, vastag szalagként lefelé fut, jobbra kanyarodik,
és a kép jobb alsó negyedében kunkorral végződik. Betű és grafika egyszerre. Ezt a gondolkodást visszük tovább:
- **Egy betű kilép a szövegből.** A cím egyik betűjének szára vagy farka lelóg, és hullámzó szalagként folytatódik.
  Magyar szövegben jellemzően ilyen betű a J (JÓGA, JÓGÁZZ), az Y (a GY: EGYÉNI, GYAKOROLJ), a G vagy a Q.
  - Kisbetűs kiemelésnél a j, g, y, p.
  - Ha a szövegben nincs ilyen betű, egy vessző vagy felkiáltójel farka is lehet.
- **A szalag vezet.** A kanyar a kép üres részét tölti ki, és a szemet a következő elemhez viszi: a CTA-hoz, a névhez,
  Olívia fotójához vagy egy kunkorral lezárja a képet.
- **A háttér körülöleli.** A szöveg mögötti színmező a szöveg és a lelógó szalag körvonalát követi, mintha kiöntötték
  volna köré. A szalag így színhatárokat keresztez (piroson, krémen, narancson fut át).
- **Egyensúly:** ha a szalag jobbra kanyarodik, a kis sor (név vagy cím) az átellenes sarokba kerül, más színű mezőre.
- **Lépcsőzetes sorok:** a 3–4 sor felváltva beljebb és kijjebb indul, és együtt kitöltik a kép szélességét. A
  legfontosabb szó a legnagyobb, és általában ebből lóg le a betű.
- **Megvalósítás:**
  - A betű maga a fontból jön, a szalag SVG útvonal ugyanabban a színben, a betűszár vastagságával.
  - A szalag lekerekített végű, és pontosan a szár aljából folytatódik, varrat nélkül; nagyítva ellenőrizzük.
  - A színmezők útvonalait a szöveg és a szalag köré rajzoljuk.
- **Variációk** (nem kell minden posztban ugyanúgy):
  - a szalag felfelé is indulhat (egy ékezet vagy egy t szára);
  - körbefuthatja Olívia kivágott alakját;
  - aláhúzásként futhat egy szó alatt;
  - Story-ban a mozgás is lehet ez: a szalag „kifolyik” a betűből.

## Betű és elrendezés
- **Cím:** Gluten ExtraBold (800–900), nagybetűs, óriási, halványpink a piros mezőn.
  - Ez áll legközelebb a borító lágy, pattogós, álló betűihez.
  - Tudja az ő, ű, Ő, Ű betűket (próba: `retro-hullam/betuproba.png`).
- **Kiemelt szó** (egy): Shrikhand.
  - Dőlt, cirádás, retró; az utolsó, legfontosabb szó lehet ilyen.
  - Ennek a szónak egy betűjéből lóghat le a szalag (lásd fent: a lényeg).
- **Elrendezés:**
  - 3–4 rövid sor, balra zárva, lépcsőzetesen beljebb-kijjebb húzva.
  - A sorok majdnem összeérnek (sorköz kb. 0,9).
  - A legfontosabb szó a legnagyobb.
- **Másodlagos sor:** ugyanaz a betű, krémben, kicsiben, lent balra, egy kontrasztos mezőn. Ez lehet „Kovács Olívia”
  vagy „oliviajoga.online”.
  - Krém betű krém mezőn soha.
- **Nem jó:**
  - Coiny (a V-je U-nak látszik: „UELEM”);
  - Lilita One, Bagel Fat One, Chango, Chicle (nincs ő/ű);
  - Righteous (túl vékony és mértani ehhez).

## Szöveg
- Ugyanaz a hang, mint fent: Olívia, tegezve, emberközeli, rövid.
- A képen 2–6 szó, a többi a posztszövegbe megy.
- Ékezettel, helyesen. Egy szót soha nem törünk két sorba.

## Menet
1. Állókép-vázlatok HTML-ben (a betűk: `retro-hullam/fonts/`, SIL OFL), 2–3 változat más színösszeállítással és
   sortöréssel. Áron és Olívia választ.
2. Kép: Playwright-képernyőkép 1080 px szélesen. Story esetén mozgás is lehet: a színmezők lassan hullámzanak, a sorok
   egymás után úsznak be (az 1. stílus mozgásszabályai szerint).
3. Ellenőrzés: telefonméretben olvasható-e, nincs-e szöveg a Reels/Story felület alatt (biztonságos zóna, fent).

---

# 3. stílus: lapozós fotós poszt, kézzel rajzolt nyíllal (Áron, 2026-12-18)

Áron (11 képernyőképpel, @nicolatalia_ Instagram-posztjai): „ismét egy adag post design inspiráció. jegyezd meg a
későbbiekre!”, majd: „ezek lapozós postok, Olívia is szeret ilyeneket csinálni”.

- **A minta:** `foto-nyil/minta/01–11.webp`.
- **Amit átveszünk:** a szerkezetet, a betű jellegét, a kézzel rajzolt nyilat és a hangot. Mindig Olívia saját fotóival és
  szövegével, magyarul. Képet, szöveget nem másolunk.

## Formátum
- **Karusszel (lapozós poszt):** 4–9 kocka, IG 1080×1350 (4:5). Ugyanez Reelsként is mehet (1080×1920) zenével, kockánként
  2–3 mp.
- **Az első kocka a horog:** közeli, személyes fotó vagy egy erős mondat. Erről dönt az olvasó, hogy lapoz-e.
- **Az utolsó kocka a lezárás:** dátum, hely, „Foglalás: link a bioban”, a webcím, vagy egy gondolat.

## Kép
- **Fotó teljes kockán**, természetes fényben: otthon, a teremben, óra közben, kellékekkel (henger, takaró, blokk).
  Gyakran mozgás vagy félig elfordult alak. Nincs külön háttérszín.
- **Fotórács:** egy kockán két fotó egymás alatt (fent a hely, lent a terem), vagy egy kisebb, polaroidszerű fotó a nagy
  fotóra téve.
- **A szöveg mögé nem kerül doboz.** Ha kell, enyhe árnyék az olvashatóságért.

## Betű és szín
- **Betű:** vastag, lekerekített, geometrikus talpatlan (Poppins Bold / ExtraBold jellegű).
  - A kiemelt sor lehet dőlt vastag.
  - A nagy címkockán kézírásos, kerek, vastag nagybetű (a „SOUL MEETS BODY” kockához hasonló).
- **Két szín:**
  - fehér: a fő mondat;
  - halvány citromsárga vagy lime (kb. `#EEF39A`): a cím, a szerep és a második gondolat.

  Olívia színeivel: a citromsárga helyett a Bright Gold (`#FFDF22`) vagy egy halványabb arany, a fehér marad.
- **Méretek:** a szerepnév (pl. „The Yoga Teacher”) nagy. Alatta a fehér mondat közepes, alatta a színes, kisebb
  „régen… / most…” sorok.
- **Elrendezés:** balra zárva, vagy átlósan lépcsőzve (bal fent → jobb lent, mint a „Feeling / physically stuck / is an
  invitation / into the body” kockán). Középre csak a rövid címkék kerülnek („The Place”, „The Space”).

## A kézzel rajzolt nyíl
- Vékony, hullámos vonal nyílheggyel, a kiemelő színben.
- A szöveghez vagy az alakhoz vezet: lefelé a címre, oldalról a szerepnévre, vagy a mondat végéről kifelé (lapozz).
- Kockánként legfeljebb egy.
- Megvalósítás: SVG útvonal, kerek végű vonal, kicsit egyenetlen, mintha kézzel húzták volna.

## Szöveg és szerkezet (két bevált minta)
1. **„Ki vagyok” sorozat:**
   - 1. kocka: „Szia, Olívia vagyok, és ~~jógaoktató~~ vagyok.” A szó áthúzva, poénnak.
   - 2. kocka: „…egy nő, aki sok mindenben otthon van.”
   - Utána kockánként egy szerep: a festő, a táncos, a jógaoktató, a kismamákat kísérő stb. Mindegyiken egy fehér
     mondat, alatta a színes „Régen… / Most…” pár.
2. **Esemény vagy elvonulás:**
   - címkés kockák: „A hely”, „A tér”, „A gyakorlás”, „A játék”, „A vezető”;
   - az utolsó kockán nagy kézírásos cím, alatta a dátum | hely, „Foglalás a bioban” és a webcím.

- **Hang:** Olívia, egyes szám első vagy harmadik személyben, rövid, őszinte mondatokkal, egy kis humorral (áthúzás,
  „régen/most”).
- **Posztszöveg:** a 1. stílusnál leírt szabályok szerint.

## Menet
1. Olívia fotóiból vagy videókockáiból válogatás, és a kockák sorrendje.
2. Állókép-vázlatok HTML-ben, 1080×1350, Poppins (Google Fonts, SIL OFL), az SVG-nyilakkal. Áron és Olívia választ.
3. Kép: Playwright-képernyőkép kockánként. Ha Reels kell, ffmpeg-gel fűzve, zenével.
4. Ellenőrzés:
   - telefonméretben olvasható-e;
   - Reelsként nincs-e szöveg a felület alatt (az 1. stílus biztonságos zónája: lent kb. 400 px, jobbra kb. 130 px);
   - ékezet nem ér a fölötte lévő sorba;
   - egy szó nincs két sorba törve.

---

# 4–6. stílus: a 2026-12-28-i minták

Kérés a chatből (14 képernyőkép): „Jegyezd meg ezeknek a stilusat is postokhoz!”

- **A minták:**
  - egy 11 kockás elvonulás-karusszel („kāyaśānti – a test csendje”);
  - egy „Yoga & Nature retreat” borító;
  - egy kétkockás szaunás jógaesemény;
  - egy Facebook-hirdetés (ingyenes online workshop).
- **Amit átveszünk:** a szerkezetet, a betű és a szín jellegét, a hangot. Képet és szöveget nem másolunk: mindig Olívia
  fotóival és szövegével készül.
- **A képernyőképek nincsenek a repóban,** mert emberek arca és profilképek vannak rajtuk. A stílust ez a leírás és a
  betűpróba őrzi (`betuproba/stilus-4-6.png`, `betuproba/stilus-4-6-iast.png`).

## Ami a hármat összeköti

- **Földszínek:** krém, homok, terrakotta, rozsda, barna, olíva. Jól illik Olívia földszínes irányához (és a HathaFlow
  Homok / Föld arculatához).
- **Betűk:** egy kockán legfeljebb két betűtípus.
- **Ékezetek:** a magyar ékezetek és a szanszkrit átírás (IAST) is helyesen szerepeljen.
- **A betűpróba eredménye** (ő, ű, ā, ś, ṇ, ṣ, ṛ, ṃ):

  | Betű | Eredmény | Mire jó |
  |---|---|---|
  | Gloock | jó: ā, ī, ū, ś, ñ, ő, ű | szerif cím. Az alápontozott betűket (ṛ ṃ ṣ ṇ ṭ ḍ ḥ) nem tudja: ezeket vékonyabb tartalékbetűvel rajzolja ki. |
  | Playfair Display 600 | mindent tud | csak tartalék, ha mégis alápontozott szanszkrit betű kell (prāṇāyāma, Kṛṣṇa) |
  | Fraunces, Young Serif | **nem jó:** az ā-t és a ś-t elcsúsztatja, illetve oda nem való pontokat tesz | – |
  | Instrument Serif | mindent tud, keskeny | dőlt kis szöveg (6. stílus) |
  | Quicksand 500 | jó | kis címkék |
  | Montserrat 800 | jó | dátum, hely |
  | Domine 600 | jó | szauna-jellegű nagybetűs cím |
  | Inter Tight 800 / 500 | jó | szoros nagybetűs kérdés |

  Magyaros átírással („pránájáma”) a Gloock is mindig jó.
- **Döntés (kérés a chatből, 2026-12-28):** „nem sok szanksztir szót fogok írni szóval jöhet a szebb betűtípus”.
  A cím betűje tehát a **Gloock**. Szanszkrit szót magyarosan írunk, vagy csak ā, ī, ū, ś, ñ betűvel (ezeket a Gloock
  tudja). A Playfair Display csak akkor jön, ha egy alápontozott betű (ṛ ṃ ṣ ṇ ṭ ḍ ḥ) mégsem kerülhető el.
- **Menet:** ugyanaz, mint a 3. stílusnál.
  1. HTML-vázlat 1080 px szélesen.
  2. Playwright-kép.
  3. Telefonméretes ellenőrzés: ékezet nem ér a fölötte lévő sorba, egy szó nincs két sorba törve.

  A filmszemcse SVG `feTurbulence` zajjal készül a vázlatban, vagy Pythonnal a fotón.

---

# 4. stílus: analóg filmfotós karusszel – elvonulás, esemény

- **Mikor:**
  - elvonulás, nyári tábor, workshop, kirándulós jóga, bármi, aminek helye, napja és hangulata van;
  - egy szanszkrit fogalomra épülő gondolat-poszt is (mint az abhyasa & vairagya).
- **Formátum:** karusszel, 8–11 kocka, 1080×1350.

## Kép

- **Dokumentarista fotók:** valódiak, nem beállítottak. Gyakorlás közben, a közös asztalnál, a konyhában, a kertben,
  ablakon kinézve. Az emberek félprofilból, háttal vagy mozgásban látszanak.
- **Analóg filmhatás:**
  - finom szemcse;
  - kissé alulexponált kép;
  - meleg, fakó színek (rozsda, olíva, homok);
  - a csúcsfény krémes, a fekete nem tiszta fekete.
- **Nincs doboz vagy keret** a szöveg mögött.

## Betű és szín

- **Cím:** nagy kontrasztú, puha display-szerif, kisbetűs vagy csak az első betű nagy. Példák a mintából: „kāyaśānti”,
  „Ami rád vár:”, „Részletek”, „Akik vendégül látnak”.
  - Betűtípus: **Gloock** (döntés, 2026-12-28). Szanszkrit szó magyarosan vagy alápontozott betű nélkül; ha az mégsem
    kerülhető el, Playfair Display 600.
- **Alcím:** ugyanazzal a betűvel, kisebben. A cím és az alcím között egy rövid, vékony vízszintes vonal van: szanszkrit
  cím – vonal – magyar jelentés („a test csendje”).
- **Címkék:**
  - kicsi, vékony, kerek talpatlan betű (Quicksand 500), kisbetűvel;
  - a fotón a hozzájuk tartozó dolog mellett: „ászana gyakorlás” a gyakorlók fölött, „szakács” a szakács mellett;
  - csoportosítani kapcsos zárójellel lehet: hatha / yin / gerinc } jóga.
- **Nevek:** a címbetűvel, kicsiben, az ember mellett. Alatta vagy mellette a szerepe, a címkebetűvel (jógaoktató,
  szakács).
- **Dátum és hely:** csak a borítón, lent jobbra. Montserrat 800, nagybetűs, kicsi, két sorban.
- **Szín:** egyetlen betűszín, a meleg krém. A mintán `#FEFCDA` körüli; Olívia színeivel `#FFF4C2`.

## Szerkezet (a minta sorrendje)

1. **Borító:** szanszkrit cím ékezetekkel, vonal, a magyar jelentés; lent jobbra a dátum és a helyszín.
2. **Szakaszcím:** „Ami rád vár:” egy tág, világos fotón, mellette egy kis címkesor („étkezések és időtlen
   beszélgetések, a szabad ég alatt”).
3. **Élmények (3–6. kocka):** kockánként egy, címkékkel a fotón:
   - a gyakorlás (ászana, pránájáma, filozófia, a stílusok);
   - a közösség („elfogadó közösség”);
   - a jelenlét („tudatos jelenlét a mozgásban”, „… a megállásban”).
4. **„Részletek”:** fotó helyett szemcsés, meleg színátmenet, rajta középre zárt szöveg.
   - A színátmenet bal fentről jobb lentre: homok `#DEB496` → terrakotta `#C77D55` → rozsda `#A75F47` → mélybarna
     `#783D2E`.
   - A szöveg: mettől meddig tart, mit tartalmaz az ár, az ár (korai jelentkezéssel), hogyan lehet jelentkezni.
   - Árat csak akkor írunk ide, ha Olívia megadja.
5. **Szakaszcím:** „Akik vendégül látnak”.
6. **A vendéglátók:** kockánként egy-két ember, keresztnévvel és szereppel.
7. **Lezárás, jelentkezés:** link a bioban, a webcím.

- **Hang:** halk, lassú, érzéki. Rövid névszói szerkezetek („tudatos jelenlét a megállásban”), kevés ige, felkiáltójel
  nélkül.

## Változat: tájképes borító, jobbra zárt cím (a „Yoga & Nature retreat” minta)

- **Kép:** egyetlen tájkép (hegy, tó, ház), kissé fakó, ködös, hidegszürke éggel.
- **Cím:**
  - óriási, ugyanaz a nagy kontrasztú szerif, krémben, árnyék nélkül;
  - három sorban, jobbra zárva, a kép közepén-jobbján;
  - nagyon szoros sorközzel (kb. 0,8): a sorok majdnem egymásba érnek;
  - a „&” cirádás.
- **Fölötte jobbra:** rövid vékony vonal, mellette kicsi, félkövér nagybetűs ország vagy hely („AUSZTRIA”).
- **Alatta jobbra:** a dátum („05.28–06.01”) félkövér talpatlan betűvel.

---

## Változat: évösszefoglaló karusszel és videó, feltekeredő matraccal (kérés a chatből, 2026-12-28)

- **Karusszel:** borító (teljes fotó, cím és „lapozz →”), havonta egy kocka (fotó, Gloock hónapnév, vonal + alcím,
  egy-két mondat), lezárás. Alul halvány hónapsor, kiemelve az aktuális.
  - „számozás nem kell” – nincs „01 · 2026” felirat.
  - „jöhetnek inkább az élénkebb színek, ami az oldalon is van” – a háttér az oliviajoga.online színei, hónaponként
    váltva: sötétzöld `#002E2C`, orchidea `#DB2E5C`, napsárga `#FFDF22`, páfrány `#3E7C64`, mandarin `#FFAC81`,
    homok-narancs `#F7934C`. Sötét háttéren krém vagy fehér betű, világoson sötétzöld (`#072624`) – mint az oldalon.
  - „a főkép is lehet az élénk verzió, most fakítva van a kép” – a fotók eredeti színekkel, filmes fakítás nélkül.
  - „a színes háttereknek legyen egy kis textúrája. A sötétzöldben tetszik hogy van egy kis fény” – minden színen
    fény bal fent (fehér sugaras átmenet), finom felhős papírtextúra (SVG zaj, soft-light), szemcse.
  - A szöveg: dátumok és ponttal elválasztott címkék nélkül; a leírás az oldal betűjével (Cabin); egy kiegészítő
    bekezdés elé „+ plusz” matrica („a plusz legyen valahogy máshogy”): napsárga kitöltött kapszula, sötétzöld Gloock
    betű, vastag „+”, kicsit megdöntve, finom árnyékkal; a link helyett „(link a bioban)”.
  - Borító: csak a cím („gördítsük fel 2026-ot.”) és egy jól látható „lapozz →”; felirat és név nélkül. A cím a kép
    tetején („a gördítsük fel szöveg inkább a kép tetején legyen”), fölötte sötétedő átmenet; a „lapozz →” jobb alul („a lapozz meg jobb alul legyen”).
  - „a képek körül ne ez az uncsi keret legyen, legyen kicsit extrás, eltolva” és „lehetnek nagyobbak is a képek, akár
    le is lóghatnak … legyenek látványosak” – a fotó mögött eltolt színes blokk (a következő oldalszín), a másik
    irányba eltolt vékony körvonal, kerek pötty a sarkon; a nagy fotók kilógnak a kocka szélén, párban az egyik balra,
    a másik jobbra. A fotók nem lógnak a hónapsorba.
- **Posztszöveg:** „emlékeztető: nem kell teljesítményben mérned az éved, ez most egy mozgalmas év volt nagyon” – nem
  eredménylista, hanem megengedő, meleg hang; a hónapok csak felsorolva, egy mondatban.
- **Videó:** végül nem kell („nem is kell videó, elég a carousel”); ha mégis kérik, ez a terv: „amit küldtem videót hogy felgördül a matrac az tetszett nagyon, azt tartsuk meg”, majd: „ne másoljuk le
  pontosan ugyanazt, csak legyen hasonló”. A minta egy vonalrajzos, oldalnézetű feltekeredés volt; nálunk a kockák
  maguk a matracok, felülről nézve: a borító legördül a padlóra, minden hónap feltekeredik (a tekercs hátoldala és két
  spirális vége látszik, közben a kamera kicsit hátralép), alóla jön a következő, a végén a köszönő kocka is
  feltekeredik, és „2027” marad. Alul egy kis matrac tekeri fel az elmúlt hónapokat. 4:5, ~47 mp.
- **Elkészítés:** a kockák HTML-ből (Playwright), a videó vásznon képkockánként rajzolva, ffmpeg-gel fűzve. A fotók
  és a kész fájlok nem kerülnek a repóba.

# 5. stílus: meleg, körös info-poszt

- **A minta:** egy szaunás jógaesemény kétkockás posztja.
- **Mikor:** egyszeri esemény, nyitónap, közös program mással (jóga és szauna, jóga és hangfürdő). Ilyenkor a mikor, a
  hol és a mi a fontos.
- **Formátum:** 1080×1080 vagy 1080×1350, két kocka: borító és program.

## 1. kocka: borító

- **Háttér:** a helyszín erősen elmosott fotója: meleg fa, borostyán és narancs fények (a mintán `#A3470C` körül).
- **Középen fotókártya:** éles fotó lekerekített sarkokkal, vastag krém keretben (`#FFE9D2` körül). Rajta az oktató
  mozgásban.
- **Körök:**
  - nagy krém körök lógnak be a szélekről és a kártya sarkairól, félig a kártyára fedve;
  - bennük az infó, sötétbarna szerif betűvel (`#602D0F` körül): a hely neve, „nyitónap”, a nap és az idő, a cím;
  - Olívia oldalának díszítő körei miatt ez nála különösen jól illik.
- **Cím:**
  - nagybetűs, fehér, talpas (Domine 600 jellegű), a kártya fölött és mellett;
  - a második sor („& SZAUNA”) jobbra tolva, a kártyára lógva;
  - a „&” dőlt.

## 2. kocka: program

- **Fejléc:** fotós kártyán (fa textúra) „MIKOR? —— MIT?”.
- **Sorok:** alatta 2–4 sor, mindegyikben az idő, egy kis vonalrajz-ikon, és hogy mi lesz és ki tartja (@név).
- **Ikonok:** vékony vonalasak, egyszínűek. Például hullám (jóga), hanghullám (zene), napkorong (szauna).
- **Lent:** vékony vonal, alatta balra „Foglalás”, jobbra a webcím.
- **Háttér:** a kártya mögött krém foltok és körök.

- **Hang:** tömör, tényszerű, hívogató. Egy sorban egy információ.

---

# 6. stílus: minimalista szerkesztőségi hirdetés

- **A minta:** egy Facebook-hirdetés (ingyenes, 3 estés online workshop).
- **Mikor:** fizetett hirdetés, ingyenes workshop vagy kurzus, hírlevél-feliratkozás, vagy egy gondolatébresztő kérdésre
  épülő poszt.
- **Formátum:** 1080×1350 (Facebook- és Instagram-hirdetés).

## Kép

- **Háttér:** törtfehér, kőszürke, papírszerű, finom szemcsével (`#E9EAE5` körül).
- **Felső harmad – a kérdés:**
  - óriási, szoros, nagybetűs groteszk betű: Inter Tight 800, betűköz −0,06em, sorköz kb. 0,85;
  - majdnem fekete (`#181816` körül), balra zárva;
  - a kérdés második fele ugyanakkora, de vékonyabb (Inter Tight 500).
- **Jobb oldali hasáb:**
  - kicsi, dőlt, keskeny szerif nagybetű (Instrument Serif dőlt), jobbra zárva, sűrűn;
  - tartalma: hány alkalom, az ígéret („hirtelen fellángolás helyett tartós szokások”), „ingyenes online workshop”.
- **Alsó kétharmad – két fotó** egymás mellett, keskeny réssel:
  - egy test háttal vagy mozdulatban, arc nélkül;
  - egy tárgy, ami a témát jelképezi (a mintán agyagból gyúrt, összegabalyodott lánc: a régi szokások).
  - Tónusuk semleges, fakó bézs-szürke, élénk szín nélkül.
- **Gomb:** fehér, lekerekített pirula a két fotó határán, kis nagybetűvel („REGISZTRÁLJ INGYENESEN”).

## Szöveg

- **A képen:** egy kétrészes kérdés, ellentéttel („Miért olyan vonzó az új…, és olyan megnyugtató a régi?”).
- **A posztszöveg:**
  - egy másik, személyes kérdéssel nyit („Vajon mit veszítenél, ha végre sikerülne változtatnod?”);
  - utána rögtön elismeri, hogy furcsa a kérdés („Elsőre talán furcsának tűnik…”), és ez a csavar tartja meg az
    olvasót.
- **Olívia témáihoz:** szokások, rendszeres gyakorlás, a „nincs időm jógázni”, az újévi fogadalom. Januárban különösen
  aktuális.
