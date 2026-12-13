# Charta Vacua — Database Specification v0.1

**Stato:** proposta tecnica derivata da Foundation v0.2 — 13 dicembre 2026  
**Licenza prevista:** Apache-2.0  
**Riferimenti:** [Foundation](CHARTA-VACUA-FOUNDATION-v0.2.md), [Kernel](KERNEL-SPECIFICATION.md). R02, R07–R09 in particolare.

I requisiti fondativi sono vincolanti. Scelte di dettaglio nuove (UUIDv7, formato export, naming, meccanismi outbox e lock) sono proposte soggette ad ADR. Non è uno schema SQL definitivo né una dichiarazione di compatibilità già verificata.

## 1. Obiettivi e baseline

PHP 8.4+, PDO, PostgreSQL 16+ come riferimento, MariaDB 11+ e MySQL 8+ come target vincolanti. Driver e CI devono verificare release effettive e configurazioni supportate, non presumere equivalenza fra MySQL e MariaDB. Versioni fuori manutenzione di sicurezza non raccomandate in produzione. Nessun ORM generalista; SQL esplicito parametrizzato, repository per dominio, adapter sottili. La persistenza comprende tre problemi separati: accesso dati, schema migration, portabilità fra motori. Nessun trasferimento live nella fase iniziale.

## 2. Architettura e responsabilità

```mermaid
flowchart TD
  U[Application use case] --> R[Domain repository contract]
  U --> T[Transaction manager port]
  A[Repository implementation] -. implements .-> R
  A --> D[Driver and dialect]
  T --> C[Connection provider]
  D --> C
  C --> P[PDO]
  P --> PG[(PostgreSQL)]
  P --> MY[(MySQL)]
  P --> MA[(MariaDB)]
```

Il dominio non conosce driver, DSN, query builder o PDO. Il use case possiede il confine transazionale; repository non eseguono commit autonomi. Implementazioni comuni per CRUD, specializzazioni solo dove semantica o prestazioni lo richiedono. Nessun tentativo di creare un linguaggio SQL universale. Gli adapter devono normalizzare errori classificabili senza esporre SQL o credenziali nei messaggi utente.

```text
packages/database/src/
  Contracts/
  Connection/
  Transactions/
  Capabilities/
  Types/
  Schema/
  Drivers/
    PostgreSQL/
    MySQL/
    MariaDB/
packages/migrations/src/
packages/portability/src/
modules/content/
  src/Infrastructure/Persistence/
  migrations/
tests/database/
tests/portability/
```

Non creare directory vuote o wrapper privi di utilità. Il package database non contiene repository editoriali: appartengono ai moduli.

## 3. Contratti preliminari

```php
<?php
declare(strict_types=1);

/** Executes an application operation within a single transaction boundary. */
interface TransactionManager
{
    /**
     * Commits on success and rolls back on failure.
     * Retry semantics must be explicitly requested by the caller.
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function run(callable $operation): mixed;
}

/** Describes verified capabilities for the active database configuration. */
interface DatabaseCapabilities
{
    public function supports(DatabaseFeature $feature): bool;
}
```

`DatabaseFeature` è enum proposta; granularità per operazione, non flag generici ambigui. Connessioni private agli adapter. Testare connessione, charset, timezone, configurazioni e capability; fail-fast su configurazione incompatibile. Non esporre PDO attraverso contratti pubblici di plugin. Parametrizzare valori; identificatori dinamici solo da allowlist e quoting del dialetto. Error mode exception, prepared statement nativi dove supportati e verificati. Nessun logging di query con parametri sensibili.

## 4. Tipi, identificatori e invarianti (R08)

| Concetto | PostgreSQL | MySQL | MariaDB | Contratto logico |
|---|---|---|---|---|
| UUID | uuid | BINARY(16) | UUID | stringa canonica UUID |
| ID tecnico | BIGINT IDENTITY | BIGINT AUTO_INCREMENT | BIGINT AUTO_INCREMENT | intero signed a 64 bit |
| JSON | jsonb o json | JSON | JSON/testo validato | documento strutturato validato |
| Booleano | boolean | tipo compatibile + vincolo | tipo compatibile + vincolo | true/false |
| Tempo | timestamptz | DATETIME(6) UTC | DATETIME(6) UTC | istante UTC |
| Decimale | numeric(p,s) | decimal(p,s) | decimal(p,s) | stringa decimale esatta |
| Testo | UTF-8 | utf8mb4 | utf8mb4 | Unicode |

