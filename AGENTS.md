# Paint-Room

Paint-Room ist ein öffentlicher Zeichenraum im Browser. Alle zeichnen live auf derselben Leinwand. Zum Mitmachen genügt ein frei gewählter, noch verfügbarer Anzeigename. Wer später dazukommt, sieht das aktuelle Bild.

- Arbeite für jede Änderung auf einem eigenen Branch und bringe sie per Pull Request nach `master`.
- Die CI prüft Pull Requests und Pushes auf `master`. Tests und PHPStan auf Level 10 müssen bestehen. Unit-Tests müssen mindestens 90 % der ausführbaren Zeilen des PHP-Produktivcodes abdecken.
- Verwende Composer für PHP-Pakete und Autoloading.
- Betreibe den Raum mit genau einem Worker, solange Bild und Teilnehmerliste im Prozessspeicher liegen.
- Prüfe Änderungen an Redraw mit zwei Browser-Tabs. Die Wiedergabe läuft nur im auslösenden Tab und muss währenddessen neu eintreffende Striche erhalten. Clear leert die Leinwand und den Zeichenverlauf für alle.
- Begründe Änderungen an dieser Datei kurz im Chat.
