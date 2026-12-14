# JVSchiebetor – Einzelkachel für IP-Symcon 9.0

Eigenständiges HTML-SDK-Modul für das vorhandene **Schiebetor**, mit der bewährten Oberfläche von [JVGaragentor](https://github.com/johannes-veit/JVGaragentor): **AUF**, **STOP**, **ZU** und rechts eine farbige Zustandsfläche (grün offen, rot geschlossen, gelb pulsierend öffnend, rot pulsierend schließend). Zeitbasierte Prozent- und Restzeitanzeige.

## Grundsätze

- Die bestehende Schiebetor-Kategorie mit allen Variablen, Verknüpfungen, Skripten und Ereignissen bleibt erhalten. Das Modul löscht und verschiebt keine Bestandsobjekte.
- Torbefehle ausschließlich über die bereits vorhandenen Symcon-Skripte, niemals direkt über Garagentor-/andere Shelly-Ausgänge.
- **Bedienung standardmäßig gesperrt** (`EnableControl = false`); vor der Freigabe müssen alle Variablen/Skripte und tatsächlichen Zustände geprüft werden.
- Reines Installieren, Konfigurieren, Initialisieren und Statuslesen lösen **keine Torfahrt, keine Push-Nachricht** aus.
- Die Fahrtrichtung wird ausschließlich aus den separaten Laufmeldungen SW1/SW2 ermittelt. Die Position bleibt eine Schätzung.

## Vorbelegte IDs (vor Aktivierung auf der SymBox überprüfen)

| Funktion | Objekt-ID |
| --- | ---: |
| Shelly online | 56731 |
| Endlage AUF | 44652 |
| Endlage ZU | 56808 |
| Relais O1 AUF | 27549 |
| Relais O2 ZU | 30180 |
| Relais O3 STOP | 49383 |
| Bestehendes AUF-Skript | 12119 |
| Bestehendes STOP-Skript | 29055 |
| Bestehendes ZU-Skript | 26612 |

## Installation

1. In der IP-Symcon-Modulverwaltung diese Bibliothek als GitHub-URL hinzufügen: `https://github.com/johannes-veit/JVSchiebetor`. Änderungen übernehmen/Module aktualisieren.
2. Neue Instanz **JV Schiebetor (HTML-Kachel)** anlegen und die vorbelegten Objekt-IDs anhand des tatsächlichen Objektbaums kontrollieren.
3. Ohne Fahrbefehl Status und Visualisierung prüfen. Bedienung bleibt bis zur gesonderten Freigabe gesperrt.
4. Eine **neue sichtbare** Kategorie für die kombinierte Ansicht anlegen und Schiebetor-Kachelinstanz sowie bestehende Garagentor-Kachelinstanz #15957 dort verknüpfen: **Schiebetor oben, Garagentor darunter**.

### Wichtig: GPS-Push / ausgeblendete alte Kategorie

Die vorhandene Schiebetor-Kategorie **#21149** ist derzeit auch als bisheriges Ziel der GPS-Push-Navigation vorgesehen. Wird diese Kategorie komplett mit `IPS_SetHidden(21149, true)` ausgeblendet, verschwindet sie samt Unterobjekten aus der Visualisierung. Daher **zuerst** eine neue sichtbare gemeinsame Kategorie schaffen und die GPS-Navigation gezielt auf diese neue Kategorie umstellen. **Erst danach** die alte Kategorie in der Visualisierung ausblenden. Der Push-Auslöser und die bestehende Steuerlogik sollen unverändert weiterarbeiten.

Diese Umstellung der Symcon-Konfiguration ist **nicht** Bestandteil der GitHub-Veröffentlichung und nicht automatisch erfolgt.

## Stand

Vorbereitete Erstversion. Die PHP/HTML-Logik muss auf der konkreten SymBox noch passiv geprüft werden. Keine physische Testfahrt durchgeführt.

## Version 0.2.0 / Build 3 – Statusgerät und Warnleuchte

| Funktion | Objekt-ID |
|---|---:|
| SW1 Fahrt AUF | 56511 |
| SW2 Fahrt ZU | 32243 |
| SW3 SKS OK | 47901 |
| Erreichbarkeit | 20465 |
| O1 Warnleuchte Rückmeldung | 17910 |

Statusgerät #46468, LAN .94. Keine Änderungen an GPS, Fahrskripten oder Sicherheitskreisen. Bei SW3-Störung erscheint „Lichtgitter ignorieren“ als reine Warnleuchtenaktion; die Schutzfunktion bleibt aktiv. Notbetrieb 300 s, rot pulsierende Anzeige, 3 s Anzeigenachlauf, Rohstatus separat sichtbar. Keine automatische Verlängerung. Geräte-Timer unabhängig von Symcon. Freigabe der Warnleuchte standardmäßig AUS; erst nach physischer Prüfung, dass O1 ausschließlich die rote Leuchte steuert. Geräteseitige Konfiguration wird vor Aktivierung geprüft. Keine automatische Archivkonfiguration: die fünf Statusvariablen im Archiv aktivieren. Vor Freigabe tatsächliche Rückmeldungen, Timer, Neustart und Fehlerfall vor Ort prüfen.

## Version 0.2.1 / Build 4

Kompakte Lichtgitter-Zeile ohne zusätzliche SW3-/Warnleuchten-Beschreibung. Der Rohstatus bleibt intern unverändert; echte Kommunikations- und Warnleuchtenfehler bleiben in der Überschrift erkennbar. Keine Änderung der Steuerlogik.

## Version 0.2.2 / Build 5

Die Warnleuchten-Laufzeit wird ausschließlich in Symcon (`WARNING_LAMP_SECONDS = 300`) festgelegt und bei jeder manuellen Aktivierung als `Switch.Set`-Parameter `toggle_after` an das fest zugeordnete Warnleuchtengerät übergeben. Shelly O1: Detached, Start AUS, Auto-ON AUS, Auto-OFF AUS. Der einmalige Gerätetimer läuft unabhängig von der Netzwerkverbindung weiter. Countdown und 3 s Anzeigenachlauf bleiben unverändert. Keine automatische Änderung der Shelly-Konfiguration, keine Änderung an Torbefehlen, GPS oder Sicherheitskreisen.

## Version 0.2.3 / Build 6

Positionsschätzung aus SW1/SW2, unabhängig von Funk, LCN, Symcon oder Tastenfeld. Nominale Vollfahrt AUF 32,5 s / ZU 43,5 s; 2 s / 5 s Rampen. Physische Endlagen kalibrieren 0/100 %, auch bei kurz nachlaufender Fahrmeldung. Zwischenstopp und Richtungswechsel integrieren bis zur tatsächlichen Statusänderung; kurze Teilfahrten mit angenähertem Dreiecksprofil. Fehlende/inkonsistente Rückmeldung oder Beobachtungslücke >5 s verwirft die ungesicherte Schätzung bis zur neuen Endlagenreferenz. Kein neuer Freigabeschalter, keine Änderung der Fahrbefehle, GPS oder Warnleuchte. Für C1 Kurz=STOP bei Fahrt siehe JVGaragentor 1.2.26. Test: php tests/position_sim.php (reine Simulation).

## 0.2.4 / Build 7

Vorzeitiges Beenden der separat angeschlossenen roten Warnleuchte: sofortiger Buttontext „Wird beendet …“, eigener zeitlich begrenzter OFF-Auftrag, maximal drei bestätigte Abschaltversuche, direkte Prüfung von O1 und Timerstatus statt alleiniger RPC-Antwort oder MQTT-Zwischenspeicher. Drei Sekunden Anzeigenachlauf erst ab bestätigtem AUS. Keine automatische ON-Wiederholung, keine Änderung von 300 s, Fahrbefehlen, GPS, LCN oder Sicherheitskreisen. Test: `php tests/lamp_stop_sim.php` (ohne Hardware).

## 0.2.5 / Build 8 – Live-Kachel und Positionsstabilität

Sofortiger Aufbau mit eingebettetem Status, read-only LiveStatus-Anforderung beim Öffnen, Fokus/Resume und Wiederverbindung, 2 s Lebenszeichen bei Stillstand und 1 s bei Fahrt. Fehlgeschlagene Visu-Zustellung wird beim Watchdog erneut versucht. Keine Wiederholung von Fahr- oder Warnleuchtenbefehlen durch die Live-Kachel. Bei >8 s ohne Status wird der letzte Prozentwert ausdrücklich als historisch gezeigt; AUF/ZU werden bis zum nächsten gültigen Status nicht ausgelöst, der manuelle STOP bleibt bei bisheriger Freigabe verfügbar. Alte Client-Timer und Listener werden bereinigt; keine externen Ressourcen.

Physische Endlagen des ursprünglichen erreichbaren Shelly bleiben auch bei gestörter Fahrtrückmeldung bekannt. Verzögerte Watchdog-Ausführung verwirft die Referenz nicht, wenn Zustände und Änderungszeitpunkte der sechs relevanten Variablen unverändert sind. Bei höchstens 2 s überlappenden Laufmeldungen wird die Schätzung eingefroren und anschließend näherungsweise fortgesetzt. Bei echter Rückmeldelücke/Online-Verlust bleibt der letzte Schätzwert als historischer Wert sichtbar, bis eine neue Endlage bestätigt ist. Kein Positionswert dient als Fahrfreigabe. Bestehende Tor-, LCN-, GPS- und Warnleuchtenlogik unverändert. Tests: php tests/position_live_sim.php, node tests/visual_live_sim.js.

## 0.2.6 / Build 9 – passive Diagnose

Zwei automatisch angelegte Textvariablen `DiagnosisLigi` und `DiagnosisLamp`. JSON-Zeilen mit Zeitstempel Europe/Berlin, SW3-Flanken, relevanten Torzustandsänderungen, Endlagen, Positionsschätzung, Erreichbarkeit, O1 und Warnleuchtenphase; Ereigniswert und nachträglich gelesener Kontext werden unterschieden. RPC-Aufruf/-Antwort, HTTP, Laufzeit, cURL-/RPC-Fehler, ausgewählte Rückgabefelder, Abschaltversuche und Bestätigung. Maximal 128 KiB pro Variable, höchstens 14 Tage (stündliche Bereinigung während laufendem Symcon, bei jedem Logeintrag zusätzlich); bei hoher Ereignisrate älteste Einträge zuerst verwerfen. Keine Archivierung der neuen Textvariablen aktivieren. Historische Warnleuchtenfehler werden in der LIGI-Überschrift ausdrücklich benannt, nicht automatisch gelöscht. Keine Änderung von Torbefehlen, Sicherheitskreisen, Warnleuchten-Schaltlogik, Positionsschätzung oder Live-Zeitsteuerung. Diagnose startet ab Installation, kein rückwirkender Verlauf.

## 0.2.7 / Build 10

Nur Visu-Textkorrektur: kein Warnleuchten-Text und kein technischer Fehler-Tooltip in der Kachel. Bei beendetem Notbetrieb und O1 AUS wird ein früherer Fehler nur in der Diagnose dokumentiert. Aktuelle Fehler bleiben ohne technische Bezeichnung als „Fehler“ erkennbar. Keine Änderung der PHP-Steuerung, Diagnose, Position, Timer oder Freigaben.

## 0.2.8 / Build 11 – Live-Prozesssicherheit

Fester 1-s-Watchdog, 2-s-Lebenszeichen bei Stillstand. Monotone `liveSeq`, alte und doppelte Frames werden ignoriert. Read-only Statusbestätigung mit Client-Token beim Öffnen, nach Standby und Verbindungsabbruch; AUF/ZU erst bei bestätigtem Status, manuelles STOP ohne zusätzliche Sperre. Keine automatische Wiederholung von Fahrbefehlen. Identische direkt aufeinanderfolgende AUF-/ZU-Anforderungen innerhalb 400 ms werden clientseitig verworfen; Richtungswechsel und STOP nicht verzögert. Alte Notbetriebsrevisionen können die Bediensperre nicht aufheben. Unverändertes Layout, PHP-Fahr-/Notbetriebslogik, Positionsschätzung und Diagnose. Keine neuen Einstellungen.

## 0.2.9 / Build 12 – LIGI-Bericht für ChatGPT

Instanzkonfiguration: Button „LIGI-Diagnose – Senden an ChatGPT (nur lesen)“. Erzeugt auf Anforderung einen kopierbaren Textbericht aus den vorhandenen 14-Tage-Variablen, aktuellen Rohwerten und dem zuletzt publizierten Modulstatus. Beobachtete GRUEN/ROT-Wechsel, Zeitabschnitte, Torposition, Online-Ausfälle, zeitliche Nähe (±10 s) und vollständige erhaltene LIGI-/Notbetriebsverläufe. SW3-Flanken getrennt gezählt; unvollständige Abschnitte ausdrücklich markiert. Kein Upload, kein neuer Speicher, keine zusätzlichen Abfragen oder Timer. Keine Änderung von Visualisierung, Statusversand, Fahrbefehlen, Freigaben oder Diagnoseaufzeichnung.

## 0.2.10 / Build 13 – flüssige Positions-/Restzeitanzeige

Bei bestätigter Fahrt und gültiger Zwischenposition übermittelt der Server das vorhandene Rampenmodell zusätzlich als reine Darstellungsinformation. Die HTML-Kachel berechnet zwischen den unveränderten Servermeldungen alle 250 ms eine geschätzte Position und Restzeit, maximal 3 s ab der letzten Meldung. Keine neuen Netzwerkabfragen, Timer oder Fahrbefehle. Bei Stopp, Richtungswechsel, Endlage oder ungültiger Rückmeldung hat die neue Servermeldung sofort Vorrang. Kein extrapoliertes 0/100 %, keine Fortschreibung bei Offline, Resume ohne Bestätigung oder unbekannter Position. Nach drei Sekunden ohne Meldung wird die Fortschreibung eingefroren; der vorhandene Offline-/Letzter-Stand-Mechanismus bleibt aktiv. Bestehende Fahrzeitberechnung, Steuerung, Layout, Freigaben und Diagnoseaufzeichnung unverändert.

## 0.2.11 / Build 14 – Lichtgitteranzeige in Endlage ZU

Bei bestätigter physischer Endlage ZU bleibt das LIGI-Feld im normalen Betrieb ohne Text, Statuspunkt und Startschaltfläche. Die Rückmeldung MOD 45 ist dort laut Anlagentest nicht zuverlässig als physischer Schutzfeldstatus interpretierbar. Sobald Endlage ZU verlassen wird, erscheint der aktuelle SW3-Status wieder. Notbetrieb, Countdown, Nachlauf, Beenden-Schaltfläche und aktuelle Warnleuchtenfehler bleiben sichtbar. Unbekannte bzw. veraltete Endlagen werden nicht als bestätigt behandelt. Ausschließlich Anzeigeänderung; Rohstatus, Diagnose, Ereignisse, Timer, Motor- und Warnleuchtenlogik sowie Freigaben unverändert.
