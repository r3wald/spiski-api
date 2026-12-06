# Spiski Sync API

Backend zur Synchronisierung der Listen der Spiski-App und ihrer Einträge zwischen mehreren Geräten desselben Nutzers. Die App verwaltet Listen aller Art (Einkaufslisten, Todo-Listen, Checklisten …); der Server unterscheidet sie nicht.

Das fachliche Konzept – Datenmodell, Sync-Protokoll, Konfliktauflösung, Sicherheits- und Datenschutzentscheidungen – steht in [CLAUDE.md](CLAUDE.md). Diese Datei beschreibt nur den Betrieb.

## Umgebungen

| Umgebung | Wo | `APP_ENV` | Datenbank | Konfiguration | URL / Port | Wer nutzt sie |
|---|---|---|---|---|---|---|
| Entwicklung | lokal, `compose.yaml` | `dev` | Service `postgres` (Volume) | `.env`, `.env.dev`, `.env.local` | `http://localhost:8081` | lokale Entwicklung, App mit `API_BASE_URL` |
| Test | lokal, `compose.yaml` | `test` | Service `postgres_test` (tmpfs) | `.env.test` | – | `make test`, CI |
| Staging | Server, `~/spiski-dev` | `prod` | Compose-Projekt `spiski-staging` | `.env.staging` | `https://spiski-dev.r3wald.net` → `127.0.0.1:8082` | Dev-App „Spiski (dev)“, Integrationstests |
| Produktion | Server, `~/spiski` | `prod` | Compose-Projekt `spiski-prod` | `.env.prod` | `https://spiski.r3wald.net` → `127.0.0.1:8081` | Release-App, Web-App |

Staging und Produktion laufen mit demselben `compose.prod.yaml`, aber in getrennten Verzeichnissen und Compose-Projekten: eigene Container, eigenes Netz, eigene Datenbank, eigene Secrets, eigener Image-Tag (`spiski-api:staging` bzw. `:prod`). Deployt wird mit `./update-staging.sh` bzw. `./update-prod.sh`, siehe Abschnitt „Server“.

## Schnellstart

```bash
make build       # Images bauen
make up          # Stack starten
make migrate     # Schema anlegen
curl localhost:8081/v1/health
```

Die API hört auf `http://localhost:8081`. Ein Sync-Request braucht nichts weiter als eine selbst erzeugte UUID als Bearer-Token – der zugehörige Account entsteht beim ersten Kontakt:

```bash
ACCOUNT=$(uuidgen | tr 'A-Z' 'a-z')
CLIENT=$(uuidgen | tr 'A-Z' 'a-z')

curl -s -X POST localhost:8081/v1/sync \
  -H "Authorization: Bearer $ACCOUNT" \
  -H 'Content-Type: application/json' \
  -d "{\"since\": 0, \"clientId\": \"$CLIENT\"}"
```

## Befehle

| Befehl | Zweck |
|---|---|
| `make up` / `make down` | Stack starten / stoppen |
| `make migrate` | Migrations anwenden |
| `make diff` | Migration aus geänderten Entities erzeugen |
| `make test` | Testsuite gegen PostgreSQL |
| `make stan` | PHPStan Level 6 |
| `make lint` / `make analyze` | Mago-Linter / Mago-Analyse |
| `make fmt` / `make fmt-check` | Code mit Mago formatieren / prüfen, ob er formatiert ist |
| `make mago` | Alle Mago-Prüfungen (Format, Lint, Analyse) |
| `make fix` | Sichere Auto-Fixes von Mago anwenden, Code formatieren, behobene Befunde aus den Baselines entfernen |
| `make openapi` | `openapi.yaml` neu erzeugen |
| `make check` | Mago + PHPStan + Tests + OpenAPI-Diff + Admin-Oberfläche (wie die CI) |
| `make admin-build` / `admin-dev` / `admin-check` | Admin-Oberfläche bauen / Dev-Server / Typprüfung und Tests, siehe Abschnitt „Admin-Oberfläche“ |
| `make backup` | Dump der Entwicklungsdatenbank nach `./backups` |
| `make prod-up` / `prod-migrate` / `prod-backup` | Produktions-Stack, siehe Abschnitt „Server" |
| `make staging-up` / `staging-migrate` / `staging-backup` | Staging-Stack, dasselbe für Staging |

