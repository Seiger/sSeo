# sSeo 1.x documentation

The archive keeps the original [English](en/README.md) and [Ukrainian](uk/README.md) pages. Other site languages use English when a translation is missing.

dDocs reads `docs.json` and the localized Markdown from the installed package. The public site reads the same files from this branch. Russian requests use Ukrainian content.

Edit guides here. Use relative Markdown links and keep screenshots in `assets/images/`. Register new screenshots in `docs.config.json` on the separate [docs branch](https://github.com/Seiger/sSeo/tree/docs), which owns the Docusaurus site, theme, tests and Pages workflow.

Run `php scripts/docs-check.php` from the package root. The site build also checks links and anchors across versions.
