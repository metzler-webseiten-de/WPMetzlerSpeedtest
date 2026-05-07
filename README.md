# Metzler-Webseiten.de | Server Bandwidth Tester für WordPress

Ein schlankes und ressourcenschonendes WordPress-Plugin zur Messung und Protokollierung der tatsächlichen Upload- und Download-Bandbreite Ihres Webservers. Entwickelt von Metzler-Webseiten.de mit einem klaren Fokus auf Performance, Stabilität und Übersichtlichkeit.

Das Plugin nutzt das globale Cloudflare-Netzwerk (`speed.cloudflare.com`) für präzise cURL-basierte Messungen direkt vom Server aus – ideal zur kontinuierlichen Überwachung der Server-Anbindung und zur Diagnose von potenziellen Performance-Engpässen.

## Kernfunktionen

* **Präzise Messungen:** Testet die tatsächliche Server-Bandbreite über das hochverfügbare Cloudflare-Netzwerk durch den dedizierten Up- und Download von Test-Payloads (10 MB Download / 5 MB Upload).
* **Automatisierte Tests:** Integriert sich nahtlos in den WP-Cronjob. Die Prüfintervalle lassen sich flexibel einstellen (stündlich, alle 6 Stunden, zweimal täglich oder täglich).
* **Händischer Test-Modus:** Sofortige Bandbreitenprüfung per Knopfdruck direkt über das WordPress-Backend, inklusive Live-Feedback und Lade-Animation per AJAX.
* **Übersichtliches Dashboard:** Visuell ansprechende Darstellung der wichtigsten Metriken, wie der Durchschnittswerte (Ø Download & Ø Upload in Mbit/s) sowie der Gesamtzahl aller durchgeführten Tests.
* **Ressourcenschonend:** Lädt keine unnötigen Skripte oder Stylesheets im Frontend. Die Ausführung erfolgt asynchron (bei manuellen Tests) oder ressourcenschonend im Hintergrund via Cronjob.

## Technische Details

Wir verzichten auf unnötigen Code-Ballast. Das Plugin ist auf Stabilität und Wartbarkeit ausgelegt:
* **Eigenes Logbuch:** Die Messergebnisse werden lokal in einer dedizierten, leichtgewichtigen Datenbanktabelle (`metzler_bandwidth_logs`) gespeichert. Die letzten 50 Messungen sind als übersichtliche Tabelle direkt im Backend einsehbar.
* **Kein Frontend-Gewicht:** Das Plugin lädt absolut keine CSS- oder JavaScript-Dateien im Frontend Ihrer Webseite. Die gesamte Logik und das UI beschränken sich ausschließlich auf den Admin-Bereich.
* **Robuste cURL-Aufrufe:** Die Messung erfolgt über direkte, Timeout-gesicherte cURL-Requests (`CURLOPT_TIMEOUT`), sodass hängende Verbindungen Ihren Server in keinem Fall blockieren.

## Installation

Die aktuellste Version des Plugins wird über GitHub als Release bereitgestellt.

1. Laden Sie die neueste Version als ZIP-Datei herunter
2. Navigieren Sie im WordPress-Backend zu **Plugins > Installieren** und klicken Sie oben auf **Plugin hochladen**.
3. Wählen Sie die heruntergeladene ZIP-Datei aus und klicken Sie auf **Jetzt installieren**.
4. Aktivieren Sie das Plugin **Metzler Server Bandwidth Tester**.
5. Nach der Aktivierung steht der neue Menüpunkt **Bandbreite** in der WordPress-Seitenleiste zur Verfügung.

## Konfiguration

Das Plugin ist direkt nach der Installation einsatzbereit und erfordert keine komplexen Einstellungen.

1. **Dashboard aufrufen:** Klicken Sie im WordPress-Backend auf den neuen Menüpunkt **Bandbreite**.
2. **Auto-Intervall festlegen:** Wählen Sie im Bereich "Auto-Intervall" aus, wie oft der Test im Hintergrund ausgeführt werden soll (Stündlich, Alle 6 Stunden, Zweimal täglich oder Täglich) und klicken Sie auf Speichern.
3. **Manuelle Prüfung:** Klicken Sie im Dashboard auf den Button **Jetzt testen**, um sofort eine Messung der Server-Verbindung durchzuführen. Die Seite lädt bei Erfolg automatisch neu und die neuen Daten fließen direkt in die Durchschnittswerte und das Logbuch ein.

## Über Metzler-Webseiten.de

Hinter diesem Plugin steht Tiziano Santo Metzler von Metzler-Webseiten.de – einer Agentur für Online-Marketing, SEO und Webentwicklung aus Hoyerswerda. Wir bauen Webseiten und Systeme, die wartbar bleiben, nicht beim kleinsten Update zusammenbrechen und echten geschäftlichen Mehrwert liefern. Technik ist für uns kein Selbstzweck, sondern solides Handwerk.

Mehr Informationen unter: [metzler-webseiten.de/](https://metzler-webseiten.de/)