Mapping indicativo da testare. Definire precisione temporale, range, ordinamento, null, normalizzazione Unicode, semantica di confronto e collations esplicite dove rilevanti. Non affidare invarianti a coercizioni implicite. Validare JSON anche applicativamente, compresi duplicati di chiave quando rilevanti. BIGINT esposti a client JS come stringhe decimali se necessario per evitare perdita di precisione; non usare floating point per decimali esatti.

UUID per entità con identità stabile e portabile: contenuto, utente, media, layout, revisione referenziabile. UUIDv7 proposto tramite libreria mantenuta e generazione applicativa; nessuna dipendenza da funzioni introdotte oltre baseline. Mapping binario MySQL in ordine canonico dei byte, senza swap non documentato. Non mescolare formati fisici PK/FK. Gli UUID non sono segreti né autorizzazioni. BIGINT signed per registri interni e associazioni che non richiedono identità globale; chiavi composte quando rappresentano un vincolo naturale. Non presumere numeri consecutivi. Test di round-trip, ordinamento dove richiesto, collisione, conversione e import. Scelta per entità da ADR-011, non per comodità del driver.

## 5. Capability e differenze fra motori

| Capability | Strategia |
|---|---|
| Indici parziali/espressioni | Ottimizzazione specifica; invarianti fondamentali mantenute con schema alternativo o transazioni |
| Full-text search | Adapter separato; risultati/ranking non necessariamente identici, semantica minima documentata |
| JSON e indicizzazione | Path e indici specifici; validazione canonica comune |
| Upsert | SQL per dialetto; medesime condizioni di unicità e concorrenza |
| DDL transazionale | Rilevare per operazione; recovery esplicito dove non disponibile |
| RLS | Opzionale, non prerequisito della fase single-tenant; policy applicative sempre presenti |
| Savepoint e isolamento | Contratti espliciti, test concorrenza e deadlock |
| Paginazione | Ordinamento deterministico, tie-breaker univoco, null ordering esplicito |

Capacità ricavate da versione/configurazione e verificate in test, non solo da nome del motore. Nessun fallback silenzioso che riduca sicurezza o integrità. Ottimizzazioni native consentite se mantengono le invarianti pubbliche. Indici definiti in base a query reali e EXPLAIN; benchmark con dataset riproducibili.

## 6. Ownership, schema e foreign key (R09)

Ogni tabella ha un proprietario registrato: core/modulo ufficiale oppure estensione. Naming proposto `cv_<module>_<entity>` e namespace dedicato per estensioni, con identificatori deterministici, controllo collisioni e lunghezze compatibili; separazione fisica PostgreSQL schema o database separati solo se giustificata. Baseline proposta: singolo database per installazione per mantenere transazioni locali, senza dipendere da schema namespaces non portabili. Registro ownership controllato dal migrator, non da dichiarazioni arbitrarie del plugin.

```mermaid
flowchart LR
  X[Extension] --> API[Authorized application service]
  API --> CR[Core repository]
  CR --> C[(Core-owned tables)]
  X --> ER[Extension persistence port]
  ER --> E[(Extension-owned tables)]
  E -. logical UUID reference .-> C
  API --> O[Transactional outbox if needed]
```

Regole: nessun accesso diretto alle tabelle core dai contratti pubblici delle estensioni; nessun ALTER, DROP, trigger, indice o grant su core da plugin. FK interne al proprietario ammesse e preferite. Nessuna FK core verso estensioni. Riferimenti estensione→core logici di default (UUID stabile, validazione via servizio applicativo). FK fisiche cross-ownership solo eccezione ADR-012 approvata, creata/gestita dal core e con piano esplicito di detach/cancellazione; non assumere che NO ACTION o RESTRICT siano innocui. Nessun cascade incontrollato o veto alla cancellazione core. Anche moduli ufficiali dichiarano dipendenze e ownership; FK fra moduli core richiedono contratto di lifecycle e policy esplicita.

| Classe di credenziale | Privilegi |
|---|---|
| Core runtime | DML necessario al proprio dominio, niente DDL |
| Migrator | DDL autorizzato nel perimetro di migrazione; non accessibile a request pubbliche |
| Extension runtime | Accesso alle sole tabelle proprie ove consentito dal deployment |
| Read-only diagnostics | Letture strettamente necessarie, senza payload sensibili |

