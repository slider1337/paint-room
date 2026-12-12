# Paint Room – Spezifikation für die Umsetzung

Stand: 10.12.2026 · Grundlage: klickbarer Prototyp „Paint Room – Prototyp“ (Screenshots in `screenshots/`, Quelltext der Screens in `reference/screens/`).

Paint Room (paint-room.de) ist eine Web-App, in der mehrere Menschen gleichzeitig auf derselben Leinwand zeichnen. Die bestehende App wird neu gestaltet und zur installierbaren PWA. Alle UI-Texte sind Deutsch (Du-Form) und stehen vollständig in `design/texte-de.json`.

---

## Projektentscheidungen vom 10.12.2026

- **Bestehende Testfarben.** Beim Übergang zur neuen Palette bleibt jede weiterhin verfügbare Farbe erhalten. Fehlt eine bisherige Farbe, wird einmalig zufällig eine nach den Raumregeln zulässige Ersatzfarbe gewählt und gespeichert. Eine pauschale Neuverteilung entfällt. Gezeichnete Striche behalten ihre ursprüngliche Farbe.
- **Transaktionsmails.** Brevo übernimmt in M6 die Bestätigung der E-Mail-Adresse, den erneuten Versand und das Zurücksetzen des Passworts. Zugangsdaten werden im Deployment konfiguriert.

Die im Text genannten Referenzpfade beziehen sich auf das [Übergabepaket](Paint-Room-Uebergabepaket.zip).

## 1. Gestaltungsprinzipien

- **Gemeinsamer Zeichentisch.** Warme, helle Arbeitsfläche (`--pr-table`), darauf die Leinwand als Papierblatt mit weichem Schatten. Text und Icons in dunkler Tinte (`--pr-ink`).
- **Farbe kommt aus der Zeichnung.** Die Oberfläche bleibt ruhig. Kräftige Farben kommen nur aus der Zeichnung und den persönlichen Zeichenfarben. Ultramarin (`--pr-primary`) ist ausschließlich für primäre Aktionen, Auswahl und Fokus da.
- **Präzise, ruhige Bedienelemente.** Linien-Icons mit 1,8 px Strich (`design/icons/`), 44 px Trefferfläche, Radien 10–16 px, keine Verläufe, keine Emojis.
- **Kein Marketing.** Keine Begrüßungsbanner, keine Deko-Kacheln, keine Werbetexte.
- **Wortmarke:** „Paint Room“ in Bricolage Grotesque 700 mit einem handgezeichneten ultramarinblauen Schwung unter „Room“ und einem roten Farbtropfen rechts oben (`brand/wordmark.svg`).
- **App-Icon:** Variante C „Blatt mit Cursorn“ (`brand/`). Unter 48 px wird die vereinfachte Variante `favicon.svg` verwendet.

Alle Werte stehen in `design/tokens.css` (bzw. `design/tokens.json`). Bitte keine eigenen Farben oder Abstände erfinden.

---

## 2. Rollen und Rechte

Es gibt vier Rollen. „Superadmin“ ist eine globale Eigenschaft des Kontos, die anderen drei gelten je Raum (Mitgliedschaft).

| Aktion | Superadmin | Raumadmin | Zeichner | Zuschauer |
|---|---|---|---|---|
| Öffentlichen / per Link geteilten Raum live ansehen | ✓ | ✓ | ✓ | ✓ (ohne Konto) |
| Zeichnen (freigegebene Werkzeuge) | ✓ | ✓ | ✓ | – |
| Eigene Farbe wechseln (im Rahmen der Farbregeln) | ✓ | ✓ | ✓ | – |
| Zuschau-Link kopieren (Raum nicht privat) | ✓ | ✓ | ✓ | – |
| Mitzeichnen-Link erzeugen | ✓ | ✓ | – | – |
| Zwischenstände ansehen, „Zwischenstand speichern“ | ✓ | ✓ | ✓ | – |
| „Als neuen Raum öffnen“ (eigener neuer Raum) | ✓ | ✓ | ✓ | – |
| „Wiederherstellen“, „Leinwand leeren“ | ✓ | ✓ | – | – |
| Sichtbarkeit, Werkzeuge, Farbregeln, Rollen ändern | ✓ | ✓ | – | – |
| Raum löschen | ✓ | ✓ | – | – |
| Alle Räume der Plattform verwalten | ✓ | – | – | – |

