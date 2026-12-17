# sSeo: backlog зіставлення історичного аудиту з кодом

Дата зіставлення: **10.11.2026**. Метод: читання локального коду й документів, пошук callers і перевірка Git-стану. Це статичний огляд для планування робіт, без перевірки експлуатації.

**Оновлення 17.12.2026:** наприкінці документа додано результати ізольованих unit-тестів C-014, H-046 і textarea-сценаріїв H-047-A/B та відкриті GitHub issues. Початковий аудит нижче зберігає свій commit і межі перевірки; його формулювання «поточний» стосуються зрізу 10.11, а не стану після реалізації.

## Зріз, джерела та межі

| Поле | Перевірене значення |
| --- | --- |
| Репозиторій | `H:/PhpstormProjects/sSeo` |
| Гілка | `main` |
| Commit | `5bd6c3d5ff46616bef1ddd59f48d8996e67d7a73` |
| Дата commit за Git | `2026-09-03` — це дата commit, а не дата цього зіставлення |
| Робоче дерево перед оглядом | Чисте; staged, unstaged та untracked змін не було |
| Інструкції | Надані користувачем AGENTS.md-інструкції; `H:/PhpstormProjects/MiddleSokil/SokilBook/contracts/WRITING-CONTRACT.md`; локальні `README.md`, `composer.json` та документація адміністратора. Файлів `AGENTS.md` у репозиторії, зокрема в `docs`, і на перевірених батьківських рівнях `H:/` та `H:/PhpstormProjects/` не знайдено |
| Розташування результату | `docs/audit/sseo-audit-backlog-2026-11.md`; усталеного каталогу аудитів у checkout не знайдено, назва була вільна |

Повний архів аудиту від 06.11.2026 **не знайдений у перевірених локальних місцях**: цей checkout, `H:/PhpstormProjects/MiddleSokil`, пошук назв аудитних матеріалів у `H:/PhpstormProjects/Extras/MiddleSokil` та `H:/PhpstormProjects/MiddleSokilAI`. Це не твердження про відсутність архіву на всіх дисках. Історичним джерелом є витяг, наданий користувачем у цій задачі. Повні формулювання карток, історичний commit, додаткові докази й точний статус кожного пов'язаного варіанта за архівом не звірені.

У зрізі **04.11.2026** C-014 мала статус **PARTIAL**, інші сім прямих карток — **CONFIRMED**. CONFIRMED позначає наявність описаної конструкції у тодішньому коді, а не доведену експлуатацію. Оновлення **06.11.2026** уточнювало посилання й номери рядків; воно не було новим аудитом. Старі рядки використані лише як орієнтири. Рядки нижче відповідають перевіреному commit; шляхи відносні до кореня репозиторію.

Не читалися конфігурація production, фактичні дані БД, ACL/umask файлової системи, налаштування proxy/webserver та PHP/libxml, установлені реалізації Evolution CMS/Illuminate й інтеграцій. `composer.json` задає діапазони залежностей, але не доводить версії встановленого сайту. Мережевих запитів і звернень до внутрішніх чи metadata endpoints не було.

Застосунок не запускався; HTTP-запити, міграції, черги, експлуатаційні та інші runtime-тести не виконувалися. Код, тести, конфігурація, залежності й наявні документи не змінювалися. Створено лише цей Markdown-файл. `git pull/fetch`, commit, push і PR не виконувалися. Усі наведені нижче тести — **план майбутніх робіт**, їх не реалізовано й не запущено.

## Як читати backlog

Історичні severity/status не є новою оцінкою досяжності. Літери після ID нижче — локальні позначення незалежних сценаріїв, а не нові історичні картки. Для додаткових варіантів зв'язок із родиною збережено, але CONFIRMED основного шляху не переноситься на них автоматично.

- **P1**: перша черга аналізу й усунення конструкції або встановлення межі довіри. Не означає доведену аварію на production.
- **P2**: окрема робота після уточнення продуктового контракту/середовища або разом зі спільною зміною P1.
- **Наявне**: конструкція та вказаний локальний шлях даних знайдені статично.
- **Умовне / не встановлено**: потрібна додаткова передумова або джерело поза checkout.
- Відсутність старого caller чи точного старого шляху не означає «виправлено».

| Родина | Історичні severity / статус 04.11 | Поточний висновок | Черга |
| --- | --- | --- | --- |
| C-014 | CRITICAL / PARTIAL | PHP-серіалізація без екранування `$` та `require` наявні; довільне виконання коду не доведено | P1 |
| H-045 | HIGH / CONFIRMED | Host потрапляє в `Location`; вплив Host на canonical через CMS/config окремо не встановлено | P1; canonical P2 |
| H-046 | HIGH / CONFIRMED | Шлях request `b` → raw SQL знайдений; `d` обмежено двома значеннями; доступ і DB-ефект залежать від середовища | P1 |
| H-047 | HIGH / CONFIRMED | Сирі textarea, контекстні проблеми JS та запис robots/llms наявні; self-XSS і вплив на інших менеджерів розділено | P1; уточнення JS P2 |
| M-026 | MEDIUM / CONFIRMED | Fallback `0777` і явний `chmod` залишилися; production-права невідомі | P2 |
| M-027 | MEDIUM / CONFIRMED | Prefix-only запис `sseo_*` наявний; ресурсні ACL, snippets, `www.` та XML оцінено окремо | P1/P2 за сценарієм |
| M-028 | MEDIUM / CONFIRMED | `new_url` зберігається майже без URL-обмежень; зовнішні redirects потребують рішення продукту; return-target — окремий шлях | P2 |
| M-029 | MEDIUM / CONFIRMED | Рекурсивне читання без політики адрес і жорстких бюджетів наявне; початковий caller локальний, SSRF не доведено | P1 дослідження, P2 обмеження ресурсів |

## Спільна межа доступу G-01

Усі маршрути пакета огорнуто `Route::middleware('mgr')`: `src/Http/routes.php:6`. Група реєструється з `config('app.middleware.mgr', [])`: `src/sSeoServiceProvider.php:34`. Реалізація цієї конфігурації та middleware в checkout відсутня. Тому назва `mgr` не доводить ані анонімний доступ, ані конкретні manager-права, ані наявність серверної CSRF-перевірки. У досліджених контролерах немає власних перевірок permission для конфігурації, redirects, robots/llms, системних шаблонів чи конкретного ресурсу. `view()` лише викликає `View::make`: `src/Controllers/sSeoController.php:1250`.

У формах configure/analytics/templates/robots/llms/module є `@csrf`: `views/configureTab.blade.php:8`, `views/analyticsTab.blade.php:8`, `views/templatesTab.blade.php:10`, `views/robotsTab.blade.php:9`, `views/llmsTab.blade.php:9`, `views/moduleTab.blade.php:2`. Це захист у розмітці, а не доказ перевірки на сервері. AJAX-helper у `js/main.js:159` передає body й `X-Requested-With`; окремого CSRF-токена в дослідженому redirects-шляху не знайдено. Відсутність перевірки саме в пакеті не доводить CSRF у host-застосунку.

**Майбутня робота G-01, P1:** отримати read-only копію фактичного складу `mgr`, CSRF-політики, mapping ролей та ресурсних ACL; визначити окремі права читання/запису конфігурації, системних шаблонів, redirects, robots/llms і SEO ресурсу/сайту. Сховати пункт меню недостатньо: потрібен контроль endpoint. Меню пакета будується в `plugins/sSeoPlugin.php:586` без явної permission-умови в цій функції.

**Приймання:** погоджена матриця «роль × операція × ресурс/сайт», серверні відмови до будь-якого запису/читання заборонених даних, визначена CSRF-поведінка для form та AJAX. **План тестів:** у відокремленому test harness з fake користувачами/БД/FS перевірити анонімного користувача, менеджера без права, редактора лише сайту A, уповноваженого адміністратора; перевірити відсутність побічних ефектів при відмові. Не використовувати бойові сесії або дані.

## C-014 — генерація PHP-конфігурації

### C-014-A. Дані налаштувань стають PHP-літералами

**Історія:** C-014, CRITICAL, PARTIAL. **Поточний висновок:** описана конструкція наявна; RCE не доведено. **Пріоритет:** P1.

**Шлях даних і докази:** POST `sseo/configure` (`src/Http/routes.php:20`) → `updateConfigure()` (`src/Controllers/sSeoController.php:588`) → фіксований перелік ключів `$updates` (`src/Controllers/sSeoController.php:592`) → `saveSettings()` (`src/Controllers/sSeoController.php:677`). Рядки `meta_tags_mode`, `paginates_get`, елементи `noindex_get` і `product_attribute_aliases` можуть походити з request; перетворення типів/trim не усуває `$`. Шлях призначення фіксований через `SETTINGS_FILE` (`src/Controllers/sSeoController.php:32`) і `EVO_CORE_PATH` (`src/Controllers/sSeoController.php:679`), а не задається request.

