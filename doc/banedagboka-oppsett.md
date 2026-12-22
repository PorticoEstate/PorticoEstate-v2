# Banedagboka: kamper i innbyggerkalenderen – oppsett

Aktiv kommune kan vise kamper fra Banedagboka i kalenderen til en ressurs (en hall eller en bane). Kampene hentes av Next.js-serveren (`nextjs`-containeren), aldri av nettleseren, og holdes bare i minnet. De vises som «Kamp (Banedagboka)», bare til lesing, og hindrer ikke søknader eller bookinger.

Veiledningen har fem deler: innstillingene (1), serveren (2, teknisk drift), Aktiv kommune (3, kommunens bookingansvarlige), utrulling (4) og feilsøking (5).

## 1. Innstillingene

Dette er miljøvariabler for `nextjs`-containeren **mens den kjører**. De leses ikke ved bygging: legg dem aldri inn som build-args, for da havner de i image-et. I `docker-compose.yml` i repoet står de i blokka `x-common-variables`, med verdien skrevet rett inn eller hentet fra `.env` i rotmappa (se 2.2). Hemmeligheten skrives aldri rett inn: `docker-compose.yml` ligger i git. Bruker instansen en egen compose-fil eller en annen orkestrering, gjelder de samme navnene: sett dem i miljøet til Next-containeren.

Tom verdi betyr standardverdien.

| Variabel | Standard | Betydning |
|---|---|---|
| `BANEDAGBOKA_SOURCE` | ingen: ingenting hentes | Kilden. Bare `nif` (NIFs offisielle API, krever klienthemmeligheten) henter kamper. Uten verdi er det ingen kilde: ingenting hentes, og ruta svarer `disabled` som med `EXTERNAL_MATCHES_DISABLED=1`. `handball` (handball.no) er slått av i koden (se 1.1): den henter ingenting og gir en advarsel i loggen, som alle andre verdier. |
| `EXTERNAL_MATCHES_DISABLED` | av | `1` slår av all henting. Bare `1` virker; `true` eller `ja` gjør ingenting. |
| `NIF_CLIENT_SECRET` | – | Klienthemmelighet fra NIF. Kreves for `nif`. Hemmelig. |
| `NIF_SCOPE` | `data_venuematch_read` | Tilgangen tokenet ber om. La stå tom. |
| `NIF_DATA_BASE_URL` | `https://data.nif.no` | NIFs datavert. Bare `https://data.nif.no` (produksjon) eller `https://datadst.nif.no` (NIFs testmiljø, krever en egen testklient) godtas. |
| `NIF_VENUE_MATCHES_PATH` | `/api/v1/venues/ScheduledMatches` | API-stien. Bare denne eller `/api/v1/venues/shceduledmatches/ByVenue` godtas. La stå tom. |
| `NIF_CACHE_TTL_S` | `900` | Sekunder et svar fra NIF gjenbrukes, fra 300 til 21600. NIF begrenser antall kall per år; høyere verdi gir færre kall. Svarer ikke NIF etter dette, vises siste gode svar til det er 1 time gammelt; med en verdi på 3600 eller mer gjenbrukes svaret i hele tiden, og så vises det ikke lenger (se 2.5). |

Klient-ID-en som NIF har utstedt til Aktiv kommune, `AktivKommune`, er bygd inn i koden og er ingen innstilling. NIF skiller mellom store og små bokstaver i den. Står `NIF_CLIENT_ID` fortsatt i miljøet fra et tidligere oppsett, leses den ikke: loggen får én linje om det (2.5), og variabelen kan fjernes.

`EXTERNAL_MATCHES_TEST_UPSTREAM_ORIGIN` skal **aldri** settes på en server. Den er en innretning for utviklernes tester; et produksjonsbygg ignorerer den, men den hører ikke hjemme der, og `docker-compose.yml` sender den ikke inn.

Next-serveren leser innstillingene fra sitt eget miljø, og det settes når containeren lages. En endring krever derfor at containeren lages på nytt (se 2.3).

### 1.1 Kilden handball.no er slått av med vilje