- Wer einen Raum anlegt (auch über „Als neuen Raum öffnen“), ist dessen Raumadmin.
- Ein Raum braucht immer mindestens einen Raumadmin. Der letzte Raumadmin kann seine Rolle nicht abgeben.
- Superadmins erscheinen nicht in der Mitgliederliste eines Raums.
- Die UI blendet Aktionen ohne Recht aus. Ausnahme: Im Einladen-Dialog sieht ein Zeichner „Zum Mitzeichnen“ ausgegraut (`aria-disabled`) mit dem Hinweis „Links zum Mitzeichnen vergibt {Name} (Raumadmin).“ Das Backend prüft jede Aktion zusätzlich.

---

## 3. Datenmodell (fachlich)

An das bestehende Backend anpassen. Namen sind Vorschläge.

```
User          id, displayName, email?, emailVerifiedAt?, authProviders[google|facebook|password], isSuperadmin, createdAt
Room          id, slug, name, visibility(private|link|public), createdBy, createdAt, updatedAt,
              settings { tools: {eraser, line, shapes, fill, text: bool},  // Stift immer an
                         colorMode: free|fixed, colorsPerPerson: 1..6, uniqueColors: bool }
Membership    roomId, userId, role(roomadmin|drawer|viewer), assignedColors: colorKey[], currentColor: colorKey,
              joinedAt, lastActiveAt
Stroke        id, roomId, userId, tool(pen|line|shape|fill|text), color, width, points[[x,y]...] | geometry, createdAt, deletedAt?
Snapshot      id, roomId, name, createdBy | null (automatisch), kind(manual|auto_before_restore|auto_before_clear),
              strokes (Kopie oder Referenz auf Stroke-Stand), thumbnail (PNG/WebP), createdAt
InviteLink    id, roomId, type(view|draw), token, createdBy, expiresAt (draw: 7 Tage), revokedAt?
```

**Koordinaten:** Die Leinwand hat ein logisches Koordinatensystem von 1600 × 1000 (16:10). Gespeichert und übertragen wird in diesen Einheiten. Die Anzeige skaliert per `viewBox`/Transform. Strichstärken in der UI: 2, 4, 8, 14, 24 px (Standard 8).

**Zeichenpalette** (Schlüssel → Name → Hex), Reihenfolge = Zuteilungsreihenfolge:
grasgruen Grasgrün #2E9E4F · himmelblau Himmelblau #3C8DDE · sonnengelb Sonnengelb #F2C230 · drachenrot Drachenrot #D7362B · koralle Koralle #F06A3B · pink Pink #E25C9A · ocker Ocker #C98A1B · nussbraun Nussbraun #7A4E2D · tinte Tinte #2A2622 · violett Violett #7A3FB8 · petrol Petrol #138A7E · schiefer Schiefer #5B6B7A

---

## 4. Farbregeln (Logik)

Der Raumadmin stellt drei Dinge ein (Screen „Raumverwaltung · Einstellungen“):

1. **Farbmodus:** „Farben frei wechselbar“ (`free`) oder „Feste Anzahl zugeteilter Farben“ (`fixed`, mit Stepper 1–6, Standard 3).
2. **„Farben je Person eindeutig“** (`uniqueColors`, Standard an). Eine Farbe gehört dann immer nur einer Person. Mit `uniqueColors` ist `colorsPerPerson` auf höchstens 3 begrenzt.
3. Die Vorschau „So sind die Farben gerade verteilt“ zeigt live jede Person mit ihren Farbfeldern. Die aktuelle Farbe ist mit Ring markiert. „Farben neu verteilen“ verteilt alle Zuteilungen neu.

Regeln:
- **Startfarbe:** Beim ersten Beitritt als Zeichner bekommt die Person eine eigene Startfarbe (`currentColor`). Sie bleibt über Sitzungen hinweg erhalten, bis die Person selbst wechselt.
- **fixed:** Die Person bekommt `colorsPerPerson` Farben (`assignedColors`). Bei `uniqueColors` sind das die nächsten freien Farben in Palettenreihenfolge. Sie kann nur zwischen diesen wechseln.
- **free:** Alle 12 Farben sind wählbar. Bei `uniqueColors` ist eine Farbe, die gerade jemand anderes als `currentColor` hat, gesperrt und unter „Vergeben an andere“ mit Namen zu sehen.
- **Keine freie Farbe mehr** (eindeutig, Palette erschöpft): Die neue Person bekommt die am längsten ungenutzte Farbe eines inaktiven Mitglieds. Gibt es keines, bekommt sie Farben geteilt. Der Raumadmin sieht dann in der Verteilung den Hinweis „Farben werden geteilt“.
- Ändert der Admin die Regeln, werden betroffene Zuteilungen sofort neu berechnet und an alle gesendet. Bereits gezeichnete Striche behalten ihre Farbe.

**Darstellung der Zuordnung** (Pflicht, nicht nur über Farbe): In Teilnehmerliste, Stift-Popover und Palette steht immer der Name neben den Farbfeldern. Die gewählte Farbe hat einen Ring (2 px Abstand in Flächenfarbe + 1,5–2 px Tinte) **und** einen Haken. Farbfelder haben `aria-label` = Farbname.

