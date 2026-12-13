# Charta Vacua — Foundation v0.2

> An experimental open-source CMS framework. Inspired by WordPress. Designed for decades to come.

**Stato:** Draft revisionato / requisiti fondativi approvati — 13 dicembre 2026  
**Ambito:** specifica fondativa, guardrail operativi e roadmap preliminare  
**Progetto:** ByteHawks / Charta Vacua

## 1. Abstract

Charta Vacua è un framework editoriale sperimentale, open source, modulare e indipendente dalle tecnologie di presentazione e persistenza. Trae ispirazione dall'accessibilità e dall'estendibilità di WordPress, senza riprodurne architettura, modello dati, API o compatibilità applicativa.

Il progetto adotta PHP moderno, un microkernel proprietario e un monolite modulare. Non dipende strutturalmente da framework generalisti; utilizza componenti specialistici consolidati quando il loro impiego riduce rischi o lavoro non distintivo. L'architettura è API-first e headless-first, ma supporta anche rendering PHP tradizionale. Next.js e Tailwind CSS costituiscono il frontend di riferimento, non un requisito del backend.

Il sistema privilegia contratti espliciti, contenuti strutturati, estensioni della community, portabilità dei dati e sfruttamento delle capacità dei singoli database. PostgreSQL è il motore primario di sviluppo; MySQL e MariaDB sono obiettivi di compatibilità verificata. Sicurezza, osservabilità, distribuzione riproducibile e mantenibilità sono requisiti di progetto.

## 2. Principi e confini

- **MUST**: API versionate, moduli con responsabilità esplicite, dipendenze dichiarate, test di conformità, migrazioni riproducibili, separazione dominio/infrastruttura.
- **SHOULD**: preferire standard interoperabili e implementazioni semplici, SQL esplicito, dipendenze sostituibili, compatibilità con hosting PHP e container.
- **MAY**: ottimizzare adapter specifici, introdurre code asincrone, motori di ricerca esterni e frontend alternativi, quando giustificati.
- **MUST NOT**: introdurre Laravel/Symfony come fondamento applicativo, dipendere da un ORM generalista per il dominio, esporre tabelle interne come API, imporre Node.js al backend, promettere compatibilità non testata, riscrivere primitive crittografiche.

Non-obiettivi v0.2: compatibilità con plugin WordPress, microservizi, marketplace completo, federazione, supporto indiscriminato a tutti i database, framework PHP generalista. Multisite e multitenant sono obiettivi di roadmap esplicitamente approvati, esclusi dalla fase corrente. Le scelte attuali non devono impedirne la futura introduzione.

## 3. Architettura

```mermaid
flowchart TD
  ST[Studio React] --> HTTP[HTTP API / OpenAPI]
  NX[Next.js + Tailwind] --> HTTP
  CL[Classic PHP renderer] --> APP[Application contracts]
  HTTP --> APP
  APP --> MOD[Functional modules]
  MOD --> K[Microkernel: lifecycle, registry, events, configuration]
  MOD --> PORT[Infrastructure ports]
  AD[Infrastructure adapters] -. implements .-> PORT
  AD --> PDO[PDO / selected libraries]
  PDO --> PG[(PostgreSQL)]
  PDO --> MY[(MySQL)]
  PDO --> MA[(MariaDB)]
```

Il diagramma rappresenta flussi logici; le dipendenze del codice devono puntare verso i contratti, non verso le implementazioni concrete. Il bootstrap è la composition root e registra gli adapter. Il kernel non conosce utenti, articoli o tassonomie. I renderer classici possono usare gli stessi servizi applicativi delle API senza richieste HTTP interne artificiali.

### 3.1 Strati

| Strato | Responsabilità |
|---|---|
| Contracts | Interfacce pubbliche, DTO, errori, eventi versionati |
| Kernel | Bootstrap, container, configurazione, registry, lifecycle |
| Domain | Entità, value object, invarianti e regole funzionali |
| Application | Use case, autorizzazioni, confini transazionali |
| Infrastructure | PDO, adapter di storage/cache/queue/telemetria |
| Presentation | HTTP, CLI, renderer e frontend indipendenti |

I moduli non dipendono da controller, PDO, superglobali o implementazioni di altri moduli nel dominio. Un modulo può avere un proprio adapter di persistenza. I contratti non devono importare implementazioni infrastrutturali.

