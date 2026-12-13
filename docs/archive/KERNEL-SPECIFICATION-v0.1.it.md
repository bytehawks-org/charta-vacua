# Charta Vacua — Kernel Specification v0.1

> An experimental open-source CMS framework. Inspired by WordPress. Designed for decades to come.

**Stato:** proposta tecnica derivata da Foundation v0.2 — 13 dicembre 2026  
**Licenza prevista:** Apache-2.0  
**Riferimento:** [Foundation v0.2](CHARTA-VACUA-FOUNDATION-v0.2.md), R01–R14.

Le prescrizioni della Foundation sono vincolanti; i dettagli nuovi di questo documento sono proposte da approvare mediante ADR prima di congelare i contratti. MUST indica una condizione necessaria del disegno proposto; SHOULD una preferenza derogabile con motivazione; MAY una possibilità. Gli esempi non sono API già implementate.

## 1. Scopo e non-obiettivi

Il kernel è il runtime applicativo minimo, non un CMS generalista né un clone di Laravel. Gestisce composizione, configurazione, ciclo di vita, registrazione dei servizi e orchestrazione dei componenti. Non conosce articoli, pagine, layout, identità editoriali o schema SQL. PHP 8.4+, strict typing e OOP rigorosa; KISS prevale sulla moltiplicazione delle astrazioni. Composer e interfacce PSR sono ammessi; componenti specialistici mantenuti sono preferiti alla riscrittura di protocolli o primitive sensibili. Nessun ORM o framework applicativo generalista.

Single-site e single-tenant nella fase corrente. Nessun marketplace remoto, nessuna compatibilità WordPress, nessun microservizio obbligatorio. Il kernel non deve diventare un progetto generalista separato prima di una necessità dimostrata.

## 2. Confini e dipendenze

```mermaid
flowchart TD
  ROOT[Composition root] --> K[Kernel]
  ROOT --> AD[Concrete adapters]
  ROOT --> MOD[Functional modules]
  HTTP[HTTP and CLI adapters] --> APP[Application contracts]
  MOD --> APP
  APP --> DOM[Domain models]
  APP --> PORT[Infrastructure ports]
  AD -. implements .-> PORT
  K --> KC[Kernel contracts]
  MOD --> KC
```

La composition root è l'unico punto di assemblaggio delle implementazioni. Il dominio dipende da PHP e contratti necessari, mai da PDO, HTTP, superglobali o container. Le dipendenze fra moduli passano per contratti pubblici dichiarati, non per classi interne. Gli adapter dipendono dai port, non viceversa. Il diagramma mostra dipendenze concettuali, non impone un package per ogni nodo.

| Componente | Responsabilità | Esclusioni |
|---|---|---|
| Kernel | boot, registrazione, lifecycle, shutdown | business logic, SQL |
| Configuration | schema, validazione, risoluzione fonti | segreti in repository |
| Container | DI esplicita, scope e factory | service locator nel dominio |
| Registry | identificazione di moduli e contributi | caricamento indiscriminato |
| Events | dispatch tipizzato | affidabilità distribuita implicita |
| HTTP | routing, middleware, error mapping | autorizzazione soltanto client-side |
| CLI | operazioni amministrative e diagnostica | bypass delle invarianti |
| Application modules | use case e policy | accesso a tabelle altrui |

## 3. Alberatura iniziale

```text
bootstrap/
  application.php
config/
public/
  index.php
bin/
  charta
packages/
  contracts/src/
  kernel/src/
    Bootstrap/
    Configuration/
    Container/
    Lifecycle/
    Registry/
    Events/
  http/src/
  extensions/src/
  i18n/src/
  shortcode/src/
modules/
  identity/src/
  authorization/src/
  content/src/
frontends/
  studio/
  next/
  classic/
tests/
  unit/
  contracts/
  integration/
  security/
```

Creare solo directory necessarie al primo incremento. Namespace proposto `ChartaVacua\\`; autoload PSR-4 tramite Composer. Package separabili, monorepo iniziale. `public/` unica document root; configurazione sensibile, codice custom, vendor e dati runtime non pubblici. In produzione codice in sola lettura ove possibile.

## 4. Bootstrap e lifecycle

```mermaid
flowchart TD
  A[Entrypoint] --> B[Validate environment and configuration]
  B --> C[Read approved installed manifests]
  C --> D[Resolve enabled dependency graph]
  D --> E[Register services and contributions]
  E --> F[Validate and freeze registries]
  F --> G[Boot enabled components]
  G --> H[Dispatch HTTP or CLI use case]
  H --> I[Release request resources]
```

Configurazione proposta: default versionati, configurazione installazione, override ambiente; precedenza documentata, valori tipizzati e fail-fast su errori. Nessun segreto nei messaggi diagnostici. La scoperta non esegue codice non ancora approvato. Ordine topologico stabile, conflitti e cicli rilevati prima del boot. Registrazione distinta dall'esecuzione; nessuna scrittura DB implicita nel costruttore o durante discovery. Migrazioni solo tramite operazioni esplicite e autorizzate. Fallimento di boot: nessuna esposizione parziale dell'applicazione; modalità recovery amministrativa separata, non endpoint anonimo.

