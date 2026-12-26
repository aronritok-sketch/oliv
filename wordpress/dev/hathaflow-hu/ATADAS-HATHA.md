# Átadás a HathaFlow chatnek: Olívia kérései a magyar HathaFlow-hoz

**Áron, 2026-12-26:** „amit kért Olivia a HathaFlow-ra, azt add át a HathaFlow chatnek, és hogy csinálja meg.”

Olívia kérései 2026-12-23-ról, az oliviajoga chatből. Idézőjelben az ő szavai. Az eddigi terv és a kész részek az
oliv repóban vannak (`aronritok-sketch/oliv`, ág `claude/nifty-ramanujan-3zifiu`). Áron 2026-11-20-i döntése szerint
„a HathaFlow semmit nem ír Olívia repójába”, ezért ezeket csak olvasd, és ami kell, azt a hlprv-be vidd át.

## A lényeg

- **Külön magyar HathaFlow:** „Legyen a már meglévő teszt verzió és a magyar külön.” Az angol tesztverzió
  (`dev.helloprovision.com/hathaflow`, hlprv `claude/peaceful-bohr-7c7vok`, 0.97.0) marad, ahogy van.
- **A javaslat** (oliv `wordpress/dev/hathaflow-hu/TERV.md`): a meglévő platform külön, magyar példánya. Saját
  hálózata és dev-címe van; magyar nyelvű, forintos, budapesti idővel fut. Jutalék helyett havi vagy éves előfizetés.
- **Árak, csomagok, döntések:** hlprv `.claude/skills/helloprovision/dontesek/4-ertekesites.md` (2026-12-18 és 12-23).
  A csomagok Claude Docs dokumentuma: https://claude.ai/artifact/DJVAMBiAFYTrSWaTsdjANm

## A kérések

1. **Stúdiókra és oktatókra optimalizálva:** „a stúdiókra is legyen jól optimalizálva, oktatókra lehessen jól szűrni
   stb. Minden fontos dolog legyen benne.”
   - Az órarend szűrhető legyen oktatóra, óratípusra, helyszínre (vagy online-ra), napra, napszakra és szintre.
   - Legyenek oktatói oldalak (bemutatkozás, órák, foglalás egy kattintással).
   - Legyen stúdióoldal (helyszínek, oktatók, órarend, árak).
2. **Nem csak jógásoknak:** „az egészet fogalmazd át úgy, hogy ne csak jógásoknak szóljon, hanem pl pilateseseknek,
   táncosoknak stb”.
   - Célcsoport: jóga-, pilates- és táncstúdiók, edzők és mozgásoktatók.
   - A mintastúdióban többféle óra legyen: jóga, pilates, tánc, funkcionális edzés, kismamatorna.
3. **Próbaidő:** „Az alap koncepció legyen 3 nap próbaidő 10 perces online órakredittel”.
   - Akiknek Áron a meghívót küldi (a „tesztelők”): 10 nap és 30 perc online óra, meghívókóddal.
   - A vége előtt menjen emlékeztető. Lemondani egy kattintással lehessen. A próbaidő végén jön az első díj.
4. **Díjazás:** „éves/sima havi díjazás, minden”.
   - Havi vagy éves fizetés, az éves olcsóbb. Három csomag van: Flow, Pro és Stúdió, online órával vagy anélkül.
   - „a legfeljebb 10 oktató oké, de legyen egyéni ajánlatkérés lehetőség is ha több az oktató. A helyszín ne korlátlan
     legyen, hanem az is 10 és afölött egyéni ajánlatkérés lehetőség”.
   - Beállítási díj és jutalék nincs. Saját domain sincs: minden stúdió a HathaFlow alatt fut.
   - A magyar eladási anyagokban nincs konkrét ár (DÖNTÉSEK). Az árak Áron döntéséig csak javaslatok.
5. **Arculatválasztó az adminban:** „Lehessen választani 1-2 féle arculatot a hathaflown belül az adminban is nekik!
   vagy akár sötét/világos. Jógastúdióknál és oktatóknál inkább a bézs és minimalista földszínek jönnek be. Ahogy te
   jónak látod”.
   - Az oliv `olivia-studio` bővítményben kész, de csak a `hathaflow-hu` kiadáson kapcsol be. Három arculat van:
     - Élénk: `#002E2C #DB2E5C #FFDF22 #FFAC81 #F0EDEE`;
     - Homok: bézs, eszpresszó, terrakotta, `#3B3129 #9E5A3C #E6CFA7 #D9B79A #F4EEE6`;
     - Föld: olíva, agyag, okker, `#3A4430 #A2502D #D9C27E #D7A77E #EEEBE3`.
   - A platformnak már van négy „hangja” (Sea / Ink / Olive / Clay). Ezekhez elég a Homok és a Föld (vagy
     megfeleltetés), nem kell második rendszer.
   - Sötét mód még sehol nincs; Olívia szerint opcionális.
6. **Visszajelzés helyben, interaktívan:** „ez a koncepció így nem jó, hogy instán írogatja. Legyen ott helyben majd
   az oldalon interaktívan, ahova írogathatja az észrevételeit.”
   - Az oliv `olivia-studio`-ban kész a „Segítség” gomb (`includes/class-feedback.php`, `assets/feedback.js`,
     `assets/feedback.css`). Tudja:
     - négy fajtát: kérdés, hiba, ötlet, tetszik;
     - a képernyőképet fájlból vagy Ctrl+V-vel;
     - az oldalt és a böngészőt magától hozzáírja;
     - a „Kérek egy rövid hívást” pipát telefonszámmal;
     - „Az eddigiek” listát állapottal (Új → Megnéztük → Kész) és a válasszal.
   - A csapat e-mailt és értesítést kap, és egy admin lapon válaszol. A válasz a panelen, e-mailben és a telefonon
     is megjelenik.
   - A platform „Report a bug” ablaka már tud Ctrl+V-t. Azt bővítsd ezekkel, ne legyen két külön gomb.
   - Csak a stúdió emberei látják, a vendégek nem; az élő teremben nincs.
