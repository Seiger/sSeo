---
id: intro
slug: /
sidebar_position: 1
---

# Dokumentacja sSeo 2.x

[Poradnik użytkownika](user-guide.md) · [Poradnik dla programistów](developer-guide.md) · [Informator](reference.md)

W sSeo 2.x możesz edytować tytuły stron, przekierować stare adresy URL i sprawdzić datę ostatniego wygenerowania mapy witryny. Panel korzysta z Evo UI i Livewire.

## Panel → Narzędzia → sSeo

- **Pulpit** — `sitemap.xml`
- **Przekierowania** — `301`, `302`, `307`
- **Robots** — `robots.txt`
- **Konfiguracja** — Google Tag Manager, Google Analytics 4, `noindex`, WWW
- **Szablony metadanych** — PRO

## Integracje

W sArticles 2.x okno edycji zawiera zakładkę SEO albo sekcję dla każdego języka sLang. Dla dokumentów i artykułów witrynę wyznacza gałąź nadrzędna, dla produktów wybrany sklep. Dla każdego języka odczyt zaczyna się od wpisu witryny, a następnie `default`. Język domyślny może też korzystać ze starszych wpisów `base`.

## PHP · Evolution CMS · Evo UI

- PHP `^8.4` (8.4, 8.5, 8.6)
- `evolution-cms/evolution` `^3.5`
- `evolution-cms/evo-ui` `^1.3`
