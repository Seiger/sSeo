# sSeo documentation site

This branch builds one Docusaurus site from the same Markdown that dDocs reads in installed packages. Edit guides and images on the matching package branch. Keep site code, UI translations, tests and the version registry here.

| Package branch | English | Ukrainian | Source |
| --- | --- | --- | --- |
| 2.x | /sSeo/ | /sSeo/uk/ | [2.x guides](https://github.com/Seiger/sSeo/tree/2.x/docs) |
| 1.x | /sSeo/1.x/ | /sSeo/uk/1.x/ | [1.x guides](https://github.com/Seiger/sSeo/tree/1.x/docs) |

The 2.x site also provides German, French and Polish. Those locales fall back to English for the 1.x archive. The Russian path uses Ukrainian articles and interface strings. Old bookmarks ending in `admin/`, `getting-started/` or `pro/` open the matching archive page.

## Local build

Use Node.js 22 or later. Run these commands in the site checkout, replacing both paths with the corresponding package checkouts. Each checkout must contain `docs/docs.json`.

```sh
npm ci
npm test
npm run docs:prepare -- "2.x=/path/to/sSeo-2x" "1.x=/path/to/sSeo-1x"
npm run build
npm run test:build
npm run serve
```

Open [the local site](http://127.0.0.1:3000/sSeo/). Preparation recreates `.generated/` with directory links to the guides and versioned image copies. Register PNG and JPG screenshots in `docs.config.json` and link them from Markdown as `../assets/images/example.jpg`. Adjacent image paragraphs form a gallery.

## Publishing

Set the GitHub Pages source to **GitHub Actions**. Make the three branches available together for the first deployment. The package workflows call the reusable workflow on `docs`. A push to `docs` or a manual run also rebuilds both versions. If the Pages environment restricts deployment branches, allow the three workflow refs. Check the deployment result before sharing the new URLs.

The workflow reads `docs.config.json`, downloads only the public files for each line, runs the tests and uploads the combined build. Keep one current line. Other lines use their version as the URL prefix.
