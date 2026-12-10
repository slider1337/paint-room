# Umsetzungsplan für Paint-Room

Ausgangspunkt war ein PHP-Worker mit Teilnehmern und Zeichenstrichen im Speicher. Der Browser kennt den Stift und spielt Redraw lokal ab. Der Plan führt schrittweise von diesem Stand zu den Raumfunktionen aus der [AGENTS.md](../AGENTS.md). Etappe 1 ist umgesetzt. In Etappe 2 funktionieren Konten und Sitzungen mit GitHub. Die Anmeldung über Google und Facebook steht noch aus. Die Konfiguration für den Betrieb steht in der README.

## 1. Raumzustand adressierbar und dauerhaft machen

Den bestehenden Zeichenraum als ersten Raum mit stabiler ID führen. Raumzustand und Verbindungsverwaltung in `Room.php` trennen. Zeichenoperationen pro Raum in verbindlicher Reihenfolge dauerhaft speichern. Den Stand beim Beitritt laden und danach Live-Änderungen lückenlos anschließen. Zunächst einen Worker betreiben.

**Abnahme.** Nach einem Container-Neustart erscheint dasselbe Bild. Wer beitritt, während jemand zeichnet, sieht jeden bestätigten Strich genau einmal. Die bisherigen WebSocket-Pfade funktionieren weiter.

## 2. Social Login und verlässliche Nutzeridentitäten

Google und Facebook als Anmeldeoptionen auf der Startseite anbieten. Externe Identitäten stabil einem lokalen Konto zuordnen. HTTP-Anfragen und WebSocket-Verbindungen derselben Sitzung zuordnen, damit Raumrechte später auf beiden Wegen gelten. Den ersten Superadmin gezielt einem Konto zuweisen.

**Abnahme.** Der Beitritt zum Zeichenraum gelingt sowohl mit einem Google-Konto als auch mit einem Facebook-Konto. Die wiederholte Anmeldung beim jeweiligen Anbieter führt zum selben lokalen Konto, auch bei geändertem Anzeigenamen. Nach der Abmeldung kann eine bestehende Verbindung keine geschützte Aktion mehr ausführen.

## 3. Räume, Einladungen und Live-Zuschauer

Raumliste, Raumerstellung und Beitritt bauen. Beim Erstellen den Besitzer als Raumadmin eintragen. Öffentliche Räume auffindbar machen und den Zugriff auf private Räume über Mitgliedschaften und Einladungen regeln. Alle Rechte serverseitig pro Aktion und Raum prüfen. Der Zuschauer erhält das aktuelle Bild und anschließend denselben Live-Zeichenstrom wie ein Zeichner.

**Abnahme.** Zwei Räume parallel öffnen. Ein Strich in A erscheint nur in A. Ein Zuschauer sieht ihn live, kann aber keine Änderung auslösen. Ein Raumadmin kann in seinen Raum einladen und hat dadurch keine Sonderrechte im Nachbarraum. Eine private Raum-URL allein gewährt keinen Zutritt. Den raumübergreifenden Zugriff des Superadmins gesondert testen.

## 4. Werkzeuge und Farbregeln

Die vorhandene Stiftnachricht um Werkzeug, Farbe und die nötigen Zeichenparameter erweitern. Alte Stiftstriche mit ihren bisherigen Darstellungswerten laden. Weitere Werkzeuge einzeln ergänzen und ihre Freigabe je Raum prüfen. Die drei Farbeinstellungen unabhängig umsetzen: Wechsel erlaubt, Farben exklusiv, feste Palette mit einstellbarer Größe. Startfarbe, aktive Farbe und Palette an Konto und Raum binden. Bei festen Paletten die Farbfelder mit Namen für alle im Raum anzeigen.

**Abnahme.** Bei gleichzeitigem Erstbeitritt bleiben exklusive Farben eindeutig. Bei erneutem Beitritt sind Farbe und Palette erhalten. Ein gesperrtes Werkzeug oder eine unzulässige Farbe verändert das Bild auch über eine direkte WebSocket-Nachricht nicht. Ein bereits gezeichneter Strich behält seine Farbe, wenn sein Zeichner die aktive Farbe wechselt.

## 5. Zwischenstände und Raumsteuerung

Einen Zwischenstand an eine eindeutige Version der Zeichnung binden. Beim Erstellen eines Raums aus diesem Stand ein unabhängiges Bild anlegen. Adminaktionen im selben geordneten Zeichenstrom wie neue Striche verarbeiten, damit alle Teilnehmer dasselbe Ergebnis sehen.

| Funktion | Abnahme |
| --- | --- |
| Speichern und Reset | Stand A speichern, weiterzeichnen, auf A zurücksetzen. Bereits verbundene und später beitretende Teilnehmer sehen A. |
| Clear | Das aktuelle Bild wird bei allen leer. A bleibt für einen späteren Reset verfügbar. |
| Raum aus Zwischenstand | Im neuen Raum auf A weiterzeichnen. Ursprungsraum und gespeicherter Stand A bleiben unverändert. |
| Redraw | Zwei Teilnehmer sehen die Wiedergabe. Ein währenddessen erzeugter Strich bleibt bei beiden sichtbar. In einem zweiten Raum läuft keine Wiedergabe an. |
| Sperren und Pausieren | Die vereinbarten Regeln für neue Beitritte und laufende Zeichensitzungen prüfen, einschließlich Entsperren und Fortsetzen. |

## 6. Bildexport, Teilen und Einführung

Den aktuellen Bildstand für alle mit Lesezugriff als PNG exportieren. Zum Teilen die Bilddatei über die Gerätefunktion anbieten, mit Download als Rückfalloption. Vor dem ersten produktiven Update mit persistenten Daten Sicherung, Wiederherstellung und Datenmigration mit der Docker-Konfiguration erproben.

**Abnahme.** Ein Zuschauer kann nach Zeichnen, Reset und Clear jeweils das sichtbare Ergebnis exportieren. Ein Empfänger kann das Bild öffnen, ohne Zugriff auf den privaten Ursprungsraum zu erhalten. Nach Wiederherstellung einer Sicherung sind Zeichnung, Zwischenstände, Rollen und Paletten verfügbar.

## Offene Entscheidungen vor der jeweiligen Etappe

| Etappe | Zu klären |
| --- | --- |
| 3 | Dürfen Gäste öffentliche Räume ohne Login live ansehen? Wie wird ein Zuschauer zum Zeichner? |
| 4 | Erste zusätzliche Werkzeuge und Farbstandard für neue Räume. Was passiert, wenn für eine exklusive Palette zu wenige freie Farben bleiben oder der Admin bestehende Paletten verkleinert? |
| 5 | Wer darf Zwischenstände speichern oder als Grundlage für einen neuen Raum verwenden? Vorschlag für die Raumsteuerung: Sperren stoppt neue Beitritte, Pausieren unterbricht das Zeichnen bei weiterhin sichtbarem Bild. |

## Lieferung und Tests

Jede Änderung über einen eigenen Branch und Pull Request liefern. Die Etappen können bei Bedarf mehrere PRs umfassen. Für PHP gelten Composer, PHPStan Level 10 und mindestens 90 % Unit-Testabdeckung. Die CI prüft Pull Requests und Pushes auf `master`. Die vorhandenen Raum- und WebSocket-Tests schrittweise erweitern. Browserübergreifende Abläufe mit getrennten Sitzungen prüfen, insbesondere Wiedergabe, Rollenwechsel und Reconnect.
