# Auto CSP Manager — Release Checklist

**Version:** 1.2.0
**Prepared:** 2026-11-19 · **Release candidate verified:** 2026-11-20
**Git commit:** `ab4697e5adca92cfe704bf307bfc63ae91b71917` (branch `main`)
**Status:** release candidate built and verified. Not published. No tag.

---

> **1.3.0 note.** The branded presentation layer described below was replaced in 1.3.0 by
> wp-admin's own components (`.nav-tab`, `.notice`, `.postbox`, `.form-table`, `.widefat`,
> `.button`). `assets/brand/` and the four stylesheets no longer exist; `assets/css/admin.css`
> is the only stylesheet. The build allowlist and asset checks were updated to match. See
> `readme.txt` for the 1.3.0 changelog.

## 1. What is in this release

A presentation-layer release. The policy engine, the scanner, the report endpoint, the
header writer and the database schema are unchanged from 1.1.0.

* All administration screens redesigned against the approved brand identity.
* The old Overview screen split into **Dashboard** and **Settings**.
* Screens reordered to follow the job: Dashboard, Scanner, Policy, Reports, Settings.
* Status no longer conveyed by colour alone — every status carries a word and a shape.
* Policy editor groups its fourteen rules by how much damage getting them wrong does.
* Real scan progress, announced to screen readers.
* Proper empty states, an accessible confirmation dialog, and responsive layouts.
* Repository reorganised for release: `assets/js/`, `languages/`, `.gitignore`,
  `.distignore`, and a reproducible build script.

Full detail is in `readme.txt` (user-facing) and `AUDIT.md` Phase 6 (engineering).

## 2. Security review

Reviewed against the production source, not assumed from the previous report.

| Control | Finding |
| --- | --- |
| Capability checks | `manage_options` on all six menu pages, the report-action handler, the bulk handler and the AJAX stepper |
| Nonces | `check_admin_referer()` on all six `admin_post_*` handlers and both report paths; `check_ajax_referer()` on the scan stepper |
| SQL | 30 `$wpdb` call sites; every value goes through `prepare()`. Only table names (from `$wpdb->prefix`) and generated placeholder strings are interpolated |
| Output escaping | PHPCS reports zero `EscapeOutput` errors; every variable reaching the alert helper is escaped at the call site |
| REST endpoint | `permission_callback => __return_true` — required, since browsers post CSP reports unauthenticated. Hardened by a mode gate, a body-size cap, a per-client per-minute rate limit, JSON validation and a per-request report cap. Reports can never alter the policy |
| File operations | Theme scan skips symlinks, confines every path with `realpath()` under the theme root, caps file size at 2 MB and allows only a fixed extension list |
| SSRF | Crawl targets are built from the site's own permalinks, never from user input. `redirection => 0`, hops followed by hand, maximum 3, non-HTTP(S) schemes rejected, off-site redirects refused |
| CSP default | Ships as `Content-Security-Policy-Report-Only`. Verified on a clean install |
| Plugin screens | Always exempt from the policy, so an owner cannot lock themselves out |
| Uninstall | Drops the table, deletes all 8 options, clears transients and rate-limit rows, unschedules cron — per site on multisite. Verified empty afterwards |
| Multisite | Integration suite passes under `WP_MULTISITE=1` |

### Accepted risks

* **No private-IP deny-list on the crawler.** Deliberate, carried forward from the 1.1.0
  audit (finding F-H): the crawler only fetches the site's own permalinks, and a staging,
  Docker or intranet install legitimately lives on a private address.
* **`'unsafe-inline'` in the default policy.** Deliberate, documented in `readme.txt`:
  WordPress core, most themes and most plugins print inline code. Removing it by default
  would break most sites on activation.
* **The report endpoint is public.** Inherent to CSP reporting. Mitigations above.

## 3. Test results

Re-executed on 2026-11-20 against the committed source at `ab4697e` (exported with
`git archive`, so the toolchain ran on exactly what is committed). Docker, `php:8.3-cli`,
MariaDB 10.11, WordPress 7.1.5.