---

## 5. Screens

Die Screenshots zeigen den Sollzustand. Maße stammen aus den Quelltexten in `reference/screens/`.

### 5.1 Zeichenraum – Desktop (`01`–`04`, `Main.dc.html`)

Layout (≥ 1024 px Breite):
- **Kopfleiste** 60 px, `--pr-bar`, Unterkante `--pr-border`. Links Wortmarke (Link zur Raumübersicht), Trenner, Raumname (15/600) mit Sichtbarkeits-Pill (Icon + „Öffentlich“/„Privat“/„Nur mit Link“) und darunter die Metazeile (12, `--pr-ink-3`): „23 schauen live zu · automatisch gespeichert vor 8 s“. Rechts: Avatar-Stapel + „4 zeichnen“ + Chevron (öffnet die Teilnehmerliste), Primärbutton „Einladen“, ⋯-Menü.
- **Avatare:** 28 px, Initialen 11/600, innerer Ring 3 px in der aktuellen Farbe der Person, überlappend −6 px.
- **Tisch:** restliche Fläche, `--pr-table`. Die **Leinwand** ist mittig, 16:10, so groß wie möglich (Innenabstand oben/unten 24 px, links 104 px wegen der Werkzeugleiste, rechts 96 px). Radius 6 px, `--pr-shadow-paper`.
- **Werkzeugleiste** links, vertikal zentriert, schwebend (`--pr-surface`, Radius 14, `--pr-shadow-toolbar`): Stift, Radierer, Linie, Formen, Füllen, Text | Rückgängig, Wiederholen | Farbknopf (26 px Kreis in aktueller Farbe mit Ring). Buttons 44 × 44, aktiv: `--pr-primary-soft` mit Icon `--pr-primary`, `aria-pressed`. Nur vom Admin freigegebene Werkzeuge erscheinen.
- **Stift-Popover** (öffnet beim Wählen von Stift, Linie oder Formen. Ein erneuter Klick aufs aktive Werkzeug oder auf den Farbknopf schaltet es um. Beim Zeichnen schließt es): 256 px breit, rechts neben der Leiste. Inhalt:
  - Kopf „Stift“ + rechts „Grasgrün · 8 px“.
  - „Deine Farben“: 44-px-Kreise als `radiogroup`, gewählt mit Ring + Haken (Haken auf Gelb/Ocker in Tinte, sonst weiß).
  - „Strichstärke“: 5 Buttons (40 px) mit Punktvorschau, gewählt `--pr-primary-soft` + 1,5 px Rahmen `--pr-primary`. Darunter die **Strichprobe**: Wellenlinie in aktueller Farbe und Stärke auf `--pr-page`.
  - „Vergeben an andere“: je Person Vorname + 3 kleine Farbfelder (14 px).
  - Regelhinweis (12, `--pr-ink-3`).
- **Live-Cursor** anderer Personen: Pfeil (`design/icons/cursor.svg`) in der aktuellen Farbe der Person, weißer Rand. Daneben ein Namensfähnchen (12/600, Ecken 2/8/8/8 px) in derselben Farbe. Der Text ist weiß, auf Sonnengelb und Ocker in Tinte (Kontrast). Der Cursor sitzt am Ende des Strichs, der gerade entsteht.
- **Zoom** unten rechts: −, „100 %“, +.
- **Teilnehmerliste** (`02`): schwebendes Panel rechts oben, 328 px. Titel „Im Raum“ + „4 zeichnen · 23 schauen zu“. Je Person: Avatar 36 px, Name (bei sich selbst „(Du)“), Rollen-Chip, Statuszeile mit Punkt (zeichnet gerade / bereit / seit X Min. inaktiv), 3 Farbfelder (20 px) mit Auswahlmarkierung + Name der aktuellen Farbe. Darunter die Zuschauerzeile und ein Kasten „Farbregeln dieses Raums“ mit Link „Regeln ändern“ (nur Admin) bzw. „Die Regeln legt … fest.“
- **⋯-Menü** (`04`): Zwischenstände · Raumverwaltung (nur Admin) · Live-Ansicht öffnen | Zur Raumübersicht.
- **Einladen-Dialog** (`03`): Modal 480 px, Scrim `--pr-scrim`. Segment-Control „Zum Zuschauen“ / „Zum Mitzeichnen“, Erklärtext, Label + readonly-Feld mit Link, Button „Link kopieren“ → wird grün „✓ Kopiert“ (Clipboard API). Bei „Zum Zuschauen“ links unten „Live-Ansicht öffnen ↗“, rechts „Fertig“. Bei „Zum Mitzeichnen“ zusätzlich „Gültig 7 Tage · neue Personen erhalten die Rolle Zeichner und 3 eigene Farben“. In privaten Räumen ist der Zuschau-Link deaktiviert, mit Hinweistext.
- **Toast** (unten mittig, `--pr-toast-bg`) z. B. nach „Als neuen Raum öffnen“.