Koden har også en klient for det åpne endepunktet til Banedagboka på handball.no (`banedagboka.ts`), men ingen innstilling når den. Endepunktet er ikke dekket av noen dataavtale: avtalen om kampdataene er med NIF. Før var handball.no standardkilden, så en instans som ikke satte noe, hentet derfra. Nå gir `BANEDAGBOKA_SOURCE=handball` ingen kilde: ingenting hentes, ruta svarer `disabled`, og loggen får én advarsel om at kilden er slått av med vilje. Det finnes med vilje ingen verdi eller bryter som slår den på igjen: det krever en kodeendring og gjennomgang av den.

**Slå den på igjen bare med en avtale eller tillatelse som dekker handball.no.** Da må en utvikler, i `src/modules/bookingfrontend/client/src/service/external-matches/`:

1. `external-matches-source.ts`, funksjonen `selectBanedagbokaSource()`: legge `'handball'` til typen `BanedagbokaSource` og returnere den for verdien `handball`, aldri for en tom verdi.
2. `route-upstream.ts`, funksjonen `selectUpstream()`: gi kilden klienten sin igjen, foran `nif`-grenen, med `createBanedagbokaClient` og `resolveUpstreamOrigin` importert fra `./banedagboka`. Koden står i kommentaren øverst i `external-matches-source.ts`.
3. Fjerne `handball`-linja i `noSourceLogLine()` og oppdatere testene (`external-matches-source.test.mjs`) og denne veiledningen (1, 2.5 og 5).

Testene til handball.no-klienten (`banedagboka.test.mjs`) kjører fortsatt: de laster modulen direkte.

## 2. Serveren (teknisk drift)

### 2.1 Skaff NIF-klienten

Klienthemmeligheten utstedes av NIF (Norges idrettsforbund). Spør den som forvalter NIF-avtalen for Aktiv kommune om den. Klient-ID-en er bygd inn i koden (1). Send aldri hemmeligheten i e-post, chat eller saker. `nif` er den eneste kilden, så uten klienten vises ingen kamper.

### 2.2 Sett verdiene: i `x-common-variables`, i `.env` eller i en override-fil

De sju navnene står i blokka `x-common-variables` øverst i `docker-compose.yml`, hver som `NAVN: ${NAVN:-}`. `docker-compose.yml` ligger i git.

**Skriv aldri en ekte hemmelighet inn i en compose-fil som ligger i git.** I `docker-compose.yml` står `NIF_CLIENT_SECRET` alltid som `${NIF_CLIENT_SECRET:-}`. Verdien legges i `.env` i rotmappa (B) eller i instansens egen override-fil (C). Ingen av dem ligger i git.

**A. Rett inn i `x-common-variables` (ikke hemmeligheten).** For de seks andre navnene kan du bytte ut `${NAVN:-}` med verdien. La `NIF_CLIENT_SECRET` stå som den er:

```
x-common-variables: &common-variables
    ...
    BANEDAGBOKA_SOURCE: nif
    NIF_CLIENT_SECRET: ${NIF_CLIENT_SECRET:-}
```

- Skriv hvert `$` i en verdi her som `$$`. Docker Compose leser `$` som starten på en variabel også i compose-fila, og anførselstegn hjelper ikke der: både `ab$cd` og `'ab$cd'` blir `ab`.
- En verdi skrevet inn her gjelder; `.env` brukes da ikke for det navnet.

**B. I `.env` i rotmappa.** Rotmappa er mappa med `docker-compose.yml`. Git ignorerer `.env`. Alle navnene står i `.env.example`. Blokka henter verdien derfra så lenge den har `${NAVN:-}`. Her hører hemmeligheten hjemme:

```
BANEDAGBOKA_SOURCE=nif
NIF_CLIENT_SECRET=<hemmelighet>
```

- Skriv hemmeligheten uten anførselstegn. Inneholder den tegnet `$`, må den stå i enkle anførselstegn (`'...'`). Ellers leser Docker Compose `$` som starten på en variabel og kutter hemmeligheten.
- Skriv **ikke** `$` som `$$` her. Regelen om `$$` gjelder bare i compose-filer. I `.env` blir `'ab$$cd'` stående med to `$`.

**C. I instansens egen override-fil.** Docker Compose leser `docker-compose.override.yml` i rotmappa automatisk når kommandoen kjøres uten `-f`. Git ignorerer den fila. Sett hemmeligheten under `nextjs`-tjenesten der:

```
services:
    nextjs:
        environment:
            NIF_CLIENT_SECRET: '<hemmelighet>'
```

- Fila er en compose-fil: skriv hvert `$` som `$$`, som i A.
- Sett den under `nextjs`, ikke i en egen `x-common-variables`-blokk i override-fila. Tjenestene i `docker-compose.yml` bruker bare blokka i sin egen fil, så en blokk i override-fila når ingen tjeneste.
- Kjøres kommandoene med `-f`, må override-fila også gis med `-f`, for eksempel `docker compose -f docker-compose.yml -f docker-compose.override.yml up -d nextjs`. Ellers leses den ikke, og hemmeligheten er tom.

For alle måtene:

- **Aldri** i `src/modules/bookingfrontend/client/.env`: den fila ligger i git.
- Ikke sett de samme navnene under `nextjs`-tjenesten i `docker-compose.yml` i tillegg. En verdi der overstyrer blokka, også en tom `${NAVN:-}`.
- Blokka brukes av `slim` (PHP), `websocket` og `nextjs`. En verdi satt etter A eller B havner derfor i miljøet til alle tre, også hemmeligheten. En hemmelighet satt etter C havner bare i miljøet til `nextjs`. Bare Next-serveren leser verdiene.
- Admin-sida «php konfigurasjon» (phpinfo, `menuaction=admin.uiconfig.phpinfo`) viser miljøet til `slim` med verdiene. Står hemmeligheten i det miljøet, kan alle som kan åpne sida, lese den der, så sant phpinfo ikke er slått av i PHP på serveren. At sida viser miljøet til `slim` med verdier, er sett i et utviklingsmiljø. Det er ikke kontrollert på test- og produksjonsserverne.

### 2.3 Last inn verdiene

```
docker compose up -d nextjs
```

Det lager Next-containeren på nytt, og det er den som bruker verdiene. `slim` og `websocket` får dem først neste gang de lages på nytt, for eksempel ved `docker compose up -d` (alle tjenestene). `docker restart` og `docker compose restart` leser **ikke** nye verdier: miljøet settes når containeren lages, og `up -d` lager den på nytt når innstillingene er endret. Kontroll (vis aldri hemmeligheten på denne måten):

```
docker compose exec -T nextjs printenv BANEDAGBOKA_SOURCE      # nif
```

### 2.4 Av og på

Slå av: sett `EXTERNAL_MATCHES_DISABLED=1` i `x-common-variables` eller i `.env` (2.2) og kjør `docker compose up -d nextjs`. Kalenderen viser da verken kamper eller boksen «Bane (Banedagboka)» (3.1). Slå på igjen: fjern linja eller la den stå tom, og kjør `up -d` på nytt.

Én enkelt ressurs slås av i Aktiv kommune (del 3).

### 2.5 Kontroller at det virker

**Svaret fra ruta.** Bruk et bygg med minst én koblet ressurs (del 3) og en dato i en uke det er kamper:

```
curl -sg "https://<vert>/bookingfrontend/client/api/external-matches?building_id=<bygg-ID>&weeks[]=<ÅÅÅÅ-MM-DD>"
```

| `status` | Betyr |
|---|---|
| `ok` | Kilden svarte. Merk: et bygg uten bane-ID på bygget eller ressursene svarer også `ok`, med tomme uker. |
| `stale` | Kilden svarer ikke nå; siste gode svar vises. Det holdes i høyst 1 time etter at det ble hentet, eller i `NIF_CACHE_TTL_S` når den er lengre; deretter er svaret `unavailable`. |
| `partial` | Noen uker mangler svar. |
| `unavailable` | Ingen svar fra kilden, bygget finnes ikke eller kunne ikke leses, eller `nif` er ikke satt opp riktig (se loggen). |
| `disabled` | `EXTERNAL_MATCHES_DISABLED=1` er satt, eller det er ingen kilde: `BANEDAGBOKA_SOURCE` er ikke `nif` (tom, `handball` eller en annen verdi). Ingenting hentes. |

`weeks` har kampene som vises på en ressurs, med ressursene i `resource_ids`. Har bygget egen bane-ID (3.1), og er det kamper på baner som ikke er koblet til noen ressurs, står de i et eget felt, `lane`, med de samme ukene som nøkler og tom `resource_ids`. Feltet er bare med når det er slike kamper.