`saveSettings()` перевіряє створення каталогу та `is_writable` (`src/Controllers/sSeoController.php:681`, `src/Controllers/sSeoController.php:730`), читає поточний файл, зливає ключі та записує PHP (`src/Controllers/sSeoController.php:685`, `src/Controllers/sSeoController.php:715`). `dumpSettingsPhp()`/`dumpValue()`/`dumpArray()` серіалізують також вкладені значення й ключі (`src/Controllers/sSeoController.php:751`, `src/Controllers/sSeoController.php:761`, `src/Controllers/sSeoController.php:778`). `dumpString()` екранує backslash, подвійні лапки та керівні символи, але не `$`, і повертає подвійно цитований PHP-рядок (`src/Controllers/sSeoController.php:800`). Існуючий файл виконується через `require` перед наступним збереженням (`src/Controllers/sSeoController.php:742`). Публікація конфігу в host передбачена `src/sSeoServiceProvider.php:73`; його штатне завантаження CMS поза цим методом тут не простежене.

**Права, захисти, невідоме:** потрібні доступ до endpoint за G-01 і можливість PHP-процесу писати у фіксований файл/каталог. Немає request-керованого довільного шляху. Числові поля кастяться; analytics-шлях використовує строгі парсери IDs перед тим самим writer (`src/Controllers/sSeoController.php:621`, `src/Controllers/sSeoController.php:662`, `src/Controllers/sSeoController.php:668`), але це не захищає решту configure-рядків. При повторному `require` PHP-інтерполяція може змінювати значення; конкретний ланцюг до довільного виконання команд/коду не перевірений. Фактичні ACL, спосіб перезавантаження конфігу, версія PHP та реакція на некоректний конфіг невідомі. Результат `file_put_contents()` не перевіряється, атомарного запису тут немає — врахувати цілісність під час майбутньої зміни writer.

**Напрям роботи:** застосувати серіалізацію, яка зберігає рядки як дані без інтерполяції; перевіряти домени значень кожного ключа; погодити безпечне збереження, помилки й збереження невідомих існуючих ключів.

**Приймання:** ключі й вкладені рядки після запису/читання зберігаються буквально; `$`, лапки, backslash і Unicode не змінюють змісту; відмова FS не повертає хибний успіх і не пошкоджує попередній конфіг. **План тестів:** майбутні unit-тести serializer на інертних маркерах і типах; round-trip лише в ізольованому тимчасовому каталозі без host bootstrap/мережі та без виконуваних payload; fake FS для відмов і конкурентного запису.

### Пов'язані твердження C-014, які залишаються окремими

Історичний зв'язок: C-014, CRITICAL/PARTIAL; окремий статус цих додаткових тверджень у витягу не встановлений. Redirects зберігаються в БД та стають HTTP-заголовками (M-028-A), robots/llms пишуться у фіксовані `.txt`-файли й відображаються в manager (H-047-A/B/D), Sitemaper читає XML/streams (M-029-A/B). У перевіреному коді ці значення не передаються в `dumpSettingsPhp()` і ці файли не підключаються writer через `require`. Права каталогів перетинаються з M-026. Їхні приймання й тести описані у відповідних сценаріях; спільної «підтвердженої RCE» з цих фактів не випливає.

## H-045 — Host, redirect і canonical

### H-045-A. Host у заголовку Location

**Історія:** H-045, HIGH, CONFIRMED. **Поточний висновок:** прямий шлях даних наявний; приймання недовіреного Host конкретним сервером не перевірено. **Пріоритет:** P1.

**Шлях:** публічна подія `OnLoadSettings` → перевірка frontend/API-виключень (`plugins/sSeoPlugin.php:162`, `plugins/sSeoPlugin.php:165`, `plugins/sSeoPlugin.php:174`) → протокол із `HTTP_X_FORWARDED_PROTO`/`REQUEST_SCHEME` (`plugins/sSeoPlugin.php:192`) → корекція за `server_protocol` (`plugins/sSeoPlugin.php:202`) → сирий `$_SERVER['HTTP_HOST']` (`plugins/sSeoPlugin.php:209`) → обробка www → конкатенація з URI (`plugins/sSeoPlugin.php:225`, `plugins/sSeoPlugin.php:295`) → `Location` при `$redirect` (`plugins/sSeoPlugin.php:304`, `plugins/sSeoPlugin.php:306`). Redirect може вмикатися не лише через www/протокол, а й через очистку tracking-параметрів, слешів, регістру чи suffix (`plugins/sSeoPlugin.php:240`, `plugins/sSeoPlugin.php:253`, `plugins/sSeoPlugin.php:264`, `plugins/sSeoPlugin.php:284`).

**Права/передумови:** manager-сесія цьому шляху не потрібна; потрібен frontend-запит, що доходить до події, прийнятий Host і умова redirect. У цій функції немає allowlist доменів, нормалізації регістру/порту/IDN чи перевірки trusted proxy перед читанням forwarded proto. Server protocol із конфігурації обмежує підсумкову схему при розбіжності, але не перевіряє host. Наявність sMultisite сама по собі не є allowlist у цій функції. Фактичні vhost/default-host rejection, reverse proxy, порядок плагінів, переписування заголовків і захист кешу невідомі. Header injection або практичне отруєння кешу не доведені.

**Робота/приймання:** визначити довірене джерело origin для single/multisite, правила host/port і trusted proxy; невідомий Host не повинен породжувати довірений redirect на довільний origin. **План тестів:** чистий builder/fake headers з доменами `example.test`, дозволеними aliases, змішаним регістром, портами, відсутнім Host та неавторизованим forwarded proto; без HTTP-викликів. Окремо майбутня перевірка конфігурації server/proxy в контрольному середовищі за погодженою матрицею.

### H-045-B. Походження canonical URL

**Історичний зв'язок:** H-045, HIGH/CONFIRMED на рівні родини; підтвердження окремого Host → canonical ланцюга витяг не дає. **Поточний висновок:** прямого читання `HTTP_HOST` у canonical не знайдено. **Пріоритет:** P2, разом із політикою origin H-045-A.

`src/sSeo.php:38` бере `canonical_url` з SEO-даних, потім document/TV canonical і `link`; fallback — `UrlProcessor::makeUrl` (`src/sSeo.php:75`). Для path-pagination використовується шлях request (`src/sSeo.php:73`), відносна адреса доповнюється `site_url` (`src/sSeo.php:110`); query-pagination приймає додатне ціле й кодує query (`src/sSeo.php:78`). Є окреме backend-присвоєння `site_url` з absolute canonical (`src/sSeo.php:91`). Результат проходить HTML-escaping у `MetaBuilder` (`src/Support/MetaBuilder.php:49`, `src/Support/MetaBuilder.php:79`), що захищає HTML-контекст, але не довіреність origin.

**Передумови/невідоме:** для Host-впливу потрібно встановити, як CMS/UrlProcessor/sMultisite формують `site_url` і абсолютні посилання; цих реалізацій тут немає. Окремий шлях — право редактора змінювати SEO/TV/link (M-027-B), але це інша межа довіри. Старе твердження не позначене виправленим лише через відсутність прямого `HTTP_HOST`.

**Робота/приймання:** простежити owning CMS-код і погодити, чи дозволені cross-domain canonical; документувати джерело origin для pagination і multisite. **План тестів:** fake UrlProcessor/config із різними Host та сталим довіреним origin, relative/absolute canonical і pagination; перевірити стабільний origin за обраною політикою та незмінне HTML-кодування.

## H-046 — сортування redirects

### H-046-A. Request b у raw SQL

**Історія:** H-046, HIGH, CONFIRMED. **Поточний висновок:** локальний шлях вводу до raw SQL підтверджено статично; експлуатація SQL injection на встановленій системі не перевірена. **Пріоритет:** P1.

GET `sseo/redirects` (`src/Http/routes.php:8`) → `request()->get('b', 'old_url')` (`src/Controllers/sSeoController.php:100`) → `orderByNatural($b, $d)` (`src/Controllers/sSeoController.php:111`) → `$column` усередині SQL-рядків у PostgreSQL (`src/Models/sRedirect.php:32`), MySQL/MariaDB (`src/Models/sRedirect.php:39`), SQLite (`src/Models/sRedirect.php:46`). Allowlist колонок у controller/scope немає. Значення `data-by` в UI (`views/redirectsTab.blade.php:17`, `views/redirectsTab.blade.php:22`, `views/redirectsTab.blade.php:27`, `views/redirectsTab.blade.php:33`) не обмежують ручний request.

**Права/захисти/невідоме:** доступ залежить від G-01; конкретний DB-driver, grammar/версії, доступні SQL-функції та DB-права невідомі. Для інших drivers є fallback `orderBy()` (`src/Models/sRedirect.php:52`), тому висновок про raw-інтерполяцію стосується названих гілок. String type не є перевіркою SQL-ідентифікатора. Параметр пошуку `s` передається звичайним `where`, а не в цей raw-рядок (`src/Controllers/sSeoController.php:106`); це окреме джерело, яке тут не оголошується SQLi.

**Робота/приймання:** серверний mapping дозволених sort keys на фіксовані SQL-колонки/вирази; визначена поведінка невідомих/нестрокових ключів; однаковий контракт у controller і reusable scope. Жоден довільний fragment із `b` не потрапляє в SQL. **План тестів:** збирач запиту/spy builder без підключення до БД для всіх driver-гілок, дозволених колонок і інертних некоректних рядків; пізніше ізольовані функціональні тести natural order на fixtures для реально підтримуваних DB. Без SQL-payload на production.

### H-046-B. Request d

