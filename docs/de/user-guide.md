---
sidebar_position: 2
---

# Benutzerhandbuch

[sSeo-Dokumentation](README.md) · [Entwicklerhandbuch](developer-guide.md) · [Referenz](reference.md)

Öffnen Sie **Manager → Werkzeuge → sSeo**. Fehlt ein Reiter, prüfen Sie die Rollenrechte und Moduleinstellungen. Die Abbildungen zeigen 1.x. In 2.x sind die Bedienelemente anders angeordnet.

## Übersicht

Prüfen Sie nach Änderungen für jede Website die URL-Anzahl und das Erstellungsdatum der `sitemap.xml`. Fehlt die Datei, prüfen Sie die automatische Erstellung und die Schreibrechte des Servers.

![Übersicht](../assets/images/dashboard.jpg)

## Ressourcen

Öffnen Sie ein Dokument, ein Produkt oder einen Artikel. Wählen Sie die Sprache, geben Sie Titel, Beschreibung und Schlüsselwörter ein und speichern Sie die Ressource. Bei Bedarf setzen Sie die kanonische URL und die Robots-Anweisung. Sie können die URL aus der Sitemap ausschließen oder Priorität und Änderungshäufigkeit angeben.

Wählen Sie Website und Sprache und prüfen Sie den HTML-Quelltext. Testen Sie Weiterleitungen mit einem alten Pfad, unter dem keine Ressource mehr liegt.

## Weiterleitungen

Die Regeln greifen, wenn das CMS eine Seite nicht findet. Aktivieren Sie Weiterleitungen in der Konfiguration. Geben Sie den alten Pfad ohne Domain ein, wählen Sie eine oder alle Websites und geben Sie einen neuen Pfad oder eine absolute HTTP(S)-URL an. Wählen Sie `301` für dauerhafte, `302` oder `307` für vorübergehende Weiterleitungen. Speichern und prüfen Sie die alte URL.

`old-page` → `/new-page` · `301`

![Weiterleitungen](../assets/images/redirects.jpg)

## robots.txt

Wählen Sie die Datei der Website und speichern Sie die Crawling-Regeln. Für die Indexierung einer Seite verwenden Sie deren Robots-Feld. Hat jemand die Datei geändert, kopieren Sie Ihren Entwurf vor dem Neuladen und vergleichen Sie beide Fassungen. Prüfen Sie nach einem Schreibfehler jede Datei einzeln.

![robots.txt](../assets/images/robots.jpg)

## Konfiguration

Tragen Sie die IDs von Google Tag Manager und Google Analytics 4 in der Konfiguration jeweils durch Kommas getrennt ein. Lassen Sie ungenutzte Felder leer. Wählen Sie die Abfrageparameter, die `noindex` auslösen sollen.

- Google Tag Manager — `GTM-AAAAAAA`
- Google Analytics 4 — `G-XXXXXXXXXX`

Ersetzen Sie vorhandene Meta-Tags oder ergänzen Sie nur fehlende. Sie können auch die Sitemap-Erstellung aktivieren, sCommerce-Produktattribute für Vorlagen auswählen und festlegen, ob `www.` hinzugefügt oder entfernt wird.

![Konfiguration](../assets/images/configure.jpg)

## Meta-Vorlagen (PRO)

Legen Sie Titel, Beschreibung und Schlüsselwörter als Standard fest. Überschreiben Sie diese in den SEO-Feldern einzelner Seiten. Kopieren Sie bei einem Konflikt Ihre Änderungen, laden Sie das Formular neu und vergleichen Sie die Werte.

`[*pagetitle*] — [(site_name)]`

![Meta-Vorlagen](../assets/images/templates.png)

## sMultisite

Geben Sie für jede sMultisite-Website eigene Analyse-IDs ein. Fehlt die eigene `robots.txt`, prüfen Sie die Datei im Stammverzeichnis. Prüfen Sie die Website vor der Bearbeitung.