Separazione credenziali e grant dove possibile; test negativi sui privilegi reali. Un plugin PHP in-process fidato può comunque accedere a risorse del processo: non promettere isolamento forte. Codice non fidato fuori processo, API autorizzate, niente DSN core. Hosting condiviso con ruolo unico è profilo a protezione ridotta, dichiarata esplicitamente.

## 7. Cancellazione, concorrenza e consistenza

```mermaid
sequenceDiagram
  participant U as Authorized use case
  participant D as Core transaction
  participant O as Outbox
  participant E as Extension cleanup worker
  U->>D: Validate policy and lock/version check
  D->>D: Remove or tombstone core entity
  D->>O: Persist lifecycle event atomically if needed
  D-->>U: Commit
  O->>E: Deliver after commit (retryable)
  E->>E: Idempotent detach/purge by policy
```

Definire per entità hard delete, soft delete, retention, privacy purge e regole media/revisioni. Non confondere tombstone con cancellazione definitiva. Le operazioni critiche core si svolgono in transazione; cleanup estensioni differibile tramite outbox se non necessario per l'invariante core. Registrazione evento atomica con modifica; delivery at-least-once, deduplica e retry con limite, stato errore osservabile, recovery e riconciliazione. Nessuna chiamata di rete dentro transazione DB se non motivata. Referenze logiche non garantiscono integrità fisica: validazione di creazione, gestione race fra creazione e cancellazione, verifica dello stato al momento dell'uso, cleanup e reconciliation obbligatori. Un'estensione non può bloccare indefinitamente la cancellazione core.

Concorrenza: optimistic locking proposto con versione per contenuti/layout, transazioni e lock mirati per invarianti. Testare due update concorrenti, delete/update, duplicazione slug, rollback, deadlock, perdita connessione e commit ambiguo. Retry automatico solo per operazioni idempotenti o transazioni ripetibili con side effects esterni esclusi. Nested transaction: join esplicito o savepoint documentato, niente commit interno che renda irreversibile il lavoro del chiamante. Isolamento dichiarato per caso d'uso e testato su ogni motore.

## 8. Migrazioni schema

Migrazioni per owner e versione, ordinamento deterministico secondo dipendenze, checksum immutabile dopo rilascio, registry degli esiti e lock esclusivo con semantica verificata per ciascun driver. Migration runner separato dal web runtime. Manifest/piano include prerequisiti, operazioni distruttive, postconditions, recovery e compatibilità versione applicativa.

```text
preflight -> acquire lock -> recheck plan -> verify backup if required
-> journal start -> execute steps -> verify schema/data -> record success -> release lock
```

Dove DDL transazionale non è disponibile, registrare step e stato in modo da rilevare interruzioni; recovery con introspezione e ripetibilità controllata. Non considerare atomic DDL equivalente a rollback di una sequenza DDL. Non promettere rollback automatico. Migrazione distruttiva richiede approvazione, backup verificato e restore provato. Nessuna alterazione di migrazione rilasciata; correzione in avanti. Upgrade applicativo compatibile con stato schema; readiness negativa su schema incompatibile. Test installazione pulita, upgrade da versioni supportate, interruzione a metà, checksum mismatch, concorrenza di due migrator, recovery e disinstallazione estensioni.

## 9. Portabilità logica fra database

MVP offline, scritture sospese (inclusi worker e job), sorgente preservata, destinazione nuova. Non copiare dump SQL fra motori. Formato proposto: manifest JSON versionato, dati NDJSON a record tipizzati, checksum e inventario media; definire schema rigoroso e limiti. Export consistente da snapshot o quiescenza verificata, senza presumere snapshot equivalenti per ogni motore.

```text
export/
  manifest.json
  data/<owner>/<entity>.ndjson
  assets/manifest.json
  checksums.sha256
```

Manifest: versione formato/applicazione/schema, moduli e versioni, motore sorgente, timestamp, cardinalità, dipendenze, tipi logici, asset e checksum. Nessun segreto DSN, sessione o token nel pacchetto di default; dati personali e hash password trattati come materiale sensibile, cifratura e accesso controllato secondo profilo di export. Distinguere backup completo e trasferimento contenuti; identity/segreti esclusi o gestiti da policy esplicita. Percorsi archive validati, limiti di dimensione e niente esecuzione di contenuti esportati.

