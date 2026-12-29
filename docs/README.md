# sSeo 2.x documentation

Use [Ukrainian](uk/README.md) as the source for [English](en/README.md), [German](de/README.md), [French](fr/README.md) and [Polish](pl/README.md). Keep paths, section order, examples and identifiers in sync. The five manager screenshots show the previous UI. Replace them with 2.x captures when available.

dDocs reads `docs.json` and the localized Markdown from the installed package. The public site reads the same files from this branch. Russian requests use Ukrainian content.

Edit guides here. Use relative Markdown links and keep screenshots in `assets/images/`. Register new screenshots in `docs.config.json` on the separate [docs branch](https://github.com/Seiger/sSeo/tree/docs), which owns the Docusaurus site, theme, tests and Pages workflow.

Run `php scripts/docs-check.php` from the package root. The site build also checks links and anchors across versions.