Scope iniziali: singleton per durata dell'istanza del kernel, request per dati della richiesta, transient solo quando utile. Worker persistenti devono azzerare contesto, transazioni e riferimenti request-scoped fra job; non presumere la ricreazione del processo. Nessun contenitore globale mutabile.

```php
<?php
declare(strict_types=1);

/** Registers services and contributions without executing business operations. */
interface ModuleInterface
{
    public function register(ModuleRegistration $registration): void;

    /** Starts an enabled module after the registry has been validated. */
    public function boot(ModuleContext $context): void;
}
```

`ModuleRegistration` e `ModuleContext` sono port da definire; non devono esporre indiscriminatamente container, connessioni o segreti. Il composition root può usare PSR-11, non deve passarlo alle entità di dominio.

## 5. Moduli ed estensioni

Manifest dichiarativo con ID namespaced, versione, tipo, entrypoint, dipendenze, compatibilità, contributi, permessi richiesti e capability DB. Formato definitivo da ADR-003/008/013. Validazione schema e risoluzione dipendenze senza eseguire il package. Core riserva i propri namespace; collisioni rifiutate, non risolte con sovrascrittura silenziosa.

```mermaid
stateDiagram-v2
  [*] --> Discovered
  Discovered --> Validated
  Validated --> Installed
  Installed --> Enabled
  Enabled --> Disabled
  Disabled --> Enabled
  Disabled --> Uninstalled
  Installed --> Uninstalled
  Uninstalled --> [*]
```

Installazione/upgrade sotto lock amministrativo; verifica versione, integrità, licenza, dipendenze, migrazioni e compatibilità prima dell'abilitazione. Un'estensione disabilitata non registra route, listener, job, blocchi o shortcode eseguibili. Disabilitare una dipendenza richiesta da altri componenti richiede piano esplicito; fallimento lascia stato coerente e recuperabile. Uninstall preserva i dati; purge separato, con conferma, autorizzazione e verifica ownership. Nessun download ed esecuzione arbitraria durante una richiesta pubblica.

### 5.1 Funzioni custom

`extensions/custom/bootstrap.php` è entrypoint opt-in per adattamenti locali, indipendente dal tema. Classi OOP e callable tipizzati registrano azioni, filtri e shortcode. Usare lo stesso registry e lifecycle delle estensioni, senza un secondo motore. CLI di recovery può disabilitare il caricamento prima del bootstrap normale. Vietati editor PHP web, `eval`, upload eseguibili o codice memorizzato come contenuto. Codice custom e temi PHP sono fidati; i permessi del manifesto non sono una sandbox.

### 5.2 Eventi, azioni e filtri

Eventi immutabili, tipizzati, con identificatore, versione e contesto minimo; listener ordinati deterministicamente, senza dipendenze nascoste. Le azioni eseguono comportamenti; i filtri restituiscono un valore conforme al contratto, senza alterare la policy di sicurezza. Eventi che rappresentano un commit vengono emessi dopo commit o registrati in outbox nella stessa transazione. Non promettere exactly-once; handler asincroni idempotenti. Un listener non fidato o di terzi non può decidere se una cancellazione core sia autorizzata. Definire error policy per ogni hook; eccezioni non inghiottite silenziosamente.

## 6. HTTP, CLI e Swagger (R01)

Adottare componenti minimi PSR-7/15/17, routing semplice, PSR-18 per client HTTP ove necessario. Non riscrivere parser HTTP o protocolli complessi. Pipeline proposta: normalizzazione request e correlation ID, limiti dimensione, routing, autenticazione, autorizzazione per operazione e risorsa, parsing/validazione, use case, serializzazione/error mapping. CSRF per sessioni browser e CORS esplicito; protezioni collocate prima dell'azione mutativa. Errori esterni privi di stack trace, codice stabile e messaggio localizzato. 401/403/404 coerenti con policy anti-enumerazione. Rate limit su login e operazioni sensibili.

`/api/v1` proposto; OpenAPI 3.x, `docs/api/openapi.yaml` come contratto, Swagger UI con specifica assemblata dai moduli e validata. Endpoint amministrativi documentati ma accessibili secondo policy; Swagger non conferisce privilegi. Nessun token persistente o endpoint mutativo invocato automaticamente. CI confronta route, schemi, security declarations e risposte osservate con la spec; breaking change richiede ADR e strategia di versione/deprecazione. CLI e renderer PHP riusano use case, non effettuano chiamate HTTP artificiali né saltano autorizzazioni.

## 7. Identity, RBAC e contesto (R11–R12)

