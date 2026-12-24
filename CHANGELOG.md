# Changelog — Xperience Fusion plugin

Version lives in `xfusion_plugin.php` (header + `XFUSION_PLUGIN_VERSION`). Bump it with every release
and add an entry here. Production runs the commit tagged for the version shown under
*Tools → FUSION Schema Check*.

## 1.4.0

- New `[fusion_executive_dashboard]` and `[fusion_leadership_dashboard]` shortcodes (`includes/fusion-dashboards/`).
- Figures come from ARP, QBR, 1-on-1 and course scoring data of the viewer's organization, per quarter.
- Intelligence sections show the AI syntheses already stored by the QBR and 1-on-1 wizards, each with a link to its source record.
- With company subdomains on, non-administrators can open both dashboards only on their own company's subdomain.
- With company subdomains on, `/executive-dashboard/` and `/leadership-dashboard/` on the main domain move to the company address (`https://<company>.<base>/executive-dashboard/`), the same pattern as `/annual-readiness-plan/`. Super Admin menu links use that address. The company picker opens the chosen company's subdomain.
- Layout follows the client's mockups; sections without data show "—" or what they are still waiting for.
- Sub-role access: every company user can see ARP, QBR, 1-on-1, IRR and ARR. Only the company owner sub-role can add or edit those records. Company owner and executive can open `/executive-dashboard/`, `/leadership-dashboard/` and `/lms-home-screen/`. Leadership can open `/leadership-dashboard/` and `/lms-home-screen/`. Individual can open `/lms-home-screen/`. Dashboard access follows that sub-role only. WordPress role does not add an exception.
- No schema changes.

## 1.3.0 — not yet on production (1.2.0 is live, commit `6e80cce`)

Needs on the Laravel side: companies `slug` column (`database/sql/wp_companies_add_slug.sql`, then
`php artisan companies:backfill-slugs`), `FUSION_API_TOKEN` + matching `XFUSION_API_BEARER_TOKEN` for the
schema check, and optionally `WP_SSO_SECRET` = `XFUSION_SSO_SECRET` for "Open in WordPress".

### Added
- Company URLs: `/{company-slug}/annual-readiness-plan/` (and `annual-readiness-review`, `quarterly-business-review`,
  `individual-readiness-review`, `1-on-1-alignment`); short aliases `/arp/ /arr/ /qbr/ /irr/ /1on1/` still work.
  Non-admins opening an old module page are moved to their company URL.
- WordPress administrators can open and edit every company; a warning banner shows when the company on screen is not theirs.
- One-time sign-in hand-off from the Laravel admin ("Open in WordPress"), enabled only when `XFUSION_SSO_SECRET` is defined.
- `[fusion_core_objects]` shortcode: the Core Operating Objects menu, linking to the visitor's company URLs.
- Tools → FUSION Schema Check: verifies required tables/columns (list kept in Laravel `config/fusion_schema.php`).
- QBR picker: organization-first create for administrators.
- Admin page **FUSION Overview** (wp-admin menu, also `[fusion_admin_overview]` on the front end for administrators): every company's
  ARP/ARR/QBR/IRR/1-on-1 in one place with links to open each record.
- WordPress administrators can view IRR and 1-on-1 read-only (all pairs of the opened company). They cannot create, edit, generate or
  sign, and never see either side's raw preparation; notes only once the meeting has started or finished. Laravel decides this from
  the user's WordPress role, not from any flag sent by the browser.

- **Company subdomains** (`<company>.<base domain>`), **off by default**. One WordPress installation and one database (not
  Multisite): the label in front of the base domain is read as the company's custom URL. The `/{slug}/…` path model keeps
  working as the fallback. Sign-in happens on the main domain only; a one-time token (the same mechanism as "Open in WordPress")
  starts the session on the company subdomain, so no cookie is shared between subdomains. On a company subdomain `wp-admin` and
  `wp-login.php` go back to the main domain, `admin-ajax.php` stays, pages are not cached, and a company address nobody owns
  returns 404. See "Turning on company subdomains" below.
  **Only the course list stays on a subdomain:** a page is served on `<company>.<base>` only if its URL is a row of
  `wp_course_lists` (the same list that drives login/access/branding), one of the five FUSION module pages, or one of the
  branded paths `get_company_info()` already knows (`/resources/resource-menu/`, `/lms-home-screen/`, `/account/`, `/start-here/`,
  `/leader/`, `/individual-contributor/`, `/topics/dependability/`, `/user/<login>/`). Anything else (blog, marketing, unlisted
  pages) redirects to the same path on the main domain. Adjust with the `xfusion_tenant_page_allowed` filter.
  The reverse also holds: one of those company pages opened on the **main domain** by someone who has a company is redirected to that
  company's subdomain (same path and query, signed in by the one-time token). WordPress administrators are exempt; they browse every
  company from the main domain. Visitors who are signed out, or have no company, are not redirected.