**Історичний зв'язок:** H-046, HIGH/CONFIRMED на рівні родини. **Поточний висновок:** `d` надходить із request (`src/Controllers/sSeoController.php:101`), але scope перетворює його на `DESC` тільки для `strtolower(...) === 'desc'`, інакше на `ASC` (`src/Models/sRedirect.php:29`). Довільного тексту `d` у raw SQL за цим шляхом немає. Це наявний захист; він не закриває H-046-A й не доводить дату виправлення. **Пріоритет:** P2 у спільній зміні H-046-A.

Права ті самі за G-01; масив замість рядка може бути помилкою типу, а не SQL injection. **Приймання/план тестів:** зберегти обмеження двома напрямами, явно визначити handling невідомих значень/масивів; перевірити `asc`, `DESC`, порожній, невідомий та нестроковий ввід у fake builder. Окремого дубльованого виправлення не планувати.

## H-047 — manager escaping та robots/llms

### H-047-A. Вміст robots/llms у textarea

**Історія:** H-047, HIGH, CONFIRMED на рівні родини; старий орієнтир robots знайдений, окреме історичне підтвердження llms за архівом не звірене. **Поточний висновок:** обидва raw sinks наявні. **Пріоритет:** P1.

POST content → `updateRobots()`/`updateLlms()` → файл (H-047-D) → вибір файлу в `src/Controllers/sSeoController.php:324` і `src/Controllers/sSeoController.php:430` → `{!! file_get_contents(...) !!}` у textarea (`views/robotsTab.blade.php:31`, `views/llmsTab.blade.php:35`). Для robots є fallback `sample-robots.txt`. Вміст не HTML-кодується; спеціальний для textarea текст може змінити структуру manager-документа. CodeMirror підключається після форм і не замінює escaping первинного HTML.

**Права/передумови:** можливість записати файл через G-01 або інший файловий канал, потім відкрити вкладку. Для власного запису й власного повторного відкриття — сценарій self-XSS. Для впливу на іншого менеджера потрібні спільний файл/сайт, можливість автора записати його та відкриття цим іншим менеджером; це окремо не перевірено. Файли вибираються за server-side site records і фіксованою назвою, request тут не є довільним шляхом. CSP/браузерні умови невідомі. Frontend-віддача robots/llms із `text/plain` (`plugins/sSeoPlugin.php:337`, `plugins/sSeoPlugin.php:352`) не захищає manager textarea.

**Робота/приймання:** контекстне HTML-кодування лише при виведенні, збереження буквального тексту на диску; перевірка прав читання/запису для кожного сайту за G-01. **План тестів:** ізольований render шаблонів із інертними closing-tag/лапками/Unicode fixtures; перевірити, що textarea не створює додаткових елементів і round-trip не змінює файл. Розділити тест одного менеджера та двох менеджерів із різними правами; без бойового manager.

### H-047-B. sseo_* у textarea шаблонів

**Історичний зв'язок:** H-047, HIGH/CONFIRMED родини; конкретні варіанти не отримують окремого CONFIRMED автоматично. **Поточний висновок:** raw sinks наявні. **Пріоритет:** P1, спільна escaping-зміна з H-047-A.

POST template → `system_settings`/config (M-027-A) → `evo()->getConfig(...)` → `{!! ... !!}` у `views/templatesTab.blade.php:36`, `views/templatesTab.blade.php:54`, `views/templatesTab.blade.php:72`; аналогічні prodcat/product sinks — `views/templatesTab.blade.php:108`, `views/templatesTab.blade.php:179`. GET/controller і view мають PRO-умову (`src/Controllers/sSeoController.php:227`, `views/templatesTab.blade.php:8`); `updateTemplates()` окремої PRO/permission-перевірки не містить (`src/Controllers/sSeoController.php:290`). Прихована форма не доводить заборону POST.

**Права/невідоме:** G-01, право змінювати відповідні settings, фактичний `removeSanitizeSeed()` поза checkout, PRO-стан, спільне читання іншим менеджером. Self-XSS та cross-manager вплив мають ті самі різні передумови, що в H-047-A. Frontend `MetaBuilder` кодує результат метатегів, але не цей manager sink.

**Приймання/план тестів:** усі типи/мови textarea відображають буквальний текст, не створюють вузлів поза textarea; дозволений синтаксис шаблонів зберігається без змін. Ізольовані render-fixtures для document/prodcat/product й мов; окремо fake permissions для POST незалежно від видимості PRO UI. Зміну allowlist обліковувати в M-027-A, а escaping — тут.

### H-047-C. Повідомлення та значення у JavaScript-контексті

**Історичний зв'язок:** H-047, HIGH/CONFIRMED родини; поточні нижчі сценарії оцінені окремо. **Пріоритет:** P2 для inline session-повідомлень, P1 для збереженого `old_url` в обробнику.

**C1 — session-повідомлення.** `views/index.blade.php:68` і `views/index.blade.php:72` вставляють `session('success'/'error')` через HTML-escaped Blade всередині JS-рядка, без спеціальної JS-серіалізації. Request-пов'язане error-повідомлення формується з invalid analytics IDs (`src/Controllers/sSeoController.php:638`, `src/Controllers/sSeoController.php:665`) і шляху unwritable file (`src/Controllers/sSeoController.php:682`). HTML-escaping — наявний захист, але він не гарантує правильну обробку backslash/переносів у JS. Надійний ланцюг виконання JS тут не доведений; умови session, sanitize та поведінка зовнішнього alertify невідомі.

**C2 — збережений old_url.** `old_url` із POST лише trim/ltrim-обробляється (`src/Controllers/sSeoController.php:149`) і потрапляє в JS-аргумент inline `onclick` через `{{$item->old_url}}` (`views/partials/redirects/tableRow.blade.php:27`). HTML-атрибут і JS-рядок — різні контексти; HTML-entity лапки декодується браузером перед обробкою handler. Потрібні право створення redirect за G-01, відкриття таблиці й дія кнопки видалення; для іншого менеджера — доступ до тієї самої таблиці. Це самостійний stored manager-сценарій, а не наслідок дозволу зовнішніх redirects. Текстові комірки `old_url/new_url` натомість використовують звичайний Blade escaping (`views/partials/redirects/tableRow.blade.php:11`).

**C3 — AJAX-повідомлення.** Duplicate `old_url` включається в server message (`src/Controllers/sSeoController.php:163`), що передається `alertify.error(response.message)` (`views/redirectsTab.blade.php:140`). Це відрізняється від inline JS-серіалізації: треба перевірити, чи бібліотека інтерпретує рядок як HTML. Її код завантажується з CDN (`views/index.blade.php:18`), локально не досліджений; XSS через цей sink не підтверджено. Передумови — G-01 та дублювання наявного redirect; базовий сценарій відображає повідомлення самому автору запиту.

**Робота/приймання:** визначити безпечну JS-серіалізацію для inline data або передавати дані без inline handlers; повідомлення відображати текстом за погодженим API. Лапки, backslash, переноси та HTML-маркери не змінюють JS-синтаксис/DOM і показуються передбачувано. **План тестів:** offline render і DOM/JS harness з інертними fixtures, mock alertify з явною text-поведінкою; окрема перевірка зафіксованої версії справжньої бібліотеки після надання її коду. Сценарії self/cross-manager не зливати в один результат.

### H-047-D. Право запису robots/llms та межі шляху

**Історичний зв'язок:** H-047, HIGH/CONFIRMED родини; пов'язані твердження C-014 залишаються PARTIAL. **Поточний висновок:** операції запису наявні, власних fine-grained permissions у них немає. **Пріоритет:** P1 через G-01.

`src/Http/routes.php:14`/`src/Http/routes.php:16` → request `robots`/`llms` або `${siteKey}_robots/llms` → `EVO_BASE_PATH/robots.txt` (`src/Controllers/sSeoController.php:396`, `src/Controllers/sSeoController.php:415`), `EVO_BASE_PATH/llms.txt` (`src/Controllers/sSeoController.php:493`, `src/Controllers/sSeoController.php:512`), або `EVO_STORAGE_PATH + site->key + fixed filename` (`src/Controllers/sSeoController.php:405`, `src/Controllers/sSeoController.php:502`). Multisite loop обходить усі site records, а не дозволений поточному редактору набір. Назва `.txt` фіксована; `site->key` надходить із БД sMultisite, не з довільного POST-path. Валідація/право змінювати цей ключ належить зовнішньому пакету й тут невідомі.

Для single-site/порожнього списку sites є перевірка непорожності content; у multisite немає аналогічної відмови на відсутнє поле. Результати записів не перевіряються, явного `is_writable()` на відміну від configure тут немає. Потрібні фактичні права PHP-процесу на FS. Документація говорить про перевірку writable (`docs/i18n/uk/docusaurus-plugin-content-docs/current/admin.md:32`), але вона не замінює кодову перевірку. Довільний запис PHP чи виконання `.txt` webserver тут не доведено.

**Робота/приймання:** G-01 із правами на кожний site, визначений контракт відсутнього content, перевірка успіху FS і containment довірених site keys; запис дозволяється лише у призначений robots/llms, помилки не маскуються успіхом. **План тестів:** fake FS для permission denied/часткового запису, multisite A/B, невідомих keys, відсутніх полів; не редагувати справжні robots/llms. Escaping — H-047-A, режими каталогів — M-026.

## M-026 — режими каталогів

### M-026-A. Fallback 0777 і chmod

