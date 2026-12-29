---
title: Admin UI
sidebar_label: Admin UI
sidebar_position: 4
---

# Admin UI

## Manager session and CSRF

sSeo keeps the host `mgr` session/authentication stack and explicitly attaches the Core `EvolutionCMS\Middleware\VerifyCsrfToken` guard to its routes. When `mgr` already contains that class, the router executes it once. The verified Evolution **3.5.12 / 3.6.x** configurations initialize and proxy the session before checking CSRF, then authorize the manager. Keep this ordering when customizing `mgr`; adding the guard does not replace session initialization, manager authentication or sSeo/resource permissions.

All six write forms retain Blade `@csrf`. The manager layout also renders the current `csrf_token()` in an escaped meta tag. `sSeo.callApi()` sends that value as `X-CSRF-TOKEN` on mutations, including redirect creation and JSON DELETE. It uses the actual accumulated headers, declares the JSON content type when converting FormData, and keeps credentials on the current origin. Missing page tokens and external endpoint URLs stop before fetch; redirect responses are not followed or replayed.

The Core compares credentials with the manager session token. Missing, malformed, incorrect or rotated tokens are refused before the write handler. A submitted `_token` field/query value takes precedence over the header; an explicitly invalid field is not rescued by a valid header. Ordinary navigation without a token remains available under its existing permissions. A valid token never grants a capability or resource-edit right.

AJAX displays the Core's rejection message as escaped text. Reload the manager page after token expiration or session rotation and repeat the intended operation manually; sSeo does not retry mutations automatically. Transport/non-JSON failures also leave the redirect table unchanged. Publish the updated `assets/site/sseo.js` together with the PHP/templates, update any published view overrides and reload open manager tabs. No new configuration or database migration is required.

