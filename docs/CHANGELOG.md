# Changelog

## 1.9.1 (2026-10-07)

- **Venue addresses link to Google Maps.** On event pages, event cards and series pages, the venue's address links to a Google Maps search for it. The venue page's "View on OpenStreetMap" link, which needed coordinates, is now "View on Google Maps" and needs only an address. Both open in a new tab. It is a link, not an embedded map: no API key, and nothing is sent to Google unless the visitor follows it.
- **The venue line on event pages includes the country**, as the venue page already did ("300 Rue Quatá, São Paulo, Brazil"). Empty parts are left out, so a venue without a state or postal code shows no trailing comma (1.8.0 printed "São Paulo,").
- Markup: `.skm-events__venue-address` now holds a link, with a `.screen-reader-text` "(map, opens in a new tab)". `Links::map()` takes the address parts instead of latitude and longitude.

## 1.9.0 (2026-10-06)

This release removes the dependency on ACF and on the theme, and fixes registration, browsing, caching and timezone behaviour found in a 2026-10-06 audit. Stored data keeps its format: post IDs, slugs, URLs, settings, category colours and registrations carry over without re-saving anything.

### Upgrade notes

**What runs automatically after updating**

1. **Registrations table, schema version 3.** On the first request after the update (front end or admin), the plugin widens the unique key from `(event_id, email)` to `(event_id, occurrence_key, email)`, adds the `mail_status` and `updated_at` columns, and creates the `{prefix}skm_event_rsvp_limits` table the abuse limits use. The new version number is recorded only after `SHOW COLUMNS` and `SHOW INDEX` confirm the result. If the upgrade fails, the error is logged, administrators see a notice, and it is retried on the next request. No registration row is deleted or changed; existing rows remain whole-event registrations.
2. **One-time re-index of every event.** The query index (`_skm_*` post meta) is rebuilt in batches: 50 events on each wp-admin page load and 200 on each WP-Cron run, chained until finished. While the work is pending, each request schedules the WP-Cron event on `init`, so it finishes without anyone opening wp-admin. It reads the fields and writes only the derived `_skm_*` rows; no field is changed. It also indexes events that never had index rows. Progress is kept in `skm_events_reindex_cursor`; completion is recorded in `skm_events_maintenance_done` (`2`, autoloaded) and the timezone the index was built in in `skm_events_index_tz`.
3. **Removal of never-expiring cache rows.** 1.8.0 stored query cache entries with no expiry when Cache duration was 0. The same batches delete this plugin's own `_transient_skm_ev_*` rows that have no expiry row, up to 500 per batch. No other transients are touched. Sites with a persistent object cache have none of these rows.
4. **Cache.** Cache keys now carry a data version, so results cached by 1.8.0 are not read after the update.

Script and stylesheet URLs change with the version number, so browsers fetch the new files.

**Going back to 1.8.0**

Restore the database backup taken before the update together with the 1.8.0 files (a matched code-and-database restore); export registrations received since then first (Events → RSVPs → Export CSV). Swapping only the files is not supported: 1.8.0 needs ACF, counts per-date registrations as whole-event ones, and its installer records schema version 1 even when it cannot re-add its old unique key `(event_id, email)`, which fails once one address holds two dates of one event. If a files-only swap is unavoidable, it is safe only with ACF Pro active and no per-date rows (`SELECT COUNT(*) FROM {prefix}skm_event_rsvps WHERE occurrence_key <> ''` is 0); tested that way on a disposable copy, and updating to 1.9.0 again restores the 1.9.0 schema with every row kept. Do not delete or merge per-date rows to make the old key fit.

**Changes site owners may notice**