## 4. Stack e dipendenze

PHP 8.4+ come requisito minimo vincolante, Composer/PSR-4, PDO, estensioni native, PHPUnit, PHPStan; REST/OpenAPI; React/TypeScript/Tailwind per Studio, Next.js per il frontend di riferimento. Baseline database: PostgreSQL 16+, MariaDB 11+, MySQL 8+. Le versioni minime sono vincolanti; il supporto effettivo di minor release e versioni successive richiede verifica CI. Non utilizzare funzionalità esclusive di release superiori senza capability e alternativa compatibile. Le release fuori supporto di sicurezza non sono raccomandate in produzione.

| Componente | Strategia |
|---|---|
| Kernel, lifecycle, content engine | Proprietari |
| Persistenza, migrazioni, trasferimento dati | Proprietari sopra PDO |
| HTTP, middleware, routing | Componenti minimi interoperabili; non riscrivere per principio |
| Container, eventi, cache, logging | PSR-11/14/6/16/3 dove applicabili |
| HTTP | PSR-7/15/17/18 dove applicabili |
| Crittografia, OIDC, SAML, sanitizzazione | Primitive native e librerie specialistiche mantenute |
| Editor | ProseMirror/Tiptap o alternativa da validare |
| Telemetria | OpenTelemetry, health/readiness endpoints |

Ogni dipendenza runtime significativa richiede ADR: motivazione, licenza, manutenzione, CVE, dipendenze transitive, alternative e strategia di sostituzione. Composer non implica utilizzo di un framework generalista. Licenza del progetto: Apache License 2.0 (SPDX: Apache-2.0). Distribuire LICENSE con il testo ufficiale, preservare attribuzioni e NOTICE ove applicabile, documentare licenze delle dipendenze e verificare la compatibilità prima di accettare contributi. La licenza non impone automaticamente Apache-2.0 a plugin indipendenti.

## 5. Persistenza e portabilità

### 5.1 Contratti

PDO è un'interfaccia di accesso, non un'astrazione semantica dei dialetti. Le implementazioni dei repository possono condividere SQL portabile e specializzarsi quando necessario. Il framework non deve diventare un ORM universale.

```php
interface ContentRepository
{
    public function find(ContentId $id): ?Content;
    public function save(Content $content): void;
    public function search(ContentCriteria $criteria): ContentPage;
}
```

Ogni modulo possiede le proprie tabelle e migrazioni. L'accesso a dati altrui passa per contratti applicativi. I confini transazionali sono definiti dai use case, non dai singoli repository.

### 5.1.1 Identificatori e chiavi primarie

- UUID per entità che richiedono identità globale o stabile durante esportazione, importazione e integrazioni (es. contenuti, utenti, media, revisioni pubblicamente referenziabili). Generazione applicativa con libreria affidabile; UUIDv7 proposto, da formalizzare con ADR. Non usare l'identificatore come sostituto dell'autorizzazione.
- PostgreSQL: tipo `uuid`; MariaDB 11+: tipo `UUID`; MySQL 8+: `BINARY(16)` con conversione coerente nell'adapter. Rappresentazione canonica testuale nelle API e nei trasferimenti. Nessuna dipendenza da funzioni UUID disponibili solo in versioni successive.
- Per entità interne che non richiedono identità globale: BIGINT signed con identity/auto-increment nativo (PostgreSQL `GENERATED ... AS IDENTITY`, MySQL/MariaDB `AUTO_INCREMENT`). Non presumere ID consecutivi. Nei trasferimenti preservare o rimappare identificatori e riferimenti, riallineare le sequenze e verificare integrità.
- La scelta è motivata per entità, non demandata arbitrariamente al driver; PK e FK devono avere tipi compatibili.

### 5.1.2 Ownership, isolamento del core e foreign key

Il core possiede esclusivamente il proprio schema. Temi, plugin e funzioni custom non possono aggiungere colonne, trigger, indici o modificare tabelle core; nessuna lettura o scrittura diretta attraverso il contratto pubblico. Ogni estensione persistente usa tabelle e migrazioni dedicate, con namespace e registro di ownership. FK interne alle tabelle dell'estensione ammesse e raccomandate quando esprimono invarianti reali. Vietate FK dalle tabelle core verso estensioni. Per riferimenti al core, preferire identificatori logici e servizi applicativi; eventuali FK fisiche dall'estensione al core solo come eccezione approvata tramite ADR e gestita dal core, senza CASCADE/RESTRICT impliciti capaci di cancellare o bloccare contenuti core. Definire esplicitamente policy di cancellazione, detach, retention e cleanup; nessun record orfano silenzioso.