**Історія:** M-026, MEDIUM, CONFIRMED. **Поточний висновок:** конструкція наявна, фактичний production mode не встановлений. **Пріоритет:** P2, спільно з writer/FS-роботами.

Robots: `mkdir(... octdec(getConfig('new_folder_permissions', '0777')), true)` і `chmod` (`src/Controllers/sSeoController.php:400`, `src/Controllers/sSeoController.php:401`); llms — `src/Controllers/sSeoController.php:497`, `src/Controllers/sSeoController.php:498`; multisite sitemap — `src/Controllers/sSeoController.php:1078`, `src/Controllers/sSeoController.php:1079`; каталог PHP-config створюється тим самим fallback без явного chmod (`src/Controllers/sSeoController.php:727`). Умовою є відсутність відповідного каталогу; існуючі каталоги ці гілки не chmod-ять.

**Передумови/захисти/невідоме:** права виконати операцію в PHP-процесу, налаштування `new_folder_permissions`, owner/group, ACL, ОС/FS, результат викликів. Для `mkdir` POSIX umask може обмежити запитаний режим; наступний явний `chmod` leaf-каталогу не можна вважати автоматично обмеженим тим самим umask. На Windows діють інші ACL-семантики. Тому «production world-writable» за цим checkout не встановлено. Джерело site key — server-side sMultisite; його довіреність окремо в H-047-D.

**Робота/приймання:** безпечний погоджений fallback і валідація octal setting, спільна політика для чотирьох шляхів, без розширення прав існуючих каталогів і без ігнорування помилок. **План тестів:** fake filesystem фіксує requested modes; пізніше ізольована POSIX-перевірка двох umask і конфігурованих modes та окрема Windows ACL-перевірка. Не переносити результат однієї ОС/umask на production без огляду середовища.

## M-027 — sseo_* і незалежні варіанти

### M-027-A. Prefix-only масове оновлення system_settings

**Історія:** M-027, MEDIUM, CONFIRMED для основного шляху. **Поточний висновок:** наявний. **Пріоритет:** P1 разом із G-01.

POST `sseo/templates` (`src/Http/routes.php:12`) → усі `request()->post()` (`src/Controllers/sSeoController.php:292`) → перевірка лише `str_starts_with($key, 'sseo_')` (`src/Controllers/sSeoController.php:295`) → `removeSanitizeSeed($value)` → `system_settings.updateOrInsert` і `evo()->setConfig` (`src/Controllers/sSeoController.php:297`, `src/Controllers/sSeoController.php:301`). Фіксованого allowlist template keys, типів, мов/сутностей або окремої перевірки права/PRO у save-методі немає. Отже, обмеження UI не є обмеженням POST; зокрема prefix допускає ключі поза показаними textarea.

**Права/захисти/невідоме:** G-01; SQL викликається через query builder зі значеннями, тому це твердження про коло змінюваних settings, а не SQL injection. `removeSanitizeSeed()` зовнішній і не є доведеним allowlist чи HTML/JS-захистом. Фактичний набір додаткових `sseo_*` settings і модель довіри менеджерів невідомі. PHP-config `seiger.settings.sSeo` із C-014 є іншим сховищем — ці два writers не зливати.

**Робота/приймання:** allowlist дозволених template keys за типом/мовою та явні права на системні шаблони; невідомі `sseo_*` не створюються/не змінюються, нестрокові значення обробляються визначено, save перевіряє права незалежно від GET UI. **План тестів:** fake DB/config з дозволеними keys, довільним `sseo_unknown`, ключем керування функцією, невідомою мовою, масивом і відсутнім permission; перевірити точний набір записів та відсутність побічних змін. XSS sinks належать H-047-B, snippets — M-027-C.

### M-027-B. SEO конкретного ресурсу: читання та запис

**Історичний зв'язок:** M-027, MEDIUM/CONFIRMED родини; цей варіант не підтверджується автоматично статусом масового запису. **Поточний висновок:** request-керований вибір цілі та відсутність власної resource-authorization знайдені; порушення ACL на встановленій CMS не доведено. **Пріоритет:** P1 дослідження/ACL.

POST `sseo/modulesave` (`src/Http/routes.php:21`) → повний `sseo` із request (`src/Controllers/sSeoController.php:1200`) → `updateSeoFields()` (`src/sSeo.php:498`) → query за переданими `resource_id`/`resource_type` (`src/sSeo.php:512`) → мови з config, колонки з `describe()`, приведення типів і `save()` (`src/sSeo.php:509`, `src/sSeo.php:552`, `src/sSeo.php:586`). Перевірки права редагувати саме цей ресурс/сайт перед query/save тут немає; перелік колонок зі схеми та casts не замінює ACL. `$fillable` моделі (`src/Models/sSeoModel.php:18`) не обмежує пряме присвоєння властивостей у цьому циклі.

Є ще event-шляхи: document/product збирають `array_merge` з request **після** початкових `resource_id/resource_type` (`plugins/sSeoPlugin.php:530`, `plugins/sSeoPlugin.php:538`), тому збіг ключів дозволяє request перевизначити ці початкові значення до спільного save. Для article ціль береться із server event (`plugins/sSeoPlugin.php:562`); це інший, сильніше прив'язаний шлях. Document domain намагається визначатися з дерева (`src/sSeo.php:592`), product примусово використовує `default` (`src/sSeo.php:523`), але це не перевірка доступу користувача.

Окреме читання legacy product tab: `get=sseoproduct`, `i` → `TabProductController::content()` → пряме читання `s_seo` за ID/type (`src/Controllers/modulesSeoTabHandler.php:6`, `src/Controllers/modulesSeoTabHandler.php:11`, `src/Controllers/modulesSeoTabHandler.php:22`). Тут немає явного site/lang/resource-ACL; зовнішній controller може мати захист. Caller/include цього handler у checkout не знайдений, тому його фактична досяжність невідома й він не позначений виправленим. Звичайне frontend-читання SEO має domain/lang filters (`src/sSeo.php:706`), але це не захист manager endpoint запису.

**Передумови/невідоме:** G-01, права й callers host CMS/sCommerce/sArticles, реальна схема, allowed types і доступ редактора до ресурсу A/B. **Робота/приймання:** авторизувати ресурс/type/site на сервері, прив'язати event-save до перевіреної event-цілі, визначити поля й enum-значення, окремо встановити caller/ACL читання legacy handler. Редактор A не читає/не змінює SEO B підміною ID/type/domain; неіснуюча ціль не створює orphan SEO.

**План тестів:** fake користувачі A/B, fixture ресурси різних типів/доменів/мов, підміна top-level ID у modulesave та document/product event, заборонений read legacy tab. Перевіряти відмову до save й незмінність чужих рядків; зовнішні event/controller інтеграції перевіряти лише після надання їх коду й контрольного harness.

### M-027-C. Snippets у fallback-шаблонах метатегів

**Історичний зв'язок:** M-027, MEDIUM/CONFIRMED родини; окремий variant-status за витягом не встановлений. **Поточний висновок:** шлях виконання вже зареєстрованих snippets наявний; довільна RCE або несанкціоноване використання конкретного snippet не доведені. **Пріоритет:** P1 визначення межі довіри.

Збережений template (M-027-A) → fallback title/description/keywords (`src/sSeo.php:129`, `src/sSeo.php:147`, `src/sSeo.php:170`) → `parseSource()` із контекстом config/document (`src/sSeo.php:783`) → resolver `evo()->runSnippet($name, $params)` (`src/sSeo.php:793`) → розпізнавання snippet і invocation (`src/Support/FastTagParser.php:165`, `src/Support/FastTagParser.php:177`). Є до шести проходів (`src/sSeo.php:799`, `src/Support/FastTagParser.php:228`); field/chunk/config значення можуть стати джерелом синтаксису наступного проходу. Allowlist snippet names у цьому шляху немає. Інертний ліміт проходів обмежує вкладення, але не дозволені side effects snippets.

**Передумови:** template справді використаний як fallback, frontend HTML проходить head injection (`src/sSeo.php:288`), автор має змогу змінити template або дані, які parser повторно розбирає; установлений snippet має відповідну поведінку. Непорожнє власне meta-значення йде іншим шляхом. Вихідне HTML-escaping у MetaBuilder відбувається після parsing й не зупиняє server-side invocation. Перелік snippets, їх permissions/побічні дії та продуктовий дозвіл шаблонних викликів невідомі.

**Робота/приймання:** погодити, хто має право викликати snippets із SEO, чи потрібні allowlist/окремий privileged режим, і чи можуть значення полів вводити нові теги на наступному проході. Нижчопривілейовані дані не запускають неавторизований resolver; дозволені placeholders працюють. **План тестів:** parser harness тільки з fake snippet invoker, який рахує виклики й не має I/O; direct та вкладені теги, field/chunk/config substitutions, непорожній власний meta, ліміт проходів. Реальні snippets і CMS bootstrap не запускати для первинної регресії.

### M-027-D. Видалення префікса www.

**Історичний зв'язок:** M-027, MEDIUM/CONFIRMED родини; статус окремого варіанта не встановлений. **Поточний висновок:** дефект семантики операції наявний. **Пріоритет:** P2 разом із H-045-A.

