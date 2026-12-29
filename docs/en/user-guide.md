---
sidebar_position: 2
---

# User guide

[sSeo documentation](README.md) · [Developer guide](developer-guide.md) · [Reference](reference.md)

Open **Manager → Tools → sSeo**. If a tab is missing, check the role permissions and module settings. Screenshots below show 1.x. Controls have moved in 2.x.

## Dashboard

After changing content, check the URL count and generation date of each site's `sitemap.xml`. If the file is missing, check automatic generation and server write access.

![Dashboard](../assets/images/dashboard.jpg)

## Resources

Open a document, product or article. Select a language, enter the title, description and keywords, then save the resource. Set a canonical URL and robots directive if needed. You can also exclude the URL from the sitemap or supply its priority and change frequency.

Choose a site and language, then check the page source. To test a redirect, use an old path that no longer serves a resource.

## Redirects

Rules apply when the CMS cannot find a page. Enable redirects in Configuration. Enter the old path without the domain, select one site or all sites and supply a new path or an absolute HTTP(S) URL. Choose `301` for a permanent redirect or `302` or `307` for a temporary one. Save and check the old URL.

`old-page` → `/new-page` · `301`

![Redirects](../assets/images/redirects.jpg)

## robots.txt

Select the file for the relevant site and save the crawl rules. Use the resource's robots field for page indexing. If another editor has changed the file, copy your draft before reloading and compare both versions. After a write error, check each file separately.

![robots.txt](../assets/images/robots.jpg)

## Configuration

In Configuration, enter comma-separated Google Tag Manager and Google Analytics 4 IDs in their respective fields. Leave unused fields blank. Choose the query parameters that should trigger `noindex`.

- Google Tag Manager — `GTM-AAAAAAA`
- Google Analytics 4 — `G-XXXXXXXXXX`

Choose whether to replace existing meta tags or fill missing tags. You can also enable sitemap generation, select sCommerce product attributes for templates and configure whether to add or remove `www.`.

![Configuration](../assets/images/configure.jpg)

## Meta templates (PRO)

Set default titles, descriptions and keywords. Override them in the SEO fields of individual pages. If a save conflicts, copy your edits, reload the form and compare values.

`[*pagetitle*] — [(site_name)]`

![Meta templates](../assets/images/templates.png)

## sMultisite

Enter separate analytics IDs for each sMultisite site. If a site has no dedicated `robots.txt`, check the root file. Verify the selected site before editing.