**Banene til et bygg.** Banene med kommende kamper på bane-ID-en som er lagret på bygget:

```
curl -s "https://<vert>/bookingfrontend/client/api/external-matches/courts?building_id=<bygg-ID>"
```

- `ok` med banenavnene, `unlinked` når bygget ikke har bane-ID, `unavailable` når kilden ikke har noe svar å vise, og `disabled` som over.
- Bane-ID-en leses fra bygget. Den kan ikke sendes med i adressen.
- Kallet deler mellomlager med kalenderen: ruta spør NIF bare når kalenderen ville gjort det for samme anlegg.
- Med `?resource_id=<ressurs-ID>` i stedet svarer ruta med banene kalenderen allerede har hentet for ressursens bane-ID, og spør aldri NIF. Begge parameterne samtidig gir feil (400).

**Loggen viser kilden, aldri hemmeligheten.**

```
docker compose logs nextjs | grep '\[external-matches\]' | tail
```

- `nif`: `[external-matches] nif token result=ok expires_in_s=3600` og `[external-matches] nif venue=<ID> result=ok upcoming=<antall> …`
- Feil oppsett: `[external-matches] BANEDAGBOKA_SOURCE=nif cannot run: NIF_CLIENT_SECRET is missing or not usable; nothing is fetched`. Linja nevner variabelen, aldri verdien.
- Ingen kilde (svaret er `disabled`), én linje per oppstart, ved første kall til ruta. Ingen av dem gjentar verdien:
  - tom: `[external-matches] BANEDAGBOKA_SOURCE is not set: no source, nothing is fetched (nif is the only source)`
  - `handball`: `[external-matches] BANEDAGBOKA_SOURCE=handball is turned off on purpose (handball.no is not covered by a data agreement): nothing is fetched; …` (se 1.1)
  - en annen verdi: `[external-matches] BANEDAGBOKA_SOURCE is not nif, the only source: nothing is fetched`
- `NIF_CLIENT_ID` står fortsatt i miljøet: `[external-matches] NIF_CLIENT_ID is no longer read; the client id is built in`, én linje per oppstart, ved første kall til ruta, uansett kilde. Verdien brukes ikke, og linja gjentar den ikke. Fjern variabelen (1).

En linje fra `nif` skrives bare når kilden faktisk kalles: ved første visning etter oppstart, deretter høyst én gang per anlegg hvert 15. minutt (eller etter `NIF_CACHE_TTL_S`). Det gjelder kall som lykkes.

Feiler et kall, skrives en linje med `result=error`, og anlegget får en pause før kilden spørres igjen: 30 sekunder etter første feil, deretter dobbelt så lang pause for hver ny feil på rad (60, 120, 240 …), opp til 15 minutter (eller `NIF_CACHE_TTL_S`). Pausen står i linja som `cooldown_s=<sekunder>`. Hentingen av tilgangsnøkkelen (token) får egne feillinjer: `[external-matches] nif token result=error …`.

**Antall kall.** NIF begrenser antall kall per år. Hvert anlegg (bane-ID) spørres høyst én gang per `NIF_CACHE_TTL_S` så lenge NIF svarer, uansett hvor mange ressurser og bygg som har den, men hver Next-prosess har sitt eget mellomlager. Ved jevn bruk hele døgnet er det høyst

> antall ulike bane-ID-er × 31 536 000 / `NIF_CACHE_TTL_S` × antall Next-prosesser

kall i året, det vil si 35 040 per bane-ID og prosess med standardverdien 900 og 8 760 med 3600. Tell bane-ID-ene før kilden slås på, og sett `NIF_CACHE_TTL_S` høyere hvis tallet blir over grensen i avtalen med NIF:

```
SELECT count(*) FROM (
  SELECT banedagbok_venue_unit_id FROM bb_resource WHERE banedagbok_venue_unit_id IS NOT NULL
  UNION SELECT banedagbok_venue_unit_id FROM bb_building WHERE banedagbok_venue_unit_id IS NOT NULL) v;
```

