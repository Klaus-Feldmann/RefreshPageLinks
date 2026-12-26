# RefreshPageLinks (RPL) 0.1.0

A standalone MediaWiki extension for targeted refreshes of an existing page's derived link and category data, without editing its content or creating a revision. It originated from diagnostic work with UserAI's `refresh-page-links` tool in AufEinWort, but has no dependency on UserAI or any other extension.

[Deutsch](README.de.md) · [Release notes](RELEASE-NOTES.md) · [Downloads](https://github.com/Klaus-Feldmann/RefreshPageLinks/releases)

## Why RefreshPageLinks?

MediaWiki stores category memberships, template dependencies, page links and other derived data separately from the page revision. When a dependency changes, these records can become stale, for example while background jobs are waiting to run.

| Operation | Processing path | Derived link data |
| --- | --- | --- |
| Clear cache (ordinary purge) | Invalidates page caches without an edit. | Does not explicitly force a link-table refresh. |
| Null edit | Runs the normal save path with unchanged content; no new revision. | Can also run a native LinksUpdate as part of normal post-save processing, without the explicit freshness requirement of a forced link update. |
| RefreshPageLinks | Invalidates the cache, updates the parser cache and explicitly requests a nonrecursive refresh with a freshness timestamp; no edit. | Observes the matching native completion event, checks the revision and reports category memberships added and removed. |

RPL does not implement its own categorization algorithm. It exposes and verifies the native MediaWiki processing path corresponding to `action=purge&forcelinkupdate=1`. Null edits can also repair stale category memberships. A different outcome is useful diagnostic evidence, but does not by itself establish the cause. RPL cannot correct an active Lua or TemplateStyles error in the underlying source.

## Installation

Requires MediaWiki 1.47.0 or later (verified on 1.47.0). No extra extensions, Composer packages, new database tables or schema update are required.

Extract the release archive so that `extensions/RefreshPageLinks/extension.json` exists. Add to `LocalSettings.php`:

```php
wfLoadExtension( 'RefreshPageLinks' );
```

The `refreshpagelinks` right is granted to the `sysop` group by default. To grant it to another existing group:

```php
$wgGroupPermissions['my-group']['refreshpagelinks'] = true;
```

Native `purge` and `linkpurge` permissions and read access are also required. Anonymous users cannot execute the operation. Read-only mode, blocks and native rate limits are respected.

## Usage

On a current, existing page in Vector 2022, choose **Refresh page links** from the page tools (General). The operation runs in place and shows a dismissible dialog with:

- confirmed completion, pending/unconfirmed work, or an unsuccessful/changed-page result;
- category membership counts before and after;
- categories added and removed;
- a link to reload the page.

A confirmation form and report are available when JavaScript is unavailable. The tool is not offered on special pages, missing pages, diffs or explicitly requested older revisions.

The label in the page tools menu can be changed independently via **MediaWiki:Refreshpagelinks-toolbox** (or a language-specific subpage such as `/de`). The dialog title uses **MediaWiki:Refreshpagelinks**. English and German localization are included.

## Implementation and scope

RPL uses the native `WikiPage::doPurge()`, `updateParserCache()` and `doSecondaryDataUpdates()` methods. The secondary update is nonrecursive, scheduled with PRESEND and the request's freshness timestamp. The matching `LinksUpdateComplete` event is observed, deferred updates are executed, and the page ID and revision ID are checked again. Category memberships are read from the primary database before and after.

Only the selected page is directly refreshed; dependent pages are not recursively refreshed. Extension-specific or background jobs may still be pending. RPL reports native link completion, not completion of every extension or search-index job. Results are snapshots, not a transaction guarantee against concurrent edits. No content or revision is written.

The category report includes up to 100 names each for additions and removals, with total counts if both snapshots contain at most 5,000 memberships. Larger snapshots are explicitly reported as unavailable. These limits affect the report only, not the native refresh.

Action API: `action=refreshpagelinks` accepts a single page title, expected `pageid` and expected `revid`, a POST request and a CSRF token. It applies the same server-side permission and identity checks as the form.

## Verification

- PHP and JavaScript syntax; JavaScript dialog controller test.
- Native MediaWiki 1.47.0 / MariaDB integration tests with intentionally stale category data, queued jobs, multiple namespaces, revision and page identity checks, category differences, authorization (including a registered user without the extension right and rejection of an invalid CSRF token), and configurable menu label.
- Practical installation and dialog test on AufEinWort: the page *Kupfer* changed from 19 to 17 category memberships; two obsolete Wikidata tracking categories were removed, with confirmed native completion and unchanged revision.

Other versions, database platforms and skins have not been independently qualified. The local integration test is restricted to an explicitly enabled disposable database named `uai_refresh_fixture`; never run it on a production wiki. The dialog controller test runs with `node tests/dialog.test.cjs`.

Software design: Klaus Feldmann / AufEinWort. Programming: ChatGPT/Sophos.

[GPL-2.0-or-later](COPYING)