Verhalten beim Zeichnen:
- Pointer Events (Maus, Stift, Touch) mit `setPointerCapture`, `touch-action: none` auf der Leinwand.
- Stift: Freihandpfad. Linie: Start → aktueller Punkt. Formen: Rechteck (Kreis optional). Radierer: entfernt **nur eigene** Striche, die er berührt. Füllen färbt die zusammenhängende Fläche am gewählten Punkt. Text setzt eine einzeilige Beschriftung an die gewählte Position.
- Rückgängig/Wiederholen gelten nur für eigene Aktionen.
- Der eigene Strich erscheint sofort lokal und wird gleichzeitig gestreamt (siehe 7.).

### 5.2 Zeichenraum – Smartphone (`05`, `06`, `Mobile.dc.html`)

Eigenes Layout unter 600 px (Referenz 390 × 844, Hochformat):
- **Kopfleiste** 60 px: Zurück (zur Raumübersicht), Raumname 16/600 + „4 zeichnen · 23 schauen zu“, Avatar-Stapel 26 px, Einladen als Icon-Button 44 px in Ultramarin.
- **Leinwand** füllt den Rest bis zum Dock. Sie zeigt einen Ausschnitt (Pan/Zoom mit zwei Fingern, ein Finger zeichnet). Hinweis unten links: „Ausschnitt · 2 Finger zum Verschieben“ (verschwindet nach der ersten Geste).
- **Cursor außerhalb des Ausschnitts:** Fähnchen am nächstgelegenen Bildschirmrand mit Pfeil in Richtung (z. B. „Lena ›“ rechts). Antippen scrollt dorthin.
- **Dock unten** (92 px inkl. Safe Area, `--pr-bar`): Rückgängig · Stift · **Farbknopf** (64 px, schwebend −18 px, innen 44-px-Kreis in aktueller Farbe mit Punkt für die Strichstärke) · Radierer · Weitere Werkzeuge.
- **Palette** (`06`): Tipp auf den Farbknopf öffnet ein Bottom-Sheet (Radius 20 oben, ca. 300 px hoch). Darüber bleibt die Zeichnung sichtbar, nur leicht abgedunkelt (8 %). Inhalt: Griff, „Grasgrün · 8 px“ + „Fertig“, die eigenen Farben groß (48 px) mit Namen, Strichstärken + Strichprobe, Zeile „Vergeben: Lena ●●● Jonas ●●● Karim ●●●“. **Eine Farbe antippen wählt sie und schließt das Sheet sofort.** Eine geänderte Strichstärke lässt das Sheet offen. „Fertig“, ein Tipp auf die Zeichnung oder ein Wisch nach unten schließen es.
- Safe Areas (`env(safe-area-inset-*)`) beachten.

Tablet (600–1023 px): Desktop-Layout. Die Teilnehmerliste überlagert die Leinwand. Das Stift-Popover darf die Leinwand überdecken.

### 5.3 Zeichner-Sicht (`07`)

Derselbe Raum aus Sicht von Karim (Rolle Zeichner): keine „Raumverwaltung“ im Menü, „Zum Mitzeichnen“ ausgegraut, eigene Farben Violett/Petrol/Schiefer. Unter „Vergeben an andere“ stehen Sophie, Lena und Jonas.

### 5.4 Öffentliche Live-Ansicht (`08`, `Live.dc.html`)

Für Zuschauer ohne Konto (Route z. B. `/live/:token` oder `/live/:slug` bei öffentlichen Räumen).
- Schlanke Kopfzeile ohne Hintergrund: Wortmarke 18 px, Raumname, Pill „● Live“ (`--pr-live-bg`, pulsierender Punkt), rechts Avatare + „4 zeichnen“ · Augen-Icon (`auge.svg`) + „24 schauen zu“ und „Vollbild“.
- Die Leinwand steht im Mittelpunkt, so groß wie möglich. Live-Cursor mit Fähnchen sind sichtbar. Es gibt keine Werkzeuge.
- Unten mittig ein dezenter Hinweis (Pill, `--pr-bar`): „**Du schaust live zu.** Neue Striche erscheinen hier sofort.“
- Zuschauer zählen in die Zuschauerzahl, erscheinen aber nicht namentlich.

### 5.5 Registrieren / Anmelden (`09`, `10`, `Login.dc.html`)

