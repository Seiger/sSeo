---
id: intro
slug: /
sidebar_position: 1
---

# sSeo-Dokumentation 2.x

[Benutzerhandbuch](user-guide.md) · [Entwicklerhandbuch](developer-guide.md) · [Referenz](reference.md)

Mit sSeo 2.x bearbeiten Sie Seitentitel, leiten alte URLs um und prüfen das Datum der letzten Sitemap-Erstellung. Der Manager verwendet Evo UI und Livewire.

## Manager → Werkzeuge → sSeo

- **Übersicht** — `sitemap.xml`
- **Weiterleitungen** — `301`, `302`, `307`
- **Robots** — `robots.txt`
- **Konfiguration** — Google Tag Manager, Google Analytics 4, `noindex`, WWW
- **Meta-Vorlagen** — PRO

## Integrationen

In sArticles 2.x erscheint ein SEO-Reiter oder ein Abschnitt je sLang-Sprache. Für Dokumente und Artikel bestimmt der übergeordnete Zweig die Website, für Produkte der gewählte Shop. Pro Sprache gilt zuerst der Eintrag der Website, dann `default`. Die Standardsprache kann auch ältere `base`-Einträge verwenden.

## PHP · Evolution CMS · Evo UI

- PHP `^8.4` (8.4, 8.5, 8.6)
- `evolution-cms/evolution` `^3.5`
- `evolution-cms/evo-ui` `^1.3`