**Lekkasjesjekk.** Hemmeligheten skal ikke stå i loggen. Skriv den aldri på kommandolinja, der havner den i shell-historikken og i `ps`. Les den heller fra containeren til en midlertidig fil:

```
f=$(mktemp)
docker compose exec -T nextjs printenv NIF_CLIENT_SECRET > "$f"
wc -c < "$f"                                               # må være større enn 1
docker compose exec -T nextjs printenv | grep -c -F -f "$f"  # minst 1: kontroll av at søket virker
docker compose logs nextjs 2>&1 | grep -c -F -f "$f"         # skal være 0
rm "$f"
```

Er `wc -c` 0 eller 1, er hemmeligheten ikke satt, og tellingen etterpå betyr ingenting: en tom mønsterfil gir 0 treff med én `grep` og treff på alle linjer med en annen.

## 3. I Aktiv kommune (kommunens bookingansvarlige)

1. **Finn bane-ID-en.** Lenken til anlegget i Banedagboka på handball.no inneholder `venueUnitId=<tall>`. Tallet er bane-ID-en.
2. **Koble ressursen.** Ressurser → velg ressursen → **Rediger** → feltet **«Banedagbok bane-ID (venueUnitId)»**: skriv tallet og lagre.
3. **Velg bane (valgfritt).** Har anlegget flere baner og ressursen er bare én av dem, skriv banens navn i **«Banedagbok banenavn (valgfritt)»**. Skriv hele navnet slik Banedagboka viser det, også en eventuell del etter « - ». Store og små bokstaver og mellomrom foran og bak spiller ingen rolle. Tomt felt viser kampene på alle baner.
   - Under feltet står banene Banedagboka har vist for anlegget nylig. Lista fylles først når noen har åpnet kalenderen til bygget. Den tømmes når `nextjs` startes på nytt, og når siste svar for anlegget er eldre enn 1 time (eller `NIF_CACHE_TTL_S` når den er lengre).
4. **Slå av for én ressurs.** Tøm feltet «Banedagbok bane-ID». Da vises ingen kamper for ressursen.

Bane-ID og banenavn vises også på ressursens visningsside.

### 3.1 Bane-ID på bygget

Bygg → velg bygget → **Rediger** → feltet **«Banedagbok bane-ID (venueUnitId)»**. Det gjelder ressursene i bygget som ikke har egen bane-ID; en ressurs med egen bane-ID bruker alltid sin egen. Tomt felt betyr at bygget ikke er koblet.

- **Gyldig verdi:** et positivt heltall uten fortegn og uten innledende null, høyst 2147483647. `033848`, `+33848`, `3.5`, `0` og `abc` avvises med en feilmelding, og bygget lagres ikke.
- **Banene i bygget** kobles til ressurser i en egen tabell, `bb_building_banedagbok_court`: én rad per bane og ressurs. Hver rad husker hvilken bane-ID den ble laget for, og gjelder bare så lenge bygget har den bane-ID-en. Endres bane-ID-en på bygget (i skjemaet, ved import eller i databasen), slutter de gamle koblingene å gjelde med en gang, uten at noe slettes; settes den gamle bane-ID-en tilbake, gjelder de igjen, med mindre de er slettet i skjemaet (se under). En kobling til en ressurs som har fått egen bane-ID, eller som ikke lenger hører til bygget, gjelder heller ikke.
- **Innbyggersidene** bruker bare koblingene som gjelder (`banedagbok_court_links` i `GET /bookingfrontend/buildings/{id}`).

**Slik kobles banene:**

1. Skriv bane-ID-en på bygget og **lagre**. Banene hentes for den lagrede bane-ID-en, ikke for en som bare er skrevet inn.
2. Åpne **Rediger** igjen. Under bane-ID-en står tabellen **«Banedagboka»** med én rad per bane som har kommende kamper, og banene som alt er koblet.
3. Velg én eller flere ressurser for hver bane og lagre. En bane uten ressurs er «Ikke koblet».

