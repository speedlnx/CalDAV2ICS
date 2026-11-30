# CalDAV2ICS Bridge

Applicazione web multiutente in **PHP 8.2+** che si autentica verso uno o più calendari **CalDAV** protetti da credenziali (es. **Tweppy**, Nextcloud, Baïkal, Radicale, Fastmail) e pubblica un feed **ICS (RFC 5545)** in **sola lettura**, sempre sincronizzato via cron, importabile su **Google Calendar** tramite *"Da URL"*.

Progettata per hosting gestiti **CloudPanel (Nginx + PHP-FPM + MySQL/MariaDB)** senza permessi di root e senza demoni persistenti.

---

## Funzionalità principali

- **Multiutente con isolamento completo**: registrazione/login con `password_hash(..., PASSWORD_ARGON2ID)` (fallback automatico su `PASSWORD_BCRYPT`), sessioni rigorose (`session_regenerate_id(true)`, cookie `HttpOnly`, `Secure`, `SameSite=Lax`, prefisso `__Host-` su HTTPS), protezione anti-enumerazione su login e registrazione.
- **N connessioni CalDAV per utente**: URL server, username, password/app-password e nome calendario/collection (con discovery RFC 4791 automatico se necessario).
- **Test connessione CalDAV**: verifica autenticazione, discovery collection e conteggio eventi con messaggi di errore chiari e sanitizzati.
- **Feed ICS pubblico in sola lettura (`/ics/<token>.ics`)**:
  - Token casuale da 256 bit (`random_bytes(32)` → 64 caratteri esadecimali), non derivabile dall'ID utente.
  - `Content-Type: text/calendar; charset=utf-8`
  - Validazione e generazione RFC 5545 tramite `sabre/vobject` con `METHOD:PUBLISH`, `X-WR-CALNAME`, `NAME`, `REFRESH-INTERVAL;VALUE=DURATION:PT15M`, `X-PUBLISHED-TTL:PT15M`, `ETag` e gestione `If-None-Match` (`304 Not Modified`).
  - Rifiuta qualsiasi metodo HTTP diverso da `GET`/`HEAD` (`405 Method Not Allowed`).
- **Sincronizzazione periodica + manuale**: script CLI `bin/sync.php` con `flock()` anti-sovrapposizione per cron ogni 15 minuti + pulsante **"Sincronizza ora"** nella dashboard.
- **Sicurezza**:
  - Credenziali CalDAV cifrate a riposo con **libsodium** (`sodium_crypto_secretbox`), chiave a 32 byte in `.env` fuori dalla document root.
  - Query **PDO** con prepared statement (`ATTR_EMULATE_PREPARES => false`).
  - Protezione CSRF su tutti i form `POST`, escape HTML su tutte le viste, CSP restrittiva (`script-src 'self'`), rate limiting su `/login`, `/register` e `/ics/*.ics`.
  - Validazione URL anti-SSRF (richiede HTTPS e blocca IP privati/loopback in produzione).
  - Log di sincronizzazione sanitizzati (`LogSanitizer` rimuove password, username e header sensibili).

---

## Struttura del progetto

```text
caldav2ics-bridge/
├── bin/
│   ├── generate-key.php        # Genera APP_ENCRYPTION_KEY (32 byte libsodium)
│   ├── migrate.php             # Applica config/schema.sql su MySQL/MariaDB
│   └── sync.php                # Job CLI per cron (con flock anti-race)
├── config/
│   └── schema.sql              # Schema DB (users, caldav_connections, sync_logs, rate_limits)
├── deploy/
│   ├── cloudpanel-cron.txt     # Esempio cron CloudPanel (ogni 15 minuti)
│   └── cloudpanel-nginx.conf   # Configurazione Nginx vhost per CloudPanel
├── public/                     # UNICA directory esposta come Document Root
│   ├── assets/
│   │   ├── app.js
│   │   └── style.css
│   └── index.php               # Front controller
├── src/
│   ├── Auth/                   # AuthService, SessionManager, UserRepository
│   ├── Caldav/                 # CaldavClient (sabre/dav), CaldavClientInterface, DTO
│   ├── Connection/             # ConnectionRepository, ConnectionService
│   ├── Ics/                    # IcsController, IcsGenerator (sabre/vobject), IcsStorage
│   ├── Support/                # Config, Crypto, Csrf, Database, Http*, RateLimiter, LogSanitizer, UrlValidator, View
│   ├── Sync/                   # SyncLogRepository, SyncResult, SyncService
│   └── Web/                    # AppController (dashboard, CRUD, test connessione)
├── storage/
│   ├── ics/                    # File .ics generati (fuori dalla web root)
│   └── logs/                   # Log cron e sync.lock (fuori dalla web root)
├── templates/                  # Viste PHP responsive
├── tests/                      # Test PHPUnit (ICS conversion, isolamento, auth/crypto, endpoint)
├── .env.example
├── composer.json
└── phpunit.xml
```

---

## Requisiti di sistema

