# SkeekS CMS

This is the shared `skeeks/cms` package: a reusable Yii2 content-management core consumed by many SkeekS projects. Changes here affect every consuming project, so keep package-level behavior conservative, reusable and backward-aware.

## Package role

- The package provides CMS models, controllers, migrations, widgets, components and configuration under `src/`.
- Site structure and pages are represented by CMS tree models; publications, news, products and similar records are content elements.
- Content types and their dynamic properties allow projects to add fields through administration without creating a dedicated model for every content kind.
- User access is governed by the existing CMS/RBAC mechanisms.
- The package is a Yii2 extension configured through `src/config/common.php`, `src/config/web.php` and `src/config/console.php`.

Official links:

- Website: `https://cms.skeeks.com`
- Source: `https://github.com/skeeks-cms/cms`
- Issues: `https://github.com/skeeks-cms/cms/issues`

## Architecture and engineering rules

- Keep browser and administration behavior in backend/admin controllers.
- Keep protocol and API integrations separate from backend UI controllers.
- Put shared business behavior and write operations in services or models.
- Keep transport controllers narrow: parse requests, authenticate, authorize and format responses.
- Do not duplicate model validation or bypass Yii validation, permissions, ownership checks or transactions.
- Prefer existing package and project conventions over generic Yii assumptions.
- Avoid unrelated refactors in this shared package.
- Inspect current implementations and usages before changing public model or component contracts.

## Important CMS domains

Use `ast-index` to discover the current definitions and contracts instead of relying on memory. Common starting points are:

- `CmsTree` for site sections and pages;
- `CmsContent` for configured content containers;
- `CmsContentType` for section/content type metadata;
- `CmsContentElement` for publications and other content records;
- storage-file models and services for uploaded files;
- task models and services for CRM task behavior.

The exact namespace, active implementation and extension points must be verified before editing.

## MCP and OAuth ownership

MCP and OAuth are deliberately outside this package:

- `skeeks/cms-mcp` owns the MCP endpoint, tool contracts, providers and MCP-specific application services.
- `skeeks/cms-oauth2-server` owns OAuth controllers, models, migrations, resources and scopes.
- Do not add MCP or OAuth transport code back to `skeeks/cms`.
- Read the target package's `AGENTS.md` completely before changing MCP or OAuth behavior.

For MCP, tools must remain thin and delegate validation, model access, transactions and business rules to services. There are no delete tools: create drafts first and publish explicitly.

For a site with `skeeks/cms-mcp` installed, the canonical endpoint is `https://<site-domain>/cms/mcp`. In Codex, both `url` and `oauth_resource` must contain that exact site-specific URL. Never configure the obsolete `/cms/mcp-task/create` route. Use the actual target site's public domain rather than assuming `skeeks.com`.

The same authorized tools are available to non-MCP AI clients at
`https://<site-domain>/cms/rest-api`. The catalog has three identifiers:
`api_version`, `server_version` and the OAuth/RBAC-specific `tools_revision`.
Persist the `/tools` response outside the chat and revalidate its private ETag;
reuse cached schemas after `304 Not Modified`. Do not download and reinterpret
the complete catalog for every user request. Use `/tools/index`,
`/tools/{tool_name}` or the `prefix`, `names` and `q` catalog filters when only
a small part of an uncached inventory is needed. Never share catalog caches
between OAuth credential stores.
The Windows REST helper is owned by `skeeks/cms-mcp` at
`scripts/skeeks-rest.ps1`; this core package only documents how agents locate
and invoke the installed helper.
Common reads should use the package's `scripts/skeeks-api.ps1` direct-first
client. Known operations execute immediately; catalog or schema discovery is a
fallback after an unknown-tool or validation error, not a mandatory preflight.

When the user asks to create a SkeekS CMS task through MCP, use `create_cms_task`. Default `executor_id` is `1` unless the user specifies another executor.

## AI-assisted content direction

CMS-facing services may support AI clients that:

- inspect site, theme, content-type and field metadata;
- create or edit sections and pages;
- create or edit publications;
- upload or select files and insert their URLs into content;
- validate drafts and publish explicitly;
- return a public URL for verification.

Preserve existing content structure unless the user requests a rewrite. Resolve explicit entities for updates, validate dynamic fields for the selected content type, and ask the user when a required type or required field cannot be inferred safely.

## Code search

For PHP symbols, classes, usages, inheritance and dependencies in shared vendor code, run `ast-index` first from:

```text
C:\SkeekS\dev\php\vendor
```

Useful commands:

```powershell
ast-index search "Query"
ast-index class "ClassName"
ast-index symbol "SymbolName"
ast-index usages "SymbolName"
ast-index implementations "InterfaceName"
ast-index callers "methodName"
ast-index outline "path\to\file.php"
```

Use `rg` only for raw strings, config, markup, regular expressions, application-project searches, or when `ast-index` returns no useful result.

Only update the shared vendor index when the user explicitly asks `обнови вендоры`, `обнови индекс` or `обнови индекс вендоров`. Do not try `ast-index update` first. Run the known-good command immediately with elevated permissions:

```powershell
cd C:\SkeekS\dev\php\vendor
$env:PATH='C:\Users\User\.cache\codex-runtimes\codex-primary-runtime\dependencies\node\bin;' + $env:PATH
& 'C:\Users\User\.cache\codex-runtimes\codex-primary-runtime\dependencies\bin\fallback\pnpm.cmd' dlx @ast-index/cli update
```

## Lead visibility and recipients

Unassigned leads without company evidence are administrator triage. Ordinary
employees see a lead through an available company: an explicit company link,
a linked client/submitter/partner in CmsCompany2user, or an exact normalized
phone/email shared with that company or its contact. Names and short phone
fragments do not grant access. Explicit executors and their superiors retain
the assigned-work scope. Never automatically link CRM records while reading.
New-lead recipients are active site workers with cms/admin-lead permission
whose explicit-identity CmsLeadQuery::forManager() contains the lead. Source
ingestion selects recipients after saving contacts; repeated contact sync
checks existing new-lead notifications before emitting another one.
Test: tests/cms-lead-company-access.php with Composer autoload, isolated SQLite.

## Duplicates, «Неразобранное» and assignment (П2а)

