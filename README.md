# RefreshPageLinks (RPL) 0.5.0

A standalone MediaWiki extension for targeted refreshes of an existing page's derived link and category data, without editing its content or creating a revision. It originated from diagnostic work with UserAI's `refresh-page-links` tool in AufEinWort, but has no dependency on UserAI or any other extension.

[Deutsch](README.de.md) · [Release notes](RELEASE-NOTES.md) · [Downloads](https://github.com/Klaus-Feldmann/RefreshPageLinks/releases)

## UserAI integration (0.4.0)

The optional server-side scope planner is used by UserAI 0.6.3 and later (including 0.6.6). It supports the current page, same-namespace descendants, direct category members and direct Class assignments. An order may contain 5,000 pages including the root. If it exceeds that bound, an explicit decision is required before selecting 5,000 related pages without the root. Each exact page/revision is approved and refreshed through RPL; the root of a complete selection is refreshed only if every preceding operation was confirmed. The browser allows 100, 250, 500 or 1,000 pages (default 1,000); the UAI maintenance limit and CLI are unchanged. The authenticated user must have the RPL right and native permissions.

## Why RefreshPageLinks?

MediaWiki stores category memberships, template dependencies, page links and other derived data separately from the page revision. When a dependency changes, these records can become stale, for example while background jobs are waiting to run.

| Operation | Processing path | Derived link data |
| --- | --- | --- |
| Clear cache (ordinary purge) | Invalidates page caches without an edit. | Does not explicitly force a link-table refresh. |
| Null edit | Runs the normal save path with unchanged content; no new revision. | Can also run a native LinksUpdate as part of normal post-save processing, without the explicit freshness requirement of a forced link update. |
| RefreshPageLinks | Invalidates the cache, updates the parser cache and explicitly requests a nonrecursive refresh with a freshness timestamp; no edit. | Observes the matching native completion event, checks the revision and reports category memberships added and removed. |

RPL does not implement its own categorization algorithm. It exposes and verifies the native MediaWiki processing path corresponding to `action=purge&forcelinkupdate=1`. Null edits can also repair stale category memberships. A different outcome is useful diagnostic evidence, but does not by itself establish the cause. RPL cannot correct an active Lua or TemplateStyles error in the underlying source.

## Installation

Requires MediaWiki 1.47.0 or later (verified on 1.47.0). No extra extensions or Composer packages are required. Starting with 0.5.0, two new RPL tables store the page-tool batch plan and outcomes.

Extract the release archive so that `extensions/RefreshPageLinks/extension.json` exists. Add to `LocalSettings.php`:

```php
wfLoadExtension( 'RefreshPageLinks' );
```

After installing or upgrading to 0.5.0, run:

```bash
php maintenance/run.php update --quick
php maintenance/run.php rebuildLocalisationCache --force
```

Restart any persistent job runners after deploying the new files. No UAI or MCP update is required.

The `refreshpagelinks` right is granted to the `sysop` group by default. To grant it to another existing group:

```php
$wgGroupPermissions['my-group']['refreshpagelinks'] = true;
```

Native `purge` and `linkpurge` permissions and read access are also required. Anonymous users cannot execute the operation. Read-only mode, blocks and native rate limits are respected.

## Usage

On a current, existing page in Vector 2022, choose **Refresh page links** from the page tools (General). The operation runs in place. Where related pages can be selected, a scope dialog precedes the refresh. The result dialog shows:

- confirmed completion, pending/unconfirmed work, or an unsuccessful/changed-page result;
- category membership counts before and after;
- categories added and removed;
- a link to reload the page.

A confirmation form and report are available when JavaScript is unavailable. The tool is not offered on special pages, missing pages, diffs or explicitly requested older revisions.

The label in the page tools menu can be changed independently via **MediaWiki:Refreshpagelinks-toolbox** (or a language-specific subpage such as `/de`). The dialog title uses **MediaWiki:Refreshpagelinks**. English and German localization are included.

## Related pages in the page tool

The scope selector offers **Current page only** and, depending on the page type:

- **All subpages, then the current page**: in namespaces where MediaWiki enables subpages, all existing same-namespace descendants are selected. Deeper descendants are requested before their parents.
- **Direct category members, then the category page**: all direct members (including files and subcategories), not the contents of subcategories.
- **Direct class members, then the class page**: when Class 0.3.0 is installed, using its configured namespace and its authority-aware direct member reader. Class is optional; no Class tables are accessed by RPL when it is absent.

Choose **100, 250, 500 or 1,000** pages per run (default 1,000). The read-only plan includes existing page IDs, current revision IDs and titles; the exact list and total are available for confirmation before any refresh. If the selection exceeds the chosen limit including the root, explicit partial-selection consent and a second concrete preview are required; the partial selection contains the chosen number of related pages without the root. The server verifies the exact preview again before saving it.

RPL 0.5.0 executes the same individual refresh on the server in packages of up to 100 pages. No further page is started once eight seconds have elapsed in the package; a single slow refresh can exceed this budget. Each page claim and result is committed independently. Native rights, CSRF, revision and rate-limit checks still apply; the selection limit is not a time-based rate limit or a site-wide concurrency limit.

Pause after the current package. Reopen RPL on the same root page with the same account to inspect the saved state, continue a ready/paused batch, display results (50 at a time), or explicitly end the batch. Closing the page does not start another package. After a lost response, RPL reads the stored state, never automatically reissues the uncertain request. A running package is considered stale after 15 minutes; only if no individual operation was claimed can it then be resumed. Otherwise inspect the uncertain operation before explicitly ending the batch. Ending does not undo a refresh already started.

The current page is requested last and only if all related requests were confirmed. Pending related requests are not retried; other related pages can continue, but the root is deferred. Failed, changed or unverifiable requests halt the batch. The report retains individual results until an explicitly confirmed replacement on the same root with the same account. No automatic continuation outside the confirmed plan: a new selection may include members retained during the prior batch. The CLI remains available for large namespace or category batches. The browser batch requires JavaScript; the non-JavaScript form remains a single-page refresh.

The read-only API `action=refreshpagelinksplan` accepts title, expected pageid and revid, scope, limit and explicit `allowpartial`. It returns a preview hash. The CSRF-protected POST API `action=refreshpagelinksbatch` uses that hash to create a durable batch and exposes account/root-bound status, package execution, pause, resume, close and paginated results. The existing `refreshpagelinks` single-page API remains unchanged for UAI.

## Maintenance / batch processing

From the MediaWiki installation directory:

```bash
php maintenance/run.php RefreshPageLinks:refreshPageLinks --namespace 14 --dry-run --verbose
php maintenance/run.php RefreshPageLinks:refreshPageLinks --namespace 14 --verbose
```

The first command only selects and lists Category namespace pages. The second runs the same native RPL processing path as the page tool on each selected page. No content edit or new revision is made. Use any configured nonnegative namespace ID (e.g. 0 for main, 10 for templates, 828 for modules). Refreshing namespace 14 updates the category memberships **of category pages**, not all pages that are members of those categories.

For direct category members, or all descendants of a category, optionally restrict the selected members to a namespace:

```bash
php maintenance/run.php RefreshPageLinks:refreshPageLinks --category "Example" --recursive --namespace 14 --dry-run --verbose
```

| Option | Meaning |
| --- | --- |
| `--namespace ID` | Select pages in the specified namespace. |
| `--category NAME` | Select existing direct members of the category. |
| `--recursive` | Include descendants when selecting by category; cycles and duplicate members are handled. |
| `--start ID` | Inclusive starting page ID (default 1). |
| `--limit N` | At most N distinct pages in ascending ID order. |
| `--dry-run` | No refreshes; report the selection count and, with verbose, the page list. |
| `--verbose` | Report every page and observed category changes. |

The category filter uses stored category membership at selection time, including stale records; all selected page IDs and revision IDs are collected before the first refresh. Namespace and category filters can be combined. At least one of them is required to avoid accidental whole-wiki runs. The recursive flag only expands the selection; the actual link update of each page is nonrecursive. Run a dry run first on large category trees or namespaces; the snapshot uses memory proportional to the selection.

The administrative CLI requires access to the server and its MediaWiki installation, not an interactive wiki account; it is not exposed as a web endpoint. Read-only mode, expected page/revision identity and suppressed text are checked. The web action and API retain their existing rights, CSRF and rate-limit checks. A CLI run reports confirmed, pending, changed, skipped and failed pages, observed category differences and the next page ID. Non-confirmed results give a nonzero exit status; inspect them before retrying. No automatic replay. Category differences are observed snapshots, not proof of completion for pending work.

## Implementation and scope

RPL uses the native `WikiPage::doPurge()`, `updateParserCache()` and `doSecondaryDataUpdates()` methods. The secondary update is nonrecursive, scheduled with PRESEND and the request's freshness timestamp. The matching `LinksUpdateComplete` event is observed, deferred updates are executed, and the page ID and revision ID are checked again. Category memberships are read from the primary database before and after.

Only the selected page is directly refreshed; dependent pages are not recursively refreshed. Extension-specific or background jobs may still be pending. RPL reports native link completion, not completion of every extension or search-index job. Results are snapshots, not a transaction guarantee against concurrent edits. No content or revision is written.

The category report includes up to 100 names each for additions and removals, with total counts if both snapshots contain at most 5,000 memberships. Larger snapshots are explicitly reported as unavailable. These limits affect the report only, not the native refresh.

Action API: `action=refreshpagelinks` accepts a single page title, expected `pageid` and expected `revid`, a POST request and a CSRF token. It applies the same server-side permission and identity checks as the form.

## Verification

- MediaWiki 1.47.0 / MariaDB API integration tests with and without Class 0.3.0: exact subpage selection/deepest first, direct category and Class members, root last, stale link repair, revision identity, authorization and read-only planning. See `tests/web-batch-integration.php` (disposable fixture only). JavaScript controller tests cover confirmations, server packages, pause, recovery after lost responses, root ordering and duplicate prevention. The optional RPL_LARGE_FIXTURE=1 test performed 1,000 real refreshes in ten packages, with pause/resume and complete paginated results. On AufEinWort, the administrator exercised the 0.5.0 browser scope selection and persistent continue/resume controls, observing actual category removals and job processing. Requests could pause and require explicit continuation; uninterrupted large browser runs are not claimed. Other skins/databases remain unqualified.

- MediaWiki 1.47.0 / MariaDB batch integration: dry run leaves stale categories intact; namespace and category selection, recursive cycles and deduplication, start and limit, category repair without revision changes, and unchanged out-of-scope pages. Invalid and unbounded selections are rejected. The test is restricted to the explicitly opted-in disposable fixture (see below). Run with `RPL_DISPOSABLE_FIXTURE=1 bash tests/batch-integration.sh /path/to/mediawiki /path/to/LocalSettings.php`.

- PHP and JavaScript syntax; JavaScript dialog controller test.
- Native MediaWiki 1.47.0 / MariaDB integration tests with intentionally stale category data, queued jobs, multiple namespaces, revision and page identity checks, category differences, authorization (including a registered user without the extension right and rejection of an invalid CSRF token), and configurable menu label.
- Practical installation and dialog test on AufEinWort: the page *Kupfer* changed from 19 to 17 category memberships; two obsolete Wikidata tracking categories were removed, with confirmed native completion and unchanged revision.

Other versions, database platforms and skins have not been independently qualified. The local integration test is restricted to an explicitly enabled disposable database named `uai_refresh_fixture`; never run it on a production wiki. The dialog controller test runs with `node tests/dialog.test.cjs`.

Software design: Klaus Feldmann / AufEinWort. Programming: ChatGPT/Sophos.

[GPL-2.0-or-later](COPYING)