- **The registration form now appears on event pages.** Every published, scheduled event with Enable RSVP on shows the form (1.8.0's built-in event template never displayed it). Check which events have RSVP enabled.
- **Virtual notes are now shown publicly** on the event page with the virtual details (1.8.0 stored them but did not display them). Review existing virtual notes.
- **Events archive page now takes effect.** If the setting was already chosen (it had no effect in 1.8.0), `/program-events/` now redirects to that page with a temporary redirect (302, because the setting can change), and the page shows its content plus the full calendar. With "Use The Events Calendar's URLs" on, `/events/` keeps showing the calendar.
- **Default venue and Default organizer** are now pre-selected on new events, but only while that venue or organizer is published. A trashed, drafted or deleted default is skipped, and Events → Settings marks it as not published beside the setting. Existing events are not changed.
- **Venue, organizer and series pickers list only posts the editor may read**: published ones, plus drafts, pending, scheduled and private posts where WordPress's `read_post` allows. Contributors and Authors no longer see other users' drafts or private posts. A link already stored on an event is kept on save and shown to users who may not read it as "#ID (not available to you)".
- **Venue pickers show each venue's address** (street, city, state): the event's Venues list, a series' Venue and the Default venue setting read "Acme Corp — 10 North Rd, Albany, NY", so one organisation's several locations can be told apart, and the filter box matches addresses too. A venue without an address shows its name only. A password-protected venue's address is shown only to users who may edit that venue.
- **Only published venues, organizers and series appear publicly.** A draft, private, scheduled or trashed one linked to an event is left out of event pages, calendar views, JSON-LD, REST, the feed and the confirmation email. A password-protected venue, organizer or series page shows the password form instead of its details; elsewhere it is shown by name only.
- **Registration limits.** One connection (`REMOTE_ADDR`) can submit at most 10 registrations in 10 minutes; more get "Too many attempts. Please wait a few minutes, then submit the form again." and nothing is saved. One email address receives at most 3 confirmation emails in 24 hours, site-wide; later registrations are still saved with email status "Not sent (daily limit for this address)". Answers have size limits (name and email 200 characters, text and email questions 500, long text 5000) and a longer submission is refused, never shortened.
- **The form no longer shows "N places remaining".** It says "Only a few places left." when 10 or fewer remain and nothing otherwise, because an exact count revealed whether an address was already registered.
- **Events → All Events** shows Start and End in each event's own timezone (with the zone abbreviation when it differs from the calendar's) and has an Event Category filter (`?skm_event_category=<slug>`). Core's "All dates" filter still uses the publish date.
- **Excerpts are the plugin's own.** Cards, JSON-LD, REST and the feed use the event's manual excerpt, else the first 55 words of its content, as plain text. The theme's `excerpt_more` link (for example Twenty Twenty-One's "Continue reading") no longer appears as raw HTML on cards, and password-protected events have no excerpt instead of "There is no excerpt because this is a protected post."
- **The `.ics` feed is served at `/skm-events.ics` with no redirect**; 1.8.0 under a trailing-slash permalink structure redirected it (301) to `/skm-events.ics/`, which some calendar clients do not follow.
- **Settings stored as off are honoured.** With ACF active, 1.8.0 treated a switched-off value as missing and used the "on" default. Now an event's **Send confirmation email** turned off sends no email, and **Expose plugin REST routes** turned off removes the `skm-events/v1` routes.
- **Numeric settings are clamped** wherever they are used: Events per page 1 to 100, Recurrence horizon 1 to 60 months, Cache duration 0 to 604800 seconds. A stored value outside the range is used at the nearest limit and shown with a note on the settings screen.
- **Cache duration 0 now turns the cache off.** Nothing is read from or written to the cache.
- **Timezones.** The calendar timezone is the plugin's Default timezone, else the WordPress timezone, including a fixed UTC offset such as `+05:30`. 1.8.0 used America/New_York whenever the WordPress setting was a UTC offset rather than a named zone (and, without ACF, it could not read the Default timezone), and its browse state ("today", the current month and week, Today links) always used New York. Events without a valid timezone of their own now resolve to the calendar timezone. An imported value PHP cannot read, such as `UTC+8`, is ignored in the same way; the stored value is kept.
- **Registration closes when the event starts** when no close date is set. 1.8.0 left it open with no end. With per-date registration, each date closes when it starts.
- **Draft, private, scheduled-for-later, canceled, postponed and password-protected events refuse registrations**, including submissions from an old cached page. Canceled and postponed events show a closed or paused notice. Password-protected events show the form only after the password is entered.
- **Visitor messages after registering are neutral.** A new registration and a repeat registration with the same email both show "Thank you — your registration for <event> has been received." The message no longer promises an email. A full event says so to everyone and adds "If you registered earlier, your place is unaffected."
- **The RSVP CSV export has new columns:** `date`, `updated` and `email_sent` were added (order: name, email, date, status, registered, updated, email_sent, source, then the questions). Spreadsheets or mail merges that rely on column positions need updating. A trailing `other_answers` column appears only when some registration has answers that match no current question. The file starts with a UTF-8 byte-order mark, so Excel reads names and the dates' dashes correctly. Every cell, including the header row of question labels, that starts with `=`, `+`, `-`, `@`, a tab or a carriage return is prefixed with an apostrophe.
- **"Delete all migrated events" only removes events migrated from this site's TEC data.** Hand-created events, events migrated from another site and items with no recorded source are kept. 1.8.0 deleted every event that had a TEC source ID.
- **Theme templates.** A theme's generic `taxonomy.php`, `archive.php`, `single.php` or `index.php` no longer replaces the plugin's calendar and event pages. Block themes now show the plugin's pages inside the theme's own header and footer template parts. SKM-specific theme templates (`single-skm_event.php`, `archive-skm_event.php`, `taxonomy-skm_event_category.php`, ...) still win.
- **Site search** (`?s=`) on the event or term archives now shows the theme's search results instead of the unfiltered calendar.
- **The editor.** Events, venues, organizers and series are edited in the plugin's own Details box (same tabs and fields as before), in both the block editor and the Classic Editor. ACF's field boxes are no longer shown for these fields. The Google Maps API key setting is no longer shown; a stored key is kept.