- Ressurser med egen bane-ID kan ikke velges. Har en koblet ressurs fått egen bane-ID etterpå, står det ved banen, og koblingen fjernes neste gang bygget lagres.
- Koblinger laget for en tidligere bane-ID står under tabellen, også når bygget ikke har bane-ID nå. De brukes ikke. Kryss av for dem som skal slettes, og lagre. Ingenting slettes av seg selv.
- En kobling som er krysset av for sletting, kan ikke gjelde bane-ID-en bygget har, eller den det får med samme lagring. Da lagres ingenting, og kryssene beholdes. Det samme skjer når noen andre har slettet koblingen i mellomtiden.
- «Banene kunne ikke hentes nå»: ruta svarte ikke, eller svarte `unavailable`, `disabled` eller `unlinked` (2.5). De lagrede koblingene vises og kan endres som vanlig.
- Er en av koblingene ugyldig, lagres ingenting av bygget. Feilen står ved tabellen, og valgene i skjemaet beholdes.
- En bruker som ikke kan endre bane-ID-en på bygget, ser koblingene som tekst.

**Hvor en kamp vises.** En ressurs med egen bane-ID bruker bare sin egen, også når bygget har kobling til den. For byggets bane-ID gjelder:

| Banen kampen spilles på | Vises |
|---|---|
| Koblet til en eller flere ressurser uten egen bane-ID | på dem |
| Koblet både til synlige og til skjulte eller inaktive ressurser | bare på de synlige |
| Koblet bare til skjulte eller inaktive ressurser | ingen steder |
| Ikke koblet, eller koblet bare til ressurser med egen bane-ID | i kalenderen som «Bane (Banedagboka)» (feltet `lane`, 2.5), ikke på noen ressurs |
| Ikke koblet, men en ressurs med samme bane-ID som bygget viser banen | på ressursen |

**«Bane (Banedagboka)» i kalenderen.** Kampene på baner uten kobling har en egen avkrysningsboks under ressursene, med teksten «Kamper fra Banedagboka». ⓘ-knappen ved siden av åpner en lengre forklaring. Boksen vises alltid når bygget har egen bane-ID, også i uker uten slike kamper. Er alle banene koblet til ressurser, har den ingenting å vise: kampene står på ressursene. Boksen vises ikke når bare ressurser har bane-ID, og ikke når ruta svarer `disabled` (2.5). Den virker som boksen til en ressurs:

- Er ingenting krysset av, vises alt, også disse kampene.
- Er noen ressurser krysset av, vises disse kampene bare når «Bane (Banedagboka)» også er krysset av. Er bare den krysset av, vises alt, som når ingenting er krysset av.
- «Velg alle» gjelder bare ressursene.

Boksen er ikke en ressurs: den endrer ikke hvilke ressurser en søknad gjelder, ledig tid eller hvilke tider som kan velges. Er en slik kamp utenom tidene som kan velges, vises timene som kommer med for kampens skyld, som stengt. Verktøytipset til kampen viser banen. Boksen finnes ikke i kalenderen til en organisasjon.

Kamper på en ressurs sin egen bane-ID som ressursens banenavn siler bort, vises ingen steder, med mindre det er samme bane-ID som bygget sin.

**Bare baner med kommende kamper er kjent.** NIF-ruta gir kamper, ikke et baneregister. En bane uten kommende kamper kommer derfor ikke med i banelista, men en lagret kobling til den gjelder fortsatt.

### 3.2 Import av bygg (Eiendom → Import, tabellen `bb_building`)

Importen skriver rett til `bb_building`, utenom byggskjemaet. For kolonnen `banedagbok_venue_unit_id` gjelder:

- **Kolonnen er ikke med i fila:** verdien i databasen endres ikke.
- **Tom celle eller `#N/A`:** lagres som tom (NULL), det vil si ikke koblet.
- **Ugyldig verdi** (samme regel som i skjemaet: `0`, `-1`, `033848`, `+33848`, `3.5`, `abc`, over 2147483647): **hele fila avvises**, ingen rader endres, og feilmeldingen nevner verdien.
- **Koblingene til banene** endres ikke av importen. Endrer importen bane-ID-en, slutter koblingene som ble laget for den gamle bane-ID-en å gjelde (3.1).
- **Mellomlageret:** importen sier ikke fra til innbyggersidene. En endret bane-ID kan derfor vises med den gamle verdien i opptil 1 time, eller til bygget lagres i skjemaet.

Eiendom sitt verktøy for å kopiere databasen til et annet domene (`property.uimigrate`) kopierer kolonnen som den er lagret: en tom verdi forblir tom.

