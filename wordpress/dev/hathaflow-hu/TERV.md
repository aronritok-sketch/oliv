# Magyar HathaFlow – terv (2026-12-23)

Kérés a chatből (2026-12-23):
- „akkor kezdj el dolgozni rajta ezek alapján. a stúdiókra is legyen jól optimalizálva, oktatókra lehessen jól szűrni
  stb. Minden fontos dolog legyen benne. Illetve a múltkorit amiket beszéltünk, próbaidő, éves/sima havi díjazás, minden.”
- „Legyen a már meglévő teszt verzió és a magyar külön.” – az angol működő modell
  (`dev.helloprovision.com/hathaflow`, hlprv `claude/peaceful-bohr-7c7vok`, platform 0.97.0) marad, ahogy van.
- „ne olivia oldalán módosíts színeket hanem majd a kész hathaflow oldalon ami magyaroknak szól”.

## Mi ez

A HathaFlow magyar, egyszerűsített változata (Áron, 2026-12-18): minden stúdió a HathaFlow alatt kap saját oldalt
(saját domain nélkül), egyszeri beállítási díj és jutalék nélkül, havi vagy éves előfizetéssel. A motor ugyanaz, mint
Olívia oldalán (`olivia-studio` bővítmény + `olivia-yoga` téma); a magyar HathaFlow egy új kiadás: `hathaflow-hu`.

## Ami már kész a motorban

| Mi | Hol | Megjegyzés |
|---|---|---|
| Foglalás, bérletek, várólista, élő óra, felvétel (Drive-mentés), Stúdió app, hírlevél, kimutatások, több oktató, Motibro-import | `olivia-studio` | Olívia oldalán élesben fut |
| **Arculatválasztó**: Élénk / Homok (bézs, eszpresszó, terrakotta) / Föld (olíva, agyag, okker) | Stúdió → Beállítások → Arculat; `dev/build-looks.py` | **csak a `hathaflow-hu` kiadáson él** (`oys_looks_on`); Olívia oldalán és az angol tesztoldalon nincs |
| Tesztelői meghívó a PDF-ben: 10 nap próbaidő + 30 perc online óra | `dev/sales/kesz/` | a rendszerben még nincs próbaidő (lent) |

## Ami kell (sorrendben)

1. **Külön fejlesztői oldal** – `dev.helloprovision.com/hathaflow-hu` (Áron: `hpv-vps.py create hathaflow-hu`, ehhez a
   munkamenetben nincs távirányító-kulcs). A `projects.json`-bejegyzést előkészítjük, amint a kiadás felmegy.
2. **`hathaflow-hu` kiadás a témában**: magyar oldalak és címek (mint a hu-online), HathaFlow-márka, kitalált
   mintastúdió több oktatóval és többféle órával (jóga, pilates, tánc, funkcionális edzés, kismamatorna), minta-képek;
   „Demo” sáv a deven.
3. **Stúdiókra és oktatókra optimalizálva**:
   - órarend szűrése oktatóra, óratípusra, helyszínre (vagy online), napra, napszakra, szintre;
   - oktatói oldalak (bemutatkozás, órái, foglalás egy kattintással);
   - stúdió-oldal: helyszínek, oktatók, órarend, árak;
   - (a platformon) közös kereső: város / online, óratípus, oktató, időpont – stúdiók és oktatók egy helyen.
4. **Előfizetés és próbaidő**:
   - csomagok: Flow (1 oktató), Pro (legfeljebb 3), Stúdió (legfeljebb 10), online órával vagy anélkül; legfeljebb
     10 helyszín; 10-nél több oktatóra vagy helyszínre egyéni ajánlatkérés (kérés a chatből, 2026-12-23); az árak
     Áron döntéséig javaslatok (`dontesek/4-ertekesites.md`, 2026-12-18);
   - havi vagy éves fizetés (az éves olcsóbb), kártyás előfizetés (Stripe Billing – Áron fiókja, Áron dönt);
   - **próbaidő**: alapból 3 nap + 10 perc élő óra; meghívókóddal (a PDF címzettjei, „tesztelők”) 10 nap + 30 perc;
     emlékeztető a vége előtt, lemondás egy kattintással; a próbaidő végén az első díj (havi vagy éves).