```mermaid
flowchart LR
  EXT[Plugin / custom functions / theme] --> API[Authorized application contracts]
  API --> CORE[(Core tables)]
  EXT --> PORT[Extension persistence port]
  PORT --> DATA[(Extension-owned tables)]
  API --> EVT[Lifecycle events / outbox]
  EVT --> EXT
  DATA -. Logical core UUID reference .-> CORE
```

Il core coordina cancellazioni e operazioni multi-modulo; cleanup critico nella stessa transazione ove applicabile, oppure outbox e retry idempotente per attività differite. Testare disinstallazione, cancellazioni concorrenti, errori intermedi e recovery. Un plugin non può bloccare indefinitamente la cancellazione core. Separare le credenziali runtime da quelle di migrazione e, ove possibile, ruoli core/estensioni con privilegi minimi. Le regole applicative e i ruoli DB non isolano completamente PHP fidato nello stesso processo: per codice non fidato occorre isolamento di processo e accesso esclusivamente tramite API autorizzate.

### 5.2 Capabilities

I driver dichiarano capacità effettive sulla base di motore, versione e configurazione. Il supporto di una capability non equivale alla portabilità della sintassi.

| Area | Elementi da verificare |
|---|---|
| Tipi | UUID, booleani, JSON, precisione numerica, timestamp UTC |
| Query | upsert, full-text, paginazione deterministica, ordinamento NULL |
| Schema | indici parziali/espressioni, vincoli, introspezione |
| Transazioni | DDL transazionale, savepoint, livelli di isolamento |
| Testo | Unicode, collation, case sensitivity |
| Security | ruoli DB, eventuale row-level security |

Le funzionalità fondamentali devono conservare invarianti equivalenti su tutti i motori supportati. Le capability opzionali possono essere dichiarate e non disponibili; nessuna degradazione silenziosa della sicurezza o della consistenza.

### 5.3 Schema migrations

Registro per modulo/versione/checksum, lock di migrazione, piano esplicito, preflight, journaling e verifica finale. Migrazioni immutabili dopo il rilascio; correzioni mediante nuove migrazioni. Dove il DDL non è transazionale, prevedere recovery e operazioni ripetibili. Operazioni distruttive esplicite, backup verificato e procedura di ripristino; il rollback automatico non è garantito.

### 5.4 Database portability

Separata dalle schema migrations. Esportazione logica versionata, manifest di moduli e schema, mapping dei tipi, checksum, riferimenti media, importazione per dipendenze, validazione di cardinalità e integrità, prova di ripristino. MVP: migrazione offline a scritture sospese, con destinazione nuova e sorgente conservata. Nessun trasferimento live o zero downtime promesso. Testare tutte le sei direzioni fra PostgreSQL, MySQL e MariaDB, oltre a restore omogenei.

## 6. Content engine

Il dominio editoriale deve supportare tipi di contenuto dichiarativi, campi tipizzati e validati, identificatori stabili, slug e URL, revisioni, bozze, pubblicazione, tassonomie, relazioni e media. Modello relazionale per identità, vincoli e relazioni principali; payload strutturati JSON per estensioni dove appropriato. Evitare sia EAV indiscriminato sia documenti JSON monolitici privi di vincoli.

Il formato canonico del documento deve essere versionato e documentato, indipendente dall'editor visuale. Un formato JSON a blocchi è una proposta da validare con una RFC. HTML generato come rappresentazione derivata, con sanitizzazione e escaping contestuale. Definire import/export, round-trip e gestione dei blocchi non riconosciuti senza perdita silenziosa. Ricerca e indicizzazione trattate come adapter.

## 7. Moduli, plugin e temi

- Moduli: capacità funzionali ufficiali o di terzi, installabili con dipendenze dichiarate.
- Plugin: estensioni applicative di un'installazione, con contratti versionati e punti di estensione espliciti.
- Temi: presentazione, template, design token, asset e configurazione; nessuna scrittura diretta sulle tabelle core.