- Karte 420 px auf `--pr-table`, Wortmarke 32 px.
- Modus „Konto erstellen“ (Standard für neue Besucher) bzw. „Anmelden“, umschaltbar über den Link unten.
- „Weiter mit Google“, „Weiter mit Facebook“ (OAuth). Danach Trenner „oder mit E-Mail“.
- **Registrieren mit E-Mail:** Anzeigename, E-Mail-Adresse, Passwort (≥ 8 Zeichen, Augen-Button zum Anzeigen) und Checkbox für Nutzungsbedingungen/Datenschutz (Pflicht). Button „Mit E-Mail registrieren“. Validierung beim Absenden: Fehlertext rot unter dem Feld, `aria-invalid`, `aria-describedby`. Der Passwort-Hinweis wird grün, sobald die Regel erfüllt ist.
- Danach Screen „Bestätige deine E-Mail-Adresse“ (`10`): Adresse fett, Link 24 h gültig, Primärbutton „Bestätigt – weiter zu meinen Räumen“, „E-Mail erneut senden“ (→ „Erneut gesendet“, mit Rate-Limit), „Andere Adresse verwenden“, Spam-Hinweis.
- **Anmelden:** E-Mail, Passwort, „Passwort vergessen?“ (Reset-Flow per Mail, analog gestaltet).
- Fußzeile: „Nur zuschauen? Öffentliche Räume kannst du ohne Konto ansehen. Montagsatelier live ansehen“ (Link auf einen öffentlichen Raum oder die Liste öffentlicher Räume).
- Nach dem Login geht es zur ursprünglich angefragten Seite (z. B. aus einem Mitzeichnen-Link), sonst zur Raumübersicht.
- Mit derselben bestätigten E-Mail-Adresse werden OAuth-Konten verknüpft.

### 5.6 Raumübersicht (`11`, `Rooms.dc.html`)

- Kopfleiste: Wortmarke, Suche „Räume durchsuchen“ (Filter nach Name), „+ Neuer Raum“ (Primär), Konto-Avatar. Im Kontomenü stehen „App installieren“ (wenn möglich, siehe 8.) und „Abmelden“.
- **Zuletzt geöffnet:** Große Karte des zuletzt besuchten Raums mit großem Vorschaubild, „Live“-Pill, Name, Sichtbarkeit + Rolle, Avatare + „2 zeichnen gerade · 3 im Raum · 23 schauen zu“, „Zuletzt von dir bearbeitet: heute, 14:12“ und Primärbutton **„Fortsetzen“** (ein Klick öffnet den Raum). Daneben zwei kleinere Karten.
- **Meine Räume:** Raster `repeat(auto-fill, minmax(230px, 1fr))`. Karte = Vorschaubild 16:10, Name, Sichtbarkeit, Präsenz („2 zeichnen“ mit grünem Punkt / „Niemand aktiv“ mit grauem Punkt), Rolle + Mitgliederzahl.
- **Öffentliche Räume:** gleiche Karten, dazu „23 schauen zu“ und „von {Name}“. Ein Klick öffnet die Live-Ansicht, Mitglieder landen im Zeichenraum.
- **Vorschaubilder** sind Ausschnitte der echten Zeichnung: serverseitig gerendertes WebP (z. B. 640 × 400), erneuert höchstens alle 60 s bei Änderungen. Gezeigt wird ein interessanter Ausschnitt (Bounding Box der Striche), nicht das leere Blatt.
- Leere Zustände: „Noch keine Räume. Leg mit „Neuer Raum“ los.“ (ohne Illustration).

### 5.7 Raumverwaltung – Einstellungen (`12`, `Admin.dc.html`)

Seite mit „‹ Zurück zum {Raum}“, Titel „Raumverwaltung“ (Display 28), Tabs „Einstellungen“ | „Zwischenstände“. Hinweis „Änderungen gelten sofort für alle im Raum.“ (Speichern ohne Button, sofort mit optimistischem Update). Abschnitte als Karten (Radius 16):
1. **Sichtbarkeit:** drei Radio-Karten Privat / Nur mit Link / Öffentlich mit Erklärtext.
2. **Werkzeuge freigeben:** Schalter (`role="switch"`) für Stift (immer an, gesperrt), Radierer, Linie, Formen, Füllen, Text, jeweils mit Hinweistext.
3. **Farbregeln:** siehe Abschnitt 4.
4. **Mitglieder und Rollen:** Avatar, Name, E-Mail, Auswahl „Rolle“ (Raumadmin/Zeichner/Zuschauer). Darunter die Zuschauerzeile und der Superadmin-Hinweis. Ergänzend „Mitglied entfernen“ im Zeilenmenü.