При `manage_www == 1` і `str_starts_with($domen, 'www.')` код викликає `ltrim($domen, 'www.')` (`plugins/sSeoPlugin.php:211`, `plugins/sSeoPlugin.php:213`). Другий аргумент `ltrim` — набір символів, тому можуть видалятися також початкові `w`/крапки основного домену; наприклад для `www.world.example.test` за семантикою функції очікується втрата початкової `w` після префікса. Це статичний приклад, не виконаний тест.

**Передумови/невідоме:** відповідне налаштування, Host із префіксом та frontend-шлях H-045; production host/settings невідомі. Перевірка `starts_with` є, але не робить `ltrim` видаленням одного префікса. **Робота/приймання:** видаляти рівно один погоджений префікс, зберігаючи решту домену, погодити case/port поведінку в спільній політиці host. **План тестів:** чиста функція на `www.example.test`, `www.world.example.test`, домені без www, uppercase і port; не створювати окремий дубль host-normalizer.

### M-027-E. Значення в sitemap XML

**Історичний зв'язок:** M-027, MEDIUM/CONFIRMED родини; основний статус не доводить усі XML-варіанти. **Поточний висновок:** для `loc` escaping є, для трьох інших елементів writer конкатенує raw значення. **Пріоритет:** P2, підвищити до P1 при доведеному нижчопривілейованому контролі структурного XML.

Ресурси/SEO-рядки → `generateSitemap()`/`generateMultisiteSitemap()` (`src/Controllers/sSeoController.php:825`, `src/Controllers/sSeoController.php:948`) → `writeSitemap()` (`src/Controllers/sSeoController.php:1096`). Для `loc` є normalization/deduplication і `htmlspecialchars($loc)` (`src/Controllers/sSeoController.php:1105`, `src/Controllers/sSeoController.php:1112`), для `lastmod/changefreq/priority` — пряма конкатенація (`src/Controllers/sSeoController.php:1113`, `src/Controllers/sSeoController.php:1114`, `src/Controllers/sSeoController.php:1115`). SitemapLoc приводить product/article link до поточного site URL (`src/Controllers/sSeoController.php:1159`), але не є XML encoder для всіх полів.

**Передумови/захисти/невідоме:** генерація вмикається config (`src/sSeo.php:649`) та save events (`plugins/sSeoPlugin.php:533`, `plugins/sSeoPlugin.php:579`); потрібен контроль даних і право/можливість їх запису. Lastmod будується Carbon-форматуванням (`src/Controllers/sSeoController.php:860`), у заявленій міграції `priority` decimal, `changefreq` enum (`database/migrations/2024_11_18_094556_create_s_seo_table.php:34`, `database/migrations/2024_11_18_094556_create_s_seo_table.php:35`); спільний SEO updater кастить за describe-типами. Це звужує шляхи введення raw XML. Фактична схема/DB-driver/строгість enum і зовнішні callers публічного writer невідомі. Тому структурна XML injection через штатний editor не доведена; твердження «loc не екранується» поточному writer не відповідає.

**Робота/приймання:** XML-кодування всіх текстових вузлів з явним UTF-8/XML-контрактом, валідація format/enum/range; узгоджена поведінка некоректного вводу без порушення структури XML. **План тестів:** writer у fake FS із fixtures `&`, кутових дужок, Unicode, невалідних значень для кожного поля; offline XML parsing без мережі та зовнішніх сутностей. Окремо перевірити реальні DB casts після отримання схеми. Перетин із M-029 умовний: writer генерує `urlset` (`src/Controllers/sSeoController.php:1100`), а не sitemap index, тому ланцюг до рекурсивного читання не доведений автоматично.

## M-028 — збережені redirects і повернення після save

### M-028-A. Збережений new_url → Location

**Історія:** M-028, MEDIUM, CONFIRMED родини. **Поточний висновок:** шлях наявний, класифікація зовнішнього redirect залежить від продуктового контракту. **Пріоритет:** P2; G-01 і H-047-C2 виконувати в P1.

POST `aredirect` → allowlist імен полів (`src/Controllers/sSeoController.php:139`) → `trim(new_url)` (`src/Controllers/sSeoController.php:150`) → непорожність, type у `[301,302,307]` і duplicate-check (`src/Controllers/sSeoController.php:153`, `src/Controllers/sSeoController.php:160`) → `sRedirect::create` (`src/Controllers/sSeoController.php:167`; модель `src/Models/sRedirect.php:11`) → frontend `OnPageNotFound`, коли redirects enabled і збігається old path/site → raw `new_url` у `Location` (`plugins/sSeoPlugin.php:315`, `plugins/sSeoPlugin.php:319`, `plugins/sSeoPlugin.php:322`). `new_url` не має явних обмежень schemes/origins, protocol-relative адрес або керівних символів у пакеті. Реакцію PHP на некоректний header не перевірено.

**Права/довіра:** редактор має пройти G-01; site_key подається з request, перевірки права редагувати обраний site чи значення `all` у save немає. Список redirects не використовує `forCurrentSite()` (`src/Controllers/sSeoController.php:104`, `src/Models/sRedirect.php:63`). Це потребує рішення про глобальних і site-редакторів. Frontend lookup має site filter, path без query й feature flag — наявні обмеження. Зовнішній перехід може бути штатною функцією перенесення сторінок; документація описує Old URL → New URL, але явної політики origins не задає (`docs/pages/admin.md:15`). Без вимог продукту це не оголошується вразливістю «open redirect».

**Робота/приймання:** погодити дозволені relative/absolute targets, schemes, cross-origin і роль для global/site redirects; валідовувати на save і забезпечити визначену поведінку старих записів. Дозволені зовнішні переходи зберігають функціональність; заборонені схеми/керівні символи та чужий site відхиляються без запису. **План тестів:** fake repository/header collector, fixtures relative URL, same-origin, дозволений зовнішній `example.test`, protocol-relative, userinfo, fragment, порожній target, некоректний type і site A/B/all. Без фактичних переходів чи викликів target.

### M-028-B. Return-target після збереження SEO

**Історичний зв'язок:** M-028, MEDIUM/CONFIRMED родини; це інший шлях, ніж `new_url`. **Поточний висновок:** довіра до back-target не встановлена. **Пріоритет:** P2.

`updateModuleFields()` після `updateSeoFields()` викликає `header('Location: ' . htmlspecialchars_decode(back()->getTargetUrl()))` (`src/Controllers/sSeoController.php:1200`, `src/Controllers/sSeoController.php:1201`). У пакеті немає перевірки origin цього return-target. Джерело `back()` може залежати від Referer, session previous URL і реалізації framework; owning реалізація тут відсутня. Не прирівнювати його до POST `new_url` і не стверджувати керованість Referer без перевірки. Подібні `redirect()->back()` в інших save-методах теж залежать від host framework, але тут додатково застосовується `htmlspecialchars_decode` перед ручним header.

**Права/передумови:** G-01 та реальна керованість previous URL/Referer; дані вже збережено до повернення. **Робота/приймання:** встановити framework provenance, погодити same-origin/manager-only повернення з безпечним fallback; target не довіряти через сам факт HTML-decoding. **План тестів:** fake previous URL/session/header collector для локального manager URL, зовнішнього origin, порожнього target, entity/керівних символів; перевірити і header, і очікуваний save. Без browser navigation.

## M-029 — рекурсивне читання sitemap

### M-029-A. Адреси початкового sitemap і вкладених loc

**Історія:** M-029, MEDIUM, CONFIRMED родини. **Поточний висновок:** читання та рекурсія наявні, віддалений недовірений root/caller і практичний SSRF не встановлені. **Пріоритет:** P1 встановлення передумов та політики адрес.

**Callers:** у checkout знайдено лише dashboard → `Sitemaper::count($file)`: локальний `EVO_BASE_PATH/sitemap.xml` (`src/Controllers/sSeoController.php:67`, `src/Controllers/sSeoController.php:75`) або `EVO_STORAGE_PATH + domain->key + sitemap.xml` (`src/Controllers/sSeoController.php:49`, `src/Controllers/sSeoController.php:57`), із `file_exists` перед викликом. GET dashboard під G-01. Request URL тут не стає початковою адресою. `eachUrl()` (`src/Support/Sitemaper.php:62`) та `detectType()` (`src/Support/Sitemaper.php:74`) є публічними API, але зовнішніх для класу callers цих методів у checkout не знайдено. Це невідомий інтеграційний обсяг, а не підтверджене виправлення старого шляху.

**Вкладений ввід:** `count()` → cache callback → `countInternal()` (`src/Support/Sitemaper.php:44`, `src/Support/Sitemaper.php:109`). Для `sitemapindex` `loc` декодується й передається в наступний `countInternal` без policy-check (`src/Support/Sitemaper.php:147`, `src/Support/Sitemaper.php:148`); fallback читає весь stream через `file_get_contents()` й рекурсує (`src/Support/Sitemaper.php:267`, `src/Support/Sitemaper.php:276`). `eachUrlInternal()` має такі самі index-paths (`src/Support/Sitemaper.php:220`, `src/Support/Sitemaper.php:232`, `src/Support/Sitemaper.php:239`). Для `urlset` iterator тільки видає URL (`src/Support/Sitemaper.php:206`, `src/Support/Sitemaper.php:250`), не завантажує кожну сторінку. `.gz` вмикає `compress.zlib://` wrapper (`src/Support/Sitemaper.php:297`). DetectType fallback теж використовує `file_get_contents` (`src/Support/Sitemaper.php:93`).