```yaml
id: community/newsletter
version: 0.1.0
kind: plugin
requires:
  framework: '^0.1'
  modules:
    content: '^0.1'
    identity: '^0.1'
database:
  engines: [postgresql, mysql, mariadb]
entrypoint: Community\\Newsletter\\Plugin
permissions: [content.read, users.read]
extensions: [events.subscribe, admin.navigation]
```

Manifest illustrativo, non formato definitivo. Lifecycle: discovered -> validated -> installed -> enabled -> disabled -> uninstalled. Update è un'operazione controllata; purge dati separato, esplicito e autorizzato. Risoluzione dipendenze, rilevamento cicli, compatibilità e migrazioni prima dell'abilitazione. Un plugin disabilitato non registra route, listener o task. Installazione e aggiornamento richiedono privilegi amministrativi e non avvengono mediante download/esecuzione arbitraria da richieste pubbliche.

Plugin PHP e template eseguibili nello stesso processo sono codice fidato: il manifest non è una sandbox. Estensioni non fidate devono usare processi o servizi isolati, API con scope e limiti. Eventi sincroni in-process inizialmente; consegna affidabile verso sistemi esterni mediante outbox transazionale quando necessaria.

### 7.1 Funzioni custom

Supportare piccoli adattamenti locali analoghi al concetto di `functions.php` di WordPress, ma senza dipendere dal tema attivo. Directory `extensions/custom/`, autoload PSR-4, entrypoint esplicito, registry e hook/action/filter tipizzati; funzioni organizzate in classi OOP o callable registrati mediante contratti. Il caricamento è opt-in e ordinato, con gestione collisioni e disabilitazione di emergenza via CLI. Nessuna esecuzione di PHP immesso in campi CMS, shortcode o editor web; niente `eval`, upload eseguibili o modifica del codice in produzione dalla UI. Le funzioni custom sono codice fidato distribuito mediante filesystem/deployment e rispettano gli stessi vincoli di sicurezza e persistenza dei plugin. Non costituiscono un quarto sistema di lifecycle indipendente.

### 7.2 Shortcode core e custom

Registry unico con nomi riservati al core e namespace per estensioni (es. `[cv:gallery id="..."]`, `[custom:notice type="info"]`); sintassi illustrativa da RFC. Parser deterministico, attributi tipizzati con schema, supporto a escaping e limiti di profondità, quantità e dimensione; niente esecuzione PHP arbitraria, niente regex ricorsive incontrollate. Handler OOP registrati esplicitamente, con contesto di rendering, autorizzazione, locale e output tipizzato. Conservare il markup sorgente, gestire shortcode sconosciuti o disabilitati senza perdita di dati; definire comportamento di preview e pubblicazione. Rendering HTML sanitizzato/escaped e rappresentazione strutturata per client headless. Nessun accesso diretto al DB core; cache solo per handler compatibili e con chiavi comprensive delle varianti necessarie. Testare nesting, input malevoli, ricorsione, collisioni e invalidazione.

## 8. API e frontend

REST versionata (`/api/v1`), specifica OpenAPI 3.x come contratto e documentazione interattiva Swagger UI, paginazione, errori uniformi, validazione server-side, limiti richieste e controllo accessi per ogni risorsa. Nessuna esposizione diretta di modelli DB. Compatibilità dei contratti verificata in CI; eventuali modifiche breaking richiedono nuova versione o deprecazione documentata.

Studio è un client API separato, compilabile in asset statici per hosting PHP. Frontend Next.js di riferimento, con runtime Node solo per funzionalità che lo richiedono; frontend classico PHP/HTML/CSS/JS via adapter di rendering. I contenuti rimangono indipendenti dal tema. Preview bozze autenticata, cache key sensibili a identità/permessi, invalidazione dopo pubblicazione. Niente token segreti nei bundle frontend.

### 8.1 Swagger / OpenAPI

Conservare la specifica in `docs/api/openapi.yaml`; esporre documento machine-readable e Swagger UI (ad es. `/api/openapi.json` e `/docs/api`, percorsi da confermare). Specificare schemi, esempi, errori, paginazione, security schemes e operationId stabili. I moduli contribuiscono frammenti validati e assemblati in CI; nessuna route pubblica non documentata. Test di conformità tra specifica e implementazione, rilevamento breaking change e generazione SDK opzionale. Documentazione amministrativa protetta secondo configurazione; niente token persistenti, esempi con segreti o chiamate mutative involontarie in produzione.

