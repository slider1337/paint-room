# Paint Room

Draw together on a shared browser canvas. The PHP 8.5 WebSocket worker serves independent public and private rooms. A second HTTP process handles Google, Facebook and GitHub sign-in. Both use the same SQLite database. The site and login page are public.

The sign-in page shows each provider that has both credentials configured. A returning user keeps their local account, rooms and colors when their display name changes. Each provider has its own identity namespace.

## Setup

Register the providers you want to enable. Use these exact redirect URIs for production.

| Provider | Application setup | Redirect URI |
| --- | --- | --- |
| Google | In Google Auth Platform, configure Branding and Audience, then create a Web application OAuth client. Add test users during testing and publish for public sign-in. | `https://paint-room.de/auth/callback/google` |
| Facebook | In Meta for Developers, add Facebook Login for the web, enable the web OAuth login flow, and enter the URI under Valid OAuth Redirect URIs. Complete the app dashboard's publication requirements for public sign-in. | `https://paint-room.de/auth/callback/facebook` |
| GitHub | Register an OAuth App with homepage `https://paint-room.de`. | `https://paint-room.de/auth/callback` |

For a local instance, use an HTTPS reverse proxy and register its origin and callback separately. Forward `/auth/` to the HTTP service on 8081, and WebSocket upgrades on `/rooms/<id>/socket`, `/paintroom` and `/wss2/paintroom` to the worker on 8080. Keep both backend ports private.

Configure these variables in the local Compose `.env` or, for automatic deployments, in `/opt/paint-room/auth.env` on the server (readable only by the deployment user):

```dotenv
PAINT_ORIGIN=https://paint-room.de
PAINT_GOOGLE_CLIENT_ID=
PAINT_GOOGLE_CLIENT_SECRET=
PAINT_FACEBOOK_APP_ID=
PAINT_FACEBOOK_APP_SECRET=
PAINT_CLIENT_ID=
PAINT_CLIENT_SECRET=
PAINT_ADMIN_GITHUB_ID=
```

The unprefixed provider settings `PAINT_CLIENT_ID` and `PAINT_CLIENT_SECRET` belong to GitHub. Recreate the auth container or deploy after changing the environment. Set the optional admin value to the intended person's **numeric GitHub user ID**. An empty value gives no account superadmin status. The account ID survives GitHub username changes. Each browser has a separate session valid for one day. Sign out revokes that session on HTTP and on subsequent WebSocket actions. Login from www redirects to the configured origin.

Use Docker Compose with the existing `benna-web` reverse-proxy network:

```sh
bash deploy/start.sh
```

The room worker commits each stroke before sending it to all clients. Joining reloads the committed picture, followed by live updates. Clear removes the current room's strokes. The named volume `paint-room_canvas` holds the drawing, local accounts and sessions across deployments. Removing the volume removes this data. The first upgrade from the in-memory version starts with an empty canvas.

## Rooms and drawing

After signing in, use the room selector to switch rooms or create one. New public rooms admit signed-in viewers. A private room requires an invitation. The creator and the configured superadmin can create single-use viewer or artist links. An artist invitation also promotes an existing viewer. The original main room keeps drawing access for signed-in accounts.

Room administration controls pencil (5 px), brush (14 px), color changes, exclusive colors and fixed palette size (1–16, or 0 for free choice). Changing palette rules keeps active colors where possible, resolving existing duplicates in account order. Previously saved strokes keep their original appearance.

## Checks

Use Linux with PHP 8.5 CLI, pcntl, posix, pdo_sqlite, XML, mbstring, Xdebug and Composer 2. Run:

```sh
composer install
composer validate --strict
composer audit
composer analyse
XDEBUG_MODE=coverage composer coverage
```

The quality workflow also runs the real HTTP and WebSocket processes against a temporary SQLite database, followed by the Docker proxy checks. The integration test provisions test accounts directly in its isolated database. For an end-to-end provider check, sign in once with Google and once with Facebook in separate browser profiles, draw, restart the worker and rejoin. After signing out of one profile, another tab of that profile should be unable to clear the picture.

## Automatic deployment