1. Preflight inventario, versione e compatibilità target; verificare estensioni e capability.
2. Sospendere scritture e creare export coerente, checksum e conteggi.
3. Inizializzare destinazione con migrator, senza riutilizzare dati esistenti.
4. Importare in ordine di dipendenze, batch controllati; preservare UUID e ID tecnici o rimapparli con registro completo.
5. Riallineare sequence/auto-increment; validare FK, unicità, riferimenti logici, cardinalità, checksum semantici, asset e query funzionali.
6. Verificare applicazione in destinazione; cutover solo dopo approvazione; conservare sorgente fino a conferma e piano rollback.

Non disabilitare vincoli indiscriminatamente. Se un driver richiede strategia speciale di caricamento, verificare integralmente vincoli prima del cutover. Import interrotto: destinazione non pubblica, ripartenza da checkpoint verificato o ricreazione. Nessuna perdita silenziosa di tipi, precisione, metadati o blocchi sconosciuti. Plugin non compatibili bloccano preflight o richiedono esclusione esplicita documentata, non vengono omessi automaticamente.

## 10. Modello editoriale preliminare (non DDL)

```mermaid
erDiagram
  CONTENT_TYPE ||--o{ CONTENT : classifies
  CONTENT ||--o{ REVISION : owns
  CONTENT ||--o{ CONTENT_TERM : tagged
  TERM ||--o{ CONTENT_TERM : associates
  CONTENT ||--o{ CONTENT_MEDIA : references
  MEDIA ||--o{ CONTENT_MEDIA : associates
```

Relazioni concettuali, ownership e FK fisiche da ADR. Entità core con identità, stato e timestamp; revisioni immutabili, riferimento revisione pubblicata coerente con contenuto. Metadati relazionali e payload JSON strutturato per documenti versionati; non EAV indiscriminato né JSON monolitico. Layout e content distinti, associazioni media e tassonomie esplicite. Indici per lookup, slug nel relativo scope, query editoriali e FK necessarie. Non introdurre `tenant_id` ovunque senza modello di isolamento approvato: single-site ora, estensione futura valutata per chiavi, uniqueness, contesto e export; nessuna promessa di conversione automatica.

## 11. Matrice CI e accettazione

| Suite | PostgreSQL 16 | MySQL 8 | MariaDB 11 |
|---|---|---|---|
| Repository contract | richiesto | richiesto | richiesto |
| Schema fresh/upgrade/recovery | richiesto | richiesto | richiesto |
| Types e UUID round-trip | richiesto | richiesto | richiesto |
| Transazioni/concorrenza | richiesto | richiesto | richiesto |
| Ownership e grant | richiesto | richiesto | richiesto |
| Delete/uninstall/reconciliation | richiesto | richiesto | richiesto |
| Export/import e restore | richiesto | richiesto | richiesto |

Matrice portabilità: PG→MY, PG→MA, MY→PG, MY→MA, MA→PG, MA→MY, oltre a restore omogenei. Fixture con Unicode, null, precisione, UUID, BIGINT, JSON, contenuti/revisioni/media, estensioni, vincoli e casi invalidi. CI su istanze reali con versioni esatte registrate, non SQLite come sostituto. Supporto di una versione dichiarabile solo dopo test; M1 PostgreSQL prima slice non implica che gli altri motori siano già operativi.

| ID | Criterio di accettazione |
|---|---|
| D01 | Stessi invarianti di repository su motori dichiarati |
| D02 | UUID e BIGINT preservati/rimappati senza perdita o collisioni |
| D03 | Plugin non modifica schema core attraverso API/migrator; grant testati |
| D04 | Cancellazione core e uninstall non compromettono altri owner |
| D05 | Recovery dopo migrazione interrotta verificato |
| D06 | Export/import nelle sei direzioni e restore con integrità verificata |
| D07 | SQL injection, error leakage e segreti nei log esclusi dai test negativi |
| D08 | Transazioni, retry e side effects rispettano invarianti concorrenti |
| D09 | Benchmark query riproducibili con dataset e versioni registrati |

## 12. Decisioni aperte e deliverable

ADR-004 contratti persistence, lock/migration e formato portability; ADR-011 versione UUID e mapping entità; ADR-012 naming/ownership, FK e semantica delete; ADR-005 isolamento futuro; ADR-006 schema documenti. Prima slice: connessione PostgreSQL, transazione, un repository content, migrazione iniziale, test reali; successivamente adapter alternativi e conformance suite. Non costruire un query builder universale preventivamente. Questa specifica non include DDL eseguibile né prove di compatibilità già effettuate.