### 8.2 Full Site Visual Editor

Requisito fondativo: editor web visuale dell'intero sito, ispirato a WPBakery e Divi per usabilità, non per compatibilità o replica del codice. Studio dovrà gestire contenuti e layout di pagine, header/footer, template, sezioni, componenti riutilizzabili, design token, responsive breakpoint, stili globali, preview, undo/redo, bozze e pubblicazione atomica delle revisioni. Separare documenti di contenuto dai documenti di layout e dagli asset. Un documento strutturato versionato (proposta JSON a blocchi) è la fonte canonica; HTML/CSS/JS sono artefatti derivati. I blocchi espongono schema, editor, renderer e migrazioni; output coerente tra preview, Next.js e rendering classico, senza imporre React sul sito pubblico.

```mermaid
flowchart LR
  UI[Visual editor] --> DOC[Versioned layout and content]
  DOC --> VAL[Validation / authorization]
  VAL --> REV[Draft and published revisions]
  REV --> R[Rendering adapters]
  R --> NEXT[Next.js]
  R --> PHP[Classic PHP]
  R --> CACHE[Versioned render cache / assets]
```

Qualità: HTML semantico e accessibile, CSS deduplicato e circoscritto, design token, JS solo se necessario, niente wrapper e stili inline superflui, output deterministico e sanitizzato. Performance editor: aggiornamenti incrementali, rendering virtualizzato dove utile, lazy loading, debounce autosave, undo/redo con limiti, evitare ricostruzione dell'intero albero a ogni modifica. Performance sito: pre-render/cache selettiva per revisione, tema, locale e contesto; invalidazione al publish e dipendenze esplicite; no runtime editor nel frontend pubblico. Definire fixture piccole/medie/grandi, hardware e profili browser; misurare latenza interazioni p95, autosave, memoria, TTFB, LCP, INP, CLS, dimensioni HTML/CSS/JS e numero nodi DOM. Stabilire budget numerici dopo baseline, con gate di regressione e test di accessibilità, sicurezza e parità dei renderer. Non dichiarare prestazioni superiori a Divi/WPBakery senza benchmark comparabili.

## 9. Sicurezza e osservabilità

Threat model prima dell'identità e dei plugin. Deny by default, RBAC con autorizzazione object-level, autenticazione con primitive native/librerie mantenute, CSRF per sessioni cookie, CORS restrittivo, rate limiting, session rotation, cookie sicuri, segreti fuori dal repository, query parametrizzate e allowlist per identificatori SQL dinamici. Upload con limiti, MIME verificato e storage non eseguibile; sanitizzazione HTML e escaping per contesto. Proteggere SSRF, traversal, XSS, SQL injection e supply chain. Log e audit senza segreti o dati personali non necessari. Policy vulnerabilità, SBOM e scansione dipendenze. Revisione indipendente prima di una release stabile.

### 9.1 RBAC e autenticazione

RBAC applicativo nativo: utenti, ruoli, permessi atomici e assegnazioni; deny by default, controlli per risorsa e azione sul server, separazione autenticazione/autorizzazione. Ruoli editoriali iniziali proposti (admin, editor, author, reader) configurabili; estensioni registrano permessi namespaced, non possono autoassegnarli. Audit delle modifiche, revoca effettiva e test negativi per ogni operazione protetta. Prevedere confini di scope evolutivi senza introdurre tenancy funzionante in questa fase.

Autenticazione locale su DB con password_hash/password_verify e algoritmo sicuro disponibile (Argon2id preferito), reset a token monouso con scadenza, sessioni revocabili e rate limiting. SSO tramite OpenID Connect (non OpenID legacy) e SAML 2.0 con librerie mantenute. Charta Vacua opera come relying party/service provider; verifica issuer, audience, firme, scadenze, nonce/state e PKCE per OIDC ove applicabile; per SAML verifica assertion, destinatario, correlazione e replay, con gestione sicura dei metadata/certificati. Identità esterne legate a identificatori stabili del provider, non al solo indirizzo email. Mapping gruppi/ruoli esplicito, provisioning e account linking controllati, nessuna escalation implicita, account amministrativo locale di emergenza protetto. Definire logout, revoca e MFA in ADR; non implementare protocolli a mano.