After PHP, WebSocket and container checks pass, pushes to master and manual
runs on master transfer the two tested images over SSH to the production
Docker host. Pull requests run the checks without production credentials.
Each release uses a private directory under /opt/paint-room/releases.
The current symlink advances after Compose health checks pass. A health
check failure attempts to restart the preceding release. No other Compose projects are updated.

Configure GitHub Actions for this repository:

- Variables: DEPLOY_USER and DEPLOY_SSH_KNOWN_HOSTS (verified OpenSSH known_hosts
  entry for the SSH endpoint). DEPLOY_HOST defaults to server-2026.benna.me and
  DEPLOY_PORT to 22. Use the matching host key entry if overriding either.
- Secret: DEPLOY_SSH_KEY (private SSH key).
- The SSH account needs Docker Compose v2, access to the existing benna-web network
  and write access to /opt/paint-room. Provision the directory once if necessary.
- Run the PHP quality workflow on master after adding any missing settings.
  Check both HTTPS hostnames for a valid certificate and HTTP 200 without credentials.

## Redesign

[Konzept und Projektentscheidungen](docs/redesign/SPEC.md) für Zeichenraum, Raumverwaltung und PWA.

## E-Mail-Anmeldung und Live-Links (M5–M6)

Für Transaktionsmails in `/opt/paint-room/auth.env` die Werte `BREVO_API_KEY` und `BREVO_SENDER_EMAIL` hinterlegen. Die Adresse muss in Brevo als Absender freigegeben sein. Der Auth-Container liest beide Variablen beim Start. Ein Bestätigungslink gilt 24 Stunden, ein Passwort-Reset eine Stunde. Nach dem Zurücksetzen laufen die bisherigen Sitzungen ab.

Die Startseite führt angemeldete Personen zur Raumübersicht. Öffentliche Räume können Gäste über `/?public` finden. Ein Raum mit „Nur mit Link“ erscheint ausschließlich für seine Mitglieder in der Übersicht. Sein Zuschau-Link öffnet eine anonyme, nur lesende WebSocket-Verbindung. Mitzeichnen-Links können mehrere angemeldete Personen innerhalb von sieben Tagen verwenden.

### Raumgrenzen und private Mitgliedschaft

Pro Konto sind 32 Räume möglich, insgesamt 512. Eine Leinwand umfasst maximal 8.192 gespeicherte Segmente und 2 MiB Frame-Daten einschließlich rückgängig gemachter Striche. Der Server akzeptiert pro Sekunde bis zu 90 Segmente pro Konto und 240 pro Raum. Pro Raum sind 32 WebSocket-Verbindungen möglich, dienstweit 256. Für Beitritt und Wiedergabe stehen je Raum und Fünfsekundenfenster 65.536 Frame-Zustellungen zur Verfügung. Pro Empfänger werden mindestens 512 Einheiten berechnet.

Ein Raum kann 32 Zwischenstände mit insgesamt 16 MiB Frame- und Vorschaudaten speichern. Identische unveränderte manuelle Stände verwenden dieselbe ID. Pro Raum und Minute sind sechs neue Sicherungsversuche und sechs Fork-Versuche möglich. Eine Vorschau verarbeitet maximal 100.000 Radierer-Vergleichsschritte. Bestehende übergroße Daten bleiben erhalten. Scheitert eine Sicherung, bleiben Leinwand und bisherige Zwischenstände erhalten. Die Zahlen begrenzen Anwendungsdaten, SQLite benötigt zusätzlichen Platz für Tabellen, Indizes und Transaktionen.

Seit dieser Version begründen öffentliche Besuche keine private Mitgliedschaft. Eigentümer, Superadmins und ausdrücklich per Einladung oder Rollenvergabe berechtigte Personen behalten Zugriff. Beim Upgrade werden belegbare Altberechtigungen übernommen. Bei älteren M7/M8-Daten sind frühere Zuschauerrechte und Zeichenrechte im Hauptraum teilweise nicht von öffentlichen Besuchen unterscheidbar. Diese Personen müssen für privaten Zugriff erneut eingeladen oder vom Raumadmin bestätigt werden.