These guarantees were tested offline against the pinned Core profiles, without a production session or HTTP server. Strict PHP 8.5/8.6 checks on Core **3.5.12** additionally require the null-action correction documented in [the test profile](https://github.com/Seiger/sSeo/blob/1.x/tests/ci/README.md); the tested 3.5 profile includes this one-line backport, while 3.6 does not need it. sSeo does not patch an installed Core automatically. Older Core patches, particularly versions before the stricter checks introduced in **3.5.8**, can have different behavior; use an updated Core rather than disabling CSRF validation. See the [official 3.5.8 migration guidance](https://evo.im/blog/releases/evolution-cms-3-5-8-manager-security-better-diagnostics-and-runtime-coverage.html).

### Global editor return routes

Handled success and error responses from global editors return **303 See Other** to their own named GET route:

| Save operation | Return GET route |
| --- | --- |
| Templates | `sSeo.templates` |
| Configuration | `sSeo.configure` |
| Analytics | `sSeo.analytics` |
| robots.txt | `sSeo.robots` |
| llms.txt | `sSeo.llms` |

Referer, session previous URL, submitted return targets and request query parameters do not select the destination. The server generates the named route and retains only its path, preserving the installation directory and any explicit `index.php` prefix. Host/scheme and query are omitted from Location; no origin registration is needed for this fixed navigation. Only the five global editor GET names are accepted by this response helper.

Existing success/error messages remain session flashes. Invalid Analytics ID strings retain only their allowed POST fields as old input, excluding the CSRF field and query parameters; that data never chooses the redirect destination. Malformed Configure/Analytics fields or types and invalid templates return HTTP 422; access/CSRF refusals keep their own responses. These 303 responses use `Cache-Control: no-store` and unwind the ordinary session middleware, which persists flashes and attaches the cookie. Filesystem/config write and rollback behavior is unchanged. No migration, new setting or asset publication is required.

## Dashboard
- Last **sitemap generation** info (from Event Log)
- Quick links to other tabs
![Dashboard](../assets/images/dashboard.jpg)

### Local sitemap reading

The dashboard's sitemap count and the `Sitemaper::count()`, `eachUrl()` and `detectType()` APIs read **local files only**. Remote URLs, caller-supplied stream wrappers (`file://`, `php://`, `compress.zlib://`, etc.), UNC/network-share syntax, query/fragment components and control characters are rejected before content access. Page URLs inside a `urlset` are returned as data and are never fetched.

The empty default `sitemap_allowed_directories` uses the defined CMS `EVO_BASE_PATH` and `EVO_STORAGE_PATH` directories, including descendants. To narrow this scope, configure dedicated existing directories in `core/custom/config/seiger/settings/sSeo.php`:

```php
'sitemap_allowed_directories' => ['/srv/example/sitemaps'],
```

A nonempty list replaces the defaults. Each entry must be an existing absolute local directory; malformed types or any invalid entry deny all sources rather than falling back. Without configured/default directories, reading is denied. Root sources must be absolute paths. Relative index `loc` values resolve against the containing index's directory; every child must resolve to a readable regular file inside the allowed canonical directories. Traversal and symlinks that escape those directories are rejected. Paths preserve case and percent sequences remain literal filenames, without URL decoding. Use native absolute paths on the host, including drive-absolute paths on Windows.

Denied/missing roots return `0`, no URLs, or `unknown` respectively. Denied index children are skipped while allowed siblings continue. Unannotated HTTP(S) child `loc` values are skipped even for your own domain. Generated multipart indexes carry a narrowly recognized local-part processing instruction, described below; this never enables HTTP transport or general URL-to-file mapping. Integrations that previously passed URLs must migrate to authorized local paths. Standard local `.gz` files remain supported through decompression of an already-open local handle. Both XMLReader and the fallback apply the same source policy; DTD documents and external entity loading are excluded. XMLReader consumes an existing stream using the [PHP 8.4+ API](https://www.php.net/manual/en/xmlreader.fromstream.php).

Directory policy, processing limits and parser profile are part of the count cache key. Every `count()` call authorizes, reads and stages each current source under the shared budget, including cache hits. Runtime and persistent records contain a content fingerprint and the complete count of one `urlset`; the count is reused only when the newly staged XML matches. Index aggregates are not cached: current children are traversed even when their parent index is unchanged. This also detects changed gzip content, new/deleted children and external in-place updates with unchanged size/mtime. Cache hits save leaf XML parsing, not source I/O or decompression. `eachUrl()` and `detectType()` retain their existing traversal/detection contracts.

Fingerprinting and parsing use the same owned staged stream, without reopening its pathname. A reader that captured old bytes before a concurrent publication may finish with that snapshot, but a late old cache write cannot match newer bytes on the next read. Cache updates are deferred until the complete traversal succeeds. Failed or superseded publications leave the XML unchanged and do not create a different content version merely by registering a generation. No writer callback, global cache flush or new sidecar is needed; the v3 cache namespace ignores old v2 aggregate records. The filesystem and allowed directories must remain under trusted operators: this is not a multi-file snapshot transaction or an OS sandbox against hostile path replacement, hardlinks or mounts. No migration, setting, dependency or new runtime file is required; deploy the updated `Sitemaper.php`.

### Sitemap processing limits

Every `count()`, `eachUrl()` and `detectType()` operation has one finite budget shared by the root, authorized children and all gzip members. Configure partial overrides in the same custom PHP config; omitted keys retain these defaults:

```php
'sitemap_limits' => [
    'max_depth' => 8,
    'max_files' => 64,
    'max_bytes' => 33554432,              // 32 MiB of raw input
    'max_uncompressed_bytes' => 67108864, // 64 MiB of XML, including plain files
    'max_time_ms' => 2000,
],
```

Root depth is zero; `max_depth => 0` permits only the root file. Each unique canonical authorized source consumes one file slot; cycles, aliases and denied references do not consume another. Both byte caps cover the entire traversal, including index files. All values must be native integers: depth may be zero, every other value must be positive. Numeric strings, unknown keys, nonarrays or invalid values raise a configuration error; zero never disables a limit.

Plain and gzip input is read in small chunks. XMLReader and fallback receive the same completely staged, bounded XML stream; large staging streams spill to temporary storage after one MiB. Gzip inflation checks every member and rejects truncated members or trailing non-gzip data. Raw input may use one lookahead byte to detect overflow; an inflated chunk is checked before retention. These are limits on accepted input/XML data, not an exact PHP heap ceiling: native decompression, libxml and regex operations may use temporary memory. The [monotonic clock](https://www.php.net/manual/en/function.hrtime.php) supplies a cooperative deadline checked around I/O, decompression, parsing and generator work. It cannot interrupt one blocking filesystem/library/cache call, and a paused generator is checked when resumed.

A limit raises `SitemapLimitExceeded` (its `limit` names the setting); incomplete reads or invalid configuration raise `SitemapReadException`. Both belong to `Seiger\sSeo\Support`, with the limit exception extending the read exception. No partial count reaches the runtime or persistent cache. Completed zero counts remain cacheable; the cache namespace and normalized limit identity prevent older/broader counts from bypassing changed limits. Integrations must handle these exceptions; if `eachUrl()` fails after yielding values, discard the partial set. `detectType()` also stages and budgets the whole root source before returning its type. The dashboard catches these errors and shows an unavailable count with a localized message, while other widgets continue to render.

XMLReader parse errors become explicit read failures through scoped libxml error handling; PHP error reporting and PHPUnit diagnostics are not filtered. The fallback remains a simplified XML reader and rejects visibly incomplete supported elements; it is not a general XML validator. Content validation removes the count cache's dependency on a CMS-wide flush, without making every malformed-input case equivalent across parsers. Source-byte and inflated-byte accounting is charged by staging once per admitted file; hashing the bounded temporary snapshot adds deadline checkpoints without charging those input bytes a second time.


### Sitemap XML fields

The sitemap writer declares UTF-8 and XML-encodes every emitted field with explicit XML 1.0 rules. Input is raw text: existing entity-looking text such as `&amp;` remains literal after XML parsing. Invalid UTF-8 or forbidden XML characters in a required `loc` skip that entry; malformed rows and non-string locations are also skipped. Existing root trailing-slash normalization and first-entry deduplication remain. This does not add URL origin validation or percent-encode URLs.

Optional metadata is checked independently. Invalid or missing values omit only that element, retaining the URL and other valid metadata:

- `lastmod`: a real `YYYY-MM-DD` date, or `YYYY-MM-DDTHH:MM:SS[.fraction](Z|±HH:MM)`. Years are 0001–9999; timestamps require seconds and a timezone, ordinary time ranges and an offset no larger than ±14:00. Impossible dates, rollover times, leap seconds and relative date phrases are omitted. Valid strings are preserved; the writer does not invent a generation date.
- `changefreq`: exactly `always`, `hourly`, `daily`, `weekly`, `monthly`, `yearly` or `never`, in lowercase.
- `priority`: an unsigned decimal string in `[0,1]`, native integer `0`/`1`, or a finite float in that range. Decimal strings retain their precision; string signs, whitespace, comma decimals and exponent notation are rejected. Small native floats are expanded to decimal notation without rounding to zero. No fallback priority is inserted by the writer.

See the [Sitemap protocol](https://www.sitemaps.org/protocol.html). The timestamp and decimal lexical forms above describe this writer's accepted profile. Source date handling is described below. Output limits and file publication retain their separate policies. No database migration is required.

### Source dates in sitemap generators

Root and multisite generators use the same strict date conversion for documents, products and articles. They read raw Eloquent attributes before date casts/accessors can parse or repair a stored value. An explicit `last_modified` takes priority; only null or an empty string selects the resource's `editedon`/`updated_at`. An invalid explicit value omits `lastmod` instead of silently using a different source. Invalid or absent dates retain the URL and valid `changefreq`/`priority`; there is no current-time fallback and the generation continues.

Accepted source forms are positive native Unix seconds or their exact decimal strings (UTC, through the end of year 9999), the protocol date/timestamp text above, exact SQL `YYYY-MM-DD HH:MM:SS[.fraction]` with one to six fractional digits, and native DateTime/Carbon objects. Unix zero is treated as an unset CMS date; negative, signed, padded, floating or scientific numeric values are rejected. Relative phrases, impossible dates, zero dates, calendar/time rollovers, malformed text, arrays, booleans and arbitrary objects are rejected without stringification. Source objects are not mutated. Protocol text retains its spelling; native/SQL fractional seconds retain their value with insignificant trailing zeros removed.

Naive SQL timestamps use the current PHP default timezone, matching the host context previously used by Carbon. The validator does not change that timezone or add a setting. Nonexistent or ambiguous local SQL times at timezone transitions are omitted instead of normalized or guessed. Explicit-offset text and native DateTime objects already identify an instant and retain their own offset. Offsets with seconds, offsets beyond ±14:00 and years outside 0001–9999 cannot be represented by this protocol profile and are omitted. Database/session timezone alignment and the accuracy of imported source records still require deployment review; an already normalized stored value cannot reveal its original invalid input. Deploy the new `SitemapDate.php` with the controller and updated `SitemapXml.php`; no migration, new dependency or asset publication is required.



### Sitemap output limits

Generators and `writeSitemap()` apply one output budget per complete document. Defaults follow the [Sitemap protocol](https://www.sitemaps.org/protocol.html). Set partial overrides in `core/custom/config/seiger/settings/sSeo.php`:

```php
'sitemap_write_limits' => [
    'max_urls' => 50000,
    'max_bytes' => 52428800,
],
```

Each value must be a positive native integer no larger than its default protocol ceiling. Omitted keys retain defaults; unknown keys, a nonarray, numeric strings, booleans, floats, zero, negatives and oversized values raise `InvalidArgumentException`. Zero never disables a budget. These are server-owned settings preserved by configuration saves; there are no manager POST fields, migration or asset changes.

Only emitted URL elements count after normalization and invalid-row filtering. Direct prepared arrays keep the first normalized URL. Generators retain the last metadata for an identical raw URL and keep the first raw spelling when distinct URLs normalize to the same location. Bytes are the actual UTF-8 XML after entity encoding, including metadata, whitespace and the complete document envelope. Exact limits are allowed. Prepared-array APIs retain strict single-file URL/byte limits. Automatic generators apply aggregate limits while collecting and plan final entries into bounded parts after duplicate replacements. Overflow raises `Seiger\sSeo\Support\SitemapWriteLimitExceeded` (a `SitemapWriteException`) whose `limit` is `max_urls` or `max_bytes`. The controller logs and propagates it before destination XML staging. Direct `writeSitemap()` can create a temporary spool before final validation, but does not open a destination, sidecar or destination directory on overflow. Generators register before resource reads, so their coordination sidecars/directories may already exist. Existing XML stays unchanged, and an absent sitemap stays absent. No truncation or partial-success result occurs; automatic splitting is described below.

### Background sitemap generation with sTask

Keep **Automatic sitemap.xml generation** enabled. With the optional `seiger/stask` package (2.2 or later), schedule `php artisan stask:worker` from the CMS `core` directory. The manager and the CLI runner must share writable storage. The first eligible document or article save registers `sseo.sitemap` with the `generate` action. No separate worker schedule or sSeo migration is needed.

A pending job covers further saves for the same root. Edits during generation schedule one more pass. The worker reads the latest data, checks that automatic generation and the site layout still apply, and publishes through the same atomic writer. The current XML remains available until publication succeeds. Check failures in sTask. For single sites the public base URL is kept in `storage/sseo/sitemap.queue` under a short lock so CLI execution preserves the installation URL. Only the CMS resolves output paths.

Without a recent sTask heartbeat, with a disabled or incompatible worker, or if submission fails, `sSeo::generateSitemap()` publishes synchronously. Check the runner if saves become slow. Turning off automatic generation also stops queued jobs that have yet to run. To request immediate publication directly, use the controller’s `generateSitemap()` or `generateMultisiteSitemap($root)` method.

For sCommerce category links, each page of up to 250 joined product rows loads the primary categories together. A multisite map uses its own `primary_<site key>` scope. Missing or deleted categories fall back to the catalog root. sCommerce still builds the links, including hidden category paths and friendly suffixes.

### Paged sitemap generation and memory

Root and multisite generators read documents, products and articles in pages of **250 joined rows**, ordered by the owning resource ID and `s_seo.seoid`. A page boundary may split a resource's language rows; offset paging keeps them all, whereas resource-ID-only keyset paging would skip some. Only sitemap SEO fields are selected; document bodies and SEO descriptions/JSON are not hydrated. Product/article attributes remain available to their link accessors. Pages are not a database snapshot: concurrent source edits can change membership between queries. Registered generation ordering still governs publication.

`SitemapDocument` serializes one entry at a time into an owned `tmpfile()` in PHP's temporary directory. It keeps only URL keys, byte offsets/lengths and, in generator mode, raw spelling identities in memory. Final XML is copied in chunks of at most **8192 bytes** into the existing same-directory atomic stage under the publication lock. The spool is closed/deleted in `finally` on success, failure and superseded work. Temporary I/O failures preserve the old XML. A whole PHP XML string and the full generator metadata/result arrays are no longer built. Existing `writeSitemap($file, array $urls)`, `writeSitemapGeneration($generation, array $urls)` and string writer APIs retain their signatures; caller-owned prepared arrays remain in memory. Internal generators publish through the new protected `publishSitemapDocument()` seam; overrides of `writeSitemapGeneration()` apply to explicit prepared-array calls. Deploy `SitemapDocument.php`, the controller, `SitemapWriteBudget.php`, `SitemapFileWriter.php` and its shared `AtomicSeoFileWriter.php` together; no dependency, migration or setting is added.

Memory still grows with unique URL keys and one model page/serialized entry; Core `getChildIds()` supplies an in-memory multisite membership list. This is not a fixed heap/time limit. The temporary directory needs enough space for the spool, including superseded duplicate entries; repeated replacements can grow disk use beyond the final XML size. Publication also needs a same-directory stage. Configure host temp/disk capacity and write permissions accordingly. Output and M-029 reader budgets remain independent: the default reader raw-byte cap is 32 MiB, so a larger accepted output can exceed the dashboard reader budget. The next count validates newly published content and nested sources without relaxing authorization/limits or clearing unrelated caches.

### Multipart sitemap publication

Automatic root and multisite generators keep an ordinary `sitemap.xml` urlset when the final output fits one file. Larger output is split greedily, in final URL order, using `sitemap_write_limits` for each part. An individual entry that cannot fit a part is rejected. Existing prepared-array/string APIs retain their single-file overflow behavior. New server-only aggregate limits may be lowered from these finite defaults; unknown keys, nonintegers, zero, negatives and values above the defaults are rejected:

```php
'sitemap_split_limits' => [
    'max_parts' => 1000,
    'max_total_urls' => 1000000,
],
```

The total URL cap stops collection early; part count and exact per-part byte limits are checked before publication. The index has independent protocol ceilings of 50,000 references and 52,428,800 XML bytes, and each public part URL is at most 2048 ASCII bytes. These constraints follow the [Sitemaps protocol](https://www.sitemaps.org/protocol.html) and [index schema](https://www.sitemaps.org/schemas/sitemap/0.9/siteindex.xsd). URL keys/range metadata remain in memory; splitting is not a fixed heap/time or temporary-disk quota.

Each publication uses immutable sibling names `sitemap-<32 lowercase hex>-<number>.xml`. All parts are copied through the checked stage/flush/sync/rename transport under the existing `sitemap.xml.lock`; the root index is replaced **last**. Existing part names are never overwritten. A handled query, serialization, limit, origin, part or index failure leaves the previous root and its parts unchanged. Newly published, unreferenced parts are removed on failure; cleanup failures are logged. A process crash can leave orphan files, but cannot expose a new index before its complete parts exist. Older successfully published parts are deliberately retained, including after a return to a single urlset, so readers holding an old index can finish. There is no automatic garbage collection: operators must account for retained sets and arrange a separate retention policy that respects active readers/jobs. Disk exhaustion and power-loss/directory durability still need host verification.

Index `loc` values are full HTTP(S) URLs under the owning installation path. Their origin must match `redirect_trusted_origins` or the existing CMS/multisite registrations, with the shared `manage_www` policy. Missing or unregistered origins reject a split publication rather than using request Host as authority. In multisite, the plugin streams the current site's index and immutable parts; a missing own-site part does not fall through to a root-site part when an own index exists. Root installations normally serve sibling XML files directly; subfolder routing, webserver/CDN caches and multisite delivery need host acceptance.

For offline count/URL traversal, generated index entries contain `<?sseo-local-v1 sitemap-...xml?>` before `loc`. This processing instruction leaves public URLs and index schema unchanged. Both parsers map it only to an exact matching generated sibling basename, then apply the normal directory policy and shared budgets before opening that local file. No DNS, HTTP, redirects or remote opt-in is introduced. A missing/denied annotated part raises a read failure; incomplete counts are not cached. Ordinary unannotated HTTP(S) loc values remain skipped. Existing whole-tree reader budgets remain independent of per-part writer limits, so a large complete set can still show an unavailable dashboard count until suitable reader limits are configured.

Deploy the new `SitemapParts.php` together with the controller, `SitemapDocument.php`, `SitemapFileWriter.php`, `AtomicSeoFileWriter.php`, `Sitemaper.php`, plugin and settings defaults. The plugin must be republished using the installation's usual package update process. No migration, permission grant or dependency update is required. No host deployment was performed by the isolated tests.

### Sitemap paths and atomic publication

Root/index targets are restricted to `EVO_BASE_PATH/sitemap.xml` and `EVO_STORAGE_PATH/<site-key>/sitemap.xml`; immutable generated parts are literal siblings in those same directories. The public `writeSitemap($file, $urls)` method now enforces the same layouts: integrations passing arbitrary filenames, directories, relative paths or URLs must migrate to these targets. Site keys follow the robots/llms single-segment policy below. Each generator validates its destination before querying resources; a missing/invalid multisite key never selects the root sitemap. Candidate paths are checked against configured/canonical operator roots before resolving site directories. Root symlinks may define trusted anchors; site-directory, target and lock symlinks (including dangling links) and special-file targets are rejected. Publication uses only local filesystem paths; generated reader annotations do not enable network transport.

Sitemap, robots and llms share one checked publication protocol, with separate filename and exception policies. `sitemap.xml.lock` is a persistent advisory sidecar that also stores the current generation stamp. Keep both its inode and contents: never delete, replace, truncate or edit it while jobs may be active. External writers must share the generation protocol too. The complete serialized XML is staged in the destination directory, written with short-write retries, flushed, assigned ordinary permissions, synchronized and closed before one checked rename. Until replacement, readers retain the old complete file. A handled failure removes the stage and leaves old XML intact (or a missing target absent); there is no unlink/copy fallback. New files use `0644` restricted by umask; existing ordinary mode bits are retained, and read-only targets are rejected. Directory creation uses the common `new_folder_permissions` policy. The PHP process needs permission to read/write/synchronize the sidecar, create stages and replace directory entries.

Invalid destinations raise `InvalidArgumentException`, directory failures raise `Seiger\sSeo\Support\DirectoryCreationException`, and checked I/O failures raise `Seiger\sSeo\Support\SitemapWriteException` with their original cause. The controller logs publication errors and passes them to the caller in synchronous mode or to the sTask runner in background mode. This is not a transaction with an already-saved document/product/article. No success notification, rollback of the resource or partial-file repair is performed here.

### Concurrent sitemap generations

Root and multisite generators register an opaque stamp under the file's lock **before collecting resources**. The newest successfully registered attempt supersedes every older attempt for that file. Queries and XML serialization run outside the lock. Before publication, stamp comparison and the complete staged replacement share one exclusive lock, so a newer registration cannot slip between the comparison and rename. Multisite reads its target record once to select the file, then refreshes payload metadata after registration; a changed target fails rather than retargeting the admitted handle. Separate sitemap files coordinate independently.

If a newer registered run fails during queries, validation, output-budget checks or publication, the **last published XML remains available**. Earlier runs stay superseded and cannot publish afterward. Start a fresh generation after fixing the failure; the current latest handle can also retry a failed publication until another attempt supersedes it. Superseded publication returns `false`, logs `sSeo sitemap generation skipped: superseded.`, and creates no XML stage or success flash. There is no automatic rollback to an earlier in-flight job.

The stable lock stores only `sseo-generation-v1:` plus a 64-character random hex stamp and a newline. This internal PHP handle is not an HTTP input or authorization credential. Registration checks short writes, truncation, flush and sync before returning a handle. A registration error admits no handle and leaves XML unchanged; depending on where it failed, prior handles may remain current or become invalid. Empty, oversized or damaged state rejects fenced publication; a new successful registration repairs it without replacing the lock inode. Ordering uses registration, without wall-clock comparison or job-expiry timers.

For integrations, call `$generation = $controller->beginSitemapGeneration($file)` **before reading resources**, then `$controller->writeSitemapGeneration($generation, $urls)`. The writer-level pair is `SitemapFileWriter::begin()` and `publishGeneration()`. Keep the handle inside trusted PHP code. Legacy `writeSitemap($file, $urls)` and `SitemapFileWriter::publish($file, $xml)` remain available: they register a fresh attempt under the publication lock, invalidating pending handles. They cannot infer the age of data collected externally before that call; concurrent integrations must use the explicit begin/publish pair. Tools that ignore this protocol remain outside its guarantees.

XML encoding, metadata validation, normalization/deduplication and the M-029 reader budgets are unchanged. Replacement creates a new inode, so ownership/ACLs and other metadata need host review. Trusted directory ownership remains required; checks do not isolate hostile path-replacement races, hardlinks or mounts. Native Windows ACL/sharing, network filesystems and crash durability need deployment verification; synchronizing XML and coordination files alone does not promise directory-entry durability after power loss. The underlying APIs are documented by PHP: [rename](https://www.php.net/manual/en/function.rename.php), [flock](https://www.php.net/manual/en/function.flock.php), [fsync](https://www.php.net/manual/en/function.fsync.php). No new setting, migration or asset publication is required.

## Redirects

Listing, adding and deleting redirect rules requires a manager login, manager access, and the separate `sseo.manage_redirects` permission. Without it, the menu link is hidden and direct GET/POST/DELETE requests return HTTP 403 before record queries, writes or cache clearing. PRO, CMS `settings`, `sseo.manage_settings`, file/template permissions, resource-edit rights or an administrator role number do not replace this capability check. The existing `redirects_enabled` flag also controls menu visibility; the new permission does not enable frontend redirects.

After updating, run the package migrations. Migration `2026_12_17_000003_add_sseo_redirect_permission` registers **sSeo: manage redirects** under **Seiger packages**. Only the standard Administrator role (ID `1`), if present, receives the initial grant. Assign it explicitly to other trusted roles, then log out and log in again to refresh manager session permissions. Rerunning the migration preserves existing grants, revocations and custom metadata. Rollback removes only this capability and its grants, keeping settings/file/template rights and the shared group.

The permission is global across all sites, including all-site rules. Search, sort, pagination and AJAX responses retain their existing shape. Separate site ACLs are not added; destination validation is described below. The host retains responsibility for manager session/authentication configuration; sSeo explicitly includes the Core CSRF guard as described above.

- Add/delete simple redirects: **Old URL** → **New URL** (301/302/307), per-site (*sMultisite*).
- Sort by fields.
- Check for duplicates/empty files.
![Redirects](../assets/images/redirects.jpg)

### Stored redirect destinations

An authorized redirect manager may save a relative reference (`/New`, `../New`, `?Page=2`, `#Section`) or an absolute HTTP(S) URL on any valid origin. External destinations are an intentional feature and do not use the automatic canonical origin allowlist. Relative references are resolved by the browser against the requested URL, not the CMS installation base. Destination existence, content equivalence and redirect loops are not checked.

Validation happens before duplicate queries or writes and again when a stored rule is used. It refuses non-string/empty values, non-HTTP schemes, protocol-relative URLs, credentials, ambiguous or invalid hosts/ports, raw controls/spaces/backslashes, unsafe literal ASCII delimiters, malformed percent escapes and one-layer percent-encoded C0/DEL characters. Absolute URLs follow the Core's ASCII URL contract: use punycode for international domains and percent-encoding for Unicode path/query/fragment data. Relative Unicode paths remain supported. Only outer ordinary spaces are trimmed; path/query/fragment case, repeated query pairs, plus signs, valid percent sequences and literal entity-looking text are retained without URL/HTML decoding. The supported statuses are exactly 301, 302 and 307.

Invalid legacy destinations or unsupported legacy statuses are **skipped at delivery**. Their database rows stay unchanged, visible and removable in the manager; remove and recreate a rule with a valid target to correct it. Skipping resumes normal not-found/file handling, including robots/llms responses. It does not emit Location, substitute another destination/status, clear cache, or search for another matching rule after the existing first match. There is no migration or automatic cleanup of old data. The native Core redirect guard remains an additional check for accepted rules. Target policy does not change site authorization or the separate return-after-SEO-save flow.

### Redirect delivery and CMS lifecycle

Canonical redirects from `OnLoadSettings` and stored rules from `OnPageNotFound` delegate once to `Core::sendRedirect()` through `FrontendRedirect`. The adapter passes the target unchanged, uses `REDIRECT_HEADER`, disables the optional `err` attempt counter, and retains the existing status (canonical `301`; ordinary stored rules `301/302/307`). It adds no response send or defensive `exit`. Rule lookup, permissions and canonical URL decisions remain separate from delivery.

In the verified Evolution **3.5.12 / 3.6.x** profiles, `OnLoadSettings` runs during Core initialization, before `processRoutes()` binds and dispatches the request. `invokeEvent()` collects a returned response instead of sending it; returning a Laravel redirect or throwing a router response exception at that point does not complete an early redirect. The Core helper explicitly saves the initialized session proxy/store and prepares its cookie before emitting headers. This follows the Core early-exit path; it does not run the complete router middleware response phase. The 3.5 helper exits the process; 3.6 uses `evo_exit()`, which terminates only the request in its worker runtime. The plugin leaves both termination mechanisms to the Core.

Relative and same-host targets use the default local-target guard. A hostname different from `EVO_SITE_URL` (including adding/removing `www`) selects the Core's explicit external-target mode for the trusted canonical decision or validated stored manager rule. The Core remains an additional validation boundary. Its external guard is stricter than its local guard; this can affect automatic WWW canonicalization with encoded control characters in an otherwise opaque query. sSeo does not rewrite such data to bypass the guard. Stored rules now reject those encoded controls for every origin before delegation, as described above; automatic canonical redirects retain their separate URI policy. Site authorization remains separate backlog work.

These Core versions still build their own status line and do not invoke a dedicated redirect observation/veto event. Delegation centralizes emission; it does not add those capabilities or prove historical session loss. Older CMS patch versions can have different session/guard behavior and were not covered by this matrix. Native worker helpers, session ordering and no continuation were tested offline with actual Core/session code and in-memory fixtures; production SAPI, proxy, browser cookie delivery and a live worker server were not exercised. No migration is required.

## Meta Templates *(PRO)*
> Currently, the *(PRO)* version is only available if the website is developed by **[Seiger IT](https://seigerit.com/)**.

Define fallback templates for meta **Title / Description / Keywords** per language and entity:

- Documents (EVO Resources)
- sCommerce **Categories** and **Products**, when sCommerce is enabled

Opening and saving this global editor requires a manager login, manager access, **PRO**, and the separate `sseo.manage_templates` permission. The menu link is hidden without access; direct GET/POST requests return HTTP 403. `settings`, `sseo.manage_files`, and resource-edit permissions do not grant template access. This permission controls global fallback templates across all sites.

Run the package migrations after updating. Migration `2026_12_17_000001_add_sseo_template_permission` registers **sSeo: manage global SEO templates** under **Seiger packages**. Only the standard Administrator role (ID `1`), if present, receives the initial grant; assign it explicitly to other trusted roles. Log out and log in again to refresh manager session permissions. Rerunning the migration preserves assignments and revocations. Rollback removes this capability and its grants, retaining file rights and the shared group.

The writable keys are exactly `sseo_meta_{title|description|keywords}_{document|prodcat|product}_{language}` for the enabled types and configured languages. Without sLang, only `base` is accepted; with sLang, only its configured identifiers are accepted. Locale identifiers use ASCII letters/digits, hyphens or underscores, start with a letter and are limited to 19 characters by the CMS setting-name schema. Articles/custom resource types are outside this editor's current allowlist.

Partial updates and empty strings are supported. Unknown keys/languages/types, nonstring values, invalid UTF-8 or an empty update reject the entire POST with HTTP 422 before any setting is written. SQL updates run in one transaction; configuration/cache changes follow a successful commit.

### Concurrent template edits

Templates reads current values and per-key versions directly from the primary `system_settings` connection, rather than the manager config cache or a read replica. Missing rows use the existing literal defaults; saved empty/null values display as empty. Each form submits `_sseo_settings_versions[field]`. Existing field/type/language validation, PRO, template permission and Core CSRF checks still apply.

Only fields changed from the displayed baseline are written. Comparison accounts for browser CRLF/CR/LF conversion, NUL-to-replacement-character rendering and Core sanitization seeds without trimming or interpreting template tags. NUL characters are replaced for HTML display so a saved control character cannot manufacture a user edit or an invalid HTML tokenizer input. Changed text retains its submitted de-seeded spelling. An unchanged form creates no rows and does not write SQL, change in-memory config or clear CMS cache. Independent edits, languages and resource types merge; omitted/unchanged fields preserve current storage.

The save owns one transaction on the primary connection. It locks current changed rows, compares exact key presence and raw value, then uses conditional updates or plain primary-key inserts. Any overlap, late update mismatch or duplicate insert rolls back the entire batch, including earlier independent changes. DB concurrency retries are limited to three attempts and recheck current state each time; exhausted contention returns a recoverable conflict. Other SQL failures still propagate after rollback. Config/cache updates follow only a successful commit. Calling this save inside an existing transaction is refused, so it cannot report success before an outer commit.

Conflicts return to the Templates GET with HTTP303/no-store. The session draft contains only intended validated POST edits under `sseo_settings_draft.templates`; unchanged fields refresh from current storage. Current saved values are shown with field/type/language labels for review; save again to explicitly apply the draft using fresh versions. Query data, CSRF/version metadata, unrelated fields and other editors' old input are excluded. Missing/malformed form versions refuse writes before SQL and retain all validated input. Drafts are redirect session flashes, not durable autosaves. The version describes current state, not a monotonic edit history; restoring exactly the same state is accepted.

Deploy `sSeoController.php`, `TemplateSettingsWriter.php`, `TemplateSettings.php`, `SettingsFormState.php`, `templatesTab.blade.php`, the shared `settingsFormState.blade.php` partial and EN/UK/RU language files together. Update published view overrides/compiled caches; older overrides without versions are rejected with draft recovery. No new migration, setting, permission, dependency or JS change is required. Host acceptance must verify a transactional settings table with a unique `setting_name` key, native DB locking/isolation/collation behavior, primary/read-replica routing, session flash persistence/capacity and actual CodeMirror forms. Local SQLite concurrency and compiled MySQL locking SQL do not prove native MySQL/MariaDB behavior.

### Snippets and substituted values

Snippets in global fallback templates are **disabled by default**. To approve specific snippets, set an explicit list in `core/custom/config/seiger/settings/sSeo.php`:

```php
'template_snippet_allowlist' => ['SeoTitle'],
```

Only those exact, case-sensitive names may run from the original template, for example ``[[SeoTitle? &mode=`short`]]``. The `[[!SeoTitle]]` form follows the same policy and parser cache behavior. A missing/empty list denies all snippets; non-list values or any invalid member also deny all. Wildcards, comma-separated strings, whitespace around names and automatic permission-based grants are not supported. Names follow the parser's snippet syntax: an ASCII letter or underscore first, then word characters or hyphens. Denied snippet tags produce empty text. `sseo.manage_templates` permits editing templates but does not approve snippets. The snippet allowlist is a server configuration option, outside the template POST allowlist; existing config saves preserve it.

Only tags written in the **original template** are interpreted. Document fields, configuration values, chunks, links, filter output and snippet results are inserted as literal text, even if they contain tags or join into a tag. Snippet parameters remain literal too. Ordinary placeholders and output filters still work when written directly in the template. Put placeholders directly in the template when migrating older nested templates; increasing the legacy parser pass argument does not enable recursive parsing.

This changes existing templates that rely on snippets or recursively expanded chunk/field values. Review those templates before updating and approve only reviewed snippets. An approved snippet still runs PHP and may have side effects or interpret its own parameters; this allowlist does not sandbox its implementation. Actual resource meta values continue to bypass fallback-template parsing, and metadata output escaping remains separate.

Use placeholders like `[*pagetitle*]`, `[*longtitle*]`, `[(site_name)]`.
![Templates](../assets/images/templates.png)

## Resource SEO fields

SEO editors inherit the resource's edit permissions. Existing CMS documents require `edit_document` and `save_document`, plus access to that document's manager group when `privatemgr` is enabled. The standard administrator role retains the CMS document-group bypass but still needs the action permissions. Creating a document uses `new_document` and `save_document` only when the server save event reports creation; a direct SEO POST cannot select this mode.

Products require `exec_module` and the installed sCommerce catalog policy (`contentSave`, currently `scommerce_catalog_edit`). Legacy sCommerce installations without that policy and the inspected sArticles module use their existing `exec_module` boundary. The owning package must be enabled, and the target record must exist. These module permissions do not add per-product, per-article, or per-site isolation where the owning module has none.

Direct SEO saves return HTTP 403 for forbidden or missing targets, unknown resource types, and deleted CMS documents. Document/product save events bind the ID and type to the server event, overriding submitted identities; unauthorized event payloads are not passed to the SEO writer. The trusted programmatic `updateSeoFields()` API remains available to integrations, which must authorize their callers. Global SEO templates and robots/llms use separate access rules.


### Resource SEO input contract

`updateSeoFields()` accepts a positive canonical integer `resource_id`, `resource_type` of `document`, `product` or `article` (omitted type means document), and partial language groups. Without sLang only `base` is allowed. With sLang, group names come from its configured list; the resource table supports at most four ASCII letters/digits/underscore/hyphen characters, starting with a letter. `base` aliases the configured default locale. Submitting both aliases is ambiguous and rejected. Legacy base rows remain reusable by the default locale. Omitted fields stay unchanged; empty groups create no row.

The writable fields are `meta_title`, `meta_description`, `meta_keywords`, `canonical_url`, `og_title`, `og_description`, `og_image`, `og_type`, `twitter_card`, `robots`, `structured_data`, `extra_meta`, `exclude_from_sitemap`, `priority`, `changefreq` and `last_modified`. Unknown fields, including extra database columns, primary keys and timestamps, reject the entire submission. Nested `resource_id`, `resource_type` and `lang` never override the enclosing identity. The server render extension hook does not register new writable fields.

Text is literal valid UTF-8 without NUL/non-text ASCII controls; TAB/LF/CR are allowed. Varchar limits follow the package schema: 255 characters for title/canonical/image fields, 50 for `og_type`/`twitter_card`; medium-text fields retain their storage byte ceiling. Empty strings clear text. `robots` accepts the blank value and four index/noindex, follow/nofollow combinations from the editor; `changefreq` accepts the seven lowercase sitemap values. The checkbox accepts only native booleans, integers 0/1 or strings `'0'`/`'1'`. Priority is a finite 0–1 decimal representable by the schema's single fractional digit; extra trailing zeros are allowed, lossy rounding is rejected. `last_modified` accepts a real exact `YYYY-MM-DD HH:MM:SS` database timestamp, or null/empty to clear it; relative phrases, rollovers and implicit timezone conversion are not accepted. Database timestamp ranges/timezone remain host-dependent.

Both JSON fields accept object/list JSON text or native arrays containing JSON primitives, with depth limited to 64. Blank text or an empty array clears to `[]`. Malformed/scalar JSON, invalid UTF-8, nonfinite numbers in native arrays, cycles, resources and PHP objects are rejected before any serialization callback can run. Valid caller JSON text is stored without decode/re-encode: nested keys, empty objects, numeric spelling and large integers survive. Native arrays are encoded with keys, zero, false and null retained. There is no JSON-LD/schema.org semantic validation or output rendering change. Existing Eloquent array reads remain available with PHP's existing numeric precision behavior; use raw stored JSON when exact numeric text is needed. JSON dirty comparison uses raw storage text so two large integers cannot become the same rounded float and silently skip an update.

An explicit top-level or per-group `domain_key` may select **any active registered sMultisite key**, plus the reserved `default` site, for a resource the caller may edit. Keys are portable single ASCII letters/digits/underscore/hyphen segments (maximum 255 characters, excluding Windows device names); hostnames/URLs and unregistered/disabled keys are refused. Without multisite only `default` is available. If both top-level and group keys are supplied they must agree; different group sites are permitted when no common top-level key is supplied. Without an explicit key, documents use their owning tree, articles use their parent's document tree, and products retain `default`. This follows the agreed registered-site policy and adds no separate site ACL. Product events preserve valid explicit selections, and article saves retain other domain/default rows instead of deleting them. The hidden domain field uses the displayed resource context before the ambient site setting; review published overrides of partials/fieldsBlock.blade.php when updating.

All groups are validated before any SEO row query/write. Invalid fields/language/domain groups return HTTP 422 through authorized manager saves and propagate a validation exception through event/programmatic callers, without a success redirect or partial SEO update. Article events accept both legacy flat `data.seo` (wrapped in the content locale) and complete grouped modal data; missing fields are not filled with clearing defaults. The actual persistence uses one connection transaction for all groups, retains Eloquent model events/timestamps, and rolls back on SQL failure or an observer save veto. Transactional guarantees require a transactional database engine; an already-saved owning resource or external observer side effect is outside this transaction. Existing resource authorization, template/snippet and canonical URL policies remain in force. No migration, new permission or asset publication is needed.

### Return after a resource SEO save

The `modulesave` POST returns an origin-relative **303 See Other** after an authorized save. It considers Referer first, then session previous URL when the header is absent/empty. Only paths inside the configured Core `EVO_MANAGER_URL` directory are retained. Renamed manager directories and installation subdirectories are supported. A foreign, malformed, public-site or missing candidate falls back to that manager directory; an invalid header does not fall through to a different session candidate. Submitted `return_url` fields are ignored.

Absolute candidates must also match the current effective origin verified against the existing `redirect_trusted_origins`/CMS domain registrations. Proxy headers influence this decision only under the host's existing HttpFoundation proxy trust. Another registered site's origin is still refused. The response contains only path/query/fragment, so neither request Host nor the URL generator can insert an authority into Location. Without origin registrations, a safe root-relative candidate or the manager-root fallback remains available. Configure registrations to retain an ordinary absolute browser Referer.

Raw/encoded controls, credentials, protocol-relative references, path traversal and encoded/double-encoded path separators are refused. Accepted query/fragment bytes and entity-looking text are preserved without HTML decoding. The Core manager directory must be valid and bounded; malformed/missing directory configuration stops the operation before its SEO write. An invalid candidate with valid configuration still permits the authorized save and selects the fallback.

The controller returns an `Illuminate\Http\RedirectResponse` with `Cache-Control: no-store`. Core SessionProxy and StartSession can then synchronize/save the session and add its cookie before Core sends the response. No manual header/exit or frontend early-redirect helper is used on this routed POST. Resource `modulesave` uses this manager-directory policy; global editors use their named GET destinations described above. No migration, new setting or asset publication is needed. The middleware/session behavior was checked offline on the pinned 3.5/3.6 profiles; production cookies, reverse proxies and optional-package integration still need deployment verification.

## Robots.txt and llms.txt

Both editors require a manager login, manager access, and the dedicated `sseo.manage_files` permission. Without it, their menu links are hidden and direct editor/save requests return HTTP 403. The permission covers the root files and **all sites** in sMultisite; it does not restrict access to individual sites.

After updating sSeo, run the package migrations as described in [Getting started](getting-started.md). Migration `2026_12_17_000000_add_sseo_file_permission` registers **sSeo: manage robots.txt and llms.txt for all sites** in the **Seiger packages** permission group. On first registration, only the standard Administrator role (ID `1`), if present, receives the permission. Assign it explicitly to other trusted roles in the manager's role editor; `settings` and `file_manager` do not grant it. Existing registrations and role assignments are preserved when the migration is rerun.

Log out of the manager and log in again after registration or role changes to refresh session permissions. Until the permission is registered and loaded into the session, the editors remain unavailable. Rolling back the migration removes this permission and all its role assignments while retaining the shared permission group.

The editors use `EVO_BASE_PATH/robots.txt` or `llms.txt` for a single site (also when the multisite registry is empty), and `EVO_STORAGE_PATH/<site-key>/robots.txt` or `llms.txt` otherwise. Editor reads prefer the site's file and retain the root fallback. Only these fixed names and local absolute roots are accepted. Site keys must be a single ASCII letters/digits/underscore/hyphen segment, up to 255 characters, excluding Windows device names. Keys with dots, separators or other characters require correction in the owning multisite configuration; they are rejected, never silently rewritten. Site-directory, target-file and lock-file symlinks or special files are rejected for reading/editing. An operator-configured root symlink defines the trusted canonical root.

All expected **POST body** fields, text and paths are validated before directory creation or the first write. Query values do not fill missing fields. Values must be strings containing valid UTF-8 without NUL or non-text ASCII controls (TAB, CR and LF are allowed). Text is literal: newlines, Markdown, robots directives and characters such as `<`, `&` and `$` are retained; it is not evaluated as PHP or checked as robots/Markdown syntax. Root empty text remains an error; root `"0"` is valid. In multisite, an explicitly submitted empty string clears that site's file; a missing or array-valued field never clears it. Incomplete/malformed batches are rejected before saving any site.

Each file is published independently under a persistent `robots.txt.lock` or `llms.txt.lock` sidecar. A complete, exclusively created same-directory temporary file is written with checked short-write retries, flush, mode, sync and close, then one checked rename replaces the destination. Before replacement, failures retain the previous file and report a fixed translated error; diagnostics remain in the server log. There is no delete/copy fallback. Temporary files are removed after handled failures; a killed process may leave an unused stage. Keep sidecars while writers may be active; external writers must share the protocol. Manager writes additionally compare the captured editor state under that same lock, as described below. Unconditional writes remain available only through the trusted PHP writer API.

This is **per-file atomicity**, not a multisite transaction: an I/O failure on a later site leaves earlier successful files published. Retry after correcting the failure. Existing ordinary POSIX permission bits are preserved; new files use `0644` restricted by umask. The PHP process needs permission to create locks/staging files and replace directory entries, as well as write the existing target. Replacement creates a new inode: ownership, ACLs and other metadata need deployment review. Root/directory ownership must prevent hostile path replacement; lexical and symlink checks are not a race-proof filesystem sandbox. Native Windows ACL/sharing, network filesystems and crash durability need host verification; file sync alone does not promise directory-entry durability across power loss. No new setting, migration or asset publication is required.

### Conflicts in robots/llms forms

The GET editor captures text and its version together. A version describes the target path/existence and the selected source bytes: the site's own file, its root fallback, or the robots sample when neither file exists. Empty files differ from missing files. The template displays captured bytes and does not reopen the source after calculating a version. Reading the editor creates no directories or sidecars and does not require write access.

Each form sends an exact `_sseo_versions[field]` value alongside its text. All expected text fields, paths and version shapes are checked before writing. A missing/malformed version, including an old deployed form, refuses publication and asks the manager to reload. The writer compares the current state again **after acquiring the target lock**, and keeps that lock through atomic replacement. For a missing site target, it first holds the root fallback lock and then the site lock; an existing own-site file needs no root lock. First-site publication therefore also needs permission to create/open the root sidecar and access its directory. The robots sample is an operator-managed read-only fallback; noncooperating external edits/path changes remain outside the locking guarantee.

A conflict preserves the current file and returns a fixed localized error through the existing named GET **303/no-store** flow. Only validated POST text for the current editor's expected fields is flashed under `sseo_text_draft`; query data, version maps, CSRF tokens and unrelated fields are excluded. The next authorized GET restores that text in the editor, captures a fresh version, and shows the current saved text for comparison where it differs. Both draft and current preview are HTML-escaped. After reviewing/merging, saving again explicitly submits the fresh version; another concurrent change causes another conflict. Draft recovery uses normal session flash input for the redirected page, not permanent draft storage or an automatic forced overwrite.

Checks remain per-file. If a later site conflicts, earlier successfully saved sites stay saved; all expected submitted text is retained in the scoped draft. Missing/invalid content and I/O failures retain their existing validation/error behavior. Versions compare content/state, not mtime/size or a monotonic edit log: identical current state is acceptable even if an external editor changed it and later restored the exact same bytes. A version is not an authentication or CSRF credential; existing manager/file permission and Core CSRF checks remain required.

Deploy the controller, `SeoTextFileWriter.php`, new `SeoTextConflictException.php`, both Blade forms and EN/UK/RU language files together. Update published manager views and compiled view caches using the installation's normal update process. Overrides that omit version inputs fail closed and recover the submitted text; they must adopt the new captured snapshot fields. There is no migration, new permission, dependency, setting or JS change. Filesystem locks, fallback-directory permissions, session persistence and actual editor rendering still need host acceptance.

![Robots](../assets/images/robots.jpg)

### Directory creation policy

The PHP configuration writer, multisite robots/llms editors and multisite sitemap generator share one directory policy. A missing or invalid CMS `new_folder_permissions` value uses **`0755`**. Valid strings contain three octal digits with an optional leading zero, such as `'750'` or `'0750'`. Native integers are already permission bitmasks: PHP `0750` is decimal `488`, while integer `750` is invalid. Booleans, floats, arrays/objects, whitespace, partial numeric strings, non-octal digits and special permission bits use the fallback. An explicit valid `'0777'` remains supported.

The validated mode is passed to recursive `mkdir`; the process umask stays effective on newly created parents and the leaf. There is no subsequent directory `chmod`, temporary umask change or modification of existing directories. For example, `'0777'` with umask `0027` produces ordinary mode bits `0750` on POSIX. A restrictive mode such as `'0000'` is valid but can prevent later traversal/writes; the policy does not grant permissions to repair it. Directory existence is checked again after creation, including when another writer created it concurrently.

A creation failure aborts the affected file write and records native diagnostics in the server log. Robots/llms return a fixed translated error; earlier sites may already have been saved, so this is not a transaction across sites. Sitemap generation propagates path, directory and publication failures as described above; integrations invoking the generator must handle them. Configuration saves retain their checked transaction error and leave the config/cache unchanged on a directory failure. Robots/llms and sitemap additionally use the checked publication policies described above.

Mode bits describe POSIX behavior; PHP ignores the `mkdir` mode on Windows. Native Windows ACLs, ownership/default ACLs and network filesystems require deployment verification. This is not a path/ownership sandbox; existing broad permissions are not repaired. Robots/llms validate site keys separately as described above; the sitemap writer now applies the same site-key policy as described above. No database migration is required. See the [PHP mkdir contract](https://www.php.net/manual/en/function.mkdir.php).

## Configure

Opening and saving **Configure** or **Analytics** requires a manager login, manager access, and the separate `sseo.manage_settings` permission. Without it, both menu links are hidden and direct GET/POST requests return HTTP 403 before reading editor data, writing the PHP configuration or clearing caches. The permission applies across all sites and does not require PRO. CMS `settings`, file/template permissions, resource-edit rights or an administrator role number do not replace this capability check.

After updating, run the package migrations. Migration `2026_12_17_000002_add_sseo_settings_permission` registers **sSeo: manage settings and analytics** under **Seiger packages**. Only the standard Administrator role (ID `1`), if present, receives the initial grant. Assign it explicitly to other trusted roles, then log out and log in again to refresh manager session permissions. Rerunning the migration preserves existing grants, revocations and custom metadata. Rollback removes only this capability and its grants, keeping file/template rights and the shared group.

Authorized requests retain the existing configuration fields, GTM/GA4 validation and per-site analytics mapping. This global capability does not provide separate access per site or permission to edit SEO templates or robots/llms. The host retains responsibility for manager session/authentication configuration; sSeo explicitly includes the Core CSRF guard as described above.

Toggle functions: WWW control, redirection, sitemap creation, GET name for pagination, list of $_GET parameters prohibited from indexing, elements on the page in the interface, etc.
![Configure](../assets/images/configure.jpg)

### Configure input contract

Configure accepts only POST-body fields `meta_tags_mode`, `manage_www`, `paginates_get`, `noindex_get`, `redirects_enabled`, `generate_sitemap` and `product_attribute_aliases`. The CSRF field is handled by middleware and is not saved. Query parameters cannot supply or override these settings. Unknown body keys, including server-only policy options or Analytics fields, reject the whole update. At least one Configure field is required. Partial updates retain omitted settings instead of resetting them to defaults; submit an explicit value to change a field.

`meta_tags_mode` is exactly `replace` or `fill`; the previously tolerated `append` value is invalid. `manage_www` accepts integer `0`, `1`, `2` or their exact HTML string forms. The two switches accept native booleans, integer `0`/`1` or strings `'0'`/`'1'`, stored as integers. Floats, nulls, arrays, objects, padded values and strings such as `yes`, `on` or `1extra` are rejected without coercion.

`paginates_get` is a nonempty ASCII key of at most 128 characters, using letters, digits, `_` or `-`, with case preserved. It is not trimmed. `noindex_get` and `product_attribute_aliases` accept comma-separated strings, with at most 128 comma-delimited slots and 32,768 input bytes each. ASCII spaces around items and empty slots are ignored; duplicates retain their first position. Query names use the same 128-character key grammar; product aliases use the same characters with a 255-character maximum. A literal `0` is preserved. Empty/space/comma-only strings clear a list. Arrays, invalid UTF-8, controls (including TAB/CR/LF), dots, brackets, tag syntax and other unsupported characters are rejected. Attribute names are not checked against the live sCommerce registry by this validator; existing consumers continue to resolve configured aliases.

Any invalid field returns a fixed translated HTTP 422 before config reads/writes, directory/lock/stage creation, cache invalidation or success flash. Existing configuration bytes and server-owned keys remain intact. Existing manually installed configurations are not rewritten on read; correct unsupported values before submitting them through Configure. Analytics retains its separate GTM/GA4 validation and site mapping. No new configuration key, migration or asset publication is required; deploy the new `ConfigureSettings.php` with the controller and language files.

### Analytics input contract

Analytics accepts POST-body text fields only. With multisite disabled or an empty site registry, these are `gtm_container_id` and `ga4_measurement_id`. With registered sites, the allowed fields are `<site-key>_gtm_container_id` and `<site-key>_ga4_measurement_id` for exactly the rows returned by the server registry and displayed in the editor, including inactive registered sites. This retains the global `sseo.manage_settings` capability and does not add site ACLs. Site keys must be unique nonempty ASCII letters/digits/underscore/hyphen strings of at most 255 characters. Malformed stored keys fail instead of being skipped or coerced; fix the registry before saving Analytics. Unprefixed fields are not accepted in a nonempty multisite context, and clients cannot register another site by inventing a prefix.

The controller processes `_sseo_settings_versions` separately; only the middleware-owned `_token` is ignored by field validation. Unknown body fields, Configure/server-policy options, arrays, objects, booleans, numbers, nulls, invalid UTF-8 and non-text controls return a fixed translated HTTP 422 before config I/O, lock/stage creation, cache clearing or success flash. TAB/CR/LF remain allowed as text whitespace for the existing parser; NUL and DEL are rejected. Each string is limited to 32,768 bytes and 128 comma-delimited slots. A body with no Analytics fields is invalid. Query parameters cannot supply, override or clear fields, and are never flashed as Analytics input.

Valid text uses the existing strict GTM/GA4 ID parser: normalization to uppercase, first-occurrence deduplication and comma-list syntax remain. Any invalid ID, including the literal string `0`, blocks the entire save across fields/sites and returns the existing Analytics GET303/error flash. Only allowed submitted POST text is retained as old input, without the CSRF field. Partial updates preserve omitted IDs/sites and server-owned configuration; an explicit empty/whitespace/comma-only string clears its field. Successful and I/O-failed writes retain the existing atomic file/cache/flash contract. Deploy `AnalyticsSettings.php` with the controller and EN/UK/RU language files; no migration, setting, dependency or asset publication is added.

### Concurrent Configure and Analytics edits

Both editors read a fresh config-file snapshot for their values and per-key versions, bypassing the request's config cache. A save normalizes values with the existing validators and writes only fields changed from the displayed baseline. Different keys merge, including between editors and registered Analytics sites. A no-op succeeds without creating directories, locks or stages, writing config or clearing CMS cache.

If any edited key changed in storage, the entire save is rejected before staging and cache invalidation. The named editor GET303 retains intended POST edits in its own session draft; untouched fields refresh from the saved config. The editor shows current saved values beside the retained changes for review. Save again to explicitly apply the draft against that fresh baseline. Invalid Analytics IDs use the same scoped draft recovery. Query fields, CSRF tokens and version metadata are never included in drafts; another editor's old input is ignored. Drafts are session flashes for the redirect, not durable autosaves.

Forms without valid per-key `_sseo_settings_versions` are rejected before filesystem effects and retain all validated input for review. Deploy the controller, `SettingsFormState.php`, `SettingsConflictException.php`, `SettingsFileWriter.php`, both editor views, the new `settingsFormState.blade.php` partial and EN/UK/RU language files together. Update published views and compiled view caches using the installation's normal process; custom view overrides must send the captured versions. No migration, new setting, permission, dependency or JS change is needed.

Versions compare key presence, raw value/type and normalized displayed intent, not timestamps or a monotonic history. Changing and restoring exactly the same state is accepted. Versions do not grant access or replace CSRF validation. Tools that write the config must cooperate with the existing stable lock; production session persistence, view publication and filesystem semantics require host verification.

### Saving the PHP configuration

Configure and Analytics save to `core/custom/config/seiger/settings/sSeo.php`. Each save holds an exclusive lock on the persistent `sSeo.php.lock` sidecar, then reads the latest configuration, merges only normalized user-edited fields and preserves unrelated server-owned keys. Do not remove the lock file while writers may be active. Other tools updating this file must use the same sidecar protocol; advisory locking does not serialize an external editor that ignores it. Changed keys are compared with their form baseline under this lock; a conflict rejects the whole save. Unchanged fields do not overwrite concurrent edits.

The complete PHP literal is written to an exclusively created temporary file in the same directory. Short writes, flush, permission updates, file synchronization and close are checked before one rename replaces the live file. A failure before replacement keeps the previous configuration intact, reports an error and leaves the application cache unchanged. Filesystem diagnostics go to the server error log; manager notifications contain a fixed translated message. Malformed or non-array existing configurations fail instead of being replaced with defaults.

The PHP process now needs permission to create the sidecar and temporary file and replace files in the configuration directory, in addition to reading/writing an existing config. Existing POSIX mode bits are preserved; a new config uses `0644` restricted by umask. Atomic replacement creates a new inode, so ownership, ACLs and other filesystem metadata require deployment review. Newly created directories retain the CMS `new_folder_permissions` policy. The sidecar is intentionally kept after requests; temporary files are removed after handled failures. A killed process may leave an unused staging file.

This requires a filesystem with working advisory locks and atomic same-directory replacement. Network filesystems, native Windows sharing/ACL behavior and crash durability require host verification; file synchronization alone does not guarantee directory-entry durability across power loss. There is no delete/copy fallback when rename fails. Available OPcache APIs invalidate stale config opcodes before reading and around publication. An opcode invalidation error after a successful replacement is logged as a cache diagnostic; the already committed save still clears the CMS cache and reports success.

### URL canonicalization
sSeo sends a 301 to the canonical URL (protocol, WWW, single slashes, friendly URL suffix) only for `GET` and `HEAD` requests. CMS path case is preserved by default. `POST`, `PUT`, `PATCH`, `DELETE` and other methods are never redirected, because a 301 turns them into a `GET` without a body.

Canonical redirects require a trusted origin. Configure canonical HTTP(S) origins in `core/custom/config/seiger/settings/sSeo.php`:

```php
"redirect_trusted_origins" => ["https://example.test", "https://shop.example.test:8443"],
```

A nonempty list replaces automatic sources, and its schemes select the canonical protocol. List one canonical origin per authority; paths, credentials, query strings, fragments and wildcards are rejected. The existing WWW setting permits the corresponding www/non-www spelling of each registered DNS host; it leaves IP literals unchanged. Custom ports must match; standard ports are normalized. Hostnames are case-insensitive; IDNs normalize to punycode when IDNA support is available. Trailing-dot hosts are rejected.

With an empty list, sSeo uses the CMS `valid_hostnames` registration (`EVO_SITE_HOSTNAMES`) and active persisted sMultisite domains, combined with the configured `server_protocol`. It never infers trust from `site_url`, `EVO_SITE_URL` or the incoming Host. **Without registered domains, or for an unknown Host, sSeo skips canonical redirects.** Existing installations without a domain registration need to add one to retain path/WWW/protocol canonicalization. The same registrations now govern automatic canonical metadata as described below. They do not themselves reject the HTTP request or change saved redirect targets.

Proxy information comes from HttpFoundation's trusted proxy IPs and header mask, configured **before `OnLoadSettings`**. sSeo does not trust forwarded headers by default or change the application's proxy configuration. For TLS termination that preserves the public Host, an application bootstrap may configure:

```php
use Symfony\Component\HttpFoundation\Request;

Request::setTrustedProxies(['192.0.2.10'], Request::HEADER_X_FORWARDED_PROTO);
```

Use the actual proxy IP/range and only headers the proxy overwrites. Forwarded host/port are used only if the application's mask also trusts them; the resulting origin still needs to match the registrations above. Unknown or conflicting forwarded origins skip canonicalization.

Paths under `/api` and the sApi prefix (`SAPI_BASE_PATH`) are skipped. Add other endpoint prefixes with `redirect_skip_prefixes` in `core/custom/config/seiger/settings/sSeo.php`:

```php
"redirect_skip_prefixes" => ["mcp", "webhooks"],
```

### Canonical metadata origins

Automatic canonical URLs and relative canonical fields use the same `redirect_trusted_origins` / CMS hostname and active multisite registrations as redirects. Request authority selects a registration under the existing proxy/WWW policy; it never grants trust to an unknown host or port. Without a usable registration, automatic/relative canonical output is empty and sSeo emits no canonical link. Add a registration before relying on automatic metadata. Request-derived `site_url` and `EVO_SITE_URL` are not fallback trust sources.

Explicit `canonical_url`, document `canonical` and `tv_canonical` fields may intentionally point to **any valid HTTP(S) origin**, without an external allowlist or extra permission. Source priority and CMS TV tuples are supported; invalid sources are ignored. An explicit absolute target works independently of current Host/registration. It does not mutate global `site_url`, receive automatic language prefixes or get lowercased. Resource editors allowed to change these fields can therefore select an external canonical. Product/custom `link` and `UrlProcessor` output are automatic sources: they contribute path/query data, but their foreign origin is rebased onto the registered site origin.

Only HTTP(S) URLs or local references are accepted. Protocol-relative URLs, credentials, unsupported schemes, raw controls/backslashes and malformed UTF-8 are ignored. Fragments are removed; normalized scheme/host/default-port spelling does not alter path/query case, percent escapes, plus signs or repeated query pairs. Root-relative paths resolve from the origin root; other relative paths use the installation base. `MetaBuilder` still HTML-escapes the result. This operation does not fetch URLs, resolve DNS, send redirects or provide full URL-content validation.

Pagination remains self-referencing and overrides explicit targets: path pagination uses the current path and the installation base once; query pagination uses the generated resource URL and adds only a valid page integer greater than one. Unrelated request query fields are excluded; POST body fields do not trigger query pagination. Language prefixes apply only to automatic URLs at the installation boundary, once; inner path/query text is not rewritten. `force_lowercase` affects redirect paths, not canonical metadata.

For backend multisite preview, an absolute resource URL from the owning `OnMakeDocUrl` hook may select a matching registered origin. Otherwise one unambiguous backend registration is required. With multiple registrations and no resource origin, the automatic canonical is omitted even when the manager Host is registered: that Host does not establish the resource's site. Native sMultisite/sLang production integration remains a deployment check. No global config mutation, new manager field or migration is introduced. [RFC 6596](https://www.rfc-editor.org/rfc/rfc6596) permits cross-domain canonical references; this package separates that explicit intent from automatic origin trust.

### Custom routes and case-sensitive URLs

sSeo preserves the complete raw path and query for any matching registered **non-fallback custom route**, regardless of parameter names: static routes, `{sku}`, `{code}`, `{token}` and optional/constrained parameters follow the same policy. For example, `items/{sku}` keeps `/items/AbC123` without a suffix. Repeated query fields, encoded values, tracking parameters and `index.php` text remain unchanged. Protocol and WWW redirects still apply, with the original URI attached verbatim to the trusted canonical origin.

Route probing uses the current regular or cached route collection, respects method/domain/scheme constraints and excludes the CMS parser fallback. It checks the original and canonical origins without dispatching routes, running middleware, binding a shared request or changing registered route parameters. The installation base is removed only as an exact prefix for matching; raw path case, escapes and duplicate slashes are not normalized to manufacture a route match. For unmatched/fallback document paths, existing suffix/slash/tracking rules continue to apply.

`/payment-callback` and its descendants remain preserved even without a router. Routes registered after `OnLoadSettings` cannot be discovered at that earlier point; use site-relative prefixes in the same server configuration file for those endpoints. On an installation under `/shop/`, this example covers `/shop/partner/return/AbC123`:

```php
"redirect_preserve_prefixes" => ["partner/return"],
```

Each prefix matches whole path segments. An entry in `redirect_skip_prefixes` takes precedence and skips all canonical redirects. If a browser or proxy cached an older 301, clear that entry and retry the original link. The server cannot recover a token's original case from an already-lowercased URL.

### Correcting the case of document aliases

`force_lowercase` defaults to **false**. To correct mistyped URLs such as `/Catalog/` when the published alias is `catalog`, set the PHP boolean `true` in `core/custom/config/seiger/settings/sSeo.php`.

```php
"force_lowercase" => true,
```

Since 1.4.1, sSeo checks the full alias path in the CMS cache and verifies the destination is a published, public resource. If `ExampleBrand` and `examplebrand` identify different resources, each keeps its own URL. If only `ExampleBrand` exists, a missing trailing slash can still trigger a redirect to `/ExampleBrand/`.

sSeo keeps the original case when the destination is uncertain, the alias cache is partial or disabled (`aliaslistingfolder` or `full_aliaslisting`), or the path contains percent escapes. Custom routes and excluded prefixes take precedence on both spellings. The option does not change canonical metadata. No database migration is required.
