# LOVE-reel: a videó vége (CTA az egyéni online jógára) – 2026-12-17

**Végleges, 2. kör (Áron, 2026-12-17): a 3. vázlat** – „SZERESS” balról, „BELE.” jobbról becsúszik Olívia felemelt
keze mögé (Anton), jobbra „A fordított ászanákba, a gyakorlásba, a jógába.”, lent: „Egyéni jóga / Itt több figyelem jut
rád, mint csoportban. / oliviajoga.online” (Inter Tight). A kép kicsit sötétebbre, melegebbre hangolva (fehér betű a
világos falon). Forrás: `final3.html`, `f3render.js`, `kivagas.py` (Olívia kivágása a „kéz mögé” hatáshoz: rembg
BiRefNet + élkezelés); a felirat úgy áll, hogy a kar az E függőleges szára előtt menjen fel (a vízszintes szár ne vágja
ketté az ujjakat).

**Korábbi (1. kör):** „Szeress bele. / A fordított ászanákba, a gyakorlásba, a jógába. / Egyéni online jóga –
több figyelem, mint egy csoportban. · oliviajoga.online” – a szöveg a képen, fehér betűkkel, „mintha telóval dobtam
volna össze” (Instagram-stílusú kiemelősávok). Forrás: `phone.html` (Inter), `kep.py` (Olívia képe álló, teljes
képernyős fotóvá: a fal felfelé, a padló lefelé kiterjesztve), `prender.js`; ugyanígy fűzve a videóhoz (0–687. kocka +
207 kocka, a hang bitre azonos). A korábbi három változat (lent) és két letisztult, külön szöveges próba nem kell.


Olívia LOVE-videója (1080×1920, 30 fps, 29,8 mp) 22,93 mp-től (688. kocka) fekete, alatta szól a zene. Ide három változat
készült, Olívia választ (Áron: „Csináld meg mind a 3 ötletet, és Olivia dönt majd”):

1. **Fejjel lefelé** – „Nem kell fejen állnod…” fejjel lefelé, ütemre megfordul → „…ahhoz, hogy elkezdd.”
2. **Kérdés, válasz** – „Fejjel lefelé? Ijesztő.” → „Kettesben már nem az. ♥”
3. **A szív** – az O betű szíve kinő a képre → „Ezt is meg lehet tanulni. Veled.”

Mindegyik vége: Olívia képe az élő online óráról (harcos póz), „EGYÉNI ONLINE JÓGA”, oliviajoga.online.

Készítés: `tail.html` (Titan One + Cabin; a Lilita One-ból hiányzik az ő/ű), `render.js` kockánként (Playwright, a zene
ütemére: ~85 BPM, ütemek a fekete rész elejétől .09 .80 1.51 2.22 2.93 3.63 mp), majd ffmpeg: az eredeti 0–687. kocka +
a 207 vágóképkocka, a hang átmásolva (bitre azonos). Kell mellé: `last.png` (az eredeti 687. kockája), `class-crop.png`
(Olívia képe a lejátszósáv nélkül: 151,0–1149,690), `blur` nem kell (CSS). A Reels gombjai alá nem kerül szöveg.
A videók és a képek nincsenek a repóban (méret, Olívia anyagai).