| Check | Result |
| --- | --- |
| `php -l`, 26 files | **Pass** |
| PHPCS, WordPress standard, errors | **Pass — 0 errors**, 12 files |
| PHPUnit unit | **Pass — 145 tests, 292 assertions** |
| PHPUnit integration | **Pass — 45 tests, 154 assertions, 1 skipped** |
| PHPUnit integration, multisite | **Pass — 45 tests, 154 assertions, 1 skipped** |
| `node --check assets/js/admin.js` | **Pass** |
| `bash -n` on all three shell scripts | **Pass** |

The skipped test is `A foreign policy is detected and recorded`, which cannot run under
CLI. It was instead verified by hand against a live site — see below.

### Verified on a clean WordPress, installed from the 1.2.0 ZIP

Installed from `build/auto-csp-manager-1.2.0.zip` on a WordPress with no bind mount, so
the plugin arrived through the package exactly as a user would receive it. WordPress
reported version 1.2.0 and the path was `wp-content/plugins/auto-csp-manager/` with no
nested directory.

Exercised: install, activate, dashboard, full AJAX scan to completion with results saved,
all fourteen policy directives present and a policy edit verified through to the live
`Content-Security-Policy-Report-Only` response header, the wildcard block-conflict panel
with narrow-and-block, report allow / block / ignore and a bulk action, settings save
with both client-side and server-side validation (a retention of 400 was clamped to 365
by the server), deactivate, reactivate, and uninstall.

After uninstall: every `acsp_*` option gone, `wp_acsp_reports` dropped, plugin directory
removed.

No PHP notices, warnings or fatals were logged at any point (`WP_DEBUG_LOG` was on and
`debug.log` was never created). No browser console errors. No same-origin request
failures; all seven plugin assets returned 200 and cache-bust on `?ver=1.2.0`. The only
failing requests were to `secure.gravatar.com`, which is WordPress's own avatar fetch and
fails because the test container has no outbound internet.

Responsive: zero horizontal overflow at 390 px, 768 px and 1440 px on all five screens.
The dashboard refinement is present in the package and renders — page surface
`rgb(247, 247, 245)`, status headline 32 px against 24 px statistics (a 1.33 ratio).

## 4. The two previously outstanding manual checks

| Check | Result |
| --- | --- |
| Header collision with a host that sends its own CSP | **Pass.** With a second `Content-Security-Policy` injected ahead of the plugin, both headers appeared on the response, the plugin recorded the collision in `acsp_foreign_csp`, and the Dashboard showed the warning naming the offending header |
| Behaviour behind a full-page cache | **Ran, and it found a real limitation.** See below |

### Full-page cache: measured behaviour

Tested with WP Super Cache 1.12 in its default PHP caching mode.

* Cache **miss**: the response carried `Content-Security-Policy-Report-Only`.
* Cache **hit**: the response carried **no CSP header at all**.

WP Super Cache stores a snapshot of the response headers and replays it on a hit; that
snapshot did not include the CSP header. A cached page is served without running
WordPress, so any cache that does not store and replay the header will serve visitors
with no policy. Caches that write a plain HTML file served directly by the web server,
and most CDNs, behave the same way.

This is not a regression and not specific to 1.2.0 — it is inherent to page caching — but
it materially affects the protection a site actually receives, so `readme.txt` now states
it plainly instead of the previous, weaker wording about a "stale header". **No code change
was made for this**: the correct fix is to send the header from the web server or CDN, or
to integrate with individual cache plugins, and neither belongs in a packaging release.

### Fixed: the Dashboard now reports delivery, 2026-11-20

The gap recorded above — a Dashboard that could report a policy as enforced while cached
visitors received none — has been closed. `ACSP_Delivery` separates two different things
and never conflates them:

* **Signals.** Local, cheap evidence that something could be caching pages: the `WP_CACHE`
  constant, an `advanced-cache.php` drop-in, or one of nine caching plugins that announce
  themselves with a constant. Extensible through the `acsp_cache_signals` filter for hosts
  that cache outside WordPress. A signal proves a cache exists, never that it drops the
  header.
* **A probe.** After a scan the plugin requests `home_url( '/' )` over HTTP the way a
  visitor would, with no cookies and no cache-busting, and looks for the header its own
  mode should have produced. When the header is missing it asks again with a one-off query
  string, which a cache cannot answer from store, to separate "a cache is dropping it"
  from "it is not being sent at all".

Four states result, and the Dashboard says only what is true of each:

| State | Dashboard |
| --- | --- |
| Policy disabled | Nothing — there is nothing to deliver |
| Verified arriving, or no cache signals at all | Nothing |
| Signals present, delivery unconfirmed | Warning, stating plainly that it is unconfirmed |
| Confirmed missing | Error, naming what was measured |

In the last two states the protection-status sentence is qualified, so the screen no longer
claims enforcement is effective for people it cannot vouch for.

A cache that replays the header correctly produces **no** warning, verified live: with
WP Super Cache installed and all three signals present but caching switched off, the probe
confirmed delivery and the Dashboard stayed clean.

What it still cannot see: the probe is a loopback request and reaches the origin. A CDN is
a separate hop the origin cannot observe. The Dashboard copy and `readme.txt` both say so
rather than implying the check covers the edge.

## 5. Packaging

Built by `bin/build-release.sh`, which copies an explicit allowlist rather than excluding
a denylist, so an unlisted new file fails the build instead of silently shipping.

The script refuses to continue unless: the plugin header, `ACSP_VERSION` and the readme
stable tag agree; a changelog entry exists for the version; every `require_once` in the
bootstrap resolves inside the package; every asset referenced by the code is present,
no development file is present; and
every staged PHP file parses. It refuses to overwrite an existing artefact without
`--force`.

### The 1.2.0 artefact

Built on 2026-11-20 from commit `ab4697e`, after the dashboard refinement. The artefact
that shipped before that refinement (`6e94c96e…0391dc5`, 87,986 bytes) is superseded and
must not be published.

> **This artefact is now stale too.** It predates the delivery-check work described in
> section 4. Rebuild with `bin/build-release.sh --force` and record the new checksum
> before publishing.

| | |
| --- | --- |
| Path | `build/auto-csp-manager-1.2.0.zip` |
| Size | 89,886 bytes |
| Files | 22 (plus 7 directory entries) |
| SHA-256 | `252a32e8a796c0d777ea1569c2f7b80a2091235f36c95fd3e7e52ba53cc7e970` |
| Built | 2026-11-20T07:16:07Z |
| Source commit | `ab4697e5adca92cfe704bf307bfc63ae91b71917` |

### A note on reproducibility

The build is **reproducible in content but not byte-identical**. Rebuilding the same
commit produces a different SHA-256, because a ZIP stores each entry's modification time
and the archive therefore embeds the moment it was built. Verified by rebuilding and
comparing: every per-file CRC matched exactly, and only the timestamps differed.

So the checksum above identifies *this* artefact, not the source. To confirm an artefact
matches the source, compare file CRCs or extract and diff against the commit; do not
expect a rebuild to reproduce the hash. Making the build bit-for-bit deterministic would
mean normalising mtimes (for example `TZ=UTC` with a fixed timestamp from the commit
date) — worth doing if reproducible builds become a requirement, but it is not one today.

See section 6 for installation.

## 6. Installation

1. **Plugins → Add Plugin → Upload Plugin**, choose the ZIP, install, activate.
2. The plugin starts in **Report only** mode. Nothing on the site is blocked.
3. It opens on the Scanner and runs a first scan of the database and theme.
4. Use the site normally for a few days, then review **Reports** and decide each entry.
5. When no new reports arrive, switch the mode to **Enforce** on **Settings**.

Requires WordPress 5.8 or later and PHP 7.4 or later.

**If the site uses a full-page cache or a CDN, read section 4 before relying on the
policy.**

## 7. Rollback

The release changes no database schema, so rolling back is safe and needs no migration.
`ACSP_DB::DB_VERSION` is `'1'` in both 1.1.0 and 1.2.0.

* **Preferred:** Plugins → deactivate → delete, then upload the 1.1.0 ZIP and activate.
  Deactivating stops the header immediately; settings, policy and reports are preserved
  because they live in options and a table that deactivation does not touch.
* **Fastest mitigation, no rollback:** set the mode to **Report only**, or **Disabled**,
  on the Settings screen. This stops the policy from blocking anything within one page
  load and does not require touching files.
* **If the admin is unreachable:** rename or delete
  `wp-content/plugins/auto-csp-manager/` over SFTP. WordPress deactivates a plugin whose
  files have gone, and the header stops. Stored data survives for when it is restored.