**Наявні захисти:** XMLReader open використовує `LIBXML_NONET | LIBXML_COMPACT` (`src/Support/Sitemaper.php:80`, `src/Support/Sitemaper.php:118`, `src/Support/Sitemaper.php:181`); цикл повторної адреси обмежується visited (див. M-029-B); початковий dashboard path локальний, існує cache. `LIBXML_NONET` потрібно врахувати для фактичної libxml/PHP-гілки, але він не є спільною allowlist початкових/вкладених адрес і не захищає PHP `file_get_contents` fallback.

**Відсутні в класі policy-checks:** allowlist schemes/hosts, розділення локальних шляхів і remote URLs, containment локальних файлів, DNS/IP-перевірка та повторна перевірка після redirects, явна redirect policy/stream context. Фактична доступність wrappers/remote I/O, `allow_url_fopen`, libxml, DNS, outbound network і глобальні stream defaults невідомі.

**Передумови ризику:** для знайденого dashboard caller потрібен контроль локального sitemap як index або інший доведений канал змінити його структуру, доступ до dashboard, cache miss і придатна I/O-гілка/мережеве середовище. Штатний writer створює `urlset`, не index; сам факт SEO-редагування не доводить можливість підкласти index. Інший шлях — зовнішня інтеграція, яка передає недовірений root у публічний API; такої інтеграції тут не знайдено. Саме читання файлу не доводить виведення його вмісту користувачу. SSRF, витік локального вмісту або ланцюг від C-014 не оголошуються доведеними.

**Робота/приймання:** визначити потрібність remote API; розвести довірені локальні файли та remote fetcher з узгодженою address/redirect/DNS-IP політикою. Кожний вкладений target проходить ті самі правила, що root; заборонений target відхиляється до I/O, незалежно від XMLReader/fallback/gzip-гілки. Встановити всіх callers у host перед остаточною оцінкою досяжності.

**План тестів:** тільки fake transport/resolver і локальні інертні XML-fixtures у майбутньому harness; перевірити root/index/urlset, невідомі schemes, вихід локального шляху за allowed root, redirect chain і зміну DNS-відповіді між перевірками. Класи заборонених адрес моделювати даними resolver; не робити запитів до loopback, внутрішніх мереж або metadata endpoints. Для XMLReader/fallback перевіряти однаковий контракт, а не припускати ідентичну поведінку бібліотек.

### M-029-B. Рекурсія, час, розмір і gzip

**Історичний зв'язок:** M-029, MEDIUM/CONFIRMED родини. **Поточний висновок:** частковий loop guard є; жорстких бюджетів ресурсів у класі немає. **Пріоритет:** P2, спільно з M-029-A.

`visited[strtolower($src)]` обмежує повтор точного lowercased джерела (`src/Support/Sitemaper.php:111`, `src/Support/Sitemaper.php:174`), але не кількість різних вкладених файлів чи максимальну глибину. Кеш `rememberForever()` і runtime cache (`src/Support/Sitemaper.php:36`, `src/Support/Sitemaper.php:44`) зменшують повторну роботу, але не обмежують перший обхід; lowercasing може зливати різні case-sensitive paths. XMLReader стримить XML, а fallback буферизує все (`src/Support/Sitemaper.php:232`, `src/Support/Sitemaper.php:267`). Немає власного timeout/deadline, max-depth, max-files, max-bytes, decompressed-size або compression-ratio limits. Глобальні PHP/default socket timeout та зовнішні process limits невідомі; твердження «timeout необмежений у production» звідси не випливає.

**Передумови/права:** контроль index/джерела або помилково великий власний sitemap, право дійти до caller, cache miss; мережа не потрібна для надмірної локальної рекурсії. Реальне виснаження ресурсів не запускалося. **Робота/приймання:** спільний budget object для всього обходу, нормалізація visited за коректною семантикою paths/URLs, передбачуване повідомлення/результат при ліміті й cache invalidation. Обхід завершується в межах погоджених depth/files/bytes/time, включно з gzip і redirect hops.

**План тестів:** малі синтетичні цикли A→B→A, довгий ланцюг із малим test-limit, fan-out, повтори/регістр paths, fake clock і transport bytes-counter, маленький gzip fixture з обмеженням розпакування; окремо cached/uncached. Без навантаження на production, великих архівів чи реальних мережевих цілей.

## Перетини та порядок подальшої роботи

| Спільна робота | Сценарії | Як уникнути дублювання |
| --- | --- | --- |
| G-01: manager/resource/site permissions і CSRF-контракт | C-014-A, H-046-A, H-047-A/B/D, M-027-A/B, M-028-A/B, dashboard M-029 | Одна матриця доступу та спільні server-side policy checks; у картках залишити перевірку їх конкретного застосування |
| PHP writer і безпечний FS | C-014-A, M-026-A | Serializer перевіряти окремо від mode/ACL; не називати chmod виправленням інтерполяції |
| Політика origin/host та www | H-045-A/B, M-027-D | Один погоджений normalizer/source origin; canonical і `Location` мають різні джерела й sinks |
| Manager-контексти виведення | H-047-A/B/C | Спільні правила HTML/textarea/JS/text messages; не «санітизувати все при записі», не ламати шаблони |
| Системні SEO templates | M-027-A/C, H-047-B | Allowlist keys, permission на executable templates й escaping — різні критерії одного потоку |
| Redirect CRUD і читання | H-046-A/B, M-028-A, H-047-C2/C3 | Спільні permissions/site policy; SQL sort allowlist, target URL policy та JS escaping залишаються незалежними |
| Sitemap writer і reader | M-027-E, M-029-A/B | XML output correctness і address/resource limits не підмінюють одне одного; передача від writer до index-рекурсії потребує доказу |
| Robots/llms | H-047-A/D, M-026-A; пов'язане C-014 | Один FS-policy шар, окреме кодування textarea; без непідтвердженого припущення виконання PHP у `.txt` |

Рекомендована послідовність: (1) зібрати матеріали G-01 та origin/FS/runtime provenance без production-записів; (2) усунути в майбутній окремій задачі небезпечну серіалізацію, sort-column interpolation, manager sinks та прив'язку SEO-save до авторизованого ресурсу; (3) погодити snippets/external redirect/remote sitemap контракти; (4) виконати modes/XML/recursion-budget роботи й заплановані регресії. Кожна зміна потребує окремої авторизації на реалізацію — цей документ її не виконує.

## Блокери для остаточної оцінки та закриття

1. Повний архів 06.11, історичний commit і докази конкретних варіантів: без них можна зіставляти конструкції з витягом, але не відновити повну історію виправлень.
2. Фактичний `app.middleware.mgr`, CSRF handling, permission matrix та CMS/resource/site ACL, include/caller legacy product tab. Без них не встановлена найнижча роль, яка дістається кожного sink.
3. Конфігурація server/proxy, trusted forwarded headers, host allowlist і owning реалізації `site_url`, UrlProcessor та sMultisite. Без них не встановлено production Host/canonical-вплив.
4. Продуктові вимоги до зовнішніх redirects, cross-domain canonical, snippets у SEO, прав глобальних/site редакторів і remote sitemap API. Без них штатну можливість не можна остаточно класифікувати як порушення довіри.
5. Версії host-залежностей/DB/PHP/libxml, реальна схема, перелік snippets і код alertify; фактичні FS ACL/modes/umask, stream/network defaults. Без них невідомі ефект DB-вводу, окремі XSS/SSRF-передумови й фактичні права.

Жодну родину не закрито як «виправлену» за цим статичним зіставленням. Наявні локальні захисти враховано окремо: нормалізація `d`, HTML-escaping frontend метатегів і sitemap `loc`, casts/enum у заявленій схемі, локальний dashboard root, XMLReader flags, visited/cache. Їхні межі й решту передумов потрібно перевірити під час подальшої роботи.

## Доповнення 17.12.2026

Поточний зріз: `main`, commit `65e8eb567e650eef040567394bd418f7c9934af9`, плюс новий незакомічений `tests/Unit/SettingsSerializationTest.php`. Під час перевірки зміна серіалізатора вже потрапила в цей commit; її вміст збігається з перевіреним робочим варіантом. Попередній commit для контрольного порівняння — `a6fd00de004bbd634bdc6525efd8bb825be0ea73`. Посилання нижче відповідають поточному зрізу. Зміни попередніх commit враховані там, де вони впливають на додані GitHub-задачі. Повторного аудиту всіх восьми родин це доповнення не виконує.

### C-014-A: перевірка першої зміни

**Історія:** C-014, CRITICAL/PARTIAL залишається історичною оцінкою. **Стан реалізації:** екранування `$` додано в `src/Controllers/sSeoController.php:812`; той самий метод використовується для ключів, вкладених ключів і рядкових значень. Формат PHP-конфігу збережений. Цей крок не закриває всю C-014-A: permission-політика, перевірка помилок запису й цілісність збереження залишаються в backlog. Довільне виконання коду не перевірялося й не заявляється доведеним.

**Перевірка 17.12.2026:** PHP CLI **8.4.20** у WSL, PHPUnit **11.5.58**, окремий файл `tests/Unit/SettingsSerializationTest.php`, без запуску Evolution CMS, HTTP, БД, міграцій або черг. Використано standalone bootstrap пакета; залежності та конфігурація репозиторію не встановлювалися й не змінювалися, кеш результатів вимкнено.