Moduli identity e authorization distinti dal kernel. Il kernel riceve un principal verificato, non interpreta password o assertion SAML. Login locale con `password_hash`/`password_verify`, preferenza Argon2id ove disponibile e parametri verificati; sessioni sicure, revoca, rate limiting, recupero credenziali con token monouso. OIDC Authorization Code + PKCE, verifica issuer/audience/state/nonce e firma; SAML 2.0 tramite libreria mantenuta, verifica firma, audience, recipient, scadenze, correlazione e replay. Nessuna implementazione domestica dei protocolli. Linking account esplicito con identificatore stabile issuer/subject, mai sulla sola email. Mapping gruppi esterni controllato da policy locale; nessuna elevazione automatica.

RBAC default deny; permessi namespaced, ruoli assegnati esplicitamente, controllo server-side su risorsa e operazione, proprietà/visibilità come ulteriori policy. Le interfacce pubbliche non accettano un ruolo dichiarato dal client come prova di autorizzazione. Test negativi di escalation, IDOR, revoca e cross-resource. Contesto request-scoped tipizzato per principal, locale e correlation ID. Preparare confini per futuro site/tenant senza introdurre oggi tenant ID fittizi, filtri tenant o amministrazione multisite. La topologia futura richiede ADR-005 e threat model.

## 8. Shortcode e rendering (R03–R05)

Registry shortcode core/custom comune: ID namespaced, schema attributi, handler, policy, output tipizzato. Parser deterministico con limiti di input, nesting, espansione e ricorsione; preservare sorgente sconosciuta, segnalare errore di preview senza eseguire codice. Vietati `eval`, SQL arbitrario e handler scelti dall'utente per nome di classe. Output HTML sicuro e rappresentazione strutturata per frontend indipendenti; cache solo con dipendenze e varianti esplicite. Sintassi `[cv:gallery]` illustrativa, da RFC.

Studio è client web API-first, con React/TypeScript/Tailwind come riferimento. Separare documenti content, layout, design token, blocchi e artefatti renderizzati. Formato JSON a blocchi proposto, versionato e migrabile; schema e conformance fixtures da ADR-006/014. Blocchi hanno schema, editor e renderer, ma niente dipendenza da React nel backend. Preview protetta, pubblicazione atomica della revisione, rendering incrementale, cache per revisione e invalidazione selettiva. HTML semantico, accessibilità, DOM contenuto, CSS deduplicato, JS soltanto necessario; nessun editor runtime obbligatorio sul sito pubblico. Parità semantica dei renderer Next.js e classico PHP verificata con fixture; budget numerici dopo baseline riproducibile. Editor completo è milestone successiva, non responsabilità del kernel.

## 9. I18n e osservabilità (R14)

Cataloghi JSON UTF-8 rigorosi, namespace per proprietario, locale BCP 47, fallback esplicito e ICU/CLDR attraverso componenti mantenuti. Rifiutare chiavi duplicate prima della decodifica ordinaria che potrebbe sovrascriverle. Validare placeholder, plurali e override; nessun testo utente hardcoded. Codici errore API stabili indipendenti dalla lingua. Locale distinto da site e tenant. Supporto RTL e formati locali da verificare. Traduzioni editoriali: RFC distinta dai cataloghi UI.

Log strutturati PSR-3, correlation ID, redazione segreti e dati personali; metriche e tracing OpenTelemetry opzionali. Nessuna telemetria remota obbligatoria. Liveness non dipende da servizi esterni; readiness segnala impossibilità di servire richieste senza rivelare configurazioni. Test del comportamento a DB indisponibile.

## 10. Criteri di accettazione iniziali

| ID | Verifica |
|---|---|
| K01 | Bootstrap riproducibile HTTP/CLI, config invalida fallisce in modo sicuro |
| K02 | Dipendenze circolari, ID duplicati e versioni incompatibili respinti |
| K03 | Modulo disabilitato non esegue contributi; recovery CLI verificato |
| K04 | Container non raggiungibile da domain model; nessuna dipendenza circolare |
| K05 | Contratti HTTP e Swagger validati, errori privi di informazioni sensibili |
| K06 | RBAC default deny e controlli server-side; slice pre-auth non pubblica |
| K07 | Cataloghi JSON verificati, fallback e pluralizzazione testati |
| K08 | Worker/request scope senza contaminazione fra richieste |
| K09 | Nessun accesso diretto a repository core da estensioni pubbliche |
| K10 | Core/custom shortcode con test malicious input e disabilitazione |
| K11 | Test di preview/publish e parità semantica renderer per fixture |

M0: bootstrap, contratti minimi, CI e threat model. M1: slice content su PostgreSQL, CLI/API locale, i18n e Swagger. M2: sicurezza, identity/RBAC/SSO, driver alternativi. M4–M5: editor ed estensioni. Evitare di implementare l'intera tabella prima di validare la prima slice.

## 11. ADR da chiudere

ADR-003 lifecycle e API pubbliche; ADR-005 tenancy futura; ADR-006 documento canonico; ADR-007 identity e RBAC; ADR-008 trust model; ADR-010 OpenAPI; ADR-013 funzioni/shortcode; ADR-014 editor/rendering; ADR-015 i18n. Le librerie concrete, il formato manifest, gli endpoint esatti e le firme dei contratti sono ancora da validare. Nessuna implementazione o benchmark effettuati in questa specifica.