`make help` listet alles auf. Jedes Target funktioniert auf dem Host und im Container. Auf dem Host laufen die PHP-Targets per `docker compose exec` im `php`-Container und starten den Stack vorher selbst (`make up`, wartet bis alle Dienste healthy sind); im Container selbst oder in GitLab CI laufen sie direkt, `up` ist dort ein No-op. Targets, die Docker steuern (`build`, `down`, `logs`, `prod-*`, `staging-*`), brechen im Container mit einem Hinweis ab.

### Mago

[Mago](https://mago.carthage.software/) prüft den Code zusätzlich zu PHPStan: Formatierung (`mago format`), Lint-Regeln (`mago lint`, mit den Integrationen Symfony, PHPUnit und Doctrine) und eine eigene statische Analyse (`mago analyze`). Konfiguration in `mago.toml`; installiert als Composer-Dev-Abhängigkeit `carthage-software/mago` (der Wrapper `vendor/bin/mago` lädt die passende Binärdatei beim ersten Aufruf).

- **Formatierung ist verbindlich:** `make fmt` vor dem Commit, `make fmt-check` (und die CI) schlägt sonst fehl.
- **Schranke:** Jeder neue Befund ab Stufe *warning* lässt `make check` und die CI scheitern; reine Hinweise (*help*, *note*) nicht.
- **Baselines:** Der Bestand bei der Einführung steht in `mago-lint-baseline.toml` (vor allem Komplexitätsmetriken wie `too-many-methods`, `cyclomatic-complexity`) und `mago-analysis-baseline.toml` (gemischte Typen aus `json_decode` im Request-Parser und in den Tests, veraltete swagger-php-Attribute). Wer einen davon behebt, räumt mit `make mago-baseline-prune` auf. Eine Baseline nicht einfach neu erzeugen (`--generate-baseline`): Das würde auch neue Befunde verstecken.
- **Angepasste Regeln:** `assertion-style` erwartet `self::assertX()` (Projektkonvention), `literal-named-argument` ist aus, `no-literal-password` gilt nicht für Tests (feste Test-Tokens).
- **Offen:** `OA\JsonContent` und `OA\Schema` sind seit swagger-php 7 veraltet (Ersatz `OpenApi\Spec\MediaType\Json` bzw. `OpenApi\Spec\Schema`, entfernt in 8.0). Die 64 Fundstellen in den Controllern stehen in der Baseline.

## Endpunkte

| Methode | Pfad | Auth |
|---|---|---|
| `POST` | `/v1/sync` | Bearer |
| `DELETE` | `/v1/me` | Bearer |
| `POST`, `GET` | `/v1/lists/{id}/invites` | Bearer (Einladung mit Rechten anlegen, offene auflisten) |
| `DELETE` | `/v1/lists/{id}/invites/{code}` | Bearer (offene Einladung zurückziehen) |
| `POST` | `/v1/short-invites/{shortId}`, `/v1/short-invites/{shortId}/join` | Bearer (Kurzlink abrufen bzw. einlösen, mit Nachweis) |
| `GET` | `/j` | – (statische Seite, Kurzlink; alles Weitere steht hinter `#`) |
| `POST` | `/v1/lists/{id}/share`, `/v1/lists/{id}/share/renew` | Bearer (für ältere Apps: Einladung mit allen Rechten) |
| `DELETE` | `/v1/lists/{id}/share`, `/v1/lists/{id}/membership` | Bearer |
| `POST` | `/v1/shares/{code}` | Bearer |
| `GET` | `/v1/me/encryption` | Bearer (Header `X-Spiski-Protocol: 2`) |
| `POST` | `/v1/me/encryption/begin`, `/v1/me/encryption/commit` | Bearer (Header `X-Spiski-Protocol: 2`) |
| `GET` | `/join/{code}` | – (statische Seite, Teilen-Link) |
| `GET` | `/.well-known/assetlinks.json` | – (Android App Links) |
| `GET` | `/v1/health` | – |
| `GET` | `/status.json`, `/status.html` | – (Statusseite, siehe unten) |
| `GET` | `/` | – |
| `GET` | `/admin/` | nein (statische Vue-App, ohne Daten) |
| `GET` | `/v1/admin/lists`, `/v1/admin/lists/{id}`, `/v1/admin/owners` | Admin-Token |
| `DELETE` | `/v1/admin/lists/{id}`, `/v1/admin/items/{id}` | Admin-Token (Liste bzw. Eintrag löschen) |

`/` liefert eine statische Startseite (`public/index.html`, dazu `public/robots.txt`). FrankenPHP liefert sie direkt aus, ohne PHP – siehe `handle /` in `docker/frankenphp/Caddyfile` und `Caddyfile.prod`. Alle anderen Pfade außerhalb von `/v1` landen weiterhin bei Symfony und ergeben dort einen 404.

Die vollständige Beschreibung liegt als [openapi.yaml](openapi.yaml) im Repo und wird in der CI gegen den Code geprüft. Im dev-Environment ist sie zusätzlich unter `/api/doc.json` abrufbar.

## Umgebung

| Variable | Bedeutung |
|---|---|
| `DATABASE_URL` | PostgreSQL-DSN |
| `APP_ENV` | `dev`, `test` oder `prod` |
| `APP_SECRET` | Symfony-Secret |
| `ADMIN_TOKEN` | Token für die Admin-Oberfläche, mindestens 32 Zeichen. Leer oder kürzer = Admin-Zugang abgeschaltet |
| `SPISKI_CLOCK_SKEW_TOLERANCE` | Sekunden, die ein `updatedAt` in der Zukunft liegen darf, bevor der Server es kappt (Default 300) |
| `SPISKI_ENCRYPTION_DEADLINE` | Frist für die Umstellung auf Verschlüsselung, ISO-Datum (z. B. `2027-01-31T00:00:00Z`); leer = keine Frist. Erst setzen, wenn die App mit Verschlüsselung veröffentlicht ist – siehe „Verschlüsselung“ |

Achtung: `APP_ENV` und `DATABASE_URL` sind bewusst **nicht** im `php`-Service der `compose.yaml` gesetzt. Echte Umgebungsvariablen haben in Symfony Vorrang vor `.env`-Dateien; gesetzt würden sie `.env.test` aushebeln und den Testlauf auf die Entwicklungsdatenbank lenken, die er zwischen den Tests per `TRUNCATE` leert.

## Statusseite

`/status.json` und `/status.html` zeigen den Zustand der Anwendung, **ohne Anmeldung**. Beide liefern dieselben Daten; die HTML-Seite kommt ohne JavaScript aus und lädt sich alle 60 Sekunden neu.

| Bereich | Inhalt |
|---|---|
| `status` | `ok`, `degraded` (Migrationen ausstehend) oder `down` (Datenbank nicht erreichbar) |
| `api` | `version` – Version der API, dieselbe wie `info.version` in `openapi.yaml`; `revision` – Git-Commit, `-dirty` bei uncommitteten Änderungen; `deployedAt` |
| `database` | erreichbar ja/nein, Antwortzeit in ms |
| `migrations` | Schema aktuell oder Zahl ausstehender Migrationen, zuletzt angewendete Migration |
| `statistics` | Summen: Konten (gesamt, aktiv in 24 h / 7 / 30 Tagen), Listen (aktiv, gelöscht, geteilt), Einträge (aktiv, archiviert), Mitgliedschaften |

HTTP-Status ist `503` bei `down`, sonst `200` – ein externer Monitor muss nur den Statuscode prüfen. Antworten sind `no-store`; `/status.json` erlaubt CORS (`*`). Höchstens 60 Anfragen pro Minute und IP, danach `429`.

**Version.** Die API-Version steht an genau einer Stelle, dem Parameter `spiski.api_version` in `config/services.yaml`; `openapi.yaml` übernimmt sie (danach `make openapi`). Revision und Deployment-Zeitpunkt schreiben `update-prod.sh` bzw. `update-staging.sh` bei jedem Deployment nach `build-info.json` (nicht im Repo, landet über `COPY . .` im Image). Lokal fehlt die Datei, dann steht dort „unbekannt“.

**Datenschutz.** Die Seite zeigt nur Summen – keine Account-UUIDs, keine Kürzel, keine Listennamen oder Einträge, keine Software-Versionen der Infrastruktur und keine Fehlermeldungen. Die Nutzungszahlen sind damit öffentlich sichtbar.

`/v1/health` bleibt der schlanke Check für den Container-Healthcheck.

## Admin-Oberfläche

`/admin/` ist eine eigenständige **Vue-Anwendung** (Vue 3, Vue Router, TypeScript, Vite) ohne Symfony-Integration. Die Quellen liegen in `admin/`, der Build landet in `public/admin/` und wird von Caddy statisch ausgeliefert (ohne PHP). Ihre Daten holt sie über die JSON-Schnittstelle `/v1/admin`.

- **Übersicht** aller Listen aller Accounts: Name und Farbe, Account-Kürzel und Verschlüsselungszustand des Kontos, **Zugriff** (ob und mit wie vielen Nutzern geteilt), Einträge (aktiv / gesamt), Erstellt, Geändert (lokale Zeit, dazu das Alter) und Status. **Geändert** ist die letzte Änderung an der Liste **oder einem ihrer Einträge**: Den Inhalt verschlüsselter Listen sieht man nicht, eine Änderung aber schon.
- **Sortierung** per Klick auf die Spaltenköpfe (Liste, Account, Zugriff, Einträge, Erstellt, Geändert; erneuter Klick dreht die Richtung). Verschlüsselte Listen stehen beim Sortieren nach Namen immer am Ende.
- **Filter:** Suche (Listenname oder Account-Kürzel), **Status** (alle / aktiv / gelöscht), **Eigentümer** (Drop-down mit allen Accounts, denen eine Liste gehört, samt Zahl ihrer Listen; ein Klick auf ein Kürzel in der Tabelle setzt den Filter ebenfalls), Verschlüsselung des Kontos und **Alter** (jünger als 1/7/30 Tage, älter als 30/90/365 Tage), gemessen an der Erstellung oder der letzten Änderung.
- Filter, Sortierung und Seite stehen in der URL: Neuladen, Zurück und Links auf eine gefilterte Ansicht funktionieren.
- **Detailseite** je Liste (`/admin/lists/{id}`): alle Felder (bei „Geändert“ mit dem Hinweis, wenn die letzte Änderung an einem Eintrag war), Zahl der Listen desselben Accounts (mit Link auf die gefilterte Übersicht), Teilen-Zustand und alle Einträge (Menge, Einheit, Name wie in der App, Notiz, *erledigt*, *verschoben*, Zeitpunkt der letzten Änderung; **archivierte** lassen sich einblenden).
- **Löschen** von Listen und Einträgen auf der Detailseite, nach Bestätigung im Dialog (siehe unten).

### Entwickeln und bauen

Node und npm bringt das Docker-Image mit (Debian bookworm, Node 18 – deshalb Vite 6). Die Targets laufen im `php`-Container:

| Befehl | Zweck |
|---|---|
| `make admin-build` | Abhängigkeiten installieren (nur bei geändertem `package-lock.json`), Typprüfung, Build nach `public/admin/` |
| `make admin-dev` | Vite-Dev-Server mit Hot Reload: `http://localhost:5173/admin/`; `/v1` geht an Caddy im selben Container |
| `make admin-check` | Typprüfung (`vue-tsc`) und Unit-Tests (Vitest); Teil von `make check` |
| `make admin-install` | `npm ci` erzwingen |

`public/admin/` und `admin/node_modules/` stehen nicht im Repo. `update-prod.sh`/`update-staging.sh` bauen die Oberfläche vor dem Deployment (`make up admin-build`) und kopieren `public/admin/` mit `rsync --delete` auf den Server; dort kommt sie wie die Web-App über den Bind-Mount von `public/` in den Container, das Image enthält sie nicht.

### Anmeldung

Die Oberfläche fragt beim ersten Aufruf nach dem **Admin-Token** und schickt es bei jeder Anfrage im Header mit:

```
Authorization: Bearer <ADMIN_TOKEN>
```

Das Token liegt nur im `sessionStorage` des Tabs (weg mit dem Schließen, „Abmelden“ löscht es sofort), nie in einem Cookie und nie in der URL (`?token=…` wird **bewusst nicht akzeptiert**: URLs landen in Server-Logs, im Browserverlauf und im Referer). Gegen XSS schützt eine strenge Content-Security-Policy auf `/admin/*` (nur eigene Skripte und Styles, kein Inline-Code, keine fremden Ressourcen, `connect-src 'self'`); Nutzertexte setzt Vue ausschließlich als Text, nie als HTML. Eine Header-Erweiterung wie *ModHeader* funktioniert weiterhin; dann entfällt die Anmeldung (URL-Filter auf die eigene Domain setzen, sonst geht das Token an jede Website).

Kommt schon der **Aufruf der Seite** mit `Authorization: Bearer <token>` (Header-Erweiterung, die nur Seitenaufrufe ergänzt, oder ein vorgeschalteter Proxy), übernimmt die Oberfläche dieses Token und fragt nicht nach. JavaScript kann die Header des Seitenaufrufs nicht lesen; Caddy rendert `index.html` deshalb als Template (`templates`, nur `text/html`) und schreibt den Header HTML-escaped in das Meta-Tag `spiski-admin-authorization`. Die App liest es beim Start, entfernt das Tag und hält das Token nur im Speicher (beim Neuladen bringt der Header es wieder mit). Weil die Antwort das Token enthalten kann, liefert Caddy `/admin/*` mit `Cache-Control: no-store` und `Vary: Authorization`. Ist das Token falsch, erscheint wie gewohnt die Anmeldung.

Per Kommandozeile:

```bash
curl -H "Authorization: Bearer $ADMIN_TOKEN" "https://spiski.r3wald.net/v1/admin/lists?status=active&sort=name&dir=asc"
curl -H "Authorization: Bearer $ADMIN_TOKEN" "https://spiski.r3wald.net/v1/admin/lists/<list-id>"
curl -X DELETE -H "Authorization: Bearer $ADMIN_TOKEN" "https://spiski.r3wald.net/v1/admin/items/<item-id>"
```

### JSON-Schnittstelle

| Methode | Pfad | Antwort |
|---|---|---|
| `GET` | `/v1/admin/lists` | `{total, ownerCount, limit, offset, lists: [...]}` |
| `GET` | `/v1/admin/owners` | `{owners: [{owner, encryptionState, listCount, activeListCount}]}`: alle Accounts mit mindestens einer Liste (gelöschte eingeschlossen), nach Kürzel sortiert |
| `GET` | `/v1/admin/lists/{id}` | eine Liste mit `ownerListCount` und allen Einträgen (`items`, archivierte eingeschlossen); `404`, wenn unbekannt |
| `DELETE` | `/v1/admin/lists/{id}` | `{"result": "deleted"}` oder `{"result": "already-deleted"}`; `404`, wenn unbekannt |
| `DELETE` | `/v1/admin/items/{id}` | ebenso für einen Eintrag |

Parameter von `GET /v1/admin/lists` (ungültige Werte: `422`):

| Parameter | Wirkung |
|-----------|---------|
| `q` | Teilstring des Listennamens (ohne Groß-/Kleinschreibung, nur unverschlüsselte Listen) **oder** Anfang eines Account-Kürzels; `%` und `_` gelten wörtlich; höchstens 100 Zeichen |
| `status` | `all` (Standard), `active`, `deleted`. Ältere Form: `includeDeleted=0` = `active` |
| `owner` | Anfang des Account-Kürzels, 1–12 Hex-Zeichen |
| `encryption` | Zustand des Besitzerkontos: `plaintext`, `migrating`, `encrypted` |
| `minAgeDays`, `maxAgeDays` | nur Listen, die mindestens bzw. höchstens so viele Tage alt sind (0–36500, leer = ohne Grenze) |
| `ageField` | Bezug des Alters: `created` (Standard) oder `updated` (letzte Änderung an Liste oder Einträgen, `lastChangeAt`) |
| `sort` | `updatedAt` (Standard; nach `lastChangeAt`), `createdAt`, `name`, `owner`, `items` (aktive Einträge), `users` (Mitglieder) |
| `dir` | `desc` (Standard) oder `asc` |
| `includeItems=1` | die Einträge jeder Liste unter `items` mitliefern |
| `includeArchivedItems=1` | dabei auch archivierte Einträge |
| `limit`, `offset` | Seitengröße (Standard 100, höchstens 500; die Oberfläche nimmt 50) und Versatz |

**Geändert.** Jede Liste trägt `updatedAt` (die Liste selbst: Name, Farbe, Position, Löschen) und `lastChangeAt` (das spätere von `updatedAt` und der jüngsten Änderung eines ihrer Einträge, archivierte eingeschlossen). Spalte, Sortierung und Altersfilter nehmen `lastChangeAt`; wer einen Eintrag abhakt, ändert die Liste selbst nämlich nicht.

**Zugriff / Teilen.** Geteilt heißt: mindestens ein Mitglied (wie auf der Statusseite). Zugriff haben **Besitzer + Mitglieder**: „geteilt · 3 Nutzer, Besitzer + 2 Mitglieder". Sind Einladungen offen, steht dahinter „· 2 offen" bzw. ohne Mitglied „2 Einladungen offen, noch niemand beigetreten". Die Codes selbst werden **nie** ausgeliefert: Wer einen kennt, kann der Liste beitreten. Im JSON stehen dazu pro Liste `shared`, `memberCount` (ohne Besitzer), `userCount` (Besitzer + Mitglieder) und `openInvites` (offene, nicht abgelaufene Einladungen).

### Einträge und Listen löschen

Auf der Detailseite haben die Liste (solange nicht gelöscht) und jeder nicht archivierte Eintrag einen Knopf **Löschen**. Er öffnet einen Bestätigungsdialog, der die Wirkung und die Zahl der betroffenen Nutzer nennt; erst **„Ja, … löschen“** schickt `DELETE /v1/admin/lists/{id}` bzw. `/v1/admin/items/{id}`.

- **Wirkung wie in der App:** Der Eintrag wird archiviert (Tombstone), nicht hart entfernt, und verschwindet beim nächsten Sync auf allen Geräten aller Nutzer der Liste – bei geteilten Listen also auch bei den Mitgliedern. Geöffnete Apps erfahren es sofort per Live-Update. Ein hartes Löschen ginge nicht: Das nächste Gerät mit dem alten Stand würde den Eintrag per Sync wieder anlegen.
- **Gegen Wiederauferstehung:** Der Tombstone ist immer neuer als der bisherige Stand. Ein Gerät, das seinen alten Stand erneut schickt, verliert den Last-Write-Wins-Vergleich und bekommt den Tombstone zurück. Ändert ein Nutzer den Eintrag danach in der App, gilt wie immer die spätere Änderung.
- **Listen** werden wie in der App gelöscht: Nur die Liste bekommt den Tombstone, ihre Einträge bleiben unverändert und verschwinden mit ihr. Der Besitzer findet sie danach im **Archiv** der App und kann sie wiederherstellen. Mitgliedschaften und Einladungen bleiben; nach einer Wiederherstellung sehen die Mitglieder sie wieder.
- **Verschlüsselte Einträge und Listen** lassen sich genauso löschen; der Chiffretext bleibt unberührt.
- **Schutz gegen fremde Seiten (CSRF):** Löschen geht nur per `DELETE`. Ein HTML-Formular kann das nicht, und ein fremdes `fetch()` scheitert am CORS-Preflight. Zusätzlich lehnt der Server Browser-Anfragen ab, deren `Sec-Fetch-Site` nicht `same-origin` ist (`403`) – wichtig, falls eine Header-Erweiterung das Token an jede Anfrage hängt. curl schickt den Header nicht und braucht nur das Token.
- Doppelt abgeschickt: `already-deleted`, es passiert nichts mehr.

### Token, Datenschutz, Grenzen

Token erzeugen und wechseln:

```bash
openssl rand -hex 32      # als ADMIN_TOKEN in .env.prod (Produktion) bzw. .env.local (lokal) eintragen
make prod-restart         # danach neu starten
```

Ist `ADMIN_TOKEN` leer oder kürzer als 32 Zeichen, ist der Zugang abgeschaltet und jede Anfrage ergibt `401` (dieselbe Meldung wie bei einem falschen Token). Die Oberfläche selbst ist öffentlich abrufbar, enthält aber keine Daten.

**Datenschutz.** Die Oberfläche zeigt Listennamen, Einträge und Notizen und damit Nutzerinhalt, aber keine Account-UUID: Sie ist das Zugangs-Secret der Nutzer und wird deshalb nie ausgeliefert, sondern nur ein 12-stelliges Kürzel (SHA-256 der UUID), mit dem sich Listen demselben Account zuordnen lassen. Alle Antworten sind `no-store` und tragen `Referrer-Policy: no-referrer`. Nur mit dem Token zugänglich halten und nicht weitergeben.

**Missbrauchsschutz.** Höchstens 120 Anfragen pro Minute und IP an `/v1/admin` (auch erfolgreiche); danach `429` mit `Retry-After`. Die Oberfläche fragt bei jedem Filterwechsel neu (die Suche erst nach einer kurzen Tipp-Pause). Die Admin-Endpunkte stehen bewusst nicht in `openapi.yaml`.

## Server (Produktion und Staging)

`compose.prod.yaml` startet FrankenPHP (PHP und Webserver in einem Container, Code im Image, mit eingebautem Mercure-Hub für Live-Updates) und PostgreSQL. Die Anwendung ist **nur lokal erreichbar**: FrankenPHP lauscht auf `127.0.0.1:8081` (Produktion) bzw. `127.0.0.1:8082` (Staging), PostgreSQL veröffentlicht keinen Port. TLS und die öffentliche Erreichbarkeit übernimmt ein Nginx-Reverse-Proxy auf dem Host.

Alle Secrets stehen in `.env.prod` bzw. `.env.staging` (nicht im Repo, nicht im Image, Rechte `600`). Staging hat **eigene** Secrets: Ein Admin-Token oder Mercure-Schlüssel aus Staging öffnet in der Produktion nichts. Die Make-Targets setzen Env-Datei, Compose-Projekt (`spiski-prod`/`spiski-staging`), Image-Tag und Port automatisch:

| Produktion | Staging | Zweck |
|---|---|---|
| `make prod-up` | `make staging-up` | Image bauen und Stack starten |
| `make prod-migrate` | `make staging-migrate` | Migrations anwenden |
| `make prod-logs` | `make staging-logs` | Logs von FrankenPHP folgen |
| `make prod-restart` | `make staging-restart` | FrankenPHP neu starten (lädt auch ein geändertes `Caddyfile.prod`) |
| `make prod-backup` | `make staging-backup` | `pg_dump` der Datenbank nach `./backups` |
| `make prod-down` | `make staging-down` | Stack stoppen (Daten bleiben im Volume `postgres_data` des Projekts) |

**Deployment** vom Entwicklungsrechner aus, per rsync und ssh auf den Host `private`:

```bash
./update-staging.sh   # -> ~/spiski-dev, https://spiski-dev.r3wald.net
./update-prod.sh      # -> ~/spiski,     https://spiski.r3wald.net
```

Beide Skripte kopieren nur die Env-Datei ihrer eigenen Stage (die andere ist ausgeschlossen), schreiben `build-info.json` und führen dann `make <stage>-build <stage>-migrate <stage>-up <stage>-restart` aus. Sie sind bis auf den Block „Ziel“ gleich; Änderungen in beiden nachziehen.

Ersteinrichtung: Env-Datei prüfen (`DEFAULT_URI`, `MERCURE_JWT_SECRET` mit mindestens 32 zufälligen Zeichen, z. B. `openssl rand -hex 32`), dann das Update-Skript ausführen – es baut, migriert und startet. Bei jedem Update dasselbe: Das Image enthält Code und `vendor/`, `composer install` und `cache:warmup` laufen beim Bauen.

Staging läuft wie die Produktion mit `APP_ENV=prod`, damit dort genau das Verhalten getestet wird, das später live geht. Die Mercure-Kennungen (`issuer`/`resource_identifier`, CLAUDE.md 13) sind feste Namen und bleiben auch in Staging `https://spiski.r3wald.net`; getrennt sind die Umgebungen über das Secret.

`public/` wird als Bind-Mount in den Container gelegt und muss deshalb zum selben Stand wie das Image gehören (gleicher Checkout bzw. gleicher rsync). So kommen auch die App-Downloads (`spiski.apk`, `spiski.json`) und die Web-App (`public/app/`) ohne Neubau dazu.

### Nginx

Zwei `server`-Blöcke nach demselben Muster: `spiski.r3wald.net` → `127.0.0.1:8081`, `spiski-dev.r3wald.net` → `127.0.0.1:8082`. Beispiel Produktion:

FrankenPHP spricht hier kein TLS. Der Nginx terminiert es und muss die Client-IP weiterreichen, sonst sieht das IP-Limit für neue Accounts nur die Proxy-Adresse. Für den Mercure-Hub braucht er einen eigenen `location`-Block: Die Abos sind dauerhafte Server-Sent-Events-Verbindungen, die Nginx weder puffern noch nach 60 Sekunden schließen darf.

```nginx
server {
    listen 443 ssl;
    server_name spiski.r3wald.net;
    # ssl_certificate / ssl_certificate_key ...

    # Die API akzeptiert höchstens 1 MiB (SyncLimits::MAX_BODY_BYTES); PHP erlaubt 2 MiB.
    client_max_body_size 2m;

    location / {
        proxy_pass http://127.0.0.1:8081;
        proxy_set_header Host              $host;
        proxy_set_header X-Forwarded-For   $remote_addr;
        proxy_set_header X-Forwarded-Proto $scheme;
    }

    # Live-Updates (CLAUDE.md 13): dauerhafte SSE-Verbindungen.
    location /.well-known/mercure {
        proxy_pass http://127.0.0.1:8081;
        proxy_set_header Host              $host;
        proxy_set_header X-Forwarded-For   $remote_addr;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_http_version 1.1;
        proxy_set_header Connection "";
        proxy_buffering off;
        proxy_cache off;
        proxy_read_timeout 24h;
    }
}
```

Für Staging denselben Block mit `server_name spiski-dev.r3wald.net;`, eigenem Zertifikat und `proxy_pass http://127.0.0.1:8082;` in beiden `location`s. Zusätzlich hält dort ein `add_header X-Robots-Tag "noindex, nofollow" always;` Suchmaschinen fern (die Startseite und die Teilen-Seiten sind sonst identisch zur Produktion).

Steht vor dem Nginx noch ein weiterer Proxy oder CDN, statt `$remote_addr` `$proxy_add_x_forwarded_for` verwenden. `SYMFONY_TRUSTED_PROXIES=PRIVATE_SUBNETS` (in `.env.prod`) und `trusted_proxies` in `docker/frankenphp/Caddyfile.prod` vertrauen nur privaten Adressbereichen; das ist unbedenklich, solange der Port ausschließlich an `127.0.0.1` gebunden bleibt.

### Verschlüsselung: Frist und Löschen des Klartexts

Ablauf (`CLAUDE.md`, Abschnitt 14): Übergangszeit eine Woche. Eingetragen sind `SPISKI_ENCRYPTION_DEADLINE=2026-11-23T23:00:00Z` in `.env.prod` (24.11.2026, 0 Uhr deutscher Zeit) und ein bereits abgelaufenes Datum in `.env.staging` (Staging verlangt sofort Verschlüsselung). Wirksam erst nach dem Deployment (`./update-prod.sh` bzw. `./update-staging.sh`). Nach Ablauf bekommen alte Apps `426`, unverschlüsselte Konten dürfen nur noch umstellen.

Täglich per Cron auf dem Host (vorher einmal mit `--dry-run` prüfen):

```bash
docker compose --env-file .env.prod -f compose.prod.yaml exec -T php bin/console app:purge-plaintext
```

Vor Ablauf der Frist tut der Befehl nichts. Danach löscht er Listen und Artikel aller Konten, die noch `plaintext` sind (Konten selbst und ihr Zähler bleiben). PostgreSQL hält den Klartext danach noch in toten Tupeln; einmalig im Wartungsfenster (sperrt die Tabellen):

```bash
docker compose --env-file .env.prod -f compose.prod.yaml exec -T postgres \
  psql -U spiski -d spiski -c 'VACUUM FULL shopping_list, shopping_item, list_member'
```

Alte Backups mit Klartext laufen über die Rotation aus.

### Backups

`make prod-backup` legt Dumps in `./backups` ab. Die Integritätsprüfung per `pg_restore --list` läuft auf dem Host und wird übersprungen, wenn dort kein `pg_restore` installiert ist. Cron, Ablage außerhalb des Servers, Verschlüsselung und ein Restore-Test sind weiterhin offen (siehe `CLAUDE.md`, Abschnitt 9).

## Tests

Die Testsuite läuft gegen eine echte PostgreSQL-Instanz (Compose-Service `postgres_test`, Daten in tmpfs), nicht gegen SQLite: `SELECT … FOR UPDATE`, `bigint` und `ON DELETE CASCADE` verhalten sich dort abweichend – ausgerechnet bei der Logik, die am schwersten zu debuggen ist. Das Schema wird zu Beginn jedes Laufs über die echten Migrations aufgebaut.

## Backups

`bin/backup.sh` erzeugt einen `pg_dump` im Custom-Format, prüft ihn mit `pg_restore --list`, schreibt eine SHA-256-Summe und rotiert alte Dumps.

```bash
BACKUP_DIR=/srv/backups RETENTION_DAYS=30 bin/backup.sh
```

Die Dumps enthalten personenbezogene Daten: verschlüsselt und außerhalb des Servers ablegen. Und der wichtigste Teil bleibt manuell – ein Backup, das nie zurückgespielt wurde, ist keins.
