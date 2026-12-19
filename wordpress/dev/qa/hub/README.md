# A Stúdió hub ablakai és felvételei – böngészős próbák

Áron, 2026-12-18:
- „nem tudok felgörgetni és ki x-elni, ha legörgettem”;
- „a stúdió hubba tedd bele a felvételeket is, hogy könnyen el lehessen érni”.

A próbák a helyi bemutató oldalon futnak (8095-ös port; `dev/sales/seed.php` adataival, belépés: olivia). Élő oldalra
soha.

| Fájl | Mit néz |
|---|---|
| `sheets.js` | az óra névsora és az új üzenet ablaka |
| `card.js` | a vendégkártya a beszélgetés mellett |
| `recordings.js` | a felvételek |
| `calendar-dialog.js` | a naptár kis ablaka |
| `phone-bar.js` | a telefon alsó sávja |
| `newsletter-editor.js` | a hírlevél szerkesztője: eszköztár, élő előnézet, kép, mentés |

A `sheets.js` minden méretben nézi:
- lefelé görgetve az X látszik és kattintható;
- a háttér nem mozdul;
- a sötét részen görgetve a lista megy vissza;
- az X bezár.

A `card.js` nézi, hogy a kártya végére görgetve is látszik az X.

A `recordings.js` nézi:
- a „Felvételek” fül gépen és telefonon is (Áron: „a felvételek telefonon is látszon”), és a „Több” csempe;
- a lista és a lejátszó;
- a „Mentés a gépemre” és a cím, ami a videót adja;
- a „Ma” oldal blokkját;
- az óra ablakának gombját;
- a bezárást Esc-re.

A `calendar-dialog.js` nézi, hogy kis ablakban is belefér a cím és a gombok, és hogy a „Megtartom” semmit nem mond le.

```
node sheets.js chromium <képek> ; PLAYWRIGHT_BROWSERS_PATH=<webkit> node sheets.js webkit <képek>
node card.js chromium <képek>
node recordings.js chromium <képek>
node calendar-dialog.js chromium oys-calendar <képek>
```

A `phone-bar.js` nézi, hogy a hat fül felirata 320, 375, 393 és 430 px szélességen is egészben látszik (WebKit).

A `newsletter-editor.js` nézi, hogy az eszköztár megírja a formát (alcím, lista, idézet, vonal, félkövér), az élő előnézet
kövesse (cím, alcím, lista, kép, idézet; 2026-12-19 óta „Hírlevél · hónap” sor nélkül), megjelenjen a „Még nincs mentve”, és a mentés piszkozatot ad
(gépen és telefonon). 2026-12-19 óta az időzítőt is: a mentés gombok alatt van, nap nélkül a napra kérdez, időzít,
a sima mentés megtartja az időzítést, és az időzítés törölhető (a próba végén a piszkozatot is törli).