## 4. Utrulling (rekkefølge)

1. **Databasen først**, før eller sammen med den nye koden:
   ```
   docker compose exec slim php migrate.php status --module=booking
   docker compose exec slim php migrate.php run --module=booking
   ```
   Migreringene legger til kolonnene `bb_resource.banedagbok_venue_unit_id`, `bb_resource.banedagbok_court_name` og `bb_building.banedagbok_venue_unit_id`, og tabellen `bb_building_banedagbok_court`. Koden leser dem hver gang en ressurs eller et bygg hentes, så uten migreringene feiler alle oppslag av ressurser og bygg, også byggsidene i innbyggerportalen. Merk: `run` kjører **alle** ventende booking-migreringer, ikke bare disse. Se `status` først.
2. **Ny kode:** PHP-koden og et nytt `nextjs`-image.
3. **Språkene:** logg inn i Setup (`https://<vert>/setup`), velg «Manage Languages» og installer en, no og nn på nytt. Ellers vises feltnavnene som rå nøkler, for eksempel `banedagbok_venue_unit_id`.
4. **Innstillingene:** `x-common-variables`, `.env` eller override-fila, hemmeligheten bare i `.env` eller override-fila, og `docker compose up -d nextjs` (del 2). Uten `BANEDAGBOKA_SOURCE=nif` hentes ingenting: en instans som før brukte standardkilden handball.no, viser ingen kamper før `nif` er satt opp (1.1).

## 5. Feilsøking: ingen kamper vises

- **Avslått, eller ingen kilde?** Svaret er `disabled`. Er `EXTERNAL_MATCHES_DISABLED=1` satt, fjern den. Ellers er `BANEDAGBOKA_SOURCE` ikke `nif`: sett den til `nif`, med NIF-klienten (2.1). Står den på `handball`, er det kilden som er slått av med vilje (1.1). Loggen sier hvilken (2.5). Kjør `up -d` etterpå.
- **Riktig bane-ID?** Sammenlign tallet med `venueUnitId=` i Banedagbok-lenken.
- **Banenavnet?** Et banenavn med `(`, `)`, `;`, `=` eller `--` ble tidligere lagret feil på ressursen og traff ingen kamper, selv om det så riktig ut i skjemaet. Åpne ressursen, velg **Rediger** og lagre på nytt, så er det rettet. Prøv ellers med tomt banenavn. Treffer navnet ingen kamper, står dette i loggen, med banene anlegget faktisk har: `[external-matches] court filter «<navn>» matched none of <antall> at venue <ID>; courts there: …`
- **NIF avviser klienten?** `reason=token_invalid_client` i loggen. Klient-ID-en er bygd inn (`AktivKommune`), og en `NIF_CLIENT_ID` i miljøet brukes ikke (1). Kontroller hemmeligheten (2.1, og lekkasjesjekken i 2.5 viser om den er satt).
- **Er kilden oppe?** `unavailable`, eller `result=error reason=…` i loggen, betyr at kilden ikke svarte eller at NIF avviste klienten. Etter en feil venter serveren fra 30 sekunder og lenger for hver ny feil før den prøver samme anlegg igjen. Siste gode svar vises i høyst 1 time etter at det ble hentet (eller i `NIF_CACHE_TTL_S` når den er lengre); varer feilen lenger, vises ingen kamper før NIF svarer igjen.
- **Feil i oppsettet?** `nif cannot run: <VARIABEL> …` i loggen: variabelen mangler eller har ugyldig verdi, og svaret er `unavailable`. `BANEDAGBOKA_SOURCE is not nif, the only source` betyr skrivefeil i kilden.
- **`x-common-variables`, `.env` eller override-fila endret, men ingen effekt?** Kjørte du `docker compose up -d nextjs`? Setter `nextjs`-tjenesten i `docker-compose.yml` de samme navnene selv? En verdi der overstyrer blokka (2.2). Kjøres kommandoene med `-f`: er override-fila med (2.2 C)? Kontroller med `docker compose exec -T nextjs printenv BANEDAGBOKA_SOURCE`.
- **Tidligere uker er tomme med `nif`?** NIF viser bare kommende kamper.
- **Uka er tom?** En uke uten kamper i Banedagboka gir `ok` med tom liste.
