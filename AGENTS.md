# Paint-Room

- Verwende Composer für PHP-Pakete und Autoloading.
- PHPStan muss auf Level 10 fehlerfrei durchlaufen.
- Unit-Tests müssen mindestens 90 % der ausführbaren Zeilen des PHP-Produktivcodes abdecken.
- Die CI muss bei jedem Push die Tests, die Abdeckungsgrenze und PHPStan prüfen.
- Betreibe den gemeinsamen Raum mit genau einem Worker, solange Bild und Teilnehmerliste im Prozessspeicher liegen.
- Prüfe Änderungen an Redraw mit zwei Browser-Tabs: Während der lokalen Wiedergabe müssen neue Striche aus dem zweiten Tab erhalten bleiben. Redraw selbst darf das Bild im zweiten Tab nicht verändern.
- Begründe jede Änderung an dieser Datei kurz im Chat.
