# Paint-Room

## Produktziel

Menschen melden sich mit ihrem Google- oder Facebook-Konto an und können öffentliche oder private Zeichenräume anlegen. Jeder Raum hat eine eigene gemeinsame Leinwand. Wer beitritt, sieht das aktuelle Bild und kann alle weiteren Striche live verfolgen.

## Rollen und Rechte

| Rolle | Rechte |
| --- | --- |
| Superadmin | Darf alle Aktionen in allen Räumen ausführen. |
| Raumadmin | Wer einen Raum erstellt, wird dessen Besitzer und Raumadmin. Darf dort zeichnen, Werkzeuge freigeben, Farbregeln festlegen, Personen einladen, den Raum sperren oder pausieren sowie Reset, Clear und Redraw auslösen. |
| Zeichner | Darf im jeweiligen Raum mit den freigegebenen Werkzeugen zeichnen. |
| Zuschauer | Hat Lesezugriff und kann das Zeichnen live verfolgen. |

Alle mit Lesezugriff können die aktuelle Leinwand jederzeit als Bild herunterladen oder teilen. Wer ein geteiltes Bild erhält, braucht für den Zutritt zu einem privaten Raum weiterhin eine eigene Berechtigung.

## Zeichnen im Raum

- **Werkzeuge.** Es gibt mehrere Zeichenwerkzeuge. Der Server prüft bei ihrer Verwendung sowohl das Zeichenrecht der Person als auch die Werkzeugfreigabe des Raums.

### Farben

Beim ersten Beitritt erhält jede Person eine Startfarbe. Ihre aktive Farbe bleibt beim erneuten Beitritt zum selben Raum erhalten. Der Raumadmin legt drei Regeln pro Raum fest:

| Einstellung | Wirkung |
| --- | --- |
| Farbwechsel | Erlaubt oder sperrt den Wechsel der aktiven Zeichenfarbe. Bei einer festen Palette ist der Wechsel auf deren Farben beschränkt. |
| Eindeutige Farben | Legt fest, ob eine Farbe im Raum nur einer Person zugeordnet sein darf. Das gilt bei der Erstzuweisung, für feste Paletten und bei späteren Farbwechseln. |
| Feste Palette pro Zeichner | Legt fest, ob jeder Zeichner eine feste Palette erhält und wie viele Farben sie enthält. Die Zuordnung von Namen und Farbfeldern ist für alle im Raum sichtbar. |

## Leinwand und Zwischenstände

Der aktuelle Bildstand lässt sich als Zwischenstand speichern. Aus einem gespeicherten Zwischenstand kann ein neuer Raum mit einer unabhängigen Leinwand entstehen.

| Adminaktion | Wirkung für alle im betroffenen Raum |
| --- | --- |
| Reset | Stellt einen ausgewählten gespeicherten Zwischenstand auf der aktuellen Leinwand wieder her. |
| Clear | Löscht das aktuelle Bild. Die Leinwand ist danach leer. Gespeicherte Zwischenstände bleiben erhalten. |
| Redraw | Spielt die Zeichnung für alle im Raum erneut ab. Während der Wiedergabe eintreffende Striche bleiben erhalten. |

## Entwicklung

- **Workflow.** Jede Änderung erfolgt auf einem eigenen Branch und gelangt per Pull Request nach `master`. Begründe Änderungen an dieser Datei kurz im Chat.
- **Qualität.** Die CI prüft Pull Requests und Pushes auf `master`. Tests und PHPStan auf Level 10 müssen bestehen. Unit-Tests müssen mindestens 90 % der ausführbaren Zeilen des PHP-Produktivcodes abdecken.
- **PHP.** Verwende Composer für Pakete und Autoloading.
- **Betrieb.** Betreibe den Dienst mit genau einem Worker, solange Raumzustände nur im Prozessspeicher liegen.
- **Redraw-Test.** Prüfe mit zwei Teilnehmern im Zielraum und einem in einem anderen Raum, dass beide im Zielraum die Wiedergabe samt neuen Strichen sehen und der andere Raum unbeeinflusst bleibt.