### 5.8 Zwischenstände (`13`–`16`, `Snapshots.dc.html`)

- Kopf mit Primärbutton **„Zwischenstand speichern“** (sichert das aktuelle Bild, Name „Zwischenstand HH:MM“, Toast „Zwischenstand gespeichert.“, neuer Eintrag oben und ausgewählt).
- Links eine Liste (`listbox`) der Zwischenstände: Vorschaubild 120 × 75, Name, Zeitpunkt („Heute, 13:05“, „Mo., 7. Dez., 19:40“), „gespeichert von {Name}“ bzw. „automatisch gesichert“. Gewählt: 1,5 px Rahmen Ultramarin + Halo. Darunter die Gefahrenzone „Leinwand leeren“ (roter Rahmen, Button „Leinwand leeren …“).
- Rechts die Detailansicht: große Vorschau, Name (Display 22), Zeit + Person und zwei klar getrennte Aktionen in je einem Kasten mit Erklärung:
  - **„Wiederherstellen“** (sekundär, Ultramarin-Rahmen): „Setzt das {Raum} für alle auf diesen Stand zurück.“
  - **„Als neuen Raum öffnen“** (primär): „Startet mit diesem Bild einen eigenen Raum. Das {Raum} bleibt unverändert.“
- **Dialog Wiederherstellen** (`14`): Vorher/Nachher nebeneinander („Jetzt“ | „Nach dem Wiederherstellen · Heute, 13:05“, das Nachher-Bild mit Ultramarin-Rahmen), Erklärung, dass vorher automatisch gesichert wird, „Abbrechen“ / „Wiederherstellen“. Wirkung: Auto-Zwischenstand „Automatisch vor dem Wiederherstellen“ anlegen, Strichstand ersetzen, an alle senden, Toast.
- **Dialog Als neuen Raum öffnen** (`15`): kleine Vorschau, „Aus „{Name}“ · {Zeit}“, Feld „Name des neuen Raums“ (vorbelegt mit dem Zwischenstandsnamen), Sichtbarkeit (Radio, **Privat vorausgewählt**), Hinweis „Du bist Raumadmin und vorerst allein im Raum.“, „Abbrechen“ / „Raum anlegen“. Wirkung: neuer Raum mit Kopie der Striche, Weiterleitung in den neuen Raum, dort Toast (`17`).
- **Dialog Leinwand leeren** (`16`, `role="alertdialog"`): Wirkung für alle wird genannt, Checkbox „Vorher den aktuellen Stand als Zwischenstand speichern“ (Standard an), „Abbrechen“ / roter Button „Leinwand leeren“.
- Zeichner sehen die Seite ohne „Wiederherstellen“ und ohne Gefahrenzone.

### 5.9 Neuer privater Raum (`17`)

Zeichenraum mit Raumname aus dem Dialog, Pill „Privat“, Meta „Aus dem Montagsatelier · nur du · gespeichert gerade eben“, Avatar-Stapel „Nur du“. Keine fremden Cursor. Toast „Privater Raum aus dem Zwischenstand „Drache, erste Skizze“ angelegt. Das Montagsatelier bleibt unverändert.“ mit „OK“. Man kann sofort weiterzeichnen.

---

## 6. Abläufe (müssen durchgängig funktionieren)

1. **Raumübersicht → Montagsatelier öffnen → Stiftfarbe wechseln → zeichnen.** „Fortsetzen“ öffnet den Raum. Stift ist aktiv, das Popover zeigt die eigenen drei Farben. Ein Klick auf eine Farbe setzt sie (bei allen anderen sofort in Teilnehmerliste und Cursorfarbe sichtbar). Der nächste Strich hat diese Farbe und erscheint bei allen live.
2. **Einladen → Link zum Zuschauen kopieren → öffentliche Live-Ansicht öffnen.** Der Dialog zeigt den Zuschau-Link. „Link kopieren“ legt ihn in die Zwischenablage und zeigt „Kopiert“. „Live-Ansicht öffnen“ öffnet die Live-Ansicht in neuem Tab. Ein Inkognito-Fenster mit dem Link zeigt ohne Login dieselbe Zeichnung live.
3. **Zwischenstand auswählen → als privaten Raum anlegen → im neuen Raum weiterzeichnen.** ⋯ → Zwischenstände → Eintrag wählen → „Als neuen Raum öffnen“ → Privat → „Raum anlegen“. Der neue Raum öffnet sich mit dem Bild des Zwischenstands. Neue Striche landen nur dort.
4. **Neu registrieren mit E-Mail → bestätigen → erster Raum.**
5. **PWA installieren → App vom Startbildschirm öffnen → zuletzt geöffneter Raum per „Fortsetzen“.**

