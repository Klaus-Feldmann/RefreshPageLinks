# RefreshPageLinks 0.5.0 — 2026-12-28

- Standalone durable browser batch controller: 100, 250, 500 or 1,000 pages per confirmed run (default 1,000). Server enforces these four values.
- Server-side packages: at most 100 pages; stop starting new pages after 8 seconds, not a hard per-page deadline. Persist claims and results, pause after a package, resume on reopening the root page, explicit closure and paginated detailed outcomes with per-page duration.
- Exact preview hash checked before plan creation; no silent truncation, automatic replay or retry of uncertain operations. An old in-flight claim is never automatically repeated.
- Two new tables: run MediaWiki maintenance update and rebuild localization cache after deploying. No UAI or MCP update required. Native single-page API, CLI and UAI 5,000-page cap are unchanged.
- Verified on isolated MediaWiki 1.47.0 / MariaDB, with and without UAI/Class. Actual 1,000-page partial run (10 packages), pause/resume, 1,000 stored outcomes. JavaScript controller simulations passed. AufEinWort production browser scope selection, explicit continuation and actual category removals were exercised by the administrator. Complex-page performance, uninterrupted large browser runs and other database engines are not qualified.

# RefreshPageLinks 0.4.1 — 2026-12-28

- Interactive limit of 1,000 pages including the root. Oversized selections offer an explicit 1,000-related-page partial plan without the root; confirmation of the exact preview is still required.
- Partial reports identify the omitted root and remaining members. No automatic continuation or retries.
- UAI 5,000-page maintenance limit, CLI, rights and database schema unchanged.

# RefreshPageLinks 0.4.0 — 2026-12-27

- Optional server-side scope selection for UserAI 0.6.3 and later, using the same single-page refresh API.
- Up to 5,000 pages (including the root for a complete selection). An oversized selection requires an explicit decision; an approved partial selection contains 5,000 related pages without the root. No automatic continuation.
- Browser scope limit of 500 pages and maintenance CLI behavior unchanged.
- No database migration or mandatory new dependency.

# RefreshPageLinks 0.3.0 — 2026-12-27

- Scope selection and read-only preview in the page tool: current page, subpages, direct category members and optional direct Class 0.3.0 members.
- Related pages before the root; the current page is refreshed only after all related updates have been confirmed.
- Sequential single-page API requests, progress, stop after the current request, explicit per-page results, and bounded selection (500 pages including root).
- Existing single-page web/API behavior and 0.2.0 maintenance script retained. No schema update or new required extension.
- Verified on the isolated MediaWiki 1.47.0 / MariaDB API fixture, with and without Class; JavaScript controller tests pass. Production UI verification pending.

# RefreshPageLinks 0.2.0 — 2026-12-27

- Administrative maintenance script for namespace-based batch processing and optional category/member selection.
- Dry run, verbose per-page reporting, inclusive start page ID and limit; optional recursive category selection with deduplication.
- Same verified native refresh path as the web tool, with revision checks, category differences and distinct completion statuses.
- No new database tables or schema update. Web permissions and API behavior unchanged.

# RefreshPageLinks 0.1.0 — 2026-12-26

Initial public release.

- Targeted, nonrecursive refresh of native derived page data without a content edit.
- Page tools integration and a dismissible result dialog; confirmation form without JavaScript.
- Confirmed native link-update status, category membership differences and revision checks.
- Independent configurable system message for the tools label, German and English.
- Separate permission (administrators by default), native access checks, POST and CSRF protection.
- No additional extension or database migration required.

The runtime is identical to the initially installed 0.1.0 package. The public release adds documentation and release-verification checks. Tested on MediaWiki 1.47.0 / MariaDB and on AufEinWort.