Status `new` is «Неразобранное» for employees (`CmsLead::staffStatuses()`,
`staffStatusName`); partners keep `statuses()`. The one duplicate check is
`crm\CrmMatcher` (component `crmMatcher`), employee CRM rights are
`crm\CrmAccess` (component `crmAccess`), sorting and the client of a deal are
`crm\LeadTriage`, access requests `crm\CrmAccessRequests`
(`cms_crm_access_request`), "Это другая компания" `cms_crm_duplicate_mark`
(migration m261028_100000). Actions: `controllers\traits\LeadTriageActions`
(create window with "Кто это", triage, identity, assign, match, requests).
Sorted deals: `triage_result` (merged, support, spam), `merged_into_id`; out
of the report and the kanban "Отказ". Contract and order of the create
window: skill `references/crm-duplicates-and-triage.md`.
Links employee ↔ company/client carry `access_level` (full, sales; migration
m261028_110000); «Передать клиента» is `crm\CrmClientTransfer` behind
`controllers\traits\ClientTransferActions` in the company and user cards.
Every CRM change in the core must keep a simple site (no cms-communication, no
CRM data) working as before — the "base site" rule of the skill reference.
Test: tests/crm-lead-triage-stand.php (CRM_TRIAGE_STAND_TEST=local, stand DB,
rolled back).
The origin of a new request named by a package (`CmsLeadService::EVENT_LEAD_ORIGIN`
/ `EVENT_LEAD_ORIGIN_SAVED`, `crm\LeadOriginEvent`: its client or an open deal;
`InboundQueue::route()` gives it to that client's main responsible) — skill
`references/lead-ingestion.md`, «Origin of a request». Test:
tests/lead-origin-stand.php (LEAD_ORIGIN_TEST=local, stand DB, rolled back).
«Откуда узнали» (05.11.2026): the site list `CmsLeadReferral`
(`cms/admin-cms-lead-referral`, migration m261105_100000 with the starting
list), the deal field `cms_lead_referral_id` + `referral_note`, the channel
`CmsLead::SOURCE_VISIT`; `crm\LeadReferrals` fills an empty field in
`CmsLead::beforeSave()` and from an incoming call (`fillByCall()` in
`CmsTelephonyCallLinkService`), `EVENT_DETECT` for packages; the one-click
`widgets\admin\LeadReferralInputWidget`; the report table and the setting
`crmSettings->referralRequiredManual`. Contract: skill
`references/crm-lead-referrals.md`. Tests: tests/lead-referrals-stand.php
(LEAD_REFERRALS_TEST=local), tests/lead-referral-migration-db.php
(LEAD_REFERRAL_MIGRATION_TEST=local, separate database).
П2г: a deal made by an employee always has a client (`LeadTriage::requireClient()`
in `createLead()` and the create window, except a record source); phones,
emails, addresses, requisites and links of a deal are read-only request data
(`AdminCmsLead{Phone,Email,Address,Link,Contractor}Controller`: create/update
answer 403), moved to the client by «Указать клиента» (`defaultContacts()`,
`copyRequestDataToCompany()`). Contract: skill
`references/crm-duplicates-and-triage.md`, «A deal by an employee always has a client».

## Verification

`WidgetRenderable` logs rendering exceptions and PHP errors server-side and
returns a neutral message in normal mode. With YII_DEBUG, render the original
failure's getTraceAsString() inline. Never expose exception text/traces in public widget HTML
or cache a failed render. `tests/widget-render-error.php` checks privacy,
logging, recovery and successful-render caching.

Before finishing a change:

1. Check the package Git status and preserve unrelated work.
2. Run `php -l` for changed PHP files.
3. Run the narrowest relevant automated tests or smoke checks available.
4. Verify package boundaries and configuration wiring.
5. Stage only intended files; never stage `.idea/`.

Keep durable agent knowledge in this root `AGENTS.md`. Do not add auxiliary Markdown documentation directories unless the user explicitly changes this convention.

## Native scheduled maintenance

The existing cms/cache/flush-all and ajaxfileupload/cleanup route keys now
resolve to cms.flush-cache and cms.cleanup-temporary-files native job types.
Keep their schedule identities, intervals, activation and execution dates.
Manual execution uses the existing CMS admin permission.

CacheFlusher is shared with the CLI. It discovers configured CacheInterface
components using the Yii console cache rules, skips APC under CLI and raises
an error when flush returns false. Native runs report skipped caches as warnings.
It flushes cache components only; runtime directories and published assets are
not part of this operation.

The upload handler delegates to yii2-ajax-file-upload's TemporaryFileCleanup
service (release 2.0.2 or newer), which the upload CLI also uses. No console
subprocess is involved. CMS owns job registration; the upload library owns file
expiry behavior and has no cms-job dependency.

Keep cms-job optional at the CMS core dependency boundary to avoid a cycle.
Queued maintenance requires cms-job and its migrations/workers at installation
level. Both jobs fail closed without that runtime. Deploy new services/classes
before configuration and restart maintenance consumers. This change adds no
schema migration.

tests/native-cache-smoke.php uses only in-memory caches; the upload package's
tests/temporary-cleanup-smoke.php uses its own disposable filesystem directory.

## Category synchronization protection

Tree/CmsTree owns `is_sx_info_update` (boolean, default 1), exposed in the existing
admin-tree form for records linked by sx_id. Migration m260917_210000 protects
pre-existing GPD categories (`sx_id > 0`) by setting it to 0 once, across all sites.
Do not repeat this backfill at runtime or reset a user's later choice. Import
writers in cms-shop must honor the flag before preparing media or modifying data.
The migration intentionally refuses automatic rollback to avoid removing protection.
`tests/tree-gpd-sync-migration.php` verifies old/new and prefixed-table behavior.
## Protection of login codes

`auth\AuthCodeGuard` (`authCodeGuard`, bootstrapped in `config/web.php`) is the
only way to send a login code by SMS, call or email. Contract: skill
`references/login-code-protection.md`. Settings and the summary by day:
`AdminAuthProtectionController` («Настройки → Защита входа»). Test:
tests/auth-code-guard-stand.php (AUTH_CODE_GUARD_TEST=local, stand application
and database after the migration, no real sending).

## Upload limits of sections and elements

The `Cms` component settings «Загрузка фото и файлов» (MB and pieces:
`tree_*` and `element_*` image/file max size and count) feed the
FileValidator rules of `Tree` and `CmsContentElement` (products inherit them)
through `fileUploadLimits()` → `Cms::getUploadLimits($scope, $overrides)`.
Defaults equal the former hardcoded values; empty or non-positive stored
values fall back to them. A future CmsTreeType/CmsContent level passes its
values as `$overrides` inside `fileUploadLimits()`. Uploads are chunked, so
the model rule at save (on the assembled temporary file) is the only size
check: no PHP/nginx warnings, no client-side check. `PropertyTypeStorageFile`
keeps `maxSize`/`minSize` in bytes; its form edits virtual `maxSizeMb`/
`minSizeKb`. Contract: skill `references/resumable-file-uploads.md`, «Size and
count limits of a field». Test: tests/upload-limits-stand.php
(UPLOAD_LIMITS_TEST=local, stand application, no database writes).

## Trusted HTML before output (`Skeeks::trustedHtml()`)

One place prepares the HTML written by those who may edit the site: the text of a section or a record on its own page, the own
header and footer. Templates print `\Yii::$app->skeeks->trustedHtml($model->description_full)`. Packages add a filter by a code
to `components.skeeks.trustedHtmlFilters` (`callable(string $html): string`; `skeeks/cms-site-blocks` runs `<sx-block>` there).
Without filters the text is returned byte for byte; a filter that throws is logged and skipped.

Never pass a finished page, a list of records or anything a visitor could type: packages run live blocks in this HTML. The older
markup `[sx]w=…[/sx]` (`TextWidgetMarkup`) is a different thing: it is searched in every rendered view and so allows only a short
list of widgets.

Test: `php tests/trusted-html.php`.

## Titles and descriptions of pages (`Skeeks::metaText()`)

`metaText($text, $stripTags)` prepares `meta_title` and `meta_description`: a live block (`<sx-block …>fallback</sx-block>`) becomes a plain text,
to be escaped by whoever prints it. Without a block the text comes back byte for byte and no package is asked. Packages add
`components.skeeks.metaTextFilters` (`callable(string $text, bool $stripTags): string`). Without one, when it throws or leaves the tag, the visitor gets
the fallback text (`Skeeks::withoutBlocks()`).

`TreeController` and `ContentElementController` call it for `<title>`, the description, Open Graph and the link card; the controllers of products and projects
that extend them get it as well. Everything else (saved filters, brands, collections, own controllers) is covered by the last net in
`web\View::beginPage()`: it puts the fallback texts in place of blocks in `$view->title` and in the meta tags already registered. Blocks are not run there.
A theme that prints `$model->meta_title` itself, past the view, must call `metaText()`.

Test: `php tests/meta-text.php`.

## Contacts of a site hidden from visitors (`is_active`)

A phone, an email, an address and a social link of a site have `is_active` (`traits\HasSiteVisibilityTrait`). The relations of `CmsSite` (`cmsSitePhones`, `cmsSitePhone`,
`cmsSiteEmails`, `cmsSiteAddresses`, `cmsSiteSocials` and the single ones) give only the shown records, so themes and projects ask nothing. Whoever needs all of them —
the administration, the API, a clean-up — queries the model itself. Before the migration the column is absent and everything is shown.

An address may have no point: `latitude` and `longitude` are both set or both NULL. Code that draws a map takes only the addresses with a point.

Test: `tests/site-contacts-visibility-migration-db.php` (`SITE_CONTACTS_MIGRATION_TEST=local`), `cms-mcp/tests/site-contacts.php`.

## Views of a section's page brought by packages (`Skeeks::$treeViews`)

`components.skeeks.treeViews['<code>'] = ['name', 'description', 'viewFile' => '@vendor/…', 'isOffered' => bool|callable]`. `Theme::getTreeViews()`
adds the offered ones to those of any theme, `TreeController` renders the file when neither the theme nor the project has a view of this name.

An own view of a section (`view_file`) whose file is no more — the package or the theme was taken away — is replaced by the view of the
section's type and written to the log; before 6.4.9.110 the page answered 500. An error inside of a view stays an error, and without a view of
the type everything is as before. The page of a saved filter never uses a view of a package.

## Own pages of records brought by packages (`Skeeks::$elementPages`)

`components.skeeks.elementPages['<package>'] = callable(CmsContentElement $model): ?string` — the finished HTML between the header and the footer of the site
instead of the view of the theme, `null` — not mine. The first answer wins, an exception is logged and skipped, `null` instead of a callable switches one off.

`ContentElementController::actionView()` asks last of all: the record, the access, the address (301), the section, the breadcrumbs, the counter and the
metadata are already done, so a package does not repeat them and must not weaken them. `cms-shop` replaces this controller but not `actionView()`, the point works
there too. A project with its own `actionView()` has no such pages unless it calls `Skeeks::elementPage($model)` itself.

The HTML is printed by the view `content-element/package-page` and not by `renderContent()`: the old markup `[sx]w=form[/sx]` is run after a view is rendered, and
the scripts of its form have to get into the layout. Without packages nothing is added: no query, no byte.

`components.skeeks.contentPageNotes['<package>'] = callable(CmsContent $content): ?string` — one line of plain text next to the field of the template in the card of
a content in the administration: whose template shows the pages of its records now. It is encoded by the form; without packages the form is the same.

Test: `php tests/element-page.php`.

## The header and the footer of the site brought by packages (`Skeeks::$siteAreas`)

`components.skeeks.siteAreas['<package>'] = callable(string $area): ?string`, `$area` is `header` or `footer` — the finished HTML instead of those of the theme, `null` — not mine.
The first answer wins, an exception and a blank answer are skipped, `null` instead of a callable switches one off. Without packages there is no query and no byte more.

The theme asks in the first line of its `views/header.php` and `views/footer.php` (`cms-theme-unify-v2` 2.2.2.12 and newer), before its own settings, `custom` included:

```php
$area = method_exists(\Yii::$app->skeeks, 'siteArea') ? \Yii::$app->skeeks->siteArea('header') : null;
if ($area !== null) { echo $area; return; }
```

A project with its own `header.php` decides itself: nothing changes there until the file asks the same way. The point is called after the content of the page is ready
(a layout prints the header later), and a package answers the same HTML to a repeated call. The counters, `title`, the callback window and the toolbar of the
administrator do not belong to the header and must not be printed by it.

`components.skeeks.siteAreaNotes['<package>'] = callable(string $area): ?string` — one line of plain text next to the choice of the header and the footer in the
settings of the theme: whose they are now. The theme asks `siteAreaNotes($area)` and encodes the text itself.

Test: `php tests/site-area.php`.

## What else a package adds to sections

- `components.skeeks.treeActions['<id>'] = ['class' => …]` — a tab of the card of a section (`AdminTreeController`), a `BackendModelAction`. Actions of the
  controller itself are not replaced. The model it gets is `Tree`, not `CmsTree`. A tab without a permission of its own sets `generateAccess = false`
  and an `accessCallback`.
- `components.skeeks.treeSearch['<name>'] = callable(string $idColumn, string $text, array $condition): array` — the search by text in the list of
  sections of the administration. The first one gets the condition on `description_full`, each next one what the previous returned.
- `Tree::EVENT_COPY` (`models\events\TreeCopyEvent`, `$event->copy`) — `Tree::copy()` has copied the section and its properties, the transaction is still open: an
  exception undoes the copy. Raised for every copied child as well.

## History of site texts (`siteRevisions`)

`revision\Revisions` keeps every value of `description_short` / `description_full` of `cms_tree` and `cms_content_element` and of
the settings `header_custom_html`, `footer_custom_html`, `css_code` of `cms_theme` in `cms_site_revision` (model
`CmsSiteRevision`). Written by `HasRevisionsTrait` in `beforeSave` / `afterSave` of `Tree`, `CmsContentElement`, `CmsTheme`: an
override and not a behavior, so lists of records shown on the site pay nothing. The contract for consumers is the skill's
`references/site-revisions.md`. Settings are properties of the component:

| Property | Default | |
|---|---|---|
| `enabled` | true | |
| `limit` | 50 | revisions of one text, the latest ones |
| `maxBytes` | 3 MB | packed bytes of the history of one text; the latest two always stay |
| `maxTextBytes` | 2 MB | the longest text `replace()` / `restore()` write |
| `treeFields` | the two texts | what is kept of a section; a package may add an attribute (`view_file`). An added one is changed as a whole, `replace()` refuses it, empty is stored as NULL |
| `elementFields` | the two texts | the same of a record |
| `themeFields` | the three above | settings of a theme that are texts |
| `guards` | `[]` | callables of packages by a code, `(ActiveRecord $model, string $field, ?string $value, string $kind)`, `$kind` tells a change from a return: asked under the locks before `replace()`, `set()` and `restore()` write, refuse with an exception. Ordinary saves are not asked |
| `productsFromConsole` | false | changes of products by console programs (imports) are not kept |
| `orphanDays` | 30 | the history of a deleted record |
| `keepers` | `[]` | callables of packages by a code: of the revisions the limits are about to remove, which must stay |

A revision is written right after the UPDATE, before the handlers of the save, from the values of the database: a handler may fail
or save the record once more (`Tree::processNormalize()` does when the address changes), and `config` of a theme is still serialized
in the record then. Do not move it after `parent::afterSave()`.

The replaced value always stands right before the new one and is not removed by the same change. It is compared with the latest
revision only, never searched for in the whole history: the same text may have been there long ago. To tell this from a
simultaneous save, `updateInternal()` of the trait holds a named lock of the database (`GET_LOCK`, 3 seconds, then goes on without
it) while these texts are saved; `replace()` and `restore()` take it before the row.

`set($record, $field, $value, $state)` puts a whole text in place of the one that was read; `later($record, $field, $revision)` tells
what others have changed after a revision. `together($records, $change)` makes several changes in one transaction: it takes the locks of
all the records in one order, then their rows, and gives the locks back after the commit; `replace()`, `set()` and `restore()` inside
take part in it: a lock taken again is only counted, the outermost release gives it back. Unlike an ordinary save it never goes on
without a lock (`busy`), refuses a server that keeps one named lock for a connection (`not_supported`), and tells a deadlock as
`busy`: nothing is changed, repeat. Called inside of another transaction it refuses. Without it a change inside of a transaction gives its lock back
before the commit.

Limits are applied on every write; the job `cms.revision-cleanup` (daily agent `cms/revision/cleanup`) removes the history of
deleted records and applies a limit that was made smaller. There is no screen in the administration yet and no removal in the API.

`cms_theme.config` is `TEXT`: CSS, header, footer and all other settings of a theme together hold 64 KB. `Revisions` refuses a
change that would not fit; an ordinary save on a database without the strict mode still cuts it silently.

Tests: `php tests/text-patch.php`; `SITE_REVISIONS_TEST=local php tests/site-revisions-stand.php` (rolled back);
`SITE_REVISIONS_RACE_TEST=disposable php tests/site-revisions-race.php` (several processes, commits);
`SITE_REVISION_MIGRATION_TEST=local php tests/site-revision-migration-db.php` (its own database).
`tests/support/web-app.php` boots the web application for a test.

## List value ownership
PropertyTypeList adds an ownership validator through the property's getEnums relation. It validates single and multiple selections before RelatedPropertiesModel saves/replaces rows; empty optional selections remain allowed. This is validation, not a database constraint: save(false) and SQL can bypass it. tests/property-list-ownership.php covers cross-property, missing, empty and duplicate selections.

## Property handler settings on save
Serialize turns component_settings into a string before RelatedPropertyModel::_processBeforeSave; getHandler() therefore loads settings through getComponentSettingsArray() (unserializes a string, empty/broken → []), so is_multiple and property_type survive a save that never read the handler. A handler cached earlier is still reused as is. tests/related-property-handler-settings-stand.php (RELATED_PROPERTY_STAND_TEST=local, rolled back) covers create, rename, switch and the cached path. Contract: skill references/content-properties.md.

## Main domain query cache

CmsSite::getCmsSiteMainDomain keeps its ActiveQuery relation contract. For a
concrete site ID it caches SQL for 28800 seconds using the CmsSiteDomain table
tag (HasTableCache) and the site's getCacheTag() (AdminCacheController button).
The global table tag covers a domain moving between sites. Eager loading from
an unpopulated site model remains uncached. Opt in only when the DB queryCache
resolves to the application's cache used by HasTableCache; callers can use
noCache() explicitly. Direct SQL/updateAll writers must invalidate the tags,
as they bypass model events. Loaded AR relations still follow Yii's normal
object lifetime and need refresh/reload to observe later changes.
Test: tests/site-main-domain-cache.php with Composer autoload; isolated SQLite
checks cache hits, empty results, site isolation, manual invalidation, actual
model save/delete/main-domain changes, moves and a separate queryCache.

## Scoped site and address reads

CmsSite::getById caches its SQL for eight hours with the site table tag and
record/site cache tag. Its existing public static sites array remains a
per-process snapshot; resetting a persistent cache does not refresh already
loaded objects in that array. CmsSite::getCmsSiteAddress caches only the first
address query with the address table tag and owning site tag, retaining its
priority order and limit. Other address queries are unchanged. Both opt-ins
require queryCache to resolve to the cache used by HasTableCache.
UrlRuleTree URL creation reuses an already loaded matching cms.currentTree only
in web applications. Parsing URLs must not add models to the static map: that
would retain trees and relations across long-running console work. Console
lookup follows its previous path. The web test also checks 1000 replacements
of currentTree without growing the static map.
Tests: site-settings-cache.php and tree-route-reuse.php (Composer autoload).

## Image preview response

ImagePreviewController returns the saved preview through Yii sendFile with
inline disposition. Do not reopen it with Imagine show(): that encodes it a
second time and can lose the effective quality on the first response.
Thumbnail keeps the existing quality contract: explicit q is in the URL;
otherwise quality comes from seo.img_preview_quality during generation.
Existing static previews are not regenerated by a settings change.
The isolated tests/webp-quality.php accepts Composer vendor directory,
controller source path and a JPEG fixture path. It checks real WebP quality,
site-default equivalence, first-response byte identity and JPEG/PNG output,
using temporary files without bootstrapping the site or connecting to its DB.

The first requests for one preview come together. The picture is made under a
temporary name in the same folder and put in its place by `rename()`, so a
reader never gets a half of it, and a full disk leaves no damaged file behind.
Making the folders and the link tolerates a neighbour that did it first; any
other error stays an error. `tests/image-preview-race.php` covers it.

## Lead tasks

CmsTask.cms_lead_id (migration m261012_230000, FK SET NULL) links a task to a
lead independently of the exclusive company/client/project relation. The lead
card shows open tasks above the comment form and a "Задачи" related tab; its
"Поставить задачу" button opens task create with CmsTask[cms_lead_id]. The task
form keeps the lead only if CmsLeadQuery::forManager() returns it, and fills
the lead's company (else client) when no relation was chosen. Subtasks copy
the lead. cms-mcp task create/update/list accept cms_lead_id with the same
lead-access check.
Next step: an open task is one in CmsTask::activeStatuses() (new, accepted,
in work, paused; on-check is done from the executor's side). A lead in work
without one is "next step missing"; CmsLeadQuery::nextStep() backs the list
filter and CmsLead::nextTask the list column and card surface. "Не дозвонились"
(no-answer action, CmsLeadNoAnswerForm + CmsLeadNoAnswerService) increments
cms_lead.no_answer_count (m261013_100000), moves the actor's nearest open task
on the lead or creates "Перезвонить: …", writes a lead comment; closing as
unreachable rejects the lead and cancels the actor's open lead tasks through
TaskWorkflow.

## Task start, views and reminders

Every active task has a start (owner's decision 31.10.2026): `is_fixed_start`
tells a time chosen by a person from one given by `services\TaskPlanner`
(free time of `work_shedule` after fixed tasks, queue `executor_sort`).
Migrations m261031_100000 (mode, old tasks laid out) and m261031_120000
(reminders), m261031_130000 (`remind_by`, «перенесена»), m261031_140000
(`deadline_at`, «не успевает»), m261031_150000 (start NOT NULL). The planner runs
only on events (no replan on page open or by a timer); agent `cms/task/remind` (1 min).
Views of `admin-cms-task`: «Мои задачи» (day list, start time), «Сроки»
(`CmsTaskDeadlinesWidget`), «Мой календарь» (`CmsTaskCalendarWidget`, month,
week, day), «Гант» (`CmsTaskGanttWidget`); the last one opened is remembered
(cookie `sx-task-view`). Every move goes through `actionReschedule`. Tests:
`tests/task-planner-stand.php`, `tests/task-reminder-stand.php`. The contract
is in the skill, `references/task-workflow.md`.

## Lead stages and kanban

CmsLeadStage (m261013_120000, per site, unique name, sort, optional #rrggbb
color) labels steps inside the system status "in work"; cms_lead.cms_lead_stage_id
is nullable (FK SET NULL, deletion refused while leads use the stage). The four
system statuses stay authoritative for access, notifications, partner rewards
and validation. CmsLeadStatusWidget shows the stage only with showStage=true:
the UPA partner cabinet uses the widget and must not see internal stages.
The admin "Канбан" action (CmsLeadBoardService) has columns new, "in work"
without stage, one per stage, success, rejected (last 30 days). A drop into a
stage claims a new lead or reopens a terminal one through normal validation;
a drop into a terminal column only returns the process form URL with ?status=
preselected, because a result or reason is required; a drop into "new" is
refused. The board lives in skeeks/cms until a second consumer justifies a
shared cms-backend renderer. Stages are managed by administrators in
"Этапы лидов" (AdminCmsLeadStageController).
The lead card shows the same moves as a stage bar (_stage-bar.php,
CmsLeadBoardService::steps() and denyReason()); both post to kanban-move.
The process form receives a target status as ?status= and only preselects the
control (data-sx-lead-status-preselect): never assign it to the model, the
window header is rendered from the same instance.
A lead that enters "in work" without a stage (claim, creation with a manager,
reopening) gets the first stage of its site in CmsLead::beforeSave; a lead
already in work and sites without stages are untouched. The stage is kept when
a lead is closed, so reopening returns it to its previous stage.
With stages configured, the kanban hides the empty "in work without stage"
column: it only holds leads taken into work before stages existed.
AdminCmsLeadController::$defaultAction is "kanban" (tabs: Канбан, Таблица,
Новый лид); related lead tabs in company/client cards still render the table.

## Lead reject reasons

CmsLeadRejectReason (m261013_140000, per site, unique name, sort, one
is_no_answer default) is managed by administrators in "Причины отказа лидов".
Once a site has reasons, a rejected lead must have cms_lead_reject_reason_id
and reject_reason becomes an optional comment; without reasons the text stays
required as before. beforeSave copies the reason name into an empty
reject_reason, because the UPA partner cabinet, notifications and API read the
text. The no-answer form preselects the is_no_answer reason when closing.
CmsLeadStatusWidget(showStage) also shows the reason of a rejected lead.

## Lead deal amount

cms_lead.deal_amount (m261013_160000, decimal 18.2, RUB, one-off) is required
when a lead becomes successful (earlier successes are not forced) and cleared
when it leaves "success". It is employee data: shown only through
CmsLeadStatusWidget(showStage) and the kanban card. The process form offers
10/20/30% shortcuts that fill partner_reward_value from it; the reward stays
editable. Net profit (contractor costs) belongs to deals/projects, not leads.

## Lead report

The "Отчёт" tab (CmsLeadReportService, views/admin-cms-lead/report.php) counts
leads created in the period (a cohort) in their current state, within
forManager()->cmsSite(). Conversion = successful / target leads; rejections
with a reason marked is_not_target (m261013_180000: spam, duplicates) are not
target. Deal sum and average check use successful leads with deal_amount; the
partner share uses only leads that have both an amount and a reward. Partner
rewards come from EVENT_PARTNER_REWARDS (LeadReportPartnerRewardsEvent), which
skeeks/cms-shop answers from shop_partner_lead: the core does not depend on it.
A successful lead's amount is corrected through the hidden deal-amount action
(header button "Сумма сделки", executor or administrator, DynamicModel form).
It saves only deal_amount: the status does not change, so EVENT_PARTNER_SUCCESS
and the partner reward are not triggered again.

## CRM extension points for other packages

Packages such as skeeks/cms-communication extend CRM cards without core
changes. Skeeks::$logRenderers maps a log type to a CmsLogRendererInterface
class/config or a callable; CmsLog::render() calls it before the built-in
branches, so a registered type renders itself (trusted HTML: encode values).
Skeeks::$activityLogTypes adds types to the lead, company and client feeds
(CmsLogQuery::activity(), defaults: phone_call, comment); registrations merge
and never replace. Label new types through Skeeks::$logTypes.
Phone and email rows of the lead, company and client cards render their
actions through CrmContactBlockWidget::contactActions(): the card passes its
defaults (`sms`, `call`, `mailto`; none for a lead the employee cannot work
with) and the class-level EVENT_CONTACT_ACTIONS (CrmContactActionsEvent with
contactType, value, owner, actions) lets handlers replace, add or remove
entries. Handlers check their own permissions. CmsLead sources include
`email` and `max` for leads created from mailboxes and MAX bots.
"Создание из источника": Skeeks::$recordSources maps a source type to a
source\RecordSourceInterface; every standard create window
(BackendModelCreateAction) opened with `?source=<type>:<id>` is handled by
source\RecordSources (class-level events attached in Skeeks::bootstrap for
web apps): find() checks the employee's access, prefill() fills the new
record on opening (posted values win), a line from describe() stands above
the fields, enforce() sets source-owned attributes after the controller's
own beforeValidate handlers, created() links back in the save transaction
(a failure rolls the record back). Unknown, hidden or unsupported sources
are ignored. Core keeps no knowledge of the source (mail is the first one).
A source that also implements source\RecordOriginInterface says where a
saved record came from: source\RecordOriginWidget at the top of the task,
lead and deal cards shows "Создано из письма «…»" (label plain text, html
trusted, a link only when the employee may open the source); nothing when
the record has no origin.
The task card feed uses CmsLogQuery::activity() like lead/company/client,
so package log types (letters) show there. CmsTaskQuery/CmsDealQuery
forManager($user) pass the explicit user into nested company/client/project
scopes.
Package blocks in cards: widgets\admin\CrmCardBlocksWidget is rendered in
the aside of the lead, company and client (admin-user) cards and under the deal card
(POSITION_MAIN); handlers of the class-level EVENT_BLOCKS
(CrmCardBlocksEvent: owner, position, blocks id => trusted HTML, priority)
add their own surfaces ("КП" of skeeks/cms-proposal). Core has no package
blocks of its own.
Test: tests/crm-extension-points.php (Composer autoload, SQLite memory for
record sources).

## Client access to deals ("Сделка как услуга", steps У1–У2)

Client people (not employees) are checked by one service, the `dealAccess`
component (deal\DealAccess): access areas with integer levels, grants on a deal
or on all deals of a company (cms_client_access + _area), editable roles
(cms_deal_role), what a deal type/deal opens (cms_deal_type_area,
cms_deal_area), deal composition (cms_deal_item), resources from package
providers. CmsDealQuery::forClient($user, $area) and CmsTaskQuery::forClient()
use it; forClient() without an area means full access only, so screens that
do not ask for an area keep the old boundary and never widen to limited roles;
a task of a deal is decided only by the deal rights, an internal task is
hidden from everyone, a task without a deal (company or client only) is never
shown to the client. is_root of CmsCompany2user is kept equal to a company-wide
full grant in one transaction. A deal with client grants or tasks of its
company cannot be moved to another client (CmsDeal::validateClientChange).
Migrations m261026_200000 (tables, roles, carry-over of is_root and contacts of
company deals), m261026_200100 (cms_task.cms_deal_id, resource, is_internal)
and m261026_200200 (journal of moving projects).
Projects → deals: console cms/deal-access/migrate-projects (plan by default,
--apply journals each project in the same transaction, revert --run=<key>
keeps grants changed by hand). UI: «Роли доступа клиентов»
(Справочники), «Доступ клиента», «Ресурсы» and «Задачи» in the deal card,
«Сделка», «Ресурс сделки», «Внутренняя» in the task form. Full contract:
skeeks-cms-package-development references/deal-client-access.md.
Test: tests/deal-client-access.php (Composer autoload, SQLite memory).

## Contracts («Договоры», step Д1-1, 10.12.2026)

`CmsContract` (`cms_contract`, migration m261210_100000) is a contract of a
company or a person client; an appendix, an additional agreement and a
termination agreement are its children (`parent_id` + `child_kind`, one
level). Kinds — `CmsContractType`; files with a role — `CmsContractFile`;
sendings — `CmsContractSend`. The stored `status` changes only through
`contract\ContractService` (sent, signed by us / by the party, refusal,
termination, reopen, the term of the parent by an addendum); what a person
sees is `CmsContract::getState()`, the same rule in SQL is
`CmsContractQuery::state()`. Day values are made and printed only by
`CmsContract::today()` / `formatDay()` / `termEnd()` (the formatter's time
zone). The snapshot of requisites is `traits\ContractorSnapshotTrait`. Marks
are feed entries of the client with the contract as the sub-record
(`contract\ContractFeed`, `log\ContractLogRenderer`). Sections:
`cms/admin-cms-contract` (every employee, data by `forManager()`, hidden
record 404) and `cms/admin-cms-contract-type` (administrators); the tab
«Договоры» of the company and client cards. Ready list tabs — m261210_110000.
Step Д1-2 (10.12.2026): a service points to its contract —
`cms_deal.cms_contract_id` (m261210_120000, SET NULL; read it only behind
`CmsDeal::hasContractColumn()`). The rule is `CmsDeal::validateContract()`: a
main contract of the same company (of the same person for a service without a
company); what an employee may choose is `CmsDeal::availableContracts()` (the
contracts he sees, someone else's draft is not offered). A contract the
employee does not see is never named in a service (list, card, form, window,
feed — the feed logs the id). Control lists: `CmsDealQuery::contractControl()`
(the filter «Договор» and two ready tabs of «Услуги», m261210_130000), the
ready filter «Есть услуги без договора» and the column «Договоры» of the
company list, the filter of the client list. The daily job
`contract\ContractDaily` (agent `cms/contract/daily`, job type
`cms.contract-daily`, console `php yii cms/contract/daily`):
`ContractService::prolong()` / `endRefusal()` and four notification kinds
`contract.*` (core kinds, `ContractDaily::notifyKinds()`) to the responsible,
otherwise the author, each event once by `eventKey`.
Both signatures only with a confirmation (`CmsContract::hasSignProof()`: a file
«Подписан обеими» / «Скан» or an ЭДО sending with a document number); the rule
is asked by the model, by `ContractActionForm` and by `ContractService::sign()`
(it saves without validation) — keep the three together.
Contract: skill `references/crm-contracts.md`; plan: platform-plan
`crm/contracts-technical.md`. Tests: tests/contract-states.php
(CONTRACT_STATES_TEST=local), contract-access-stand.php
(CONTRACT_ACCESS_STAND_TEST=local), contract-snapshot.php
(CONTRACT_SNAPSHOT_TEST=local), contract-migrations-repeat-stand.php
(CONTRACT_MIGRATIONS_TEST=local, a separate database),
contract-deal-link-stand.php (CONTRACT_DEAL_LINK_TEST=local),
contract-daily.php (CONTRACT_DAILY_TEST=local); contracts are part of
crm-leak-audit.php.
Step Д1-5 (10.12.2026, the fixes of the independent review): the marks, the
snapshot, `cms_site_id` and the author are never filled from a request
(`CmsContract::serviceAttributes()`, `safeAttributes()`, the `beforeSave()`
guard) — only `ContractService` writes marks, and `allowTransition()` is for
one save. Related contracts (the parent, child documents, «заменяет»,
«заменён») are read for a person only through `visibleParent()` /
`visibleChildren()` / `visibleReplaces()` / `visibleReplacedBy()`; a hidden one
is told as «есть, вам недоступен» without a number, an id or a link, and its
term is not changed by an agreement of an employee who does not see it. Files
are downloaded by `admin-cms-contract/file` (`AdminCmsContractController::fileUrl()`),
never by the storage address or `admin-storage-files/download`; a file of a
contract is not removed through the storage
(`StorageFile::EVENT_BEFORE_STORAGE_DELETE`, the key is RESTRICT —
m261210_140000). The schedule `cms/contract/daily` needs cms-job (cms-agent
refuses a job schedule without the `jobs` component and never runs its name as
a command); without cms-job the console command is started by an own cron
entry. Test: tests/contract-review-stand.php (CONTRACT_REVIEW_TEST=local).
Step Д1-6 (10.12.2026, the clarity of the card): «Отметить отправку» is a
record that a person sent the contract — the CRM sends nothing before Д2, and
the window says so. What the mark needs is `CmsContract::sentFileError()`: by
mail and on paper a file (of the window, a chosen one, or the only file of the
contract — `defaultSentFileId()`; several are never guessed), through ЭДО the
operator, no file — the field «Номер или ссылка на документ»
(`edo_external_id`, m261211_130000: up to 2000 characters, a link is shown as
a link) is optional, and an ЭДО sending with an operator is what confirms both
signatures (`hasSignProof()`, owner's decisions 11.12.2026). It is asked by
`ContractActionForm` and by `ContractService`, so the API follows. The window
of the second signature without a confirmation offers «Чем подтверждается»: a
signed copy or the ЭДО document (`ContractActionForm::$proof`); with ЭДО
`sign()` records the sending through ЭДО in the same transaction. A draft
without files and with `edoDocument()` shows its first step as «Документ в
ЭДО».
A draft card shows three steps (file → sent → signatures) marked from the
contract itself; «Прикрепить файл» of the block «Файлы» is the hidden action
`attach` → `ContractService::attach()` (the right of editing, a role, the feed
entry `contract_file`). A test that marks a sending gives it a file.
Step Д2-3 (14.12.2026; m261214_100000). The numbers of contracts: `contract/ContractNumbering` (through the container) — the
format of a kind (`number_format`, `number_prefix`, `number_reset`; `{prefix}-{year}-{n}` by default), the counter
`cms_contract_counter` by the kind, our requisites and the year of the date of the contract (no model: no list, no journal).
`CmsContract::beforeSave()` numbers an insert made from a template (`isAuto()`) by `assign()` inside the transaction of the
save — the counter row stays locked until the commit; a typed number moves the counter up (`catchUp()`); `peek()` is a hint.
Child documents — 1, 2, 3… inside the parent under the lock of its row. `ContractService::assignNumber()` and the POST action
`assign-number` («Присвоить номер»). The short form «Новый договор»: `contract/ContractQuickForm`, the hidden action `quick`
(the card of a company or a client), then the file from the template and the card (`sx-generate=1` opens the window of the
generation). Tests: `contract-numbering-stand.php` (two processes at once — the only proof of the lock);
`tests/support/contract-stand.php` keeps the numbering of the CRM off for the other suites (`ContractStandNumbering::$auto`).
Details — the skill, `references/crm-contracts.md`, «Numbers».

Step Д2-4 (14.12.2026; m261214_170000). The PDF of a generated contract: `contract/template/PdfConverter` runs LibreOffice
without an interface (the path — `Skeeks::$contractPdfConverter`, empty — no converter and no process; no shell, a working
directory and a profile of its own per run, a time limit with the whole process tree killed, the result checked) and
`contract/template/ContractPdf` keeps the PDF beside the generated DOCX — the pair is the link
`cms_contract_file.source_storage_file_id`; the PDF goes with its DOCX. `ContractGenerator::generate()` converts right after
the DOCX (the state stays «Файл формируется…»); a refusal keeps the DOCX, the reason is `cms_contract.pdf_error`, the card
offers «Сформировать PDF» (the action `pdf`, POST). The card shows the preview (the action `file` with `inline=1` — only for a
PDF the CRM made) and the downloads. `tests/support/contract-stand.php` switches the converter of a stand off: a test names
its own (stub programs; a real LibreOffice once, when the stand has one). Details — the skill,
`references/crm-contract-templates.md`, «The PDF of a generated file». Checked in a browser with a real LibreOffice.

Step Д2-3а (14.12.2026, owner's decision; m261214_150000). The additional fields of a kind of contract are the standard
related properties of the platform, as in the form builder (the owner chose the standard mechanism over a table of its own):
`CmsContractTypeProperty` (a property of a kind and of its document — the main contract or a child kind; `required_mode`
instead of the standard `is_required`, which would refuse to save a draft), `CmsContractProperty` (the values),
`HasRelatedProperties` on `CmsContract` through `contract/ContractTypePropertiesTrait` (the values come with the form of the
contract, are saved in `afterSave()` inside its transaction and named in its journal entry). The mark `${field.<code>}`:
`ContractTags::catalog()/names()` take the fields of the document of a template, `values()` — of the contract; an empty
required field is a line of `ContractGenerator::missing()` with the anchor of its input. Administration — the tab
«Дополнительные поля» of a kind (`AdminCmsContractTypePropertyController`). A field with values is switched off, not deleted;
the values belong to the field, not to its code. `CmsLogBehavior` writes an entry also when a save changed only what
`log_extra_changes` tells. Tests: `contract-generation-stand.php` (section Д2-3а), `contract-migrations-repeat-stand.php`,
`crm-leak-audit.php`. Details — the skill, `references/crm-contract-templates.md`, «The additional fields of a kind».
Checked in a browser.

Step Д2-2в (14.12.2026, the owner's remark). «Актуализировать данные» (`refresh-dadata`) — at the requisites of clients too,
one code with our own ones: `contractor/DadataRefresh` (only the empty fields are filled from DaData by the INN, the signer by
`fillSignerFromDadata()`; one save of the filled fields; the answer names them) and
`controllers/traits/ContractorDadataRefreshAction` (the action, the button of the card header and the same button in the form
opened without the header — the window «Исправить» of a contract). Offered only with `dadataClient`, to an organisation or a
sole proprietor with an INN, to who may edit the contractor; POST only. Before this step the action of our requisites replaced
the filled fields. Tests: `contractor-signer.php`, section 7 (DaData is replaced by `ContractStandDadata`). Details — the
skill, `references/crm-requisites.md`. Checked in a browser.

Step Д2-2б (14.12.2026, the owner's remark on the window «Сформировать по шаблону»). «Исправить» of a line of «чего не
хватает» opens the standard action window of the backend over the window of the generation (`sx.classes.backend.widgets.Action`
with `updateSuccessCallback`, plus `getWindow().on('model-update')` for a form that stays open) at the input to correct;
after a save the list is asked again by the address of the same window (`$.get(window.location.href)`, no new endpoint). A
line of `ContractGenerator::missing()` names `target`, `id` and `field`; where it leads and who may open it —
`AdminCmsContractController::generateFixTarget()` (no right — no link, the line says who corrects it).
`helpers\FormFieldAnchor`: `anchor()` for the address and `register()` in a form (the contract, both forms of a contractor)
that shows the input its address names. Details — the skill, `references/backend-ui-assets.md`. Checked in a browser.

Step Д2-2а (13.12.2026, the owner's answers to the questions of Д2-2; m261213_160000). The gender of the signer:
`cms_contractor.signer_gender` and the same of both sides in the snapshot (`CmsContractor::hasSignerGenderColumn()`,
`CmsContract::contractorSnapshotHasSignerGender()`), `signerActingWord()` — «действующей» for `female`, «действующего»
otherwise; the mark `<side>.acting` and the phrase `<side>.intro`; never guessed (not by DaData, not by the patronymic); not
told — a warning of «чего не хватает». A sent draft without any signature is returned to work
(`ContractService::recallsSend()`, still an administrator): its sendings get `cms_contract_send.recalled_at`
(`CmsContractSend::actualCondition()` leaves them out, `isRecalled`), the summary and the snapshot are cleared, the feed entry
is `ContractFeed::TYPE_SEND_RECALLED`; with a signature the rule of Д1 stays. `phpoffice/phpword` is `suggest`, not `require`:
without it `ContractGenerator::isOffered()` hides the button and the step of the card, the templates section shows
`DocxTemplate::NO_LIBRARY_NOTICE`, a direct request is refused as before; `DocxTemplate::zipAvailable()` guards `ZipArchive`.
An empty date of a contract stays a warning (owner's decision).

Step Д2-2 (13.12.2026). Templates of contracts and the file generated from a template (m261213_120000; the contract —
skill `references/crm-contract-templates.md`): `CmsContractTemplate` / `CmsContractTemplateVersion` (an edition is never changed),
the section `AdminCmsContractTemplateController` under the permission `CmsContractTemplate::PERMISSION` (`rbac/init` after the
update), `contract\template\*` — `ContractTags` (the one class of the marks), `DocxTemplate` / `DocxProcessor` (the check of an
upload needs only zip and dom; the document needs `phpoffice/phpword`, and without it everything else works),
`ContractDataProviders` (`Skeeks::$contractDataProviders`, the core registers none), `ContractGenerator` (the generated file is
the text of the contract with `cms_contract_file.template_version_id`; a regeneration replaces only such files; refused once
the contract has a snapshot or a signature; in the request, or the job `cms.contract-generate` with the `jobs` component),
`ContractGenerateForm` (the window `generate` of the card). The state columns of the generation are written by
`updateAttributes()` and are neither safe attributes, nor grid columns, nor journalled. Tests: `contract-template-tags.php`,
`contract-generation-stand.php` (real commits, own records), `contract-migrations-repeat-stand.php`, `crm-leak-audit.php`.

Step Д2-1 (13.12.2026, templates of contracts start). The signer of a contractor and the e-mails for documents:
columns `signer_name`, `signer_name_genitive`, `signer_position`, `signer_position_genitive`, `signer_basis`,
`doc_emails` of `cms_contractor` and the same of both sides in the snapshot of `cms_contract` (m261213_100000);
`CmsContractor::hasSignerColumns()`, `getDocEmailList()`, `signerFromDadata()` / `fillSignerFromDadata()` (only empty
fields, nothing for a sole proprietor, the CRM does not decline); the form block and the card rows —
`contractor\SignerFields`; `ContractorSnapshotTrait::contractorSnapshotSignerFields()`. Test:
`tests/contractor-signer.php`. Details — the skill, `references/crm-contracts.md`.
Step Д1-16 (13.12.2026, the final review). `ContractService::sign()` with an ЭДО confirmation counts the files of
the same mark as the file of the contract (the sending is recorded before they are attached). The rest of the
step is in skeeks/cms-shop (the source of a document basis at an edit).
Step Д1-15 (12.12.2026, owner's remark). The file of the contract itself is required before any sending (ЭДО
too) and any signature: `CmsContract::hasContractFile()` / `contractFileError()` (`CONTRACT_FILE_ERROR`) — the
form, the windows (`ContractActionForm::needsContractFile()`), `ContractService` under the lock, the API. The last
file of a sent or signed contract stays (`CONTRACT_FILE_KEEP_ERROR`). Contracts marked before the rule:
`lacksContractFile()`, a warning in the card, the control list `no_file`. The test fixture gives a contract its
text by default. Details — the skill, `references/crm-contracts.md`.
Step Д1-14 (12.12.2026, the third release review and a sweep of the places that keep contract requisites).
`CmsLogBehavior`: `log_value_filters` (what of an attribute goes into the journal) and `log_extra_changes` (a fact
without values). The journal of a service keeps no contract id (`CmsDeal::contractChangeForLog()`), m261211_200000
cleans the stored entries of services and contracts. `GridView` skips `gridAutoColumnsExcluded()` of a model.
`CrmAccess::feedReadCondition()` / `foreignEntryConditions()` — a client feed read outside its card. The list of
places — the skill, `references/crm-contracts.md` («Where the requisites of a contract are kept or copied»).
Step Д1-13 (11.12.2026, the second release review). A file of a contract
leaves the storage only when the removal is final:
`contract\ContractFileRemoval::schedule()` — after the commit of the outermost
transaction and only without links left; `_saveFormFiles()` and the delete of
a draft remove links and schedule, they never call `StorageFile::delete()`.
The form of a new document prefilled from a bill hides the basis of a
contract its employee does not see (as the form of a stored one). Test with
real commits: `tests/contract-file-removal-stand.php`.
Step Д1-12 (11.12.2026, the rest of the review of Д1-6…Д1-10). The replacement
is applied whichever contract becomes active later: `applySign()` also calls
`ContractService::applyReplacementOf()` — the acting replacer of a contract
that has just become active ends it by the same `applyReplacement()` (a
replaced contract returned to work and signed again; a draft signed after its
replacer). A locked row is read by the locking query itself
(`CmsContract::findLocked()`, `refreshLocked()`). The journal across records —
`CrmAccess::journalCondition()`: what an employee may read of `cms_log`
without a card (the API tools of `cms-mcp`); `CmsLog::modelClassOf()` is
public for it. Details — the skill, `references/crm-contracts.md` and
`references/crm-access-levels.md`.
Step Д1-11 (11.12.2026, the fixes of the release review; m261211_140000,
m261211_150000). A replacement is within one side, one site and between main
contracts (`CmsContract::replaceableBy()`), asked when the link or the side
changes and again under the lock in `applyReplacement()`; one replacer per
contract is a unique index. The role of a file never comes from a request
(`fileRemovals()`, no safe `newFilesRole` / `role`); every action re-reads the
contract under the lock; `save(false)` changes no status
(`allowTransition(ContractService)`); through ЭДО the operator is required on
every path; a sending names only `sendableFiles()`. Forms carry no ids of
hidden records (`parent_id` of a stored child, `CONTRACT_KEEP` in the window
«Договор услуги»), feed texts name no other record, the common list of files
follows `CmsContractFile::storageListCondition()`. Without the columns of
Д1-10 the dependent transitions are refused (`NOT_MIGRATED_ERROR`). Details —
the skill, `references/crm-contracts.md`.
Step Д1-10 (11.12.2026, four owner's decisions; m261211_110000). Replacement:
when a contract with `replaces_contract_id` becomes active,
`ContractService::applyReplacement()` writes `replaced_end_at` of the old one
(the day before the start of the new one) in the same transaction — from
`applySign()`, and from `CmsContract::afterSave()` for a contract entered as
active or linked while active (a save of a contract is transactional). The own
term stays; `getLastDay()` is the earliest of the term, the refusal and the
replacement; the state «Заменён» (`STATE_REPLACED`) is in `getState()` and in
`CmsContractQuery::stateCondition()` together. The feeds never name the other
contract in their text — `ContractLogRenderer` adds a link for who sees it.
A reopened replacer does not restore the old contract: the action `unreplace`
(«Отменить замену») does. Sides: `CmsContract::sidesChanged()` →
`ContractService::resetProofs()` marks earlier signed copies and sendings with
`stale_at`; proofs are read with `CmsContractFile::actualCondition()` /
`CmsContractSend::actualCondition()`. New columns are read through
`CmsContract::hasColumn()`. The bill card has «Обновить основание»
(`admin-cms-bill/contract-basis`, the basis itself is cms-shop's
`BillContracts`). Details — the skill, `references/crm-contracts.md`.
Step Д1-9 (11.12.2026, ЭДО operators): `skeeks\cms\edo\EdoOperators` is the
one list of operators for the CRM (codes `diadoc`, `sbis`, `astral`, `taxcom`,
`1c-edo`, and `other`) — not a part of contracts. A stored value is a code or
the name of another operator: write through `normalize()`, read through
`code()` / `name()`; older free text is matched when it is read, no data
migration. `cms_contractor.edo_operator` (m261211_100000, read through
`hasAttribute()`) is the operator of our requisites;
`CmsContract::defaultEdoOperator()` falls back to the latest ЭДО sending with
the same requisites of ours. The windows put the default, the form model and
the API do not.
Step Д1-8 (11.12.2026, ЭДО in one action): «Отметить отправку» with the method
ЭДО has «Подписан нами при отправке» (`ContractActionForm::$sign_our`, on in
the window, off in the form itself and in the API). `ContractService::markSent()`
with `sign_our` records the sending and our signature of the same day in one
transaction, without a signed file; both rights are asked, another method is
refused (`CmsContract::SIGN_WITH_SEND_ERROR`), a second signature still needs
its confirmation (the ЭДО document of the same mark). The steps of a draft
card name both ways (ЭДО; mail or paper). The requisites of the sides: the
only requisites of the side and our default ones are put by the model
(`beforeValidate()`), several need a choice, a side without requisites may
have a draft with a warning; a sending and a signature are refused without the
requisites of both sides (`CmsContract::requisitesError()`, asked by
`ContractService`, not by `denyReason()` — the buttons stay). Empty requisites
of a contract with fixed sides can be filled (the snapshot of that side is
completed), filled ones never change. «Файлы» of the form is under the sides.
Step Д1-7 (11.12.2026, files without a chosen kind): the role of a file is set
by the action, a person sees only the kind — `CmsContractFile::kindName()`
(«Договор» for `draft` and `sent`, «Подписанный экземпляр» for the signed
roles and a scan, «Другое»). A regular upload (the form, «Прикрепить файл») is
the text of the contract; the checkbox «Это не текст договора»
(`newFilesOther`, `ContractActionForm::$other`) gives `other`, which is never
taken as the sent file (`sendableFiles()`). A signed copy comes from the
windows of the signatures, from the form of a contract entered as active at
once (`newFilesResolvedRole()`), or from «Подписанный экземпляр» of the card
of a contract signed by both (`attach-signed`, `ContractService::attachSigned()`).
A file is removed by its button in the form (the mark `FILE_DELETE`, applied on
save). No role select anywhere; roles, rules and the API are unchanged.

## Contractor delivery address

cms_contractor.delivery_address (m261015_020000, varchar 255, null) is the
consignee address used in documents. It is edited in the client contractor
form after the postcode and shown in the card; "our" contractors do not have
it. skeeks/cms-shop ShopDocument::createFromBill fills consignee_address of
UPD, waybill and invoice-facture from it, falling back to the buyer address.
Model rules, form and card access it through hasAttribute(), so code works
before the migration is applied. The API writes it through safeAttributes.

## Text property format «Телефон»

`PropertyTypeText::FIELD_PHONE` (`fieldElement = 'phone'`) is the explicit
phone format of text properties and form-constructor fields: an input
`type=tel inputmode=tel autocomplete=tel` with the dependency-free soft mask
`widgets/assets/PhoneInputAsset` (`data-sx-phone-input`: Russian numbers shown
as «+7 900 000-00-00» while typing at the end and on blur, other country codes
and text left as typed, nothing cleared), validated by `PhoneValidator`
(country `ru`, other codes by their plans) which stores the international
format. Code that needs the phone fields of arbitrary forms relies on this
format, never on field names. The hard profile mask `CmsProfilePhoneAsset`
(jquery.maskedinput) is a separate, profile-only behavior.

## Rich-text editor

RichTextInputWidget (widgets/formInputs/richText) replaces yii2-ckeditor in
the task description, CRM comments (CmsCommentWidget, comment editing, UPA
support), the visual mode of ComboTextInputWidget (always RichText, trusted
HTML; pictures only with RichTextBehavior on the model) and the
cms-communication letter form; yii2-ckeditor is removed. A preset
(basic, standard, full; RichTextHtml::PRESETS) sets the toolbar and the
server cleaning together; the font family is opt-in and used only by
letters. RichTextBehavior cleans changed attributes only and moves pasted
images from TemporaryUploads into the storage on save
(cms/admin-rich-text/upload). Full contract: skeeks-cms-package-development
references/rich-text-editor.md. Test: tests/rich-text-editor.php.

## Legal documents, consent and local Google fonts (152-ФЗ)

`LegalComponent` (`legal`) owns four documents: privacy policy, cookie policy,
personal data policy and the separate «Согласие на обработку персональных
данных» (`LegalController::actionConsent`, `doc_consent`, `template_consent`);
templates are filled by `fillTemplate()`, the side menu is
`views/legal/_menu.php`. Consent checkboxes of other packages take their label
from `legal->consentCheckboxText` (setting `consent_checkbox_template`).
`components\LocalFonts` (`localFonts`, defined in `config/common.php`,
bootstrapped in `config/web.php`) rewrites `fonts.googleapis.com` links in
`<link>`/`<style>` of HTML responses to a copy in `assets/sx-fonts/<md5>/`
linked by a direct static path; without a copy the Google link stays (owner,
19.11.2026) and the cms-job type `cms.local-fonts` (`jobs\LocalFontsJobHandler`,
queue maintenance) downloads it. Site switches in «Правовая информация» (both on by default):
is_local_google_fonts and is_auth_consent. Counters are not gated by consent (owner, 19.11.2026). Contract:
skill `references/site-legal-152fz.md`.

## Planned: storage file usage registry

Status: plan agreed with the owner on 2026-10-21, not started. Nothing below
exists in code yet; do not document it in the skill until it is implemented.
`skeeks/cms-backend` is out of scope (the owner postponed base backend changes).

Why. `cms_storage_file` does not know where a file is used. HasStorageFile /
HasStorageFileMulti delete a file when it is removed from its record, and a
manual delete in "Файловое хранилище" silently removes the file from every
record that refers to it (cascading foreign keys). This is tolerable while one
file belongs to one record. It stops being safe once a file is shared: mail
already shares one stored file between letters with the same content, and
next come retention cleanup of letter files, "create a task from a letter"
with attachments, a shared rich-text editor with images in tasks and news, and
reuse of identical content across the platform.

Design: the registry asks the owners, it does not store references. A
separate "file -> usage" table is rejected: every writer in every package
would have to keep it in sync, and one missed writer lets a cleanup delete a
live file. Instead:

1. A provider contract in `skeeks/cms` (working name
   `StorageFileUsageProviderInterface`): for a list of storage file ids return
   where each one is used — the kind of record ("Письмо", "Задача", "Товар"),
   record id, its title and its admin URL. A provider reads the same data its
   section works with, so the answer is always current.
2. `Yii::$app->storage` (`components\storage\Storage`) keeps the list of
   providers, filled from package configuration (an optional package registers
   its own provider; core never depends on it), and exposes "where is this
   file used" and "is this file used".
3. Core providers only for relations verified in code: task files
   (`CmsTaskFile`), images and files of content elements and trees, user
   images and the like. Other packages (shop, news, products) connect
   gradually, each with its own provider.
4. The storage file card in "Файловое хранилище" (`AdminStorageFilesController`
   update page) shows "Где используется" with links; deleting a used file warns
   instead of removing it everywhere.

First candidate: mail (`skeeks/cms-communication`). It already keeps its own
registry, `cms_comm_message_file` (letter -> storage file, name, attachment or
inline image, `content_hash`, size; see its `ARCHITECTURE.md`, "Файлы писем").
Connecting it is one provider class over that table (letter subject and a link
to the letter) registered in the package config; the rest of mail stays as is.

Rules until the registry covers every package that stores files:

- A file is handed from one section to another as a copy, not as a reference
  to the same storage file (e.g. "create a task from a letter"). References
  become allowed once both sections are connected.
- A section's own cleanup deletes a storage file only when its own records no
  longer refer to it and, once the registry exists, when "is this file used"
  answers no.
- While coverage is partial, "not used" means "not found in connected
  sections": do not enable a platform-wide cleanup of unused files or reuse of
  identical content across sections until every file-storing package is
  connected.

Done when: the storage card of a letter file (on the skeeks.com stand, the
files of letter #234) shows "Где используется" with a link to the letter, an
unused file shows "nowhere", deleting a used file warns, and the verified
contract is recorded in the `skeeks-cms-package-development` skill with the
partial-coverage caveat.