**Deactivating ACF after updating**

ACF is no longer needed by SKM Events. Its fields are read from the same post meta, term meta and `options_*` rows ACF wrote, so nothing has to be re-saved.

1. Update and let the automatic work finish. `wp skm-events reindex --dry-run` should report `0 event(s) to index, 0 never-expiring cache row(s) to remove.`
2. Check the theme and other plugins for ACF use. A theme that calls `get_field()` on SKM fields, or uses ACF for its own fields, needs ACF to stay active, or must switch those calls to `\SkmEvents\Fields\FieldStore::get()` (see the README).
3. Deactivate ACF. Calendars, editing, settings, colours, registration and migration keep working. Reactivating ACF later changes nothing.

**When WP-Cron is disabled**

If `DISABLE_WP_CRON` is set and no system cron calls `wp-cron.php`, the re-index only advances on wp-admin page loads (and, after a timezone change, by one batch at the end of the request that made it). A timezone settings change (`timezone_string`, `gmt_offset` or the plugin's Default timezone) re-indexes only when the effective fallback timezone actually changes. With no admin visits, run this once after updating, and again after such a change:

```
wp skm-events reindex --all
```

Until the re-index finishes, the list view and REST API can omit or misplace events near the edges of their date window. Month, week and day views are not affected.

### Security

- **Relation pickers** (event Venues, Organizers and Series, a series' venue and organizer, the Default venue and Default organizer settings) could list other users' drafts and private posts, and saving accepted the ID of any post. They now list only posts the current user may read (published, plus drafts, pending, scheduled and private posts per `read_post`). Saving refuses a newly added ID of the wrong post type or one the user may not read. A link already stored on the post is kept on save; to users who may not read it, it is shown only as "#ID (not available to you)". The events list's Venue and Series columns show only titles the viewer may read.
- **Public output of related posts.** Event pages, calendar views, JSON-LD, REST, the feed and the confirmation email's "Where:" line name only published venues, organizers and series (`Links::related()`). Password-protected venue, organizer and series pages, and the venue and organizer partials, printed every field; they now show the password form (pages) or the name only (partials).
- **REST and password-protected events.** The REST API returned the public video URL and registration URL of password-protected events, and echoed unknown stored `status` and `provider` values. A protected event now returns an empty excerpt, no venues, organizers or series, `virtual.provider` `none`, and empty `public_video_url` and `registration_url` — for every requester, including a visitor who has entered the password, so no REST or feed response depends on the password cookie and the preview's `Cache-Control: public` cannot let a shared cache serve protected text. `status`, `virtual.mode` and `virtual.provider` are always one of the field's choices.
- **Toolbar KSES allowance.** The `wp_kses_allowed_html` widening that lets the shortcode's toolbar forms through a `the_content` kses filter stayed active after a render, so an Author could store a credential-phishing form (for example through a REST batch whose first request rendered `[skm_events]`). It now applies only while a front-end page runs `the_content`: never on save (`content_save_pre`), in a REST request or in wp-admin, and `<input>` types are limited to `search`, `hidden` and `checkbox`.
- **Public registration endpoint.** It sent unlimited confirmation emails and accepted answers of any size. It now has a per-client limit (10 nonce-valid submissions per 10 minutes per `REMOTE_ADDR`; forwarded-for headers are not trusted), a per-address mail limit (3 confirmations per 24 hours, site-wide; later registrations are saved with `mail_status` `throttled`), and size limits (name and email 200 characters, text and email answers 500, long text 5000, dropdowns only their configured choices). Over-long submissions are refused with "Some answers are too long. Please shorten: <fields>." and nothing is stored or mailed. Each use of a limit is reserved atomically in the database under a per-key MySQL named lock, so simultaneous requests can neither exceed a limit nor lose a use (12 simultaneous requests at the limit: exactly one more allowed); if a limit cannot be checked the submission is refused, or the email is not sent (`mail_status` `unchecked`).
- **"N places remaining"** revealed whether an email was already registered (a repeat submission takes no place, so the count did not change). The form now says only "Only a few places left." at 10 or fewer, and nothing otherwise.
- **Unbounded `wp_options` rows from anonymous requests.** Every submission stored an outcome transient, and every distinct search created a cache row. Outcomes with nothing extra to show now travel as fixed words (`?skm_rsvp=check|expired|wait|session|closed|full|error`) and store nothing; a token is stored only for the thank-you and field corrections, and holds no row id or personal data. Queries with a free-text search are not cached.
- **CSV export.** The header row (editor-written question labels) was not formula-guarded; it now is, and cells starting with a tab or carriage return are guarded too. A refused export returned HTTP 500; a refused export or attendee screen now returns 403.
- **`tools/import-tec-rsvps.php` and `tools/verify-rsvp-import.php`** caused a fatal error that printed the server path when requested over the web. They now answer 403 "This tool runs only from WP-CLI."

### Data and editing (no ACF required)

- New field layer: `src/Fields/Fields.php` defines every field and setting once; `src/Fields/FieldStore.php` reads and writes them through WordPress metadata and options in ACF's storage layout. ACF is never called.
- A stored false, `0` or empty list is no longer replaced by the default.
- Native Details box for events, venues, organizers and series (`src/Admin/EventEditor.php`, `FieldUi.php`, `assets/js/skm-admin.js`), working in the block editor and Classic Editor. Saving never changes a value the editor did not touch; invalid input is refused with a message and the old value kept; Start, End and the recurrence end date are saved together or not at all; an expired page reports that the details were not saved. Quick Edit, Bulk Edit, REST, imports and autosaves leave the fields alone.
- New native **Events → Settings** screen at the previous address, storing in the same `options_*` rows.
- The ACF "plugin required" notice, field groups, options page and save hook were removed (`src/Acf/FieldGroups.php`, `MetaSync.php`, `OptionsPage.php`).
- **Events → All Events:** Start and End show each event's time in the event's own timezone (they used the site timezone), with the zone abbreviation when it differs from the calendar timezone. New Event Category dropdown filter (`?skm_event_category=<slug>`), which combines with sorting by Start; core's "All dates" filter still filters by publish date, not event date.
- Default venue and Default organizer are pre-selected only when published (a trashed default was still pre-selected); the settings screen marks one that is not.
- The "Registration closes" help text now says: blank closes when the event (per date: each date) starts; a set date can only close registration earlier, never reopen a started date.

### Category colours

- Colour control on the Add and Edit Event Category forms and a swatch column in the list. Clearing removes the colour; a mistyped value stops the Add with a message. Values stay in term meta `category_color`, so imported and theme-set colours keep working.

### Registrations (RSVP)

- One eligibility service (`RsvpEligibility`) used by the form, submission, mailer and staff screen: published, not password-protected, RSVP on, status scheduled, inside the opens/closes window; checked again on every submission.
- New per-event option **Registration applies to**: the whole event (default; all existing registrations) or each date separately, with capacity, duplicates, cancellation, list, CSV and email per date. The per-date form lists the next 12 open dates.
- Explicit outcomes (`saved`, `duplicate`, `closed`, `full`, `invalid`, `storage_error`). A database failure is never shown as success. The outcome crosses the redirect as a one-time token; a forged query argument cannot show success.
- Mail is sent only after a confirmed save, and its result is recorded in `mail_status` (Sent / Failed / Off / Not sent (daily limit for this address)) and shown on **Events → RSVPs**.
- Answers are stored under a key derived from the question's label (`sanitize_key()`, or `q_` plus 8 hex characters of its md5 when the label has no ASCII letter or digit or two labels would share a key; identical labels get `_2`, `_3`). Before, a label without ASCII letters was keyed by position, so reordering questions moved answers to the wrong question. Answers that match no current question (renamed or removed questions) are shown under "Other answers" and in the CSV's `other_answers` column.
- Per-client and per-address limits and answer size limits (see Security).
- Staff can cancel a registration from **Events → RSVPs**. Re-registering a canceled email restores the same row when there is room.
- Every seat-taking path is serialized with a MySQL named lock per event (or per date), with the capacity-bounded statement kept as a second guard. Tested with genuinely simultaneous processes on MySQL 8.0.35, InnoDB, REPEATABLE-READ.
- Confirmation email dates describe the date registered for (per-date), or the next upcoming date of a repeating event.
- The form has plugin-owned, accessible styles and works without JavaScript.
- CSV export is RFC 4180, UTF-8 with a byte-order mark, with spreadsheet-formula protection on every cell including the header row.
- The confirmation email's "Where:" line names only a published venue.

### Pages and themes

- Every SKM page (event, series, venue, organizer, event archive, category and tag archives, events archive page) renders from one content partial in `templates/content/`, wrapped for classic themes by `templates/page-classic.php` and for block themes through core's block template canvas with the `skm-events/content` block. Works on WordPress 6.5 and later.
- New venue and organizer pages showing address, contact links, accessibility and parking notes, logo, description and upcoming events.
- Override by SKM-specific theme templates, or `{theme}/skm-events/content/<name>.php` for the page body only.
- Events archive page setting implemented (temporary 302 redirect, links, page content plus calendar). Virtual notes rendered (with `wp_kses_post`). Stored `zoommtg:`, `zoomus:` and `msteams:` join links render as links.
- Password-protected events hide registration, joining details and notes until the password is entered; their page and list card also hide the registration link. Password-protected venue, organizer and series pages show the password form.
- Excerpts on list and photo cards come from `Text::excerpt()` (see Markup changes), so a theme's `excerpt_more` markup no longer shows as raw HTML there.
- Series and organizer descriptions keep ACF's wysiwyg formatting (shortcodes, captions, galleries, embeds) without ACF, through `Text::rich( wp_kses_post( $value ) )`.
- The event page adds the zone abbreviation next to its times when the event's timezone differs from the calendar's.
- JSON-LD of a virtual or hybrid event includes a `VirtualLocation` with the public video URL (never the private join URL; none for a password-protected event); before, a virtual event's JSON-LD had no `location`.
- oEmbed requests for SKM pages return WordPress's embed card.
- Stylesheet and script are enqueued in `<head>` for SKM pages and posts containing the shortcode, and by the calendar itself for late embeds.
- The 1.8.0 top-level templates `templates/single-skm-event.php`, `single-skm-event-series.php`, `archive-skm-event.php` and `taxonomy-skm-event.php` were replaced by the content partials. Theme copies of `skm-events/views/*` and `skm-events/partials/*` receive the same variables as before but will not include this release's markup changes; compare them with the new files.

### Markup changes themes may target

Check theme CSS and scripts that select these:

- The search field id `#skm-events-s` is kept for the first calendar on a page; later calendars get `#skm-events-s-skm2`, `#skm-events-s-skm3` and so on.
- The Featured heading id is `skm-featured-{prefix}` (`skm-featured-skm`, `skm-featured-skm2`) instead of `wp_unique_id()` numbering.
- `.skm-events__monthnav*` and `.skm-events__weeknav*` are printed only when the calendar has no toolbar. The archive's month view therefore has no `h2.skm-events__monthnav-title`; the toolbar's `.skm-events__range` carries the label.
- `.skm-events-single__cta-row` and `.skm-events-single__details` are not printed when empty.
- Venue and organizer pages are rendered by the plugin: there is no theme `article.type-skm_event_venue` or `.entry-title`; the `h1` is `.skm-events-single__title`.
- Cards, JSON-LD, REST and ICS no longer use `get_the_excerpt()`, so the theme's `excerpt_more` and `excerpt_length` filters do not apply to them.
- An embed without a toolbar spans the full width of `.skm-events-root`.
- `templates/partials/categories.php`: its docblock no longer says colours come from the theme's ACF field; they come from the Event Categories screen (term meta `category_color`).

### Calendar and browsing

- Strict date parsing everywhere: invalid months, impossible dates, arrays and inverted ranges fall back to the current period or return no events, never an error.
- The calendar uses the site's timezone for "today", periods, labels and query windows; timed events are placed by their instant in that timezone, all-day events keep their dates. Day, summary, map and list/photo cards name the event's own zone where its local time differs.
- Search, filters and links keep the selected date, view and filters; only the page number resets.
- Several calendars on one page browse independently (`skm2_*`, `skm3_*` parameters); Back / Forward restore every calendar; the newest navigation wins; modified clicks open normally.
- A category or tag archive's own term cannot be replaced by a URL filter.
- Month and week day links now open the clicked day (1.8.0 links used `skm_date`, which nothing read; it is still accepted).
- The map view is described as what it is, a location list with coordinates for a future map, and now paginates. `window.skmEventsMapReady(container)` is called on load and after updates.
- The week view scrolls inside its own container on narrow screens.
- The event archive, category and tag archives and the events archive page show the toolbar in every view, including photo, summary and map, as the 1.8.0 archive did. A `[skm_events]` embed shows it only in list, month, week and day, as before. An embed without a toolbar spans the full width instead of leaving the 260px filter column empty on desktop.
- Calendar cursors (`skm_month`, `skm_week`, `skm_day`) are honoured only for years 1000 to 9998; anything else shows the current period. The week view for the last week of 9999 gave HTTP 500.
- A `?skm_page` past the end shows the last page with its pagination, instead of "No upcoming events." with none.
- Back / Forward stay in place on block themes. The script now keeps other scripts' history state, including core's `wpInteractivityId`, when it pushes a URL; dropping it made Back / Forward reload the whole page.
- With two calendars and an in-place update, the Featured heading id could be duplicated. It is now `skm-featured-{prefix}` (see Markup changes).

### REST API and feed

- `from` and `to` are validated at the route: a malformed or impossible date, an array, a mix of the two accepted forms (`2026-1007`), or `to` before `from` returns `400 rest_invalid_param` ("must be a real date in the form YYYY-MM-DD (or YYYYMMDD)"). `YYYY-MM-DD` and `YYYYMMDD` are accepted. Relative or partial dates that 1.8.0 accepted (`from=today`, `from=2026-10`, `+N days`) now return 400 "must be a real date in the form YYYY-MM-DD"; callers must send real dates.
- `excerpt` (list, single and preview routes) is the plugin's plain decoded text, never the theme's excerpt. The list's `title` is unchanged: WordPress's rendered title, which can contain HTML entities such as `&#8217;` and starts with "Protected: " for a protected event. The preview route's title is plain text, as in 1.8.0.
- `venues`, `organizers` and `series` contain published posts only; a password-protected venue or organizer is listed by name only (`address` `''`, `lat`/`lng` null, `email` `''`). Protected events: see Security.
- The REST setting description now says it controls only the `skm-events/v1` routes.
- The ICS feed uses the clamped recurrence horizon.
- The ICS feed is served at `/skm-events.ics` without a canonical redirect (under a trailing-slash permalink structure 1.8.0 redirected it to `/skm-events.ics/`). `SUMMARY` and `DESCRIPTION` are plain text with entities decoded (they contained `&#038;`, `&#8217;` and similar); `DESCRIPTION` is the plugin's excerpt and is left out for password-protected events.

### Caching and index

- New `EventSync` service keeps the query index and cache generation in step for every writer (editor, Quick Edit and status changes, trash/restore/delete, term assignment and edits, colour changes, settings, timezone and permalink changes, TEC activation). The generation changes after the write completes.
- New `Maintenance` service and `wp skm-events reindex [--all] [--dry-run]`. Pending work is scheduled for WP-Cron on `init`, so it completes without anyone opening wp-admin (admin page loads also advance it). Completion is recorded in `skm_events_maintenance_done` (autoloaded) and the index's timezone in `skm_events_index_tz`.
- A change to `timezone_string`, `gmt_offset` or the plugin's Default timezone re-indexes only when the effective fallback timezone changes. The first batch runs at the end of that request, the rest through WP-Cron or admin requests.
- Cache keys include the effective page size, horizon and timezone.
- Calendar and REST queries with a free-text search term are never cached (their keys are unbounded). Other queries are cached for Cache duration as before; unusual combinations of filters and pages still create cache rows that expire with it.

### Migration from The Events Calendar

- The migration screen and `wp skm-events migrate-tec` no longer need ACF; writes go through `FieldStore`, and the index is written inside each item's transaction while cache updates wait for the commit.
- "Delete all migrated events" holds the migration lock and is limited to this source's events.
- The run summary includes skipped and error counts.

### Developer changes

- `RsvpRepository`: `add()`, `is_open()`, `is_enabled()`, `has_rsvp()`, `seats_remaining()` and the `ERR_*` constants were removed. Use `register()` (public registrations), `import_historical()` (trusted imports), `find()`, `get()`, `count_confirmed()` (now `?int`, null on a failed read), `counts_by_scope()`, `cancel()` (now returns a status string) and `set_mail_status()`. `RsvpEligibility` answers eligibility questions.
- `RsvpForm::notice()` (now private) and `RsvpForm::succeeded()` were removed, as was the `skm_rsvp_result` query argument. `RsvpForm::render( $event_id )` is the renderer for custom templates.
- `skm_events_rsvp_created` and `skm_events_rsvp_confirmation` receive a fourth argument, `$occurrence_key`.
- `skm_events_rsvp_created` now receives the email lowercased, as stored and de-duplicated; 1.8.0 passed the sanitized address as typed. `skm_events_rsvp_confirmation` still receives the address as typed. A listener that compares addresses case-sensitively should lowercase.
- `RsvpForm::submit( array $post, string $client = '' )` has a new optional client-address parameter for the per-client limit (`maybe_handle()` passes `REMOTE_ADDR`; `''` applies no per-client limit).
- `RsvpForm::fields_for()` rows gain a `legacy` key (the pre-1.9 positional `field_N` key, or `''`). New static `RsvpForm::match_answers( $event_id, $fields, $row )` returns `{by_key, other}`.
- New `RsvpRepository::MAIL_THROTTLED` (`'throttled'`) and `RsvpRepository::MAIL_UNCHECKED` (`'unchecked'`). New `RsvpRepository::reserve( $kind, $who, $max, $window )` (atomic sliding-window reservation; `true`, `false`, or `null` when it could not check) and `RsvpTable::limits_table_name()`.
- New `Frontend\Text::has_password()` and `Frontend\Text::public_excerpt()`: cookie-independent password checks for output that may be shared or cached (REST, the feed).
- `FieldStore::date()` accepts `Y-m-d` or `Ymd`, not a mix of the two.
- `RsvpAdmin::write_csv()` writes the byte-order mark and guards every cell; `RsvpAdmin::csv_rows()` returns values unguarded.
- `Helpers::get_field()` and `Helpers::get_option()` read through `FieldStore` and return stored false/0 values. New `Helpers::int_option()`.
- `Helpers::get_field()` for an image field (for example `logo`) returns a reduced array: `ID`, `id`, `title`, `url`, `alt`, `width`, `height` and `sizes`. ACF's other keys (`filename`, `filesize`, `link`, `author`, `description`, `caption`, `name`, `status`, `uploaded_to`, `date`, `modified`, `menu_order`, `mime_type`, `type`, `subtype`, `icon`) are not included; theme code that needs them should call `wp_prepare_attachment_for_js( $logo['ID'] )` or `get_post()`.
- `Helpers::get_field()` returns a wysiwyg field's raw stored value. Theme code that echoed a series or organizer description should print `\SkmEvents\Frontend\Text::rich( wp_kses_post( $value ) )`, as the plugin's templates do.
- New `SkmEvents\Frontend\Text` (`excerpt()`, `plain()`, `rich()`) and `Links::related( $ids, $post_type )` (published related posts only).
- `EventRepository::query()` accepts an integer `venue` or `organizer` ID.
- Tests: new WordPress-backed suites (`fields-native`, `admin-editor`, `browse-dates`, `presentation-pages`, `front-fixes`, `rsvp-repository`, `rsvp-capacity`, `rsvp-form`, `rsvp-schema`, `rsvp-concurrency`) that refuse to run outside a disposable `skm_it*` database (`tests/support/wp-test.php`). Registration tests no longer use draft events. `rsvp-form` has 140 checks and `rsvp-repository` 90. `cache-flush` and `featured-strip` now also require a disposable `skm_it*` database, and `featured-strip` seeds its own fixtures. `tec-urls` asserts the TEC base slugs only (re-registering the post types in one process keeps the default slug's rewrite rules). `presentation-pages` names its throwaway theme per database, so suites can run in parallel. The `rsvp-form` check "whole-event series: the NEXT date", which failed daily from 18:00 CDT, was fixed.