- **PHP 8.2+** (consigliato 8.2 / 8.3 / 8.4 su CloudPanel)
- Estensioni PHP: `pdo_mysql`, `curl`, `mbstring`, `sodium`, `openssl`, `simplexml`, `dom`, `xml`
- **MySQL 8.0+** o **MariaDB 10.6+**
- **Composer**
- **HTTPS** attivo (Let's Encrypt via CloudPanel)

---

## Installazione passo-passo su CloudPanel

### 1. Crea il sito PHP su CloudPanel
1. Accedi al pannello CloudPanel → **Sites** → **+ Add Site** → **Create a PHP Site**.
2. Imposta il dominio (es. `caldav.tuodominio.it`), seleziona PHP **8.2+** e crea il sito.
3. Imposta la **Document Root** su:
   `/home/<user>/htdocs/<dominio>/public`
4. Attiva il certificato SSL **Let's Encrypt** dalla scheda **SSL/TLS** del sito.

### 2. Crea il database MySQL/MariaDB
1. In CloudPanel → **Databases** → **+ Add Database** (oppure dalla scheda **Databases** del sito).
2. Crea database `caldav2ics`, utente e password dedicata.

### 3. Carica il codice e installa le dipendenze (via SSH come utente del sito)
```bash
cd /home/<user>/htdocs/<dominio>
# Carica i file del repository nella cartella del sito, poi:
composer install --no-dev --optimize-autoloader
```

### 4. Configura `.env` e genera la chiave di cifratura
```bash
cp .env.example .env
chmod 640 .env
php bin/generate-key.php
```
Copia l'output `APP_ENCRYPTION_KEY=base64:...` dentro `.env` insieme a `APP_URL=https://caldav.tuodominio.it` e alle credenziali `DB_*`.

Assicurati che `storage/ics` e `storage/logs` siano scrivibili dall'utente PHP-FPM/cron:
```bash
chmod 750 storage storage/ics storage/logs
```

### 5. Crea le tabelle del database
```bash
php bin/migrate.php
```

### 6. Configura Nginx Vhost su CloudPanel
1. In CloudPanel → **Sites** → `<dominio>` → **Vhost**, verifica che la root punti a `.../public` e aggiungi le regole di routing e sicurezza da `deploy/cloudpanel-nginx.conf` (in particolare il blocco `location ~ /\.` e `limit_except GET HEAD` su `/ics/`).
2. Verifica la configurazione dal pannello CloudPanel (Nginx test & reload).

### 7. Configura il Cron Job ogni 15 minuti
In CloudPanel → **Sites** → `<dominio>` → **Cron Jobs** → **Add Cron Job**:
- **Schedule**: `*/15 * * * *`
- **Command**:
  ```bash
  /usr/bin/php /home/<user>/htdocs/<dominio>/bin/sync.php >> /home/<user>/htdocs/<dominio>/storage/logs/cron.log 2>&1
  ```

---

## Collegare Tweppy e importare in Google Calendar

1. Registrati ed entra su `https://caldav.tuodominio.it`.
2. Clicca **+ Nuova connessione**.
3. Inserisci:
   - **Nome visualizzato**: es. `Calendario Tweppy`
   - **URL Server CalDAV**: l'URL HTTPS CalDAV fornito da Tweppy (puoi inserire l'URL diretto della collection oppure l'endpoint principale; in quest'ultimo caso il client esegue la discovery automatica).
   - **Nome calendario / Collection**: se l'account Tweppy ha più calendari, indica il nome esatto della collection (oppure premi **Testa connessione CalDAV** lasciandolo vuoto per vedere l'elenco dei calendari rilevati).
   - **Username** e **Password / App-password**.
4. Premi **Testa connessione CalDAV** per verificare credenziali ed eventi rilevati, poi **Salva e sincronizza**.
5. Dalla dashboard copia l'**URL Feed ICS** (`https://caldav.tuodominio.it/ics/<token>.ics`).
6. Apri **Google Calendar** (web) → nella colonna sinistra clicca **+** accanto a **Altri calendari** → **Da URL** → incolla l'URL ICS → **Aggiungi calendario**.

> **Nota sul polling di Google Calendar**: Google Calendar aggiorna i calendari sottoscritti da URL con una cadenza autonoma (generalmente ogni poche ore), mentre il tuo server aggiorna il file ICS ogni 15 minuti grazie al cron. Puoi forzare l'aggiornamento lato server in qualsiasi momento con il pulsante **Sincronizza ora**.

---

## Esecuzione dei test (sviluppo)

In ambiente con `require-dev` installato (`composer install`):
```bash
./vendor/bin/phpunit
```
I test usano SQLite in-memory (nessun DB MySQL richiesto per i test unitari) e coprono:
- Conversione CalDAV → RFC 5545 ICS (`IcsGeneratorTest`)
- Isolamento multiutente e revoca/rigenerazione token (`UserIsolationTest`)
- Sincronizzazione end-to-end con sanitizzazione errori ed endpoint ICS in sola lettura (`SyncAndReadOnlyFeedTest`)
- Cifratura `libsodium` e autenticazione anti-enumerazione (`CryptoAndAuthTest`)
