# A tesztelők Segítség gombja – böngészős ellenőrzés

Kérés a chatből (2026-12-23): „Legyen ott helyben majd az oldalon interaktívan, ahova írogathatja az észrevételeit.”
Kód: `olivia-studio/includes/class-feedback.php`, `assets/feedback.js`, `assets/feedback.css`. Csak ott él, ahol be van
kapcsolva (`oys_feedback_on`: a magyar HathaFlow, vagy `OYS_FEEDBACK`) – Olívia oldalán nem.

```
# helyi tesztoldal, egy must-use bővítménnyel: add_filter( 'oys_feedback_on', '__return_true' );
BASE=http://127.0.0.1:8080 TESTER=user:pass GUEST=user:pass TEAM=user:pass OUT=<mappa> node feedback.js chromium
… PLAYWRIGHT_BROWSERS_PATH=<webkit> node feedback.js webkit      # iPhone 13
```

Mit néz (15 pont motoronként): a vendég nem látja; a tesztelő az oldalon és a Stúdió appban látja, a képernyőn belül,
44 px-es, az alsó sávokat nem takarja; a panel a képernyőn belül nyílik, a bezárás elérhető, nincs oldalra görgetés,
a szövegmező kapja a fókuszt; képernyőkép-előnézet; a hívásnál a telefonszám mező; elküldve „Köszönjük, megkaptuk!”
és a lista elején; Esc bezárja; nincs JS-hiba; a csapat a Stúdió → Segítség és visszajelzés lapon látja (szöveg,
hívás, képernyőkép), válaszol; a tesztelő a panelen látja a választ és a „Kész” állapotot.
Utolsó futás (2026-12-23): Chromium 15/15, WebKit 15/15.
