# JVSchiebetor – Einzelkachel für IP-Symcon 9.0

Eigenständiges HTML-SDK-Modul für das vorhandene **Schiebetor**, mit der bewährten Oberfläche von [JVGaragentor](https://github.com/johannes-veit/JVGaragentor): **AUF**, **STOP**, **ZU** und rechts eine farbige Zustandsfläche (grün offen, rot geschlossen, gelb pulsierend öffnend, rot pulsierend schließend). **Keine Prozent- und keine Restzeit-Anzeige.**

## Grundsätze

- Die bestehende Schiebetor-Kategorie mit allen Variablen, Verknüpfungen, Skripten und Ereignissen bleibt erhalten. Das Modul löscht und verschiebt keine Bestandsobjekte.
- Torbefehle ausschließlich über die bereits vorhandenen Symcon-Skripte, niemals direkt über Garagentor-/andere Shelly-Ausgänge.
- **Bedienung standardmäßig gesperrt** (`EnableControl = false`); vor der Freigabe müssen alle Variablen/Skripte und tatsächlichen Zustände geprüft werden.
- Reines Installieren, Konfigurieren, Initialisieren und Statuslesen lösen **keine Torfahrt, keine Push-Nachricht** aus.
- Die Fahrtrichtung wird anhand von Endlagenwechseln und Schaltimpulsen **abgeleitet**. Ein Relaisimpuls ist kein sicherer Nachweis einer laufenden Torfahrt.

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