### 9.2 Multisite e multitenant (roadmap)

Fase corrente single-site/single-tenant. Multisite (più siti sotto una installazione) e multitenant (isolamento di soggetti amministrativi) sono requisiti futuri distinti. Evitare singleton globali di dominio e assunzioni irreversibili su unicità di slug, configurazioni, media, cache, job, identità e permessi; predisporre confini di contesto applicativo e ownership senza creare oggi colonne tenant ovunque o simulare isolamento. Prima dell'implementazione futura: ADR su topologia DB, identificatori, scope, migrazione dati, isolamento e test cross-tenant.

### 9.3 Osservabilità

Health/liveness/readiness con esposizione minima, log strutturati correlati, metriche su latenza/errori/query e tracing OpenTelemetry opzionale. Nessuna telemetria remota obbligatoria. Definire budget prestazionali dopo baseline riproducibile, non numeri arbitrari.

### 9.4 Internazionalizzazione nativa

I18n obbligatoria dal primo incremento, per backend, API errors, CLI, Studio, temi e plugin. Cataloghi testuali JSON rigorosi UTF-8, chiavi stabili namespaced, validazione schema e rifiuto di chiavi duplicate; niente commenti, trailing comma o file PO come formato nativo. Locale BCP 47, fallback esplicito (es. `it-IT` -> `it` -> `en`), lingua predefinita configurabile, interpolazione sicura e plurali secondo ICU/CLDR tramite libreria/estensione mantenuta. Nessuna concatenazione di frammenti traducibili; escaping contestuale, supporto formati locali e predisposizione RTL. Errori API con codice stabile non tradotto e messaggio localizzato. Cataloghi core non sovrascrivibili arbitrariamente dalle estensioni; override autorizzati e separati. Test CI su sintassi, chiavi mancanti, placeholder e pluralizzazione. Traduzione dell'interfaccia distinta dalla traduzione dei contenuti: modello di varianti editoriali e relazioni di traduzione da RFC, senza confondere locale con tenant.

```json
{
  "content.publish": "Publish",
  "content.saved": "Content {title} saved.",
  "content.count": "{count, plural, one {# item} other {# items}}"
}
```

## 10. Repository preliminare

```text
charta-vacua/
├── README.md
├── AGENTS.md
├── CONTRIBUTING.md
├── SECURITY.md
├── LICENSE
├── NOTICE                     # if applicable
├── composer.json
├── composer.lock
├── bootstrap/
├── config/
├── public/                 # unica document root
│   └── index.php
├── bin/
│   └── charta
├── packages/
│   ├── contracts/
│   ├── kernel/
│   ├── http/
│   ├── database/
│   ├── migrations/
│   ├── portability/
│   ├── extensions/
│   ├── shortcode/
│   └── i18n/
├── modules/
│   ├── identity/
│   ├── authorization/
│   ├── layout/
│   ├── content/
│   ├── taxonomy/
│   ├── media/
│   └── publishing/
├── frontends/
│   ├── studio/
│   ├── next/
│   └── classic/
├── extensions/
│   ├── examples/
│   ├── custom/
│   └── themes/
├── locales/
│   ├── en.json
│   └── it.json
├── tests/
│   ├── unit/
│   ├── integration/
│   ├── contracts/
│   ├── database/
│   ├── portability/
│   ├── security/
│   └── e2e/
├── docs/
│   ├── architecture/
│   ├── adr/
│   ├── rfc/
│   └── api/
│       └── openapi.yaml
├── deployments/
│   ├── php-fpm/
│   ├── docker/
│   └── kubernetes/
└── .github/workflows/
```

Monorepo iniziale; package separabili tramite Composer/PSR-4 senza imporre repository multipli. Directory runtime scrivibili (cache, log, upload) esterne a document root e codice, configurabili e non versionate.

```text
modules/content/
├── composer.json
├── module.yaml
├── src/
│   ├── Domain/
│   ├── Application/
│   ├── Contracts/
│   ├── Infrastructure/
│   │   └── Persistence/
│   └── Presentation/
│       └── Http/
├── migrations/
└── tests/
```

Evitare cartelle e classi vuote create per anticipare esigenze non dimostrate. La struttura rappresenta una direzione, non un obbligo di scaffold integrale.