5. **Tesztelői oldal** (kérés a chatből: „legyen kiemelve, hogy ez kicsit VIP-bb és ők többet kapnak ingyen, legyen
   könnyen hozzáférhető a visszajelzés ezen az oldalon interaktívan”): a magyar HathaFlow-n `/teszteloknek/`
   - a meghívó: 10 nap + 30 perc, mi jár a tesztelőknek;
   - mit próbáljanak ki (lista, pipálható);
   - visszajelzés egy helyen: funkciónként „kell / jó lenne / nem kell”, „mi hiányzik?”, 0–10 „mennyire ajánlanád?”,
     a stúdió típusa és mérete, név és elérhetőség (nem kötelező); a visszajelzés a HathaFlow adminjába kerül, értesítés
     a telefonra;
   - **a bemutató PDF teljes tartalma ide kerül mobilbarát oldalként** (kérés a chatből: „ez az egész pdf majd kerülhet
     egy landingre a "VIP" tesztelő oldalra bemutatónak, hogy az alanyoknak csak egy linket kelljen küldeni amit
     telóról könnyedén meg tudnak nézni. De még azért átnézem, egy-két helyen majd magyarosítunk.”) – a végleges
     szöveg után;
   - a visszajelzés és a kérdések helyben, a Segítség gombbal (`TAMOGATAS.md`).
6. **Magyar számlázás** (számlázz.hu vagy Billingo) – Áron sürgős teendője, a PDF már ígéri.
7. **Jogi oldalak**: ÁSZF, adatkezelés a magyar előfizetéshez – Áron (jogász).

## Javaslat: a meglévő platform magyar példánya

Az angol működő modell (hlprv `hathaflow/`, `claude/peaceful-bohr-7c7vok`, 0.97.0) már tudja, amit a kérés felsorol:
órakereső szűrőkkel (jóga / tánc, stílus, hely, napszak, nyelv), tanárkereső, stúdiós arc (`/for-studios/`, csapattal
dolgozó stúdióknak), közös tanulói fiók, stúdió-pult, négy választható „hang” a stúdió oldalán (Sea / Ink / Olive /
Clay), események, tanfolyamok, videótár, értékelések, megosztás, import. A magyar HathaFlow ezért **ennek külön,
magyar példánya** legyen (saját hálózat, saját dev-cím), nem az angol tesztoldal átírása:
- magyar nyelv és forint, budapesti idő, magyar címek;
- jutalék helyett havi / éves előfizetés a három csomaggal, próbaidővel (3 nap + 10 perc; meghívókóddal 10 nap + 30 perc);
- tesztelői oldal visszajelzéssel;
- az angol tesztverzió érintetlen marad.

A platform kódja a hlprv-ben, a `claude/peaceful-bohr-7c7vok` ágon él; ebben a munkamenetben csak a
`claude/nifty-ramanujan-3zifiu` ágra írhatok, és Áron 2026-11-20-i döntése szerint „a HathaFlow semmit nem ír Olívia
repójába”. Kell tehát egy ág (vagy engedély a peaceful-bohr ágra) a magyar példánynak.

## Döntések Árontól

- Melyik ágon épüljön a magyar példány (lásd fent), és mehet-e a fenti javaslat.

- Az 1. pont (fejlesztői oldal) és a Stripe-fiók.
- A közös kereső: a meglévő angol platform (multisite, közös vendégfiók) magyar példánya legyen az alap, vagy első
  körben stúdiónként külön oldal kereső nélkül (gyorsabb), és a kereső később?
- Az árak véglegesítése.