* **Do not** use *uninstall* to roll back: `uninstall.php` drops the reports table and
  deletes every option, which discards the allow/block/ignore decisions.

Purge any page cache after a rollback, for the reason in section 4.

## 8. Outstanding before publishing

- [x] **Initialise Git and make the first commit.** Done — `ab4697e` on `main`, 76 files.
- [x] **Rebuild the artefact from the committed source.** Done — see section 5.
- [x] **Verify the artefact on a clean WordPress.** Done — see section 3.
- [ ] Review and approve the artefact and this checklist.
- [ ] Confirm the WordPress.org assets (banner, icon, screenshots) separately — they live
      in the brand kit and are not part of the plugin ZIP.
- [ ] Decide whether the cache limitation in section 4 warrants a Dashboard warning before
      release, or is acceptable as a readme note for 1.2.0.
- [ ] Decide whether a release tag is wanted, and on what name. None exists.

### Known limitations carried into 1.2.0

| Limitation | Status |
| --- | --- |
| A full-page cache can serve pages with no CSP header | Inherent to page caching, still true. The Dashboard now detects and reports it instead of implying protection — see section 4 |
| Crawler has no private-IP deny-list | Accepted since 1.1.0 (F-H). Crawler only fetches the site's own permalinks |
| `'unsafe-inline'` in the default policy | Accepted. Removing it by default would break most sites |
| Report endpoint is publicly reachable | Inherent to CSP reporting. Rate-limited, size-capped, cannot alter policy |
| Build is not byte-reproducible | Content reproducible, checksum is not. See section 5 |
| One integration test skipped under CLI | `A foreign policy is detected and recorded`. Verified by hand instead |

## 9. Sign-off

| | |
| --- | --- |
| Code review | Complete |
| Security review | Complete, with the accepted risks in section 2 |
| Automated tests | Complete, all passing |
| Live verification | Complete, from the built ZIP |
| Packaging | Complete, reproducible |
| Artefact built from committed source | Complete — `252a32e8…cc7e970` |
| Artefact verified on a clean WordPress | Complete |
| Published | **No.** Awaiting approval |
| Tagged | **No.** No tag exists |

## 8. WordPress.org submission (1.3.0)

Everything the directory needs is in the repository; nothing here ships inside the plugin ZIP.

**Listing assets** — `.wordpress-org/` (excluded from the ZIP by `.distignore` and the build script):

| File | Purpose |
|---|---|
| `banner-1544x500.png`, `banner-772x250.png` | Directory header banner (retina and standard). |
| `icon-256x256.png`, `icon-128x128.png`, `icon.svg` | Plugin icon. |
| `screenshot-1.png` … `screenshot-6.png` | Match the numbered captions in `readme.txt` → `== Screenshots ==`. |

**Before uploading**

- [ ] Replace `ACSP_ORG_USERNAME` in `readme.txt` (`Contributors:`) with the WordPress.org username that will own the plugin. The build script refuses to package while the placeholder is present.
- [ ] Confirm `Tested up to:` against the WordPress release the plugin was last exercised on.
- [ ] `bash bin/build-release.sh` → `build/auto-csp-manager-1.3.0.zip`.

**First submission** (new plugin)

1. Log in at https://wordpress.org/plugins/developers/add/ and upload `build/auto-csp-manager-1.3.0.zip`. The slug requested is `auto-csp-manager`.
2. The review team replies by email, typically within a few days to a few weeks. Answer from the same address; they often ask for small changes before approval.
3. On approval, the SVN repository is created. Commit the plugin files to `trunk/`, tag `1.3.0`, and copy `.wordpress-org/*` into the top-level `assets/` directory of the SVN repository (not under `trunk/`):

        svn co https://plugins.svn.wordpress.org/auto-csp-manager acsp-svn
        cp -R <unzipped plugin>/. acsp-svn/trunk/
        cp .wordpress-org/* acsp-svn/assets/
        svn add --force trunk assets
        svn cp trunk tags/1.3.0
        svn ci -m "1.3.0"

**Later releases** — bump `ACSP_VERSION`, the plugin header and `Stable tag`, add a changelog entry, rebuild, then commit to `trunk/` and tag; replace files in `assets/` only when they change.
