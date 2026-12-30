# Daggerheart Italia – Campaign Book

Applicazione web collaborativa per gestire la conoscenza condivisa e le note di worldbuilding per campagne di [Daggerheart](https://www.daggerheart.com/): una wiki condivisa, mappe interattive con segnaposto e note di sessione, pensata per Game Master e giocatori di una stessa campagna. L'interfaccia è in italiano, con tema scuro e stile "glass".

## Funzionalità

### Campagne e ruoli
- Creazione di campagne e dashboard con l'elenco delle proprie campagne.
- Due ruoli: **GM** e **Giocatore**. Solo il GM modifica la campagna (membri, mappe, cestino, ecc.).
- Ingresso tramite **codici invito** distinti per GM e giocatori, anche con link diretto (`/join/{codice}`).
- Gestione dei membri: cambio ruolo e rimozione.
- Chi non è proprietario può **abbandonare** una campagna.
- Il proprietario può **eliminarla definitivamente**, con tutti i contenuti e le immagini delle mappe, riscrivendone il nome per conferma.

### Account
- Pagina "Il tuo account" per cambiare password o eliminare l'account.
- Il cambio password disconnette gli altri dispositivi.
- Chi possiede campagne deve eliminarle prima di eliminare l'account. Pagine, note e mappe aggiunte alle campagne altrui restano al gruppo, senza autore.

### Wiki
- Pagine in **Markdown** organizzate per categoria (Personaggi & PNG, Luoghi & Città, Fazioni & Gilde, Oggetti & Reliquie, Lore & Storia, Mostri & Minacce, Altro).
- **Cronologia delle revisioni**, riservata al GM, con ripristino di una versione precedente e compattazione delle revisioni.
- **Modifica esclusiva con coda FIFO**: una sola sessione può modificare una pagina alla volta; gli altri utenti possono accodarsi e ricevono il turno tramite un'offerta da accettare.
- Il lock è mantenuto con heartbeat, è riconosciuto tra schede dello stesso browser e può essere forzato dal GM quando necessario. Il turno scade automaticamente se non viene rinnovato.
- Il ripristino di una revisione riapre la pagina nell'editor, così il contenuto può essere verificato o modificato prima del salvataggio.
- Eliminazione "morbida" con ripristino dal cestino.
- Creazione di una pagina direttamente da un segnaposto della mappa.
- **Esportazione** della campagna in Markdown.

### Mappe interattive
- Più mappe per campagna, caricate come immagine (fino a 50 MB) con upload a frammenti da 1 MB, per aggirare i limiti di dimensione di Apache/PHP, e con una mappa predefinita.
- Al caricamento le immagini vengono ridotte a 2048 px di lato lungo e convertite in **WebP**. Le GIF restano invariate; oltre 40 megapixel l'immagine viene rifiutata.
- Ogni utente ha 300 MB di spazio per le mappe, comprese quelle nel cestino.
- Riquadro a dimensione fissa ("Adatta"); zoom 50–300% con scroll in entrambe le direzioni.
- Trascinamento con il tasto sinistro per spostare la mappa.
- **Nuovo segnaposto** con tasto destro o doppio clic sulla mappa.
- Segnaposto con titolo, descrizione, colore (modificabile dal popup) e collegamento opzionale a una pagina wiki.
- Trascinamento dei segnaposto per riposizionarli, con possibilità di **bloccarli** (il blocco è applicato anche lato server).
- Le posizioni sono salvate in percentuale, quindi restano corrette a qualsiasi zoom o dimensione.
- Elenco dei segnaposto e interruttore per mostrare/nascondere le etichette.

### Note di sessione
- Note in Markdown per sessione, con possibilità di fissarle in alto.
- La bozza di una nuova nota è conservata nel browser finché la nota non viene pubblicata.
- Eliminazione con ripristino dal cestino.
- Aggiornamento incrementale tra gli utenti della campagna, senza ricaricare la pagina e senza sovrascrivere una bozza o una modale aperta.

### Sincronizzazione collaborativa
- Le modifiche a note e segnaposto vengono distribuite tramite eventi incrementali versionati per campagna.
- I segnaposto spostati sulla mappa vengono aggiornati senza interrompere un trascinamento locale.
- Dopo lo svuotamento del cestino viene avviata una nuova generazione di sincronizzazione; i client possono quindi riallinearsi tramite snapshot paginati.
- I cursori di sincronizzazione sono cifrati e includono la generazione e la versione elaborate dal client.

### Cestino
- Pagine wiki, segnaposto e note eliminati finiscono nel cestino e possono essere ripristinati o svuotati definitivamente dal GM.

## Stack tecnico
- **PHP 8.4** e **Laravel 13**
- **Blade**, **Alpine.js** e **Tailwind CSS 4**, compilati con **Vite**
- Test con **PHPUnit** e, per il browser, **Pest** con **Playwright**; formattazione con **Laravel Pint**
- Sviluppo con **Laravel Sail** (Docker); SQLite come database predefinito in `.env.example`

## Sviluppo locale

```bash
cp .env.example .env
vendor/bin/sail up -d
vendor/bin/sail composer install
vendor/bin/sail artisan key:generate
vendor/bin/sail artisan migrate
vendor/bin/sail npm install
vendor/bin/sail npm run dev
```

Se `vendor/` non esiste ancora, installa prima le dipendenze con un container Composer temporaneo (vedi la documentazione di Sail).

### Test e qualità

```bash
vendor/bin/sail artisan test --compact
vendor/bin/sail bin pint --dirty --format agent
vendor/bin/sail bin phpstan analyse --memory-limit=1G
vendor/bin/sail npm run build
```

PHPStan (con Larastan, livello 5) non ha segnalazioni aperte né eccezioni: qualsiasi errore è nuovo e va corretto prima del commit.

### Test nel browser

I test in `tests/Browser` usano Pest e Playwright. Prima di eseguirli la prima volta, e dopo ogni cambio di versione di Playwright, installa le librerie di sistema e Chromium nel container:

```bash
vendor/bin/sail exec -u root laravel.test npx playwright install-deps chromium
vendor/bin/sail npx playwright install chromium
```

Le librerie di sistema vanno reinstallate anche quando il container viene ricreato. Poi esegui un file alla volta:

```bash
vendor/bin/sail pest tests/Browser/CampaignBrowserTest.php
```

Se dopo un'esecuzione restano processi di Pest, Playwright o Chromium nel container, `scripts/browser-procs.sh` li elenca e `scripts/browser-procs.sh --kill` li termina.

#### Non aggiornare Playwright oltre la 1.61.1

`playwright` e `@playwright/test` sono fissati alla versione esatta **1.61.1**, senza `^`. Con Pest 4 non vanno portati alla 1.62 o successive: un test che cerca un elemento inesistente resterebbe bloccato all'infinito, invece di fallire.

- **Causa:** dalla 1.62 Playwright legge il timeout delle azioni dai `metadata` del messaggio, mentre `pest-plugin-browser` 4.3.1 lo invia solo nei `params`.
- **Riferimento:** [pestphp/pest#1908](https://github.com/pestphp/pest/issues/1908), chiusa perché non riproducibile con Pest 5.
- **Quando togliere il vincolo:** con il passaggio a Pest 5, che richiede PHPUnit 13. `pest-plugin-browser` 5.3.0 invia il timeout in entrambi i campi.

Un elemento mancante impiega comunque 30–60 secondi a far fallire il test: il timeout in `tests/Pest.php` è di 15 secondi e il plugin ripete i tentativi.

## Struttura

| Percorso | Contenuto |
| --- | --- |
| `app/Models` | `Campaign`, `CampaignMap`, `MapPin`, `WikiPage`, `WikiPageRevision`, `SessionNote`, `User` |
| `app/Http/Controllers` | Campagne, mappe, segnaposto, wiki, note, autenticazione |
| `app/Policies` | Autorizzazioni GM / Giocatore |
| `resources/views/campaigns/partials` | Schede della campagna: wiki, mappa, note, membri, cestino |
| `routes/web.php` | Tutte le rotte (autenticate tranne landing, login e registrazione) |
| `docs/implementation-plan.md` | Piano di implementazione originale |

## Deploy

In produzione l'app gira su un normale stack PHP (Apache/Nginx) senza Docker. Lo script [`scripts/deploy.sh`](scripts/deploy.sh) aggiorna il codice, installa le dipendenze, esegue le migrazioni e rigenera le cache.

### Requisiti e configurazione

- **GD con supporto WebP** nel PHP usato dal sito (di solito il pacchetto `php8.4-gd`). Se manca, il caricamento funziona ma le mappe non vengono ridotte né convertite, senza avvisi. Dalla riga di comando si controlla così; il PHP del sito (FPM) può avere estensioni diverse:

  ```bash
  php -r 'var_dump(gd_info()["WebP Support"] ?? false);'
  ```

- Variabili del file `.env`:

| Variabile | Valore | Uso |
| --- | --- | --- |
| `APP_LOCALE` | `it` | Lingua di errori dei moduli, pagine di errore ed email |
| `MAP_STORAGE_QUOTA_MB` | `300` (predefinito) | Spazio per le mappe di ciascun utente, in MB |
| `MAP_MAX_DIMENSION` | `2048` (predefinito) | Lato lungo massimo delle mappe caricate, in pixel |
