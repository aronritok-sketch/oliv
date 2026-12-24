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
  - **3. kör** („kicsit felnagyítod a grincs fejet és a nyaka a képernyő aljáról induljon”, majd: „az iránya jó volt a
    képnek, a lényeg hogy legyen olyan, mintha a háttérben lévő ember feje lenne”): a Grincs marad oldalt fordítva – ő
    a telefon mögötti ember feje, a kijelző dőlése a test vonalát követi. `rect.py` kiegyenesíti a kijelzőt (a négy
    sarok: 1232,575 · 1541,629 · 1511,819 · 1198,764), `screen2.py` kivágja a Grincset (a legnagyobb összefüggő darab, a
    kijelző lekerekített sarkai nélkül), 1,15×-re nagyítja, a nyakát a kijelző bal szélén vezeti be (ott fut a váll és a
    test a telefon mögé; a fej közepe a kiegyenesített kijelző 158. sorában), arany háttérre teszi, és a kijelző
    perspektívájával visszailleszti. Tanulság: a háttér fényességét ott, ahol közel nincs háttérminta, a tágabb
    környezetből kell venni (különben sötét folt marad); egy mém képét ne fordítsuk el – az irány a poén része.
  - `hatter.py`: 4:5-ös kivágás (törzs, kinyújtott kar, telefon), a felirat mögött enyhe árnyék → `post-bg.png`;
  - `post.html` + `render.js`: a felirat és a nyíl, Playwright-képernyőkép → `post.png`.
    A nyíl (2. kör, „a nyíl kicsit béna”, majd „jöhet az egyszerűbb”): egy sima, kézzel rajzolt ív; a feje a vonal saját irányát követi (a
    `post.html` szkriptje számolja ki a végéből), két kicsit eltérő hosszú szárral.
- **Nem jó, tanulság:** a fal felfelé nyújtása (`../love-vege/kep.py` módszere) itt nem megy: a felemelt láb kilóg a
  kép tetején, a kiterjesztésben elmosott folt lesz belőle. Ilyenkor kivágás kell.
- A fotó és a kész kép nincs a repóban (Olívia anyaga).
