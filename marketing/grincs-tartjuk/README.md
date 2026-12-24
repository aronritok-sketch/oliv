# „Amikor az oktató azt mondja: pár légzés erejéig még tartjuk.” – mém-poszt (2026-12-24)

Kérés a chatből: „Olívia post stílusában szerkeszd meg ezt a fotót azzal a felirattal … A telefon kijelzőjén lévő grincs
képnek adj hátteret, ne ez a kockás legyen.”

- **Stílus:** a 3. (lapozós fotós poszt, `../STILUS.md`): teljes fotó, vastag lekerekített betű (Poppins ExtraBold),
  fehér fő mondat, arany (`#FFDF22`) dőlt idézet, kézzel rajzolt hullámos nyíl a telefonra. IG-poszt, 1080×1350.
- **A kijelző:** a kockás (átlátszóságot jelző) háttér helyén meleg arany színátmenet halvány hópelyhekkel. A kijelző
  saját fényessége (csillanás, szélek) megmarad, a Grincs és a sapka szőrmeszegélye érintetlen.
  - `maszk.py`: a kockás háttér színkulcsa (a piros csatornán válik el a szőrmeszegélytől), a bezárt részek (szem) és
    az apró pöttyök javítása → `bgmask.npy`;
  - `kijelzo.py`: a szőrmeszegély kézzel védett sávja (a tetején a háttérhez ér, ugyanolyan színű), az új háttér, a
    kijelző pereme → `edited.png`;
  - `hatter.py`: 4:5-ös kivágás (törzs, kinyújtott kar, telefon), a felirat mögött enyhe árnyék → `post-bg.png`;
  - `post.html` + `render.js`: a felirat és a nyíl, Playwright-képernyőkép → `post.png`.
    A nyíl (2. kör, „a nyíl kicsit béna”, majd „jöhet az egyszerűbb”): egy sima, kézzel rajzolt ív; a feje a vonal saját irányát követi (a
    `post.html` szkriptje számolja ki a végéből), két kicsit eltérő hosszú szárral.
- **Nem jó, tanulság:** a fal felfelé nyújtása (`../love-vege/kep.py` módszere) itt nem megy: a felemelt láb kilóg a
  kép tetején, a kiterjesztésben elmosott folt lesz belőle. Ilyenkor kivágás kell.
- A fotó és a kész kép nincs a repóban (Olívia anyaga).
