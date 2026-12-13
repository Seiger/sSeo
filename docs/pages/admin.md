---
title: Admin UI
sidebar_label: Admin UI
sidebar_position: 4
---

# Admin UI

## Dashboard
- Last **sitemap generation** info (from Event Log)
- Quick links to other tabs
![Dashboard](/img/admin/dashboard.jpg)

## Redirects
- Add/edit simple redirects: **Old URL** → **New URL** (301/302), per‑site (*sMultisite*).
- Sort by fields.
- Check for duplicates/empty files.
![Redirects](/img/admin/redirects.jpg)

## Meta Templates *(PRO)*
> Currently, the *(PRO)* version is only available if the website is developed by **[Seiger IT](https://seigerit.com/)**.

Define fallback templates for meta **Title / Description / Keywords** per language and entity:
- Documents (EVO Resources)
- sCommerce **Categories** and **Products**
- sArticles **Publications**

Use placeholders like `[*pagetitle*]`, `[*longtitle*]`, `[(site_name)]`.
![Templates](/img/admin/templates.png)

## Robots.txt
- Edit robots for root or per site key, with **writable** check + warnings.
![Robots](/img/admin/robots.jpg)

## Configure
Toggle functions: WWW control, redirection, sitemap creation, GET name for pagination, list of $_GET parameters prohibited from indexing, elements on the page in the interface, etc.
![Configure](/img/admin/configure.jpg)

### URL canonicalization
sSeo sends a 301 to the canonical URL (protocol, WWW, lowercase path, single slashes, friendly URL suffix) only for `GET` and `HEAD` requests. `POST`, `PUT`, `PATCH`, `DELETE` and other methods are never redirected, because a 301 turns them into a `GET` without a body.

Paths under `/api` and the sApi prefix (`SAPI_BASE_PATH`) are skipped. Add other endpoint prefixes with `redirect_skip_prefixes` in `core/custom/config/seiger/settings/sSeo.php`:

```php
"redirect_skip_prefixes" => ["mcp", "webhooks"],
```

### Links with case-sensitive tokens

sSeo preserves the complete path and query string for registered routes with a `{token}` or `{token?}` parameter and for `/payment-callback` and its descendants. For example, `/gift-card/AbC123` keeps its case and receives no suffix when the route is `gift-card/{token}`. Protocol and WWW settings still apply.

For routes with other parameter names or routes registered after `OnLoadSettings`, add site-relative prefixes to the same configuration file. On a site installed under `/shop/`, this example covers `/shop/partner/return/AbC123`.

```php
"redirect_preserve_prefixes" => ["partner/return"],
```

Each prefix matches whole path segments. An entry in `redirect_skip_prefixes` takes precedence and skips all canonical redirects. If a browser or proxy cached an older 301, clear that entry and retry the original link. The server cannot recover the token's case from the redirected URL.