## 11. Metodo di sviluppo e guardrail agentici

1. Definire il problema e i criteri di accettazione in issue.
2. RFC per nuovi contratti o cambiamenti trasversali; ADR per le decisioni e i trade-off.
3. Definire invarianti, interfacce e test di conformità prima delle implementazioni critiche.
4. Implementare una slice verticale minima, con pull request piccole e revisionabili.
5. Eseguire CI, analisi statica, test e scansioni; aggiornare documentazione e changelog.
6. Revisione umana per cambiamenti di sicurezza, schema, API pubbliche e dipendenze.

### KISS, OOP e documentazione inline

KISS è vincolante: niente astrazioni speculative, gerarchie profonde, service locator nel dominio o pattern imposti senza beneficio. OOP rigorosa: strict types, visibilità esplicita, DTO/value object tipizzati, composizione preferita all'ereditarietà, dependency injection esplicita, responsabilità singole, interfacce sui confini effettivi. Le funzioni native PHP restano ammesse; la logica applicativa è organizzata in oggetti. PHPDoc e commenti inline sempre in inglese, rigorosi e dettagliati per contratti, classi, metodi, parametri non ovvi, eccezioni, invarianti, side effect, transazioni, sicurezza e motivazione delle scelte. Evitare commenti che ripetono banalmente il codice; aggiornare i commenti insieme alle modifiche. Naming tecnico e messaggi diagnostici di sviluppo in inglese; testi utente nei cataloghi i18n. PHPStan, coding standard e revisione della documentazione come quality gate.

### Regole vincolanti per gli agenti (da recepire in AGENTS.md)

- Rispettare baseline PHP/DB, licenza Apache-2.0, KISS/OOP e documentazione inline in inglese.
- Non alterare schema core da estensioni; non introdurre FK cross-ownership senza ADR e controllo del core; verificare cancellazioni e recovery.
- Non introdurre route pubbliche senza OpenAPI/Swagger, testo UI hardcoded o shortcode eseguibili arbitrariamente.
- Non introdurre funzionalità multisite/multitenant nella fase corrente; documentare le implicazioni future.
- Non bypassare RBAC, usare protocolli SSO implementati a mano o trattare manifest come sandbox.
- Non modificare contratti pubblici, schema, modello di sicurezza, licenze o dipendenze senza decisione esplicita.
- Non introdurre implementazioni duplicate, fallback silenziosi, mock come prova di compatibilità reale o feature fuori scope.
- Non disabilitare test, abbassare livelli di analisi statica o bypassare validazione per ottenere CI verde.
- Non usare SQL non parametrizzato per valori provenienti dall'esterno; identificatori dinamici solo da allowlist.
- Non committare segreti, credenziali, dump personali o artefatti runtime.
- Dichiarare assunzioni e limiti; documentare decisioni, file modificati e test realmente eseguiti.
- Se manca una decisione architetturale, produrre una proposta ADR e non consolidare modifiche irreversibili.

### Quality gates

CI su PHP 8.4 e versioni successive dichiarate, PostgreSQL 16, MariaDB 11, MySQL 8 e ulteriori release dichiarate (database reali); PHPUnit unit/integration, contract tests comuni agli adapter, migrazione da zero e upgrade da release supportate, test API e autorizzazione, restore e portabilità, lint e PHPStan, scansione segreti e vulnerabilità, verifica licenze e SBOM; validazione OpenAPI e cataloghi JSON, test shortcode, isolamento ownership, UUID e import/export, SSO/RBAC, editor E2E e regressioni rendering/accessibilità. Nessun merge di cambiamenti incompatibili non approvati. Nessuna percentuale di coverage come unico indicatore di qualità.

## 12. Roadmap incrementale e Definition of Done

| Milestone | Deliverable verificabile |
|---|---|
| M0 | ADR fondamentali, threat model, CI, scheletro minimo, LICENSE, i18n e Swagger scaffolding |
| M1 | Slice verticale su PostgreSQL: bootstrap, modulo content, lettura/scrittura, CLI/API, test |
| M2 | Identità locale, RBAC, OIDC/SAML, revisioni e pubblicazione, MySQL/MariaDB con contract suite |
| M3 | Migrazioni affidabili, export/import offline fra motori, verifica restore |
| M4 | Studio, editor a blocchi e Full Site Visual Editor incrementale, media e frontend di riferimento |
| M5 | Plugin lifecycle, funzioni custom, shortcode core/custom, tema classico, SDK ed esempio di estensione |
| M6 | Hardening, telemetria, profili hosting/container, documentazione e audit |
| 1.0 | Contratti stabili, matrice verificata, upgrade/restore testati, policy di supporto |
| Post-fase corrente | Multisite e multitenant, previa RFC e threat model dedicati; milestone da pianificare |

