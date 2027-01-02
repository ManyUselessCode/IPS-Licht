# IPS-Licht

Symcon-Modul für Licht mit KNX. Eine Instanz steuert eine Lampengruppe.

## Funktionen

- Tasten schalten die Gruppe um: Ist eine Lampe an, gehen alle aus, sonst alle an.
- MDT-LEDs (Farbwert) und Jung-LEDs (je eine GA für Rot und Grün) zeigen den Zustand: grün = an, rot = aus. Bei Jung-LEDs darf Rot fehlen, dann leuchtet nur Grün, solange das Licht an ist.
- Nachlauf 0: Der Präsenzmelder schaltet aus, sobald kein Melder mehr Präsenz meldet. Ohne Melder geht das Licht nie automatisch aus.
- Nachlauf größer 0: Präsenz wird ignoriert. Das Licht geht nach dieser Zeit aus, sie beginnt bei jedem Einschalten einer Lampe neu.
- Nach dem Symcon-Start wartet das Modul auf den Anstoß `IPS_RequestAction(ID, "Startzustand", 0)` aus einem Skript, das vorher Status und Melder gelesen hat. Kommt er nicht, startet es nach 5 bis 6 Minuten selbst. Dann liest das Modul Status und Melder und schaltet bei Nachlauf 0 aus, wenn Licht an ist und keine Präsenz gemeldet wird.
- Ein Melder schaltet nie ein.

## Dimmen

Lampen dürfen eine Instanz "Dimmen" (KNX DPT 5.001) haben. Sie werden dann gemeinsam von einer Instanz **Dimmgruppe** gedimmt:

- Jede Lampe hat eine Helligkeit von 1 bis 100 % und einen eigenen Startwert. Je Lampe wird sie auf den Bereich von der dunkelsten bis zur hellsten Stufe umgerechnet. Läuft eine Lampe umgekehrt, ist die dunkelste Stufe die größere Zahl.
- Eine Wippe macht jede Lampe, die an ist, von ihrer eigenen Helligkeit aus heller oder dunkler. Eine später eingeschaltete Lampe übernimmt die Helligkeit der hellsten. Drei Sekunden, nachdem alle Lampen aus sind, gelten wieder die Startwerte.
- Der Regler "Helligkeit" stellt alle Lampen, die an sind, auf denselben Wert.
- "Schaltaktor davor": Der Dimmwert allein schaltet die Lampe nicht ein. Der Dimmer bekommt ihn dann auch bei ausgeschalteter Lampe.
- "Hell starten": Die Lampe geht mit der hellsten Stufe an und wird nach zwei Sekunden gedimmt, für LEDs, die gedimmt nicht anspringen.
- Stimmung: Eine Taste stellt die dunkelste Stufe ein, schaltet die Lampen mit "Stimmung" ein und alle anderen aus.
- Ändert sich die Lampenliste einer Licht-Instanz, die Dimmgruppe einmal neu übernehmen.

## Variablen

- **Licht:** Schalter für die Gruppe in WebFront und App.
- **Grund:** Text zur letzten Änderung, zum Beispiel "Aus: keine Präsenz". Zum Auswerten im Archiv aufzeichnen.

- **Dimmgruppe:** Helligkeit (Regler), Stimmung (ist sie aktiv) und Grund.

## Tests

`php -d disable_functions=time,microtime tests/test.php`

## Voraussetzung

KNX-DPT-Instanzen: DPT 1 für Lampen und Jung-LEDs, DPT 3 für Dimm-Wippen, DPT 5 für MDT-LEDs und Dimmen. Schalten und Status sind getrennte Instanzen.