```text
phpunit --configuration phpunit.xml.dist --do-not-cache-result --colors=never --fail-on-warning --fail-on-deprecation --fail-on-notice tests/Unit/SettingsSerializationTest.php

OK (13 tests, 52 assertions)
```

Перевірено буквальне збереження `$variable`, braced-синтаксису, одного/двох backslash перед `$`, лапок, переносів рядків, табуляції, Unicode, пустих рядків, вкладених масивів та scalar-типів. Тести пишуть лише тимчасові конфігурації й видаляють їх у `finally`.

**Перевірка чутливості регресії:** controller із базового commit отримано через `git show HEAD:src/Controllers/sSeoController.php` в окремий тимчасовий каталог WSL; на момент копіювання HEAD відповідав `a6fd00de004bbd634bdc6525efd8bb825be0ea73`. Збіг контрольної копії з базою додатково перевірено за blob `bc57e0f1d0573be74657cd087484f5a9f7104dae`. Поточний файл у checkout не підмінявся. Той самий тестовий файл із bootstrap старого controller дав **13 tests, 52 assertions, 9 failures, 35 warnings, 4 deprecations**, exit code **1**. Діагностика відповідає інтерполяції інертних маркерів у попередньому serializer, зокрема deprecated braced-синтаксису. Це перевірка втрати буквального тексту, без викликів функцій чи експлуатаційних payload. Додатковий запуск поточного коду на наявному PHPUnit **12.5.33** також пройшов: **13 tests, 52 assertions**; результат на заявленій гілці 11.5 наведено вище.

### Відкриті GitHub issues