La slice M1 deve restare locale o non pubblicamente esposta finché mancano i controlli di sicurezza. La roadmap non costituisce una stima temporale. Definition of Done per ogni milestone: criteri di accettazione soddisfatti, test verificati, documentazione aggiornata, decisioni approvate e nessuna vulnerabilità bloccante nota.

## 13. Decisioni approvate e dettagli ancora aperti

- ADR-001: baseline approvata PHP 8.4+, PostgreSQL 16+, MariaDB 11+, MySQL 8+; matrice effettiva da verificare.
- ADR-002: Apache-2.0 approvata; governance e contributi da definire.
- ADR-003: contratto di modularità, ownership e dipendenze fra moduli.
- ADR-004: persistenza, transazioni, schema migrations e portabilità.
- ADR-005: single-site/single-tenant ora, multisite e multitenant in roadmap; topologia e isolamento futuri da definire.
- ADR-006: formato canonico dei contenuti e compatibilità editor.
- ADR-007: autenticazione locale, OIDC/SAML e RBAC approvati; sessioni, mapping e threat model da dettagliare.
- ADR-008: modello di fiducia e distribuzione dei plugin.
- ADR-009: profili di hosting, packaging e aggiornamenti.
- ADR-010: OpenAPI e Swagger UI approvati; versione esatta, percorsi e policy deprecazione da dettagliare.
- ADR-011: UUID per entità appropriate e BIGINT per le altre; versione UUID e mapping per entità da definire.
- ADR-012: ownership core, FK e semantica di cancellazione.
- ADR-013: registry funzioni custom e shortcode, sintassi e lifecycle.
- ADR-014: Full Site Visual Editor, formato layout, renderer e budget prestazionali.
- ADR-015: i18n JSON, convenzioni chiavi, fallback e traduzioni contenuti.

I quattordici requisiti forniti dal maintainer sono vincolanti; i dettagli implementativi indicati come proposte richiedono ADR prima di stabilizzare i contratti. Nessuna verifica del repository o benchmark è stata effettuata per questo documento.

## 14. Tracciabilità dei requisiti v0.2

| ID | Requisito approvato | Sezioni | Evidenza di accettazione prevista |
|---|---|---|---|
| R01 | Swagger | 8, 8.1 | UI e spec validate, contract tests |
| R02 | Baseline PHP e DB | 4, 11 | CI sui minimi dichiarati |
| R03 | Funzioni custom | 7.1 | Esempio installabile, disabilitazione CLI |
| R04 | Shortcode core/custom | 7.2 | Registry, parser e test sicurezza |
| R05 | Full Site Visual Editor | 8.2 | Editing template, preview, publish, benchmark |
| R06 | Apache-2.0 | 4 | LICENSE e verifica SPDX |
| R07 | Multisite/multitenant in roadmap | 9.2, 12 | ADR e assenza di implementazione prematura |
| R08 | UUID / BIGINT | 5.1.1 | Contract suite, FK e portabilità |
| R09 | Isolamento tabelle core | 5.1.2 | Test ownership, uninstall e cancellazione |
| R10 | KISS/OOP | 11 | Analisi statica e review |
| R11 | RBAC | 9.1 | Matrice autorizzativa e test negativi |
| R12 | Locale + OIDC/SAML | 9.1 | Test login, linking, revoca e SSO |
| R13 | Inline docs inglese | 11 | Review PHPDoc/commenti |
| R14 | I18n JSON | 9.4 | Validazione cataloghi, fallback e pluralizzazione |

## 15. Criterio fondativo

Charta Vacua deve offrire una pagina bianca, non un sistema privo di regole: libertà di composizione sopra fondamenta verificabili. Il valore aggiunto risiede nei contratti editoriali, nella portabilità, nella modularità e nella libertà di presentazione; non nella quantità di codice riscritto.