---

## 7. Echtzeit

An die bestehende Echtzeit-Technik anpassen (z. B. WebSocket/Socket.IO). Ereignisse (Server → alle im Raum, außer dem Absender, wo sinnvoll):

| Ereignis | Inhalt | Hinweis |
|---|---|---|
| `presence:join` / `presence:leave` | userId, name, initials, role, currentColor | Zuschauer nur als Zähler |
| `presence:viewers` | count | |
| `cursor:move` | userId, x, y (logische Koordinaten) | auf ≤ 30/s drosseln, nach 5 s ohne Bewegung ausblenden |
| `stroke:begin` | strokeId, userId, tool, color, width, point | |
| `stroke:points` | strokeId, points[] | Punkte ca. alle 40 ms gebündelt |
| `stroke:end` | strokeId | Server persistiert |
| `stroke:delete` | strokeIds[] | Radierer, Rückgängig |
| `member:color` | userId, currentColor, assignedColors | |
| `room:settings` | settings, visibility | Werkzeuge, Farbregeln |
| `canvas:clear` / `canvas:restore` | snapshotId? | Clients laden den Strichstand neu |
| `room:status` | lastSavedAt | für „automatisch gespeichert vor X s“ |

- Wer den Raum betritt, lädt den kompletten Strichstand (oder ein Raster-Abbild plus die letzten Striche) und abonniert danach.
- Bei Verbindungsverlust: Banner (siehe 8.), automatische Wiederverbindung mit Backoff, danach den Zustand neu laden.
- Die Live-Ansicht nutzt dieselben Ereignisse nur lesend.

---

## 8. PWA