Джерело: [список issues Seiger/sSeo](https://github.com/Seiger/sSeo/issues). Стан перевірено **17.12.2026** через GitHub connector: пошук `repo:Seiger/sSeo is:issue is:open` та REST collection `issues?state=open&per_page=100&page=1`. Collection повернула **3 issues, 0 pull requests**, отже наступна сторінка не потрібна. У всіх трьох карток `state=open`, коментарів немає, labels/assignees/milestone не призначені; остання зміна кожної картки — 13.09.2026. Це snapshot для планування; перед реалізацією/закриттям статус потрібно перечитати. GitHub-картки не змінювалися.

Severity нижче — формулювання автора issue для **sSeo v1.3.2**, а не історичні CRITICAL/HIGH/MEDIUM з аудиту й не нова підтверджена оцінка. Локальні `GH-*` — позначення задач цього backlog. Runtime-відтворення цих трьох issues у поточній роботі не виконувалося.

| Задача / джерело | Severity автора | GitHub-стан | Поточний локальний висновок | Черга |
| --- | --- | --- | --- | --- |
| [GH-12 / #12 — канонізація custom Laravel routes](https://github.com/Seiger/sSeo/issues/12) | Major | OPEN | Захист non-GET/HEAD і configurable skip-prefixes уже є; універсальна межа між CMS URL та custom route ще потребує перевірки | P1 |
| [GH-14 / #14 — raw header() і die замість response lifecycle](https://github.com/Seiger/sSeo/issues/14) | Minor–Moderate | OPEN | Raw заголовки й завершення процесу залишилися; описані lifecycle-наслідки потребують доказів у owning CMS | P2 |
| [GH-15 / #15 — примусове lowercasing aliases і route parameters](https://github.com/Seiger/sSeo/issues/15) | Major | OPEN | Додано винятки для token routes/prefixes, але решта шляхів з uppercase досі знижується до lowercase | P1 |

### GH-12. Відокремити canonicalization CMS-документів від custom routes

**Джерело й scope:** [issue #12](https://github.com/Seiger/sSeo/issues/12), OPEN; автор описує Major для v1.3.2: 301 до router міг руйнувати POST і нав'язувати suffix довільним routes поза `/api/*`. Це продуктовий bug, не нове підтвердження H-045.

**Актуальні докази:** `plugins/sSeoPlugin.php:173` та `plugins/sSeoPlugin.php:182` уже викликають `RedirectGuard::shouldSkip()` до побудови redirect. У `src/Support/RedirectGuard.php:35` є пропуск non-GET/HEAD; список доповнюється `seiger.settings.sSeo.redirect_skip_prefixes` (`plugins/sSeoPlugin.php:180`), а prefix matching працює за повними сегментами (`src/Support/RedirectGuard.php:51`). `preserveUri()` викликається з router collection (`plugins/sSeoPlugin.php:234`) і зберігає визначені prefixes/частину token routes (`src/Support/RedirectGuard.php:81`, `src/Support/RedirectGuard.php:86`). Водночас suffix/lowercase для інших GET/HEAD досі застосовуються до URI (`plugins/sSeoPlugin.php:243`). Не кожний зареєстрований custom route входить у token-виключення.

**Що лишилося встановити:** потрібний контракт для GET/HEAD custom routes, порядок події щодо route registration у підтримуваних CMS, host/method/fallback routes та поведінка protocol/WWW redirects окремо від зміни URI. POST-частину старого повідомлення не вважати досі наявною лише тому, що issue OPEN; наявність guard так само не доводить повне закриття scope.

**Приймання:** non-GET/HEAD не втрачає method/body через canonicalization; довільний custom GET/HEAD route зберігає URI відповідно до погодженої політики; CMS-документи, API, subfolder installations та explicit prefixes мають визначену сумісну поведінку. Механізм виключень має описаний спосіб налаштування.

**План тестів:** unit fixtures для methods, custom route без `{token}`, prefix boundaries, subfolder, fallback і route ordering; fake route collection без dispatch. Окремо майбутня контрольна інтеграційна перевірка життєвого циклу CMS після погодження scope, без production HTTP. Не перевиконувати заради цієї задачі всі сценарії Host з H-045.

### GH-14. Узгодити emission redirects із CMS response lifecycle

**Джерело й scope:** [issue #14](https://github.com/Seiger/sSeo/issues/14), OPEN; авторська severity Minor–Moderate для v1.3.2. Перехід від raw PHP до штатного response-механізму потребує перевірки контракту CMS-події.

**Актуальні докази:** canonicalization досі викликає raw HTTP status, `Location` і `die` (`plugins/sSeoPlugin.php:272`). Подія зареєстрована в `plugins/sSeoPlugin.php:164`. Це підтверджує механізм, але не автоматично всі описані автором наслідки для session/events/protocol. `die` може виконувати shutdown handlers; втрату session-даних потрібно довести окремо. Простий виклик `RedirectResponse::send()` сам по собі не доводить проходження повного kernel/session lifecycle.

**Напрям:** простежити owning реалізації `sendRedirect`, event dispatch, session/shutdown і response termination для підтримуваних Evolution CMS; вибрати один механізм emission без подвійного відправлення. Уточнити потребу спостереження/скасування redirect.

**Приймання:** один передбачуваний status і Location, документований lifecycle та поведінка session; немає продовження рендерингу чи дубльованого response після redirect. Бізнес-правила побудови URL не змінюються разом із механікою emission.

**План тестів:** unit spy для redirect decision/emitter; окремо контрольна CMS-перевірка session markers, подій і termination після надання host harness. Перетин із H-045-A — спільний canonicalization sink; із M-028-A — схожа raw emission на 404 (`plugins/sSeoPlugin.php:297`), але там інші джерело target і permission-передумови. Валідацію origin не зараховувати як виправлення lifecycle або навпаки.

### GH-15. Зберігати регістр aliases і case-sensitive route data

**Джерело й scope:** [issue #15](https://github.com/Seiger/sSeo/issues/15), OPEN; авторська severity Major для v1.3.2. Окремі сценарії — mixed-case CMS alias і довільний case-sensitive route parameter.

**Актуальні докази:** перед lowercase тепер є `preserveUri()` (`plugins/sSeoPlugin.php:234`); він зберігає `payment-callback`, configured preserve-prefixes, а також matched non-fallback routes з параметром `{token}`/`{token?}` (`src/Support/RedirectGuard.php:81`, `src/Support/RedirectGuard.php:86`, `src/Support/RedirectGuard.php:100`). Це частковий захист. Поза ним `[A-Z]` у path викликає `Str::lower()` (`plugins/sSeoPlugin.php:246`) без окремого opt-in чи перевірки, що lowercase URL належить тому самому документу. Змінна `{sku}` або `{code}` не стає `{token}` автоматично.

**Передумови/невідоме:** справжні mixed-case aliases, case-sensitive значення параметрів, matching route, collation/alias lookup host CMS та обрана SEO-політика. Новий guard не є доказом закриття mixed-case alias-варіанта. Runtime-відтворення в цій роботі не проводилося.

**Приймання:** канонізація не змінює case-sensitive route data й не переводить валідний CMS alias на інший ресурс/404. Погоджено поведінку для lowercase typo, вже canonical mixed-case aliases, explicit preserve-prefixes і query; наявні token-виключення збережені.

**План тестів:** unit route fixtures для `{token}`, `{sku}`, `{code}`, encoded символів, preserve prefixes і пріоритету specific/fallback routes; resolver fixtures для mixed-case aliases і case-distinct сусідів. Фактичну collation/alias-resolution перевіряти пізніше в ізольованому host harness. Спільну межу володіння URI реалізовувати разом із GH-12; Host/origin залишити в H-045, видалення `www.` — у M-027-D. У поточному commit `www.` уже видаляється через `substr($domen, 4)` (`plugins/sSeoPlugin.php:214`), тому старе твердження про `ltrim` не переносити на цей зріз.

### Черга після доповнення

1. Зберегти регресійні тести для зміни серіалізатора C-014, код якої вже в commit `65e8eb5`; permission/FS-решту C-014 залишити відкритою.
2. G-01, H-046, H-047 та M-027-B/C з початкового backlog зберігають свій пріоритет; перед реалізацією перечитувати їхні поточні owning sources.
3. GH-12 і GH-15 планувати спільно як роботу над межами canonicalization та збереженням URI, з окремими критеріями приймання кожного issue.
4. GH-14 планувати як зміну response lifecycle після перевірки CMS-контракту; не змішувати її з origin validation чи політикою зовнішніх redirects.

Зміна коду вже має commit `65e8eb5` — `fix(settings): escape dollar signs in generated PHP config`. Назва для окремого збереження тестів: `add(tests): cover literal PHP settings serialization`. Доповнення backlog є окремим документальним наміром: `upd(audit): add open GitHub issues and C-014 test results`. Коміти створює користувач; агент не виконував commit, staging чи push. Тестовий файл і цей backlog залишаються незакоміченими.

### H-046: allowlist сортування та PHP 8.4–8.6

**Історія:** H-046, HIGH/CONFIRMED для зрізу 04.11.2026. **Зріз реалізації:** гілка `main`, база `bec3fdeb7a4cd8ad311404e9d8ff04d41610125c`, плюс незакомічені зміни цієї задачі. C-014 і його тести на цьому етапі вже є в історії Git. Попередні записи про незакомічені файли описують стан на час відповідної перевірки.

**Реалізовано:** model scope `src/Models/sRedirect.php:36` перед усіма DB-гілками приймає лише `old_url`, `new_url`, `type`, `site_key` (`src/Models/sRedirect.php:17`). Невідоме або нестрокове `b` дає `old_url`; регістр/пробіли/SQL expressions не розширюють allowlist. Для `d` лише рядок `desc` без урахування регістру дає `DESC`, решта — `ASC`, включно з нестроковими значеннями. Валідація діє і для callers поза HTTP-controller. Наявні natural-order SQL expressions для дозволених полів залишилися без змін; fallback-driver теж отримує тільки дозволений ідентифікатор.

**Ізоляція тестів:** `tests/Unit/RedirectSortingTest.php` використовує справжні Illuminate query builders і connection із callback, який кидає exception при спробі відкрити PDO. Перевіряються SQL/bindings, а не виконання SQL. Після кожного виклику scope відновлюється попередній DB facade. Залежності Illuminate **12.67.0** підключено з наявного vendor без CMS bootstrap, установлення пакетів чи зміни host-залежностей. Unit bootstrap тепер підтримує `PACKAGE_AUTOLOAD` та надає пріоритет вихідному коду цього checkout перед можливим установленим sSeo. Контейнери PHP 8.5/8.6 запускалися без мережі, з read-only mounts і тимчасовим `/tmp`.

**Результати PHPUnit 11.5.58:**

| Перевірений CLI | H-046 окремо | Повна unit-suite після зміни bootstrap |
| --- | --- | --- |
| PHP 8.4.20, WSL | 210 tests, 924 assertions — OK | 263 tests, 1044 assertions — OK |
| PHP 8.5.13, ізольований контейнер | 210 tests, 924 assertions — OK | 263 tests, 1044 assertions — OK |
| PHP 8.6.0, ізольований контейнер | 210 tests, 924 assertions — OK | 263 tests, 1044 assertions — OK |

Запуски виконано з `--do-not-cache-result --fail-on-warning --fail-on-deprecation --fail-on-notice`. Окрема вибірка охоплює `pgsql`, `mysql`, `mariadb`, `sqlite` і fallback `sqlsrv`; усі чотири дозволені поля; напрями; невідомі/qualified/quoted поля, expressions, SQL-подібний текст, null-byte і нестрокові параметри. Відхилений ввід порівнюється з SQL для безпечного default. Перевірка старого `sRedirect` із базового commit в окремому тимчасовому bootstrap дала **80 failures і 35 errors**, exit code **2**, на тих самих 210 cases; поточний checkout для цього не підмінявся. Так підтверджено, що тести виявляють відсутність allowlist і колишні помилки типів, без виконання запитів.

Приклад ізольованого запуску за наявності vendor залежностей: задати `PACKAGE_AUTOLOAD=/path/to/vendor/autoload.php` та виконати `phpunit --configuration phpunit.xml.dist --do-not-cache-result --fail-on-warning --fail-on-deprecation --fail-on-notice tests/Unit/RedirectSortingTest.php`. За звичайного локального `vendor` змінна необов'язкова. У `.github/workflows/runtime-regressions.yml` матрицю розширено до **8.4, 8.5, 8.6**; GitHub Actions агент не запускав.

**Межі:** закрито кодовий шлях довільного поля сортування до SQL у перевіреному scope та збережено обмеження напрямів. Це не нове підтвердження експлуатації історичної SQLi. Фактичні manager permissions/CSRF з G-01 залишаються окремою задачею; цей запуск не перевіряє виконання natural-order функцій на реальних СУБД чи всю інсталяцію CMS. Наявна Composer-вимога `php: ^8.4` уже охоплює три запитані гілки PHP й не змінювалася.

Пропонована назва коміта: `fix(redirects): allowlist sorting fields across database drivers`. Агент не виконував commit, staging або push; паралельні зміни README не редагувалися в межах H-046.

### H-047-A/B: escaping текстових редакторів manager

**Історичний зв'язок:** H-047, HIGH/CONFIRMED на рівні родини; статус окремих додаткових варіантів не переноситься автоматично з основного robots-сценарію. **Зріз реалізації:** `main`, база `251cd798a44591befa8835611cf2a973f6c23df6`, плюс незакомічена зміна textarea і її тести. На цьому етапі H-046 уже є в історії Git.

**Реалізовано:** сирий вивід у 11 textarea замінено escaped Blade-виводом: robots (`views/robotsTab.blade.php:32`), llms (`views/llmsTab.blade.php:36`) і дев'ять document/prodcat/product meta-полів (`views/templatesTab.blade.php:37` та інші textarea цього файла). Кодування застосовується при відображенні; writer, файлові шляхи, БД і синтаксис збережених SEO-шаблонів не змінювалися. Robots sample fallback проходить те саме escaping.

Перед текстом додається один службовий LF: HTML5 поглинає перший LF безпосередньо після відкриття textarea. Це зберігає початковий перенос рядка самого вмісту. Порожнє значення залишається порожнім. CRLF/CR у DOM нормалізуються до LF за правилами HTML; цей набір не заявляє побайтового збереження EOL через browser-submit.

**Тести:** новий `tests/Unit/ManagerTextareaEscapingTest.php` містить **231 case**. Він витягає фактичні textarea-фрагменти з production Blade-файлів, компілює їх справжнім Blade та перевіряє HTML5 DOM через `Dom\HTMLDocument`. Перевіряються один textarea, відсутність інертного marker-елемента поза ним, name і текстове значення. Набір охоплює root/site field names, sample fallback, відсутні/порожні файли, всі дев'ять SEO-полів у `base`/`uk`, closing tags із різним регістром, буквальні entities, лапки, Unicode, початковий LF, CRLF та placeholder/snippet/PHP-подібний текст. Відображення не змінює fixture-файл чи settings.

`tests/Fixtures/ManagerTextarea.php` ізолює `evo()` та `EVO_BASE_PATH` у власному test namespace; реальна CMS не ініціалізується. Файли створюються тільки в тимчасовому каталозі; прибираються лише його відомі fixture-файли. Повний manager layout, CodeMirror у браузері та ACL користувачів цими unit-тестами не перевіряються.

**Результат PHPUnit 11.5.58:** повна suite пройшла на PHP **8.4.20**, **8.5.13** і **8.6.0** — на кожній версії **494 tests, 2434 assertions**, з `--fail-on-warning --fail-on-deprecation --fail-on-notice` та вимкненим result cache. Використано ту саму read-only залежність Illuminate 12.67.0, що й для H-046; PHP 8.5/8.6 — контейнери без мережі, з read-only source mounts.

**Перевірка регресії:** три Blade-файли базового commit скопійовано в окремий тимчасовий каталог; test-only `SSEO_TEXTAREA_VIEWS` перемкнув джерело фрагментів на цей snapshot. Без підміни файлів checkout старі шаблони дали **231 tests, 1160 assertions, 92 failures**, exit code **1**. Відтворено порушення DOM containment, зміну буквальних entities і втрату початкового LF на інертних fixtures; JavaScript payload не виконувався.

**Що залишається:** H-047-C — JS/session/AJAX повідомлення й stored `old_url` у handler; H-047-D/G-01 — права на robots/llms і site/resource ACL. Поточна зміна прибирає досліджені raw textarea sinks, але не закриває всю H-047 і не доводить self-XSS або cross-manager exploitation на production. Передумови спільного файлу/налаштувань та доступу іншого менеджера залишаються окремими від escaping.

Пропонована назва коміта: `fix(manager): escape SEO editor textarea contents`. Commit, staging і push агент не виконував.