### Known / before going live
- TEMP: the no-access redirect to `/resources/resource-menu/` is commented out in the ARP, ARR, QBR and IRR pickers
  (`*-picker.php`, search "TEMP: no-access"). Re-enable it for production.

### Fixed
- ARP Step 5: Executive Owners were blanked when saving without touching the form; a lone or comma-separated owner id loads again.
- Module tables keep their bottom border on the last row.
- Removed leftover debugging from the ARP AI review (`arp-ai-review-service.php`, commit `e8edc5e`).
- `get_company_info`: no undefined `$limit` for pages outside the course list; the answer for a course-list page no longer warns about a missing `company_url`.

### Changed (no behaviour change)
- `xfusion_plugin.php` is now only the header, the constants and the loader. Its contents moved to `includes/`:
  `company-detect.php` (page script), `company-info.php` (the `get_company_info` AJAX call, split into small functions),
  `password-hashing.php`, `search-homepage.php`, `leadership-checkbox-shortcode.php`.
  `get_company_info` was checked against the old version over ~466,000 generated cases (course-list or not, signed in or out,
  roles, access, tags, entries, progress links) with identical answers.
- XML-RPC is switched off (`security-hardening.php`; turn back on with the `xfusion_disable_xmlrpc` filter).
- FUSION Overview shows form submissions whose course progress could not be recorded.
- The plugin reports its version into `wp_options` (`plugin-version-report.php`), so the Admin > System check page in Laravel can compare it with the version it expects.

### Fixed (later)
- The administrator warning bar no longer covers the end of the page or other bottom-fixed bars (the page gets room for it; those bars are lifted by its height).

- The WordPress admin bar is hidden on a company subdomain (`xfusion_show_admin_bar_on_company_host` turns it back on there).

### Added (later)
- A person who moves to another company starts afresh there: the form page, the gauges and AI insights, the profile course/tool lists and the 1-on-1 evidence read only the entries of the company they are in now (`xfusion_entry_current_company_sql()` in `entry-company-stamp.php`). Their old entries stay with the old company. Laravel swaps their LearnDash progress per company on the move.
- Every new Gravity Forms entry is stamped with its author's company (entry meta `xfusion_company_id`, `entry-company-stamp.php`), so a person who moves to another company leaves their entries with the old one. Needs `database/sql/wp_xfusion_company_memberships.sql` on the Laravel side.
- Settings → FUSION System Version: the version of the whole system (not the plugin), set by hand, with the date of the last change kept
  automatically; `[xfusion_system_version]` (`prefix="v"`, `date="1"`) shows it in Elementor or anywhere. Laravel's System check shows the same number.

## Turning on company subdomains

Nothing changes until `XFUSION_TENANT_BASE_DOMAIN` is defined. Do it per environment, after the checks below.

1. **Check the data** (Laravel server): `php artisan companies:check-slugs`. Every company needs a custom URL that works as a web
   address (lowercase letters, digits and dashes, at most 63 characters, not `www`/`admin`/`sandbox`/…). Fix in the company form,
   or clear the URL and run `php artisan companies:backfill-slugs`.
2. **DNS and SSL:** a wildcard DNS record `*` to the WordPress server and a certificate that covers it.
   Production `*.xperiencefusion.com` (e.g. behind Cloudflare). A wildcard certificate covers one label only, so the sandbox
   (`sandbox.xperiencefusion.com`) needs its own: either explicit test subdomains created in cPanel (AutoSSL issues each one) or a
   separate wildcard for `*.sandbox.xperiencefusion.com`.
3. **wp-config.php** (WordPress):
   ```php
   define('XFUSION_TENANT_BASE_DOMAIN', 'xperiencefusion.com');          // production
   define('XFUSION_TENANT_BASE_DOMAIN', 'sandbox.xperiencefusion.com');  // sandbox
   define('XFUSION_SSO_SECRET', '...');  // same value as WP_SSO_SECRET in Laravel's .env; required for the hand-over
   ```
   Do **not** define `COOKIE_DOMAIN`: sessions stay per host on purpose.
4. **Laravel `.env`:** `WORDPRESS_TENANT_BASE_DOMAIN=` the same base domain (links then use `https://<company>.<base>/…`),
   then `php artisan config:clear`.
5. **Test with two companies** (one leader, one outsider): open `<company>.<base>/annual-readiness-plan/` while signed out (must go
   to the main-domain login and come back signed in), then as an outsider (must land on their own company), then
   "Open in WordPress" from the Laravel admin, then log out from a company subdomain.
6. **Page cache / CDN:** do not cache company subdomains (the plugin sends no-cache headers and `DONOTCACHEPAGE`, but confirm
   the cache plugin or CDN honours them and keys by host).

To turn it off again, remove the constant from wp-config.php (and the `.env` value): links return to the path model.

Known limits: a person belongs to one company (the `company` user meta), so there is no chooser yet; logging out on the main
domain does not end sessions already created on company subdomains (log out on the subdomain); fonts/assets are still served from
the main domain, so a CDN or server rule may need `Access-Control-Allow-Origin` for fonts.