Fertige Dateien liegen in `pwa/`:
- `manifest.webmanifest`: Name, Farben (`background_color` #EFE8DA, `theme_color` #FBF8F1), `display: standalone`, Icons (any + maskable), Screenshots (wide/narrow) für den erweiterten Installationsdialog, Shortcuts „Meine Räume“ und „Neuer Raum“.
- `icons/`: 192/512 (any), 192/512 (maskable, Inhalt im sicheren Bereich von 80 %), `apple-touch-icon.png` (180, ohne Transparenz), `favicon.svg`, `favicon.ico` (16/32/48), `favicon-16/32.png`.
- `head-snippet.html`: Meta-Tags und Registrierung des Service Workers.
- `sw.js`: Vorlage (App-Shell vorladen, Navigation network-first mit Offline-Fallback, Assets stale-while-revalidate; **API, Auth und WebSocket nie cachen**, Update per `SKIP_WAITING`).
- `offline.html`: Offline-Seite im Paint-Room-Stil.

Anforderungen:
- **HTTPS**, Manifest und Service Worker auf der Root-Scope `/`.
- **Installieren:** `beforeinstallprompt` abfangen und speichern. Angeboten wird es (a) als Eintrag „App installieren“ im Kontomenü und (b) als dezente Karte in der Raumübersicht beim zweiten Besuch auf Mobilgeräten: „Paint Room als App“ / „Leg Paint Room auf deinen Startbildschirm und öffne Räume mit einem Tipp.“ / „App installieren“ / „Später“ (30 Tage nicht erneut zeigen). Auf iOS/Safari stattdessen ein Sheet mit drei Schritten (Teilen → Zum Home-Bildschirm → Hinzufügen). In der installierten App (`display-mode: standalone`) erscheint nichts davon.
- **Offline:** App-Shell und zuletzt besuchte Raumübersicht offline verfügbar. Im Zeichenraum ohne Verbindung: Banner oben „Keine Verbindung. Du siehst den letzten Stand – Zeichnen geht wieder, sobald du online bist.“ und Leinwand schreibgeschützt (Phase 1). Phase 2: eigene Striche offline in IndexedDB puffern und beim Wiederverbinden senden. Bei Rückkehr kurz „Wieder verbunden.“
- **Updates:** Wartet ein neuer Service Worker, erscheint der Toast „Eine neue Version ist da.“ mit „Neu laden“.
- **Standalone-Darstellung:** `theme-color` passt zur Kopfleiste. Keine Browser-Zurück-Annahme, der Zeichenraum hat einen eigenen Zurück-Weg (Wortmarke bzw. Mobile-Zurück-Button). Optional `window-controls-overlay` auf Desktop.
- **Deep Links:** Einladungs- und Live-Links öffnen in der installierten App, wenn sie im Scope liegen.
- Lighthouse „Installable“ ohne Fehler, PWA-Checkliste grün.

---

## 9. Barrierefreiheit (Pflicht)

- Echte `<button>`, `<a href>`, `<input>` + `<label>`. Keine klickbaren `div`s.
- Icon-Buttons mit `aria-label`. Werkzeuge mit `aria-pressed`. Farbwahl und Strichstärke als `radiogroup`/`radio` mit `aria-checked`. Schalter als `role="switch"`. Dialoge mit `role="dialog"`/`alertdialog`, `aria-modal`, Fokusfalle, ESC schließt, Fokus zurück auf den Auslöser.
- Sichtbarer Fokus: 2 px Ultramarin, 2 px Abstand.
- Kontrast: Text ≥ 4,5:1 (gilt auch für 11–12-px-Labels). Farbe nie als einziges Merkmal (Namen, Ringe, Haken).
- Trefferflächen ≥ 44 × 44 px.
- `prefers-reduced-motion`: pulsierenden Live-Punkt und Cursor-Animation abschalten.
- Tastatur (optional, Phase 2): B Stift, E Radierer, L Linie, R Formen, Strg/⌘+Z Rückgängig, Strg/⌘+⇧+Z Wiederholen. Nur aktiv, wenn kein Eingabefeld den Fokus hat.

---

## 10. Abgleich mit der bestehenden App

Der aktuelle Stand (Screenshot der Live-Seite) hat: Raum-Dropdown, „Create a room“, Tool-Select (pencil), Color-Input, „Redraw“, „Clear“, „Sign out“, „Room administration“, „Users“. Zuordnung:

| Bestehend | Neu |
|---|---|
| Raum-Dropdown, `?room=` | Raumübersicht + Route je Raum. Bestehende `?room=`-Links weiterleiten |
| Create a room | „Neuer Raum“ in der Raumübersicht |
| Tool-Select | Werkzeugleiste (Desktop) bzw. Dock (Mobile) |
| Color-Input | persönliche Farben nach Raumregeln (kein freier Color-Picker) |
| Redraw | entfällt in der UI (Neuzeichnen passiert automatisch beim Laden/Wiederverbinden) |
| Clear | „Leinwand leeren“ in Zwischenstände, nur Raumadmin, mit Bestätigung |
| Sign out | Kontomenü „Abmelden“ |
| Room administration | Raumverwaltung (Einstellungen + Zwischenstände) |
| Users | Teilnehmerliste mit Rollen, Status, Farben |

Bestehende Daten (Räume, Nutzer, Zeichnungen) müssen erhalten bleiben. Migration: vorhandene Räume → `visibility` aus dem bisherigen Verhalten ableiten, Ersteller → Raumadmin, bestehende Rollen erhalten, bisherige Farben gemäß Projektentscheidung übernehmen.

---

## 11. Abnahmekriterien

- [ ] Die Screens entsprechen den Screenshots in Layout, Abständen, Farben, Typografie und Texten (Abweichung nur, wo das bestehende Framework es erzwingt).
- [ ] Die Abläufe 1–5 aus Abschnitt 6 funktionieren mit zwei echten Browsern parallel.
- [ ] Live-Cursor mit Namensfähnchen erscheinen beim Gegenüber in < 150 ms (lokales Netz).
- [ ] Farbregeln: Mit „3 feste Farben, eindeutig“ und 4 Personen hat jede Person 3 eigene Farben. Ein Wechsel ist nur innerhalb der eigenen Farben möglich. Die Startfarbe bleibt nach Reload erhalten.
- [ ] Rechte nach Abschnitt 2 werden im Backend durchgesetzt (getestet per API ohne UI).
- [ ] Zuschauer ohne Konto sehen die Live-Ansicht über den Zuschau-Link. Bei einem privaten Raum ist der Link wirkungslos.
- [ ] Mitzeichnen-Link: Er läuft nach 7 Tagen ab, verlangt Login und setzt die Rolle Zeichner.
- [ ] Wiederherstellen und Leinwand leeren legen vorher einen Auto-Zwischenstand an und wirken bei allen sofort.
- [ ] „Als neuen Raum öffnen“ lässt den Ursprungsraum unverändert.
- [ ] E-Mail-Registrierung mit Bestätigungsmail, Passwort-Reset, Google- und Facebook-Login funktionieren, Konten mit gleicher E-Mail werden verknüpft.
- [ ] Smartphone 390 px: Werkzeuge im Dock, Palette öffnet per Tipp auf die Farbe und schließt bei Farbwahl sofort, die Zeichnung ist danach wieder frei sichtbar.
- [ ] PWA: installierbar auf Android/Chrome und Desktop-Chrome/Edge, iOS-Anleitung erscheint in Safari, maskierbares Icon wird korrekt beschnitten, Offline-Seite erscheint ohne Netz, Update-Toast erscheint nach einem Deploy.
- [ ] Lighthouse: Accessibility ≥ 95, Best Practices ≥ 95, PWA installierbar.
