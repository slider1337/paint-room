# Paint-Room

## Produktziel

Nutzer können sich per Social Login anmelden und mehrere öffentliche oder private Zeichenräume anlegen. Jeder Raum hat eine eigene Leinwand. Wer beitritt, sieht das aktuelle Bild und alle weiteren Striche live. Die Raumrolle bestimmt, wer mitzeichnen darf.

| Rolle | Befugnisse |
| --- | --- |
| Superadmin | Darf alle Aktionen in allen Räumen ausführen. |
| Raumadmin | Wer einen Raum erstellt, wird automatisch dessen Besitzer und Raumadmin. Darf dort zeichnen, Personen einladen, den Raum sperren oder pausieren sowie Reset, Clear und Redraw für alle im Raum auslösen. |
| Zeichner | Darf im jeweiligen Raum live mitzeichnen. |
| Zuschauer | Darf das Bild und seine Änderungen live ansehen. Hat nur Leserechte. |

- Es gibt mehrere Zeichenwerkzeuge. Der Raumadmin legt für seinen Raum fest, welche Werkzeuge freigegeben sind. Der Server prüft die Freigabe und das Zeichenrecht bei der Benutzung.
- Beim ersten Beitritt erhält jede Person eine Zeichenfarbe, die aktuell niemand im Raum verwendet. Die Farbe bleibt für diese Person in diesem Raum auch beim erneuten Beitritt erhalten, bis sie sie selbst ändert.
- Zwischenstände lassen sich speichern, im selben Raum wiederherstellen und als Ausgangsbild für einen neuen Raum verwenden. Der neue Raum entwickelt sich unabhängig vom Ursprungsraum.
- Alle mit Lesezugriff können die aktuelle Leinwand jederzeit als Bild herunterladen oder teilen. Das Teilen eines Bildes gewährt keinen Zugang zum privaten Raum.

## Entwicklung

- Arbeite für jede Änderung auf einem eigenen Branch und bringe sie per Pull Request nach `master`.
- Die CI prüft Pull Requests und Pushes auf `master`. Tests und PHPStan auf Level 10 müssen bestehen. Unit-Tests müssen mindestens 90 % der ausführbaren Zeilen des PHP-Produktivcodes abdecken.
- Verwende Composer für PHP-Pakete und Autoloading.
- Betreibe den Dienst mit genau einem Worker, solange Raumzustände nur im Prozessspeicher liegen.
- Prüfe raumweiten Redraw mit zwei Teilnehmern im selben Raum und einem in einem anderen Raum. Die Wiedergabe muss im Zielraum bei beiden ankommen, neue Striche erhalten und den anderen Raum unbeeinflusst lassen.
- Begründe Änderungen an dieser Datei kurz im Chat.
