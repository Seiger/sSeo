---
id: intro
slug: /
sidebar_position: 1
---

# Documentation de sSeo 2.x

[Guide utilisateur](user-guide.md) · [Guide de développement](developer-guide.md) · [Référence](reference.md)

Avec sSeo 2.x, modifiez le titre des pages, redirigez les anciennes URL et vérifiez la date du dernier plan du site. Le gestionnaire utilise Evo UI et Livewire.

## Gestionnaire → Outils → sSeo

- **Tableau de bord** — `sitemap.xml`
- **Redirections** — `301`, `302`, `307`
- **Robots** — `robots.txt`
- **Configuration** — Google Tag Manager, Google Analytics 4, `noindex`, WWW
- **Modèles de métadonnées** — PRO

## Intégrations

Dans sArticles 2.x, la fenêtre affiche un onglet SEO ou une section par langue sLang. Les documents et les articles utilisent le site de la branche parente, les produits utilisent la boutique sélectionnée. Pour chaque langue, la lecture privilégie la ligne du site, puis `default`. La langue par défaut accepte aussi les anciennes lignes `base`.

## PHP · Evolution CMS · Evo UI

- PHP `^8.4` (8.4, 8.5, 8.6)
- `evolution-cms/evolution` `^3.5`
- `evolution-cms/evo-ui` `^1.3`
