# HathaFlow – hol és hogyan segítünk (támogatás)

Kérés a chatből (2026-12-23): „ha szeretne, kaphat egy bemutatót és segítünk, de ez a tesztelés lényege, hogy ő
csinálja, mennyire könnyen tudja használni. Az átköltöztetéshez inkább csináljunk egy útmutatót, és ha kell, szintén
tudunk segíteni. Találj ki erre valami rendszert, hogy hol és hogyan történjen a support.” – és előtte: „ez a
koncepció így nem jó, hogy instán írogatja. Legyen ott helyben majd az oldalon interaktívan”.

**Az elv:** a stúdió maga állítja be. Mi akkor lépünk be, ha kéri, és minden kérdés oda kerül, ahol felmerült: a
rendszerbe, nem Instagramra, Messengerre vagy levélbe. Így látjuk, hol akad el, és ebből tanulunk.

## 1. Magától – útmutatók a rendszerben

| Mi | Hol | Állapot |
|---|---|---|
| Az első lépéseid (órarend, árak, bérletek, szabályok, Stúdió app) | Stúdió útmutató, a Hub „Több” fülén | megvan |
| Stúdió útmutató (minden képernyő, mit hol talál) | ugyanott | megvan |
| **Átállás Motibroból** – lépésről lépésre: a három lista letöltése, „Csak ellenőrzés”, beolvasás, a megmaradt bérletek, a vendégek első belépése | a Vendégek oldal beolvasása mellett és a Hub „Több” fülén | **készül** (a Motibro menüpontjait egy valódi fiókon ellenőrizni kell, mielőtt kimegy) |

## 2. Ott helyben – a Segítség gomb

Minden oldalon és a Stúdió appban (csak a stúdió embereinek, a vendégek nem látják; az élő teremben nincs):
- **mi ez:** kérdés / segítség kell, hiba, ötlet, tetszik;
- **mit tapasztalt**, a saját szavaival, **képernyőképpel** is (fájlból vagy Ctrl+V-vel);
- az **oldalt, a képernyőt és a böngészőt** a rendszer magától hozzáírja;
- **„Kérek egy rövid hívást”** pipa (telefonszámmal), ha írásban nem megy;
- alatta **„Az eddigiek”**: minden, amit küldött, az állapotával (Új → Megnéztük → Kész) és a **válaszunkkal**.

A HathaFlow-csapat e-mailt kap minden új kérdésről (a hálózat címére; a platform a telefonokra is kérhet értesítést),
és a **Stúdió → Segítség és visszajelzés** lapon válaszol. A válasz a gomb paneljén jelenik meg, és e-mailben, a
telefonra is megy.

Kód: `olivia-studio/includes/class-feedback.php`, `assets/feedback.js`, `assets/feedback.css`. Csak ott él, ahol be van
kapcsolva (`oys_feedback_on`: a magyar HathaFlow, vagy `OYS_FEEDBACK` a wp-config.php-ben) – Olívia oldalán nem.

## 3. Ha kell – hívás vagy bemutató

Csak kérésre: ha bepipálta a hívást, vagy ha a válaszból látszik, hogy írásban nem megy. Rövid online hívás
képernyőmegosztással; az időpontot a válaszban egyeztetjük. Az átállásnál ugyanígy: az útmutató az első, a közös
beolvasás a második.

## Ki és mikor válaszol – Áron dönti el

- Javaslat: munkanapokon egy napon belül válasz; a hibák előre.
- Javaslat: hetente egy összefoglaló a kérdésekből – amit többen kérdeznek, az útmutatóba vagy a felületbe kerül.