7. **Támogatás:** „ha szeretne, kaphat egy bemutatót és segítünk, de ez a tesztelés lényege, hogy ő csinálja,
   mennyire könnyen tudja használni. Az átköltöztetéshez inkább csináljunk egy útmutatót, és ha kell, szintén tudunk
   segíteni. Találj ki erre valami rendszert, hogy hol és hogyan történjen a support.”
   - A rendszer leírása: oliv `wordpress/dev/hathaflow-hu/TAMOGATAS.md`.
     1. Magától: útmutatók a rendszerben.
     2. Ott helyben: a Segítség gomb.
     3. Csak kérésre: hívás vagy bemutató.
   - **Átállási útmutató** (pl. Motibroból) még nincs megírva. A Motibro menüpontjait egy valódi fiókon kell
     ellenőrizni, mielőtt kimegy.
   - Ki és milyen gyorsan válaszol: Áron dönti el.
8. **VIP tesztelői oldal:** „ez az egész pdf majd kerülhet egy landingre a "VIP" tesztelő oldalra bemutatónak, hogy az
   alanyoknak csak egy linket kelljen küldeni amit telóról könnyedén meg tudnak nézni. De még azért átnézem, egy-két
   helyen majd magyarosítunk.”
   - Kiemelve: „ez kicsit VIP-bb és ők többet kapnak ingyen, legyen könnyen hozzáférhető a visszajelzés ezen az
     oldalon interaktívan”.
   - A forrás:
     - oliv `wordpress/dev/sales/brochure.html` (a 13 oldalas bemutató, `kesz/HathaFlow-bemutato.pdf`);
     - `egyoldalas.html` (`kesz/HathaFlow-roviden.pdf`).
   - **A végleges szövegre várni kell** (Olívia még átnézi). A szerkezet addig elkészülhet: mi jár a tesztelőknek;
     mit próbáljanak ki, pipálható listával; visszajelzés helyben.
9. **A felvételek Drive-mentése minden stúdiónak:** „nem csak a saját drivera gondoltam hanem a rendszerben is, hogy
   akiknek eladjuk, tudják összekötni a driveval”, és „Van limit arra, meddig tárolja most a rendszer a felvételt?”.
   - Minden stúdió a saját Google-fiókját kösse be, és a felvételei a saját Drive-mappájába kerüljenek.
   - Az `olivia-studio`-ban ez megvan (Stúdió → Beállítások → Élő online órák → Google Drive).
   - A platformra is kell, és a tárolási idő kérdésére is válaszolj Áronnak.
10. **Zene az órán:** „nem lehetne-e összekötni a Spotify-jal vagy youtubebal a saját zene mellé. Nem nagyon szoktak
    saját mp3 fájlt használni órákon”.
    - Mielőtt nekiállsz, nézd meg, hogy a Spotify és a YouTube feltételei megengedik-e egy élő órába közvetítést.
    - Az eredményt add át Áronnak forrásokkal; ne építs rá, amíg ő nem dönt.
11. **Számlázás:** a PDF ígéri („Számlázás magától”). Számlázz.hu vagy Billingo lesz; ehhez Áron fiókja és kulcsa
    kell (DÖNTÉSEK, 2026-12-23).
12. **Szövegszabályok** (a PDF-ben már így van):
    - Messenger helyett „SMS-ben, WhatsAppon vagy telefonon”;
    - a „csúcsászana” sehol („ez nem mindenkinél van”);
    - „Motibro” rövid o-val;
    - magyarul mindig tegezünk.

## Ami kész, és hol van (oliv, `claude/nifty-ramanujan-3zifiu`; csak olvasásra)

| Mi | Fájl |
|---|---|
| Terv | `wordpress/dev/hathaflow-hu/TERV.md` |
| Támogatási rendszer | `wordpress/dev/hathaflow-hu/TAMOGATAS.md` |
| Bemutató és egyoldalas (PDF + HTML forrás) | `wordpress/dev/sales/kesz/*.pdf`, `brochure.html`, `brochure.css`, `egyoldalas.html` |
| Arculatok (OKLCH átszínező, színtábla) | `wordpress/dev/build-looks.py`, `olivia-studio/includes/class-settings.php` (`LOOKS`) |
| Segítség gomb | `olivia-studio/includes/class-feedback.php`, `assets/feedback.js`, `assets/feedback.css`; QA: `wordpress/dev/qa/feedback/` |
| Tesztek | `wordpress/dev/tests/run.php` (arculat- és Segítség-teszt) |

## Áron döntései (kérdezd tőle, mielőtt élesre vagy fizetősre kerül valami)

- **Ág:** hol épüljön a magyar példány (új ág, vagy a `claude/peaceful-bohr-7c7vok`).
- **Dev oldal:** `hpv-vps.py create hathaflow-hu`.
- **Stripe:** melyik fiók legyen (Stripe Billing).
- **Árak:** véglegesítés.
- **Közös kereső:** a meglévő platform (közös vendégfiók) magyar példánya legyen az alap, vagy előbb stúdiónként
  külön oldal kereső nélkül.
- **Számlázó:** számlázz.hu vagy Billingo, és melyik fiók.
- **Jogi oldalak:** ÁSZF és adatkezelés a magyar előfizetéshez (jogász).
- **Ügyfelek:** a meghívó kiküldése a tesztelőknek csak Áron jóváhagyásával. Ügyféllel közvetlenül nem
  kommunikálunk, csak Áron kérésére, az ő nevében.
