# SKM Events

An events calendar plugin for WordPress: events, venues, organizers and series; recurring events; month, week, day, list, photo, summary and location-list views; registration (RSVP) with capacity; a read-only REST API; and an iCalendar feed.

It needs no other plugin and no theme code. Advanced Custom Fields (ACF or ACF Pro) is not required; when present it is an optional integration (see [Optional ACF integration](#optional-acf-integration)). Every page the plugin owns renders on any classic or block theme.

This plugin is original work. It is not derived from, and does not depend on, The Events Calendar (TEC) or Events Calendar Pro. It includes a re-runnable migration from TEC.

What changed in this version, and what runs on update: [docs/CHANGELOG.md](docs/CHANGELOG.md).

**Contents**

- [Requirements](#requirements)
- [Installation and updates](#installation-and-updates)
- For site staff: [Editing events](#editing-events), [Venues, organizers and series](#venues-organizers-and-series), [Recurrence](#recurrence), [Settings](#settings), [Category colours](#category-colours), [Registrations (RSVP)](#registrations-rsvp), [Calendar pages and the events archive page](#calendar-pages-and-the-events-archive-page), [Shortcodes](#shortcodes), [Keeping The Events Calendar's URLs](#keeping-the-events-calendars-urls), [Migrating from The Events Calendar](#migrating-from-the-events-calendar)
- For developers: [Architecture](#architecture), [Data and storage contract](#data-and-storage-contract), [Optional ACF integration](#optional-acf-integration), [Templates and theme overrides](#templates-and-theme-overrides), [Styles and scripts](#styles-and-scripts), [Browsing URL parameters and multiple calendars](#browsing-url-parameters-and-multiple-calendars), [Timezones](#timezones), [REST API](#rest-api), [iCalendar feed](#icalendar-feed), [Caching and the query index](#caching-and-the-query-index), [Maintenance and WP-CLI](#maintenance-and-wp-cli), [Registration guarantees](#registration-guarantees), [Hooks and filters](#hooks-and-filters), [Tools](#tools), [Tests](#tests)
- [Known limitations](#known-limitations)

## Requirements

- WordPress 6.5 or later.
- PHP 8.1 or later.
- MySQL or MariaDB with InnoDB tables. The TEC migration writes each item in a transaction, and registrations use MySQL named locks (`GET_LOCK`). The registration concurrency guarantees were tested on MySQL 8.0.35, InnoDB, REPEATABLE-READ (see [Registration guarantees](#registration-guarantees)).

Not required: ACF or ACF Pro, any particular theme, Bootstrap or another CSS framework, a map provider or API key, or The Events Calendar.

## Installation and updates

1. Copy the `skm-events` folder into `wp-content/plugins/`.
2. Activate **SKM Events**. Activation registers the post types, the `.ics` feed rule and the registrations table, then flushes rewrite rules.
3. If event URLs or the `.ics` feed return 404, go to **Settings → Permalinks** and click **Save Changes**.

Updating in place (replacing the files without deactivating) is supported. On the first request after an update the plugin upgrades the registrations table if needed and schedules a re-index of every event, which runs in small batches through WP-Cron and on admin page loads; nobody has to open wp-admin for it to finish. Nothing has to be re-saved. See the upgrade notes in [docs/CHANGELOG.md](docs/CHANGELOG.md).

Deleting the plugin removes no data: events, venues, organizers, series, settings, category colours and registrations stay in the database.

**Going back to 1.8.0.** Restore the database backup taken before the update together with the 1.8.0 files — a matched code-and-database restore. Registrations received after that backup are not in it: export them first (Events → RSVPs → Export CSV, per event) so they can be kept or re-entered. Replacing only the files is not a supported rollback. 1.8.0 needs ACF to read any field, cannot represent per-date registrations (it counts them as whole-event registrations), and its table installer records its old schema version even when it cannot re-add its old unique key `(event_id, email)` — which fails as soon as one address is registered for two dates of the same event. If you must swap only the files, first check that ACF Pro is active and that `SELECT COUNT(*) FROM {prefix}skm_event_rsvps WHERE occurrence_key <> ''` returns 0. Tested on a disposable copy, 1.8.0 then re-adds its key cleanly, and updating to 1.9.0 again restores and verifies the 1.9.0 schema with every row kept. Never delete or merge per-date rows to make the old key fit.

---

# For site staff

## Editing events

Events, venues, organizers and series are edited in the plugin's own **Details** box on the normal edit screen. It works in the block editor and in the Classic Editor, with or without ACF. On events the box has five tabs:

| Tab | Fields |
|---|---|
| Dates & Time | Start (required), End, All day, Timezone, Recurring event and its rule, Inclusion dates, Exclusion dates |
| Details | Status (Scheduled / Canceled / Postponed), Status message, Featured (pin to top), Event website, Cost, Registration URL, CTA label, Custom notes / details |
| Venue & People | Venues (several), Organizers (several), Series (one) |
| Virtual / Hybrid | Mode, Provider, Public video / embed URL, Private join URL, Join URL visibility, Dial-in details, Virtual notes |
| RSVP | Enable RSVP, Registration applies to, Capacity, Registration opens, Registration closes, Send confirmation email, Message when full, Registration questions |

How saving works:

- Saving never changes a value you did not touch. A value stored by an older version or by the TEC import that the form cannot display normally (for example an imported timezone such as `UTC+8`, or a coordinate stored as `40,7128`) is shown as "(current value)" or as raw text and kept until you replace it.
- A value that fails validation is not saved and the previous value is kept. The error is shown after the save: as an admin notice in the Classic Editor, and as an editor notice in the block editor. In the block editor the box keeps showing the rejected value until you reload the page.
- Start, End and the recurrence end date are saved together or not at all. If End is before Start, or the recurrence end date is before the start date, none of the three is changed.
- A newly entered web address that WordPress would not accept as a link (for example a `zoommtg://` app link) is refused with "is not a valid web address". An app link that was already stored is kept, and the event page still links to `zoommtg:`, `zoomus:` and `msteams:` addresses.
- Custom notes, Dial-in details, Virtual notes, and the venue Accessibility and Parking notes keep links and basic formatting. Users without the `unfiltered_html` capability have their input filtered through `wp_kses_post`. Other text fields are saved as plain text.
- The box is saved only from its own form. Quick Edit, Bulk Edit, the REST API, imports and autosaves never change these fields.
- If the edit screen was left open long enough for its security token to expire (for example the computer was asleep), the post is saved but the details are not, and a notice says so. Reload the page and enter the changes again.
- The **Default venue** and **Default organizer** settings are pre-selected on new events only, and only while that venue or organizer is published; a trashed, drafted or deleted one is skipped. Clearing them on a new event saves it with no venue or organizer.
- The Venues, Organizers and Series pickers (also a series' venue and organizer, and the Default venue and Default organizer settings) list only posts you may read: every published one, plus the drafts, pending, scheduled and private posts WordPress lets you read (Contributors and Authors: their own; Editors and Administrators: all). Saving refuses a newly added item of the wrong type or one you may not read. A link already stored on the post, for example one an Administrator made, is kept when you save; if you may not read it, it is shown as "#ID (not available to you)". Venues are listed with their street, city and state ("Acme Corp — 10 North Rd, Albany, NY"), so one organisation's several locations can be told apart; the filter box matches addresses too. A password-protected venue's address is shown only to users who may edit that venue.

The **Private join URL** never appears in the REST API or the calendar feed. On the event page it is shown according to **Join URL visibility**: always, until the event starts, to logged-in users only, or never (the default).

**Featured (pin to top).** Upcoming featured events are listed in a **Featured** section above the list view on page 1: each event once, at its next date, soonest first, at most 3. The section follows the active category, tag, host and search filters. It is left out when the list is already `featured="true"` and on embeds that set their own `from`, `to` or `limit`. The TEC migration sets this flag from TEC's *Featured* checkbox or *Sticky in Month View*.

The event list in wp-admin (**Events → All Events**) has Start (sortable), End, Status, Featured, Venue and Series columns. Start and End show each event's time in the event's own timezone, followed by the zone abbreviation (for example "PST") when it differs from the calendar timezone (the Default timezone setting, else the WordPress timezone). Venue and Series show only titles you may read. An **Event Category** dropdown filters the list (`?skm_event_category=<slug>`) and can be combined with sorting by Start. WordPress's own "All dates" filter still filters by publish date, not by event date.

## Venues, organizers and series

- **Venue:** address lines, city, state/region, postal code, country, latitude (-90 to 90), longitude (-180 to 180), phone, email, website, accessibility notes, parking/transit notes.
- **Organizer:** contact name, email, phone, website, logo, description. Choosing a logo needs JavaScript; without it the current logo is shown and kept.
- **Series:** description, status (Active / Completed / Canceled), date summary text, organizer, venue.

Each has a public page. Venue and organizer pages show their stored details (address, phone, email and website as links, accessibility and parking notes, logo, description) and their upcoming events. A series page shows its description, status, organizer and venue and its upcoming events. Sections with nothing to show are left out. A password-protected venue, organizer or series page shows WordPress's password form instead of its details until the password is entered.

Public output names only published venues, organizers and series. One that is a draft, pending, scheduled, private or trashed is left out of the event page, the calendar views, the REST API, the feed and the confirmation email, even when it is linked to the event. A password-protected one is shown by name only.

## Recurrence

Recurring dates are not stored as separate posts. An event holds one rule and its dates are computed when a calendar asks for a date range. Supported:

- daily, weekly (on chosen weekdays), monthly (a day of the month, or one or more "nth weekday" positions such as the 2nd and 4th Monday), yearly;
- an interval ("every 2 weeks");
- inclusion dates (extra dates; these also work on a non-recurring event, for an irregular schedule) and exclusion dates;
- an end: never, on a date, or after a number of occurrences.

Rules that never end are expanded up to the **Recurrence horizon** setting (default 12 months ahead).

## Settings

**Events → Settings** (`wp-admin/edit.php?post_type=skm_event&page=skm-events-settings`, the same address the ACF Pro options page used). It needs the `manage_options` capability. Settings are stored where earlier versions stored them, so existing values carry over without re-saving.

| Setting | Default | Allowed | Effect |
|---|---|---|---|
| Default timezone | blank | any IANA zone | Timezone for the calendar and for events without their own. Blank uses the WordPress timezone (Settings → General), including a fixed UTC offset. |
| Default venue | none | a venue | Pre-selected on new events only, while it is published. One that is no longer published is marked as not published beside the setting. |
| Default organizer | none | an organizer | Pre-selected on new events only, while it is published. One that is no longer published is marked as not published beside the setting. |
| Default CTA label | "Learn more" | text | Button text for events with no CTA label. Blank uses the default. |
| Events per page | 10 | 1 to 100 | List, photo and location-list page size. |
| Cache duration (seconds) | 3600 | 0 to 604800 | How long query results are cached. 0 turns the cache off. |
| Recurrence horizon (months) | 12 | 1 to 60 | How far ahead never-ending rules are expanded. |
| Show past events | off | on/off | When on, the default list window starts one horizon before today. |
| Expose plugin REST routes | on | on/off | Turns the `skm-events/v1` routes on or off. It does not affect WordPress's own `/wp/v2` routes for these post types. |
| Events archive page | none | a published page | See [the events archive page](#calendar-pages-and-the-events-archive-page). |
| Use The Events Calendar's URLs | off | on/off | See [Keeping The Events Calendar's URLs](#keeping-the-events-calendars-urls). |

A switch turned off stays off. A number outside its range is refused with a message and the previous value kept; a value already stored outside today's range is shown as text with a note and used clamped to the range. The old Google Maps API key setting is no longer shown because nothing uses it; a stored key is kept.

Changing **Default timezone** or the WordPress timezone re-indexes every event in the background when it changes the timezone in effect (see [Maintenance and WP-CLI](#maintenance-and-wp-cli)). Saving the same zone again, or changing the WordPress timezone while a Default timezone is set, does not.

## Category colours

Set a colour on **Events → Event Categories**, on the Add and Edit forms. The category list shows a swatch column. Clearing the colour removes it. A mistyped value (anything other than `#rgb` or `#rrggbb`) stops the Add and is reported under the form. Colours imported from TEC or set through a theme's ACF field are kept: the value lives in the same term meta key, `category_color`.

An event takes the colour of its first category that has one. It is used for bar backgrounds in month and week views, a left stripe on month, week, day and summary items, and category pills on cards and event pages. Text on coloured pills and bars is black or white, whichever has more contrast. Canceled and postponed styling takes precedence over the category colour.

## Registrations (RSVP)

Turn on **Enable RSVP** on the event's RSVP tab. The registration form then appears on the event's page in any theme. Name and email are always asked; add more questions under **Registration questions** (text, long text, email, dropdown, checkbox; each optionally required). The form works for logged-out visitors and without JavaScript.

**Size limits.** Name and email: at most 200 characters each. Text and email questions: 500. Long text: 5000 (a line break counts as one character). A dropdown accepts only its configured choices. The form's fields carry matching `maxlength` attributes. A longer submission is refused with "Some answers are too long. Please shorten: <fields>.", those fields are marked invalid, and nothing is stored or emailed. Answers are never cut short.

**Answers and question changes.** Each answer is stored under its question's label, not its position, so reordering questions never moves answers. Renaming a question gives it a new key: earlier answers then appear under **Other answers** on Events → RSVPs (and in the CSV's `other_answers` column), as do answers to a removed question.

**Who can register.** The form is shown, and a submission is accepted, only while all of these hold:

- the event is published and not password-protected (or the visitor has entered its password);
- Enable RSVP is on;
- Status is Scheduled. Canceled and postponed events show "Registration is closed because this event has been canceled" or "Registration is paused because this event has been postponed";
- the current time is on or after **Registration opens** (blank: open now), and before **Registration closes**. A blank close date closes registration when the event starts; with per-date registration, each date closes when it starts. A close date you set applies to every date and never reopens a date that has started.

These rules are checked again when the form is submitted, so an old cached page cannot register people for a closed, draft, canceled or postponed event.

**Registration applies to** (`rsvp_scope`):

- **The whole event** (default, and how every registration made before 1.9 is treated): one registration covers every date. Capacity counts per event.
- **Each date separately**: visitors choose one upcoming date. Capacity counts per date, and one person can register for several dates. The form lists the next 12 open dates; later dates appear as these pass. Any open date is accepted.

Changing an event's dates never moves or deletes a registration. If a registered date is no longer on the schedule, the RSVPs screen shows it as "Session no longer scheduled: <date>".

**Capacity.** 0 means unlimited. With a capacity, the form says "Only a few places left." when 10 or fewer places remain (per date: "(only a few places left)" beside that date), and says nothing about places otherwise. An exact count is never shown: a repeat registration takes no place, so a count would tell anyone whether an address was already registered. When it is full, visitors see **Message when full** (or "This event is full.").

**What visitors are told.** After submitting, the visitor returns to the page with one of these messages:

- registered, or already registered with that email: "Thank you — your registration for <event> has been received." The same message is used for both, so the form does not reveal whether an address is registered. A repeat submission saves nothing and sends no email;
- full: the full message plus "If you registered earlier, your place is unaffected." Everyone sees this when the event or date is full, registered or not;
- closed, a missing or invalid field, answers that are too long, an expired form, too many attempts ("Too many attempts. Please wait a few minutes, then submit the form again."), or "could not be saved, please try again" when the database write failed.

The message never promises an email.

**Limits.** One connection (IP address) can submit the form at most 10 times in 10 minutes; further submissions get the "Too many attempts" message and nothing is saved. Visitors behind one shared office connection share this limit. One email address receives at most 3 confirmation emails in 24 hours, across all events; later registrations are still saved and the visitor sees the usual message, but no email is sent.

**Confirmation email.** When **Send confirmation email** is on, a plain-text email is sent after the registration is saved, within the limit above. It names the date registered for (for a repeating whole-event registration, the next date and a note that it repeats), the venue (a published one only) and the answers. If the email fails the registration stays saved.

**Events → RSVPs** (Editors and Administrators: `edit_others_posts`, plus permission to edit that event; a refused screen or export returns HTTP 403) lists registrations per event and per date, with each row's email status: **Sent** (WordPress accepted the email for sending), **Failed**, **Off** (confirmation turned off), **Not sent (daily limit for this address)**, or **—** (registrations from before 1.9 and imports). From there you can:

- **Cancel** a registration. This frees its place. If the same email registers again later, the same row is restored, if there is room;
- **Export CSV** for the event or one date. Columns: name, email, date, status, registered, updated, email_sent, source, then one column per question, then `other_answers` only when some registration has answers that match no current question. The file is UTF-8 with a byte-order mark, so Excel reads names and the dates' dashes correctly. Every cell, including the header row of question labels, that starts with `=`, `+`, `-`, `@`, a tab or a carriage return is prefixed with an apostrophe so spreadsheets do not run it as a formula.

## Calendar pages and the events archive page

The plugin renders these pages itself, inside the active theme's header and footer:

- the event archive at `/program-events/`, with the toolbar and every view;
- category and tag archives (`/event-category/<slug>/`, `/event-tag/<slug>/`), showing the term's name and description and only its events;
- single event, series, venue and organizer pages.

The **toolbar** has a search box, a List / Month / Week / Day switcher, previous / next / Today navigation on the calendar views, and Filters for Host (organizer), Topics (tag) and Event Type (category). Every control is a link or a plain form, so browsing works without JavaScript. With JavaScript the calendar updates in place and Back / Forward work, on classic and block themes. Weeks start on Monday.

The event archive, the category and tag archives and the events archive page show the toolbar in every view, including photo, summary and map. A `[skm_events]` shortcode shows it only in the list, month, week and day views; this includes a shortcode that serves as the events archive page's calendar. A page number past the end (`?skm_page=`) shows the last page. A month, week or day outside the years 1000 to 9998 shows the current period instead.

A site search (`?s=`) on these pages shows the theme's search results. The calendar's own search box uses its own parameter.

**Events archive page** (Settings → Events archive page): choose a published page to be the main calendar page. That page shows its title, its own content as an introduction, and the full calendar. If its content already contains `[skm_events]`, that shortcode is the calendar and no second one is added. The plugin's "All events" links point to the page, and `/program-events/` redirects to it with a temporary redirect (302), keeping any calendar parameters. The redirect is temporary because the setting can be changed or cleared at any time. Exceptions:

- the site's Posts page cannot be used (it is ignored);
- with **Use The Events Calendar's URLs** on, `/events/` keeps showing the calendar and is not redirected;
- the chosen page always uses the plugin's calendar layout; a page template assigned to it is not used.

oEmbed links to event, venue, organizer and series pages (`/embed/`) show WordPress's standard embed card.

## Shortcodes

```
[skm_events]                          List view (default), grouped by month
[skm_events view="month"]             Also: list, week, day, summary, photo, map
[skm_events view="summary"]           Compact list, 5 events unless limit is set
[skm_events view="map"]               Location list (no interactive map; see Known limitations)
[skm_events category="workshops"]     Category slug(s), comma-separated
[skm_events tag="free"]               Tag slug(s), comma-separated
[skm_events organizer="12,40"]        Organizer post ID(s)
[skm_events featured="true"]
[skm_events search="yoga"]
[skm_events limit="10"]
[skm_events from="2026-07-01" to="2026-07-31"]
[skm_events toolbar="false"]          No toolbar (e.g. a sidebar)
```

`[client_events]` is an alias of `[skm_events]`.

- `from` and `to` must be real dates written `YYYY-MM-DD`. An invalid value is ignored and the default window used. A `from` later than `to` shows no events. They apply to the list, summary, photo and map views; month, week and day show the period being browsed.
- Values in the address bar override shortcode attributes, so the toolbar works inside a shortcode. `category`, `tag` and `organizer` are starting filters a visitor can change with the Filters panel. On a category or tag archive the page's own term is fixed and cannot be changed.
- Several shortcodes on one page browse independently (see [Browsing URL parameters](#browsing-url-parameters-and-multiple-calendars)).
- Without a toolbar (`toolbar="false"`, or a photo, summary or map view) the calendar spans the full width.

## Keeping The Events Calendar's URLs

After deactivating TEC, turn on **Events → Settings → Use The Events Calendar's URLs**. SKM then serves `/events/`, `/event/<slug>/`, `/venue/<slug>/` and `/organizer/<slug>/`, and 301-redirects `/events/category/<slug>/` and `/events/tag/<slug>/` to the SKM category and tag archives. Rewrite rules are flushed automatically. While TEC is active the setting has no effect.

## Migrating from The Events Calendar

**Events → Migrate from TEC** (`manage_options`) reads TEC's data straight from this site's database and migrates events, venues, organizers, series, categories and tags. TEC can be active or inactive. ACF is not needed.

- **Preview changes** runs a dry run of every step and reports what would be created, updated or trashed. It writes nothing.
- **Migrate** applies it in batches with a progress bar.
- **Re-runnable.** Every item is matched to its TEC original by a stored source ID, so a re-run never duplicates. Items edited in TEC since the last run are updated in place and keep their SKM post ID, so registrations and links to them stay valid. Items trashed or deleted in TEC are moved to the trash. An item trashed here stays trashed until it changes in TEC. Only one run writes at a time: a second one started meanwhile is refused and changes nothing, and a batch that loses its lock mid-run stops before writing anything else; run Migrate again. Run it while editors still work in TEC, then once more just before deactivating TEC.
- **Don't run it after the cutover.** TEC's tables stay behind once it is deactivated. Migrating from them then re-creates events deleted in SKM and overwrites SKM edits with older TEC data. The screen and `migrate-tec` (without `--source-db`) warn when TEC is inactive and items were migrated.
- **All or nothing per item.** Each item is written in one database transaction (InnoDB required). A database error in the item's own tables, including one WordPress only reports by returning `false`, rolls it back, and so does an interruption; the next run finishes it. A database error outside the item's tables during the item (for example a security plugin's activity log) is reported as a warning on the item and does not fail it. Two kinds still fail it: one that ends the transaction (a deadlock or a lost connection), and one that cannot be tied to a table. An item is marked for retry, and completed by the next run, when its image could not be downloaded or a venue, organizer, series or term it links to has not been migrated yet.
- **Kept from TEC:** post slugs, category/tag slugs and hierarchy, every category term-meta value (for example colours), featured/sticky flags, co-organizers, multiple venues, series membership, recurrence rules (see [Known limitations](#known-limitations)), featured images. An image is reused when the same file is already in the media library, otherwise it is downloaded.
- **Safety:**
  - Each item and term records which source site last wrote it. Only that site can update or trash it; for other sources it is skipped, with the reason. An event is never linked to a venue, organizer, series, category or tag that another source wrote: the conflict is reported and the event retried.
  - A source that is not the origin of what was already migrated is refused before anything is read or written. Items from the old CSV importer have no recorded site, so they are matched by title, or by slug and publish date together.
  - A source that really is the same site under another address is declared with `--source-is=<url>` (CLI).
  - Items missing from the source are trashed only up to 10% per type; beyond that a notice explains why nothing was trashed.
  - Nothing is removed where trash is disabled (`EMPTY_TRASH_DAYS = 0`).
  - A failed read stops the run.
  - Hand-created SKM content is never touched.
- **Delete all migrated events** permanently deletes the events migrated from this site's TEC data, in batches, while holding the migration lock. Hand-created events, events migrated from another site, items with no recorded source, and migrated venues, organizers, series and categories are not touched. Registration rows are not deleted.
- Only venues, organizers and series used by a migrated event are created. Blog-only tags are not migrated.

TEC registrations (Event Tickets RSVP attendees) are migrated separately with `tools/import-tec-rsvps.php` (see [Tools](#tools)).

**WP-CLI:**

```
wp skm-events migrate-tec                    # dry run against this site's database
wp skm-events migrate-tec --apply            # migrate
wp skm-events migrate-tec --source-db=<db>   # read another database on this MySQL server
wp skm-events migrate-tec --source-db=<db> --source-prefix=rws_ --apply --verbose
wp skm-events migrate-tec --source-db=<db> --source-is=https://example.org   # the same site under another address
```

`--apply` must be a true value: `--apply=false` and `--apply=no` are dry runs. `--source-db` is for development: load a production dump into its own database beside a local site, then sync its events into the local site. The prefix is detected when omitted. The command exits non-zero on a refusal, a failed read, or any failed item. On a dev copy synced this way, the site's own TEC tables are older than its SKM content; migrating from them again will not touch synced items (a different source can neither update nor trash them). Keep syncing from the snapshot.

`tests/verify-against-tec-api.php` compares what SKM shows with a live site's TEC REST API; see the file header.

---

# For developers

## Architecture

- `skm-events.php` defines constants, registers the autoloader (`src/Autoloader.php`, PSR-4, no Composer), the WP-CLI commands and the activation hooks, and calls `Plugin::init()` on `plugins_loaded`. Nothing in `Plugin::init()` depends on ACF or the theme.
- `src/Fields/Fields.php`: the one definition of every field and setting (ACF field-array shape, original `field_skm_*` keys). Editors, storage, the migration and the ACF adapter all read it.
- `src/Fields/FieldStore.php`: reads and writes fields through WordPress's metadata and options APIs. ACF is never called.
- `src/Events/EventSync.php`: keeps the query index and cache generation in step with every write, whoever made it (editor, REST, CLI, migration, another plugin, ACF).
- `src/Events/Maintenance.php`: batched, resumable upkeep (re-index, removal of never-expiring cache rows) and `wp skm-events reindex`.
- `src/Events/EventRepository.php`: the single query entry point, used by the calendar, pages, REST and ICS. `RecurrenceRule`, `RecurrenceExpander`, `DateRange`, `Occurrence` are WordPress-free value objects.
- `src/Admin/`: `FieldUi` (controls generated from `Fields`, shared validation), `EventEditor` (Details box), `SettingsPage`, `TermColors`, `Columns`, `MigratePage`. Admin script `assets/js/skm-admin.js`.
- `src/Frontend/`: `Calendar` (toolbar plus view, the one browsable component), `ViewState` / `ViewController` (URL state, windows), `Shortcodes`, `Pages` (classic and block wrappers), `SingleTemplate` and `Archive` (routing), `TemplateLoader`, `Links` (link and display helpers; `Links::related()` keeps only published related posts), `Text` (`excerpt()`, `plain()`, `rich()`: the plugin's own excerpt and text formatting), `Assets`, `Schema` (JSON-LD), `TecUrls`.
- `src/Rsvp/`: `RsvpEligibility` (all eligibility rules), `RsvpRepository` (all reads and writes), `RsvpForm` (component and POST handler), `RsvpMailer`, `RsvpAdmin`, `RsvpTable` (schema).
- `src/Rest/EventsController.php`, `src/Feeds/IcsFeed.php`.
- `src/Migrate/`, `src/Import/`, `src/Cli/MigrateCommand.php`: the TEC migration.
- `src/Integrations/Acf.php`: optional, inert without ACF.

The `src/Acf/` folder name is historical: `PostTypes.php` and `Taxonomies.php` register the content model with core APIs and do not use ACF.

**Content model**

| Type | Name | Public URL (default) |
|---|---|---|
| Event | `skm_event` | `/program-events/<slug>/`, archive `/program-events/` |
| Venue | `skm_event_venue` | `/event-venues/<slug>/` |
| Organizer | `skm_event_organizer` | `/event-organizers/<slug>/` |
| Series | `skm_event_series` | `/event-series/<slug>/` |
| Category (hierarchical) | `skm_event_category` | `/event-category/<slug>/` |
| Tag | `skm_event_tag` | `/event-tag/<slug>/` |

All are `show_in_rest` (needed by the block editor), so WordPress's own `/wp/v2` routes exist for them regardless of the plugin's REST setting. Post-type slugs can be changed with the `skm_events_rewrite_slug` filter (flush permalinks afterwards).

## Data and storage contract

Fields are stored in ACF's layout, so data saved by 1.8.0 through ACF and data saved now are the same rows. Nothing was converted on upgrade.

| Kind | Storage |
|---|---|
| Scalar post field | post meta `{name}` = value, plus `_{name}` = field key (`field_skm_*`) |
| True/false | `'1'` or `'0'` |
| Date (date picker) | `Ymd` (reads also accept `Y-m-d`, which earlier imports wrote) |
| Date-time | `Y-m-d H:i:s`, wall-clock time in the event's timezone |
| Checkbox, multiple relation | serialized array of strings (`a:0:{}` when empty) |
| Single relation | a bare post ID, or `''` |
| Image | attachment ID |
| Repeater | `{name}` = row count; `{name}_{i}_{sub}` = value; `_{name}_{i}_{sub}` = sub-field key |
| Setting | option `options_{name}` (plus `_options_{name}`) |
| Category colour | term meta `category_color` (plus `_category_color`) |

Reads distinguish a missing value from a stored false, `0`, `'0'` or empty list: only a missing value falls back to the default, so a switch turned off stays off. Text fields keep a stored `''` (except Default CTA label, where blank means default). Writes never replace an existing `_{name}` reference row, because some sites' rows point at a theme's own ACF field key.

Reading fields from theme or plugin code, without ACF:

```php
use SkmEvents\Fields\FieldStore;

$start  = FieldStore::get( $event_id, 'start_at' );               // 'Y-m-d H:i:s' or null
$venues = FieldStore::get( $event_id, 'venues', [] );             // list<int>
$dates  = FieldStore::get( $event_id, 'recurrence_inclusions', [] ); // [ [ 'date' => 'Y-m-d' ], ... ]
$ttl    = FieldStore::get_option( 'cache_ttl', 3600 );
$color  = FieldStore::get_term( $term_id, 'category_color', '' );
FieldStore::set( $event_id, 'cost', 'Free' );                     // index and cache follow automatically
```

`SkmEvents\Support\Helpers::get_field( $name, $post_id, $default )` and `Helpers::get_option( $name, $default )` are equivalent wrappers. Field names are in `src/Fields/Fields.php`.

What these reads return differs from ACF's `get_field()` in two places:

- A rich-text (wysiwyg) field, such as a series or organizer `description`, returns the raw stored HTML. To display it as the plugin does, use `\SkmEvents\Frontend\Text::rich( wp_kses_post( $value ) )`; theme code that echoed the value should do the same.
- An image field (`logo`) returns an array with `ID`, `id`, `title`, `url`, `alt`, `width`, `height` and `sizes`, or null when the attachment no longer exists. ACF's other keys (`filename`, `filesize`, `link`, `author`, `description`, `caption`, `name`, `status`, `uploaded_to`, `date`, `modified`, `menu_order`, `mime_type`, `type`, `subtype`, `icon`) are not included; call `wp_prepare_attachment_for_js( $logo['ID'] )` or `get_post( $logo['ID'] )` for them.

**Derived index.** The repository queries index rows, not the editorial fields: `_skm_start_ts`, `_skm_end_ts`, `_skm_all_day`, `_skm_recurring`, `_skm_recurrence_until_ts`, and one `_skm_organizer_id` / `_skm_venue_id` row per related post. `EventSync` recomputes them after any write to an event's date, recurrence, venue or organizer fields: at `save_post` (priority 20), or at `shutdown` for writes made outside a post save. An event without index rows does not appear in calendars until it is indexed (see [Maintenance](#maintenance-and-wp-cli)).

**Registrations** live in the custom table `{prefix}skm_event_rsvps`, schema version 3 (option `skm_events_rsvp_db_version`): `id`, `event_id`, `occurrence_key` (`''` for whole-event, `"{event_id}:{Y-m-d}"` for a date), `full_name`, `email`, `status` (`confirmed`, or `cancelled` after a staff cancellation), `fields` (answers as JSON), `wp_user_id`, `source`, `legacy_tec_id`, `created_at`, `mail_status`, `updated_at`; unique key `(event_id, occurrence_key, email)`. `register()` and `import_historical()` store `email` lowercased. The abuse limits use a second table, `{prefix}skm_event_rsvp_limits`: one row per use (`bucket` = `"{kind}:{wp_hash}"`, `hit_at`), so no address is stored.

Answers in `fields` are keyed by `sanitize_key( label )`. A label with no ASCII letter or digit, or labels whose keys would collide (for example "Phone" and "Phone?"), use `q_` plus the first 8 hex characters of `md5( label )`; identical labels get a numeric suffix (`_2`, `_3`). Reordering questions never moves answers. Renaming a question changes its key, so earlier answers are then shown under "Other answers" (screen) and `other_answers` (CSV) with their stored key, as are answers to removed questions. Keys from before 1.9 that were positional (`field_N`, used for labels without ASCII letters) are shown under the N-th question only when the registration was created after the event was last saved; otherwise they appear under "Other answers". Question edits made without saving the post (code or WP-CLI calling `FieldStore::set()`) do not update `post_modified`, so that check cannot see them. `RsvpForm::match_answers( $event_id, $fields, $row )` returns a row's answers as `{by_key, other}`.

Other plugin options: `skm_ev_cache_ver` (cache generation), `skm_events_maintenance_done` (autoloaded) / `skm_events_reindex_cursor` / `skm_events_index_tz` (maintenance state, and the timezone the index was built in), `skm_events_tec_last_run` (migration). Short-lived transients: `skm_ev_*` (query cache), `skm_rsvp_o_*` (registration outcomes, 15 minutes). The registration limits are not transients; they live in `{prefix}skm_event_rsvp_limits` (see [Registration guarantees](#registration-guarantees)).

## Optional ACF integration

Nothing in SKM Events needs ACF. When ACF or ACF Pro is active, `src/Integrations/Acf.php`:

- registers the plugin's field definitions with ACF as local field groups with no location rules, so a theme's `get_field()` / `the_field()` calls on SKM fields keep returning formatted values (dates, relations and, with ACF Pro, repeater rows);
- stops ACF from drawing a theme's own field with the same name as a plugin field (for example a theme `category_color` field) on the plugin's edit screens, so there are never two editors for one value. The theme's other fields still show.

It does not draw any editor (the plugin's Details box, settings page and colour control are the only editing UI, with or without ACF), does not add an ACF options page, and is not used for any read, write, index, cache, registration or migration operation.

ACF Free has no repeater field type, so with ACF Free `get_field()` returns the row count for the two inclusion/exclusion repeaters and the registration questions. Use `FieldStore::get()` instead.

Activating or deactivating ACF changes no stored value and needs no re-save. Before deactivating it, check that the theme does not call `get_field()` on SKM fields (or on its own fields) without a `function_exists()` guard.

## Templates and theme overrides

Every page body is one content partial in `templates/content/` (`single-event`, `single-series`, `single-venue`, `single-organizer`, `archive`, `taxonomy`). `Pages` wraps it for the active theme:

- **Classic theme:** `templates/page-classic.php` calls `get_header()`, prints the body, and calls `get_footer()`. If the theme's `header.php` leaves a `<main>` open (Twenty Twenty-One does), the body is a `<div class="skm-events-page">`; otherwise it is `<main class="skm-events-page" id="main">` (without the id when the header already has `id="main"`).
- **Block theme:** `get_header()` is never called. The request renders through core's block template canvas with a template built from the theme's own header and footer template parts around a `<main>` holding the server-rendered `skm-events/content` block. This uses only APIs present in WordPress 6.5.

Overrides, from smallest to largest:

1. **Partials and views:** copy a file to `your-theme/skm-events/partials/<name>.php` (`event-card`, `event-meta`, `toolbar`, `categories`, `venue`, `organizer`, `virtual-details`, `upcoming`) or `your-theme/skm-events/views/<view>.php` (`list`, `month`, `week`, `day`, `summary`, `photo`, `map`).
2. **Page bodies:** `your-theme/skm-events/content/<name>.php` replaces only the body; the plugin keeps the theme's header and footer in both theme types.
3. **Whole pages:** SKM-specific theme templates win: `single-skm_event.php`, `single-skm_event_series.php`, `single-skm_event_venue.php`, `single-skm_event_organizer.php` (and `single-{post_type}-{slug}.php`), `archive-skm_event.php`, `taxonomy-skm_event_category.php`, `taxonomy-skm_event_tag.php` (and `taxonomy-{taxonomy}-{slug}.php`), or the block-theme `.html` equivalents in the theme's `templates/` folder. A block template can include `<!-- wp:skm-events/content /-->` to reuse the plugin's page body.

A generic `single.php`, `singular.php`, `archive.php`, `taxonomy.php` or `index.php` is not an override: those templates know nothing about dates, views or registration, so the plugin's pages are used. A page template assigned to an individual event in the editor is not an override either. The events archive page always uses the plugin's archive body.

The `skm-events/content` block prints the current SKM page's body. It is not in the inserter. Placed in post content it prints nothing (it never renders a page inside itself).

**Registration in a custom template.** `( new \SkmEvents\Rsvp\RsvpForm() )->render( $event_id )` returns the complete component (outcome notice plus form or closed/full state) or `''` when registration does not apply, and enqueues its stylesheet. It is safe for any post ID and never echoes. The plugin's event body calls it once; an overriding template should call it rather than build its own form. The eligibility rules are enforced on submission regardless of what a template shows.

TemplateLoader looks in the theme (`skm-events/<path>`) first, then the plugin, and renders each template in an isolated scope with only the variables passed to it. Templates print stored HTML notes through `wp_kses_post`; any new output of those fields must escape them too.

Text helpers in `SkmEvents\Frontend\Text`, used by cards, JSON-LD, the REST API and the feed:

- `Text::excerpt( $post_id )`: the plugin's own excerpt as plain text: the manual excerpt, else the first 55 words of the content (blocks, footnotes and shortcodes removed). `''` for a password-protected post. It does not call `get_the_excerpt()`, so a theme's `excerpt_more` and `excerpt_length` filters do not apply.
- `Text::plain( $html )`: tags stripped, then HTML entities decoded.
- `Text::rich( $html )`: formats a stored rich-text value the way ACF's wysiwyg field did (texturize, paragraphs, shortcodes, captions, galleries, embeds), without running the `the_content` filter. It does not sanitize; the plugin's templates call `Text::rich( wp_kses_post( $value ) )` for series and organizer descriptions.

Related venues, organizers and series are printed only when published: templates pass the stored IDs through `Links::related( $ids, $post_type )`, and the `venue` and `organizer` partials print nothing for any other post. For a password-protected post, the venue, organizer and series pages show WordPress's password form instead of its fields, and the partials print its name only.

## Styles and scripts

One stylesheet (`assets/css/skm-events.css`) and one script (`assets/js/skm-events.js`), neither requiring the theme or a CSS framework. They are enqueued on `wp_enqueue_scripts` for every SKM page and for a singular post whose content contains the shortcode, so the stylesheet is in `<head>`. `Calendar::render()` also enqueues them, which covers a calendar in a widget, synced pattern or template part. Event, series, venue and organizer pages load the stylesheet only (plus the script when registration is shown).

Colours come from custom properties with built-in fallbacks: `--skm-accent` (defaults to Bootstrap's `--bs-primary` when the theme defines it, else `#006AA6`), `--skm-muted`, `--skm-border`, `--skm-canceled`, `--skm-postponed`, and `--skm-rsvp-*` for the registration form. A theme can set them on `.skm-events` or `.skm-rsvp`.

Script hook: `window.skmEventsMapReady( containerElement )`, if a site defines it, is called with each location-list view's `[data-skm-map]` container on page load and after each in-place update. Items carry `data-lat`, `data-lng` and `data-title` when their first venue has coordinates.

## Browsing URL parameters and multiple calendars

Calendar state lives in the URL, so every view is a shareable link. The first calendar on a page uses these names:

| Param | Meaning |
|---|---|
| `skm_view` | `list`, `month`, `week`, `day` (switcher), or `summary`, `photo`, `map` |
| `skm_month` | `YYYY-MM` |
| `skm_week` | `YYYY-MM-DD`, any day of the week shown (weeks start Monday) |
| `skm_day` | `YYYY-MM-DD` (`skm_date`, used by 1.8.0 links, is read as an alias) |
| `skm_s` | search text |
| `skm_page` | page number (list, photo, map) |
| `skm_cat[]`, `skm_tag[]` | category / tag slugs |
| `skm_org[]` | organizer post IDs |

Invalid values (an impossible date, `2026-99`, arrays where a string is expected) fall back to the current period; they never cause an error.

**Several calendars on one page.** Each calendar is an instance, marked `data-skm-instance="N"` on its root. Instance 1 uses the names above; instance N uses `skmN_` (`skm2_view`, `skm2_month`, ...), so a parameter affects only the calendar it names. Every link and form keeps the other calendars' parameters and any other query arguments. On the event archive, a category/tag archive and the events archive page, the page's own calendar is always instance 1, even if a shortcode in a header renders first; elsewhere instances are numbered in render order. The script updates only the calendar that was used and restores all of them on Back / Forward.

`opts['fixed']` (used by term archives) fixes a filter: a URL facet for the same key is ignored, the toolbar does not offer that facet, and links never carry it.

## Timezones

- The **calendar timezone** is `Helpers::tz()`: the plugin's Default timezone, else the WordPress timezone (a named zone or a fixed UTC offset such as `+05:30`), else America/New_York.
- An **event's timezone** is its own Timezone field when that is a valid zone, else the calendar timezone. A stored value PHP cannot parse (TEC imports can carry `UTC+8`) is ignored, so the event uses the calendar timezone. The stored value is kept.
- Event dates are stored as wall-clock times in the event's timezone.
- The calendar resolves "today", the default period, toolbar labels and query windows in the calendar timezone. A timed occurrence is placed by its start instant converted to the calendar timezone; an all-day occurrence keeps its own dates. List and photo cards print the event's own local time and add its zone abbreviation when that differs from the calendar's. The event page does the same next to its times. The day, summary and map views show the calendar date and add the event's local time when it differs (for example "Local time: Nov 10, 9:00 am NZDT"). The wp-admin event list's Start and End columns also use the event's timezone, with the abbreviation when it differs.
- Registration windows and session dates are evaluated in the event's timezone.
- Changing the Default timezone or the WordPress timezone triggers a background re-index when the calendar timezone actually changes (see below). Until it finishes, the list view and REST can omit or misplace events near the window edges; month, week and day views are not affected.

## REST API

Read-only, public, under `skm-events/v1`. Registered only while **Expose plugin REST routes** is on.

```
GET /wp-json/skm-events/v1/events
GET /wp-json/skm-events/v1/events/{id}      occurrences of one published event within the horizon
GET /wp-json/skm-events/v1/preview/{id}     title, excerpt (plain text), image, permalink (calendar hover card; Cache-Control: public, max-age=300)
```

List arguments: `from`, `to` (real dates `YYYY-MM-DD`, also `YYYYMMDD`; whitespace ignored), `category`, `tag` (slugs), `featured`, `search`, `limit` (1 to 100; default Events per page), `page`. A malformed or impossible date, a relative or partial date (`today`, `2026-10`, `+7 days`), an array, or `to` before `from` returns `400 rest_invalid_param` ("must be a real date in the form YYYY-MM-DD (or YYYYMMDD)"), as does a mix of the two forms such as `2026-1007`. Every response is the same for every requester: a password-protected event's excerpt and details are left out even for a visitor who has entered its password, so the preview's public cache header can never let a shared cache hand protected text to someone else. Default window: today (or one horizon back when past events are shown) to one horizon ahead; `to` is clamped to five years from today. Totals are in `X-WP-Total` and `X-WP-TotalPages`.

Each item is one occurrence: `occurrence_key`, `post_id`, `title`, `permalink`, `start`, `end` (ISO 8601 with offset), `timezone`, `all_day`, `status`, `excerpt`, `featured_image_url`, `categories[]`, `tags[]`, `venues[]` (id, name, address, lat, lng), `organizers[]` (id, name, email), `series`, `virtual` (mode, provider, public_video_url), `registration_url`, `cta_label`. The private join URL is never included. Only published events are returned.

- `title` is WordPress's rendered title: it can contain HTML entities such as `&#8217;`, and a password-protected event's title starts with "Protected: ".
- `excerpt` is plain text with entities decoded, from `Text::excerpt()` (see [Templates and theme overrides](#templates-and-theme-overrides)), never the theme's excerpt.
- `venues`, `organizers` and `series` contain published posts only. A password-protected venue or organizer is listed by name only: `address` `''`, `lat` and `lng` null, `email` `''`.
- A password-protected event returns `excerpt` `''`, `venues` `[]`, `organizers` `[]`, `series` null, `virtual.provider` `none`, `virtual.public_video_url` `''` and `registration_url` `''`. Its title, dates, status, categories and tags are still returned.
- `status`, `virtual.mode` and `virtual.provider` are always one of the field's choices; an unknown stored value is returned as `scheduled`, `in_person` or `none`.

## iCalendar feed

```
/skm-events.ics
```

Upcoming occurrences from today to one horizon ahead, one `VEVENT` per occurrence (no `RRULE`), as `text/calendar`. Timed events are in UTC; all-day events use `VALUE=DATE`. Canceled events have `STATUS:CANCELLED`, postponed `TENTATIVE`. `SUMMARY` and `DESCRIPTION` are plain text with HTML entities decoded. `DESCRIPTION` is the plugin's excerpt (the manual excerpt, else the first 55 words of the content) and is left out for password-protected events. The feed is served at `/skm-events.ics` directly, with no redirect, under any permalink structure. It is not affected by the REST setting. If it returns 404, re-save permalinks.

## Caching and the query index

Query results are cached in transients (`skm_ev_*`) for **Cache duration** seconds. Keys include the query, the date window, the effective page size, horizon and calendar timezone, and a generation token. With a Cache duration of 0 nothing is read from or written to the cache. A query with a free-text search term (the calendar's search box, the shortcode's `search`, REST `search`) is never cached, so visitors' search text cannot add cache rows. Other combinations of filters and pages each still create a cache row, which expires after Cache duration.

`EventSync` starts a new generation (option `skm_ev_cache_ver`), making every earlier entry unreachable, after any change that could alter results: saves; status changes into or out of published (including Quick Edit); trash, restore and delete; term assignment and term edits; category colour changes; plugin setting changes; timezone and permalink changes; and TEC activation or deactivation. The generation is changed after the write completes, and the TEC migration holds it until its transaction commits, so a concurrent request cannot cache half-written data under the new generation. Superseded entries expire on their own TTL.

To clear the cache by hand, save any event, or run `wp skm-events reindex`.

## Maintenance and WP-CLI

`Maintenance` runs in bounded batches: 50 events per wp-admin page load (not AJAX), 200 per WP-Cron run, chained until done. While work is pending, every request schedules the WP-Cron event on `init`, so the work finishes without anyone opening wp-admin. When done it records `skm_events_maintenance_done` (autoloaded, so the check costs no query afterwards) and the timezone the index was built in (`skm_events_index_tz`). It:

1. re-indexes every event once after an update that changes how dates resolve (1.9.0 is one), and again when the effective fallback timezone changes: the plugin's Default timezone, else the WordPress timezone (`timezone_string` or `gmt_offset`). A settings save that leaves that zone the same does not re-index. The request that changed it processes the first batch at its end; WP-Cron and admin page loads do the rest. Indexing reads the fields and writes only the derived `_skm_*` rows; it never changes a field;
2. deletes this plugin's own `skm_ev_` transients that have no expiry row (written by 1.8.0 when Cache duration was 0). Only rows in the options table are checked; with a persistent object cache there are none.

Both are idempotent.

```
wp skm-events reindex --dry-run     # report events without index rows and never-expiring cache rows
wp skm-events reindex               # index events without index rows, remove those cache rows, flush the cache
wp skm-events reindex --all         # re-index every event (any status except trash and auto-draft), and mark maintenance done
wp skm-events reindex --all --dry-run
```

When WP-Cron is disabled and no system cron calls `wp-cron.php`, the background re-index advances only on wp-admin page loads (plus, after a timezone change, the first batch at the end of that request). With no admin visits, run `wp skm-events reindex --all` after updating and after changing a timezone setting.

## Registration guarantees

**Eligibility.** `RsvpEligibility` is the only place eligibility is decided; the form, the POST handler, the repository, the mailer and the RSVPs screen all use it. Open means: the post exists, is an `skm_event`, is published, is not password-protected for this visitor, has RSVP enabled, has status `scheduled`, and `opens <= now < close`. `close` is the explicit close date, or the start of what is being registered for (the event's start, or the chosen date's start); in per-date scope an explicit close can only bring a date's close forward. A stored date that cannot be read closes registration. Dates are read in the event's timezone. Public submissions re-check everything; the trusted historical import (`RsvpRepository::import_historical()`, used only by `tools/import-tec-rsvps.php`) skips the publication, window and capacity checks and never sends mail.

**Scopes.** Whole event: `occurrence_key = ''`. Per date: the chosen date is resolved server-side from the recurrence engine; a posted date that is not an open date is refused; the row stores `"{event_id}:{Y-m-d}"` (the date in the event's timezone). Capacity, duplicate detection, cancellation, the attendee list, CSV and email are per `(event_id, occurrence_key)`. Rows with `''` stay whole-event even if the event is later switched to per-date. Stored keys are never rewritten.

**Outcomes.** `RsvpRepository::register()` returns one of `saved`, `duplicate`, `closed`, `full`, `invalid`, `storage_error`. A duplicate is recognised only from MySQL error 1062 confirmed by finding the existing row. A failed read is a storage error, never "0 attendees" or "not registered". An active row on a full scope answers `full`, as for anyone else. Mail is sent, and `skm_events_rsvp_created` fires, only after `saved`.

**Privacy of outcomes.** Outcomes with nothing extra to show cross the redirect as fixed words and store nothing: `?skm_rsvp=check|expired|wait|session|closed|full|error` (for `full`, the date comes from `?skm_occ`). A random 32-character token (`?skm_rsvp=<token>`), whose outcome is stored server-side in a transient for 15 minutes and read once, is used only for the thank-you (`saved` or `duplicate`) and for outcomes that name fields to correct (`fields` = missing, `long` = too long). A stored outcome holds only the code, event, date, reason and field keys: no row id and no personal data. A forged value cannot show success. `saved` and `duplicate` show the same text, and the form never shows an exact count of places left. The 1.8.0 `skm_rsvp_result` query argument is no longer read.

**Abuse limits.** Both are sliding windows stored in `{prefix}skm_event_rsvp_limits` under a keyed hash (`wp_hash()`), so no IP address or email address is stored. Each use is reserved atomically (`RsvpRepository::reserve()`): the count and the new row are read and written in the database under a MySQL named lock for that bucket, with no WordPress or object cache involved, so simultaneous requests are counted one after another and can never exceed a limit or lose a use. Different clients and addresses never wait on each other. If a limit cannot be checked (lock timeout or database error) it fails closed: the submission is refused with `wait`, or, for a registration already saved, the email is not sent (`mail_status` `unchecked`). Uses older than a day are deleted as the table is used.

- Per client: at most 10 nonce-valid submissions per 10 minutes from one `REMOTE_ADDR` (`X-Forwarded-For` and similar headers are not trusted). Further submissions answer `wait` ("Too many attempts. Please wait a few minutes, then submit the form again.") and write nothing. `RsvpForm::submit( $post, $client )` applies it only when `$client` is not `''` (`maybe_handle()` passes `REMOTE_ADDR`).
- Per email address (lowercased): at most 3 confirmation emails per 24 hours, site-wide. Later registrations are still saved, with `mail_status` `throttled`; the visitor's message is unchanged.

Proven by `tests/rsvp-concurrency-test.php` with 12 separate processes released together through the real form: one client with 9 of its 10 uses taken gets exactly 1 more (11 told to wait, nothing stored or mailed for them); one address with 2 of its 3 confirmations used, registering for 12 events at once, gets all 12 registrations saved and exactly 1 more email (11 `throttled`); 12 different clients are all allowed.

**Cancellation and re-registration.** Staff cancel per row (nonce, `edit_others_posts`, and `edit_post` on the row's event). Cancelling frees the seat and is safe to repeat. A new registration from a canceled email restores that same row (same id and `created_at`; name and answers updated; `updated_at` set) under the same capacity check and lock as a new registration.

**Concurrency.** Every seat-taking path (new registration, restore) runs under a MySQL named lock per `(event_id, occurrence_key)` (`GET_LOCK`, 5-second wait; a timeout is a storage error). Inside the lock the insert or restore is a single capacity-bounded statement, as a second guard. A deadlock (1213) or lock-wait timeout (1205) is retried once and otherwise reported as a storage error, never as success. `tests/rsvp-concurrency-test.php` races separate PHP processes, each with its own connection, released together. Results on MySQL 8.0.35, InnoDB, REPEATABLE-READ, autocommit on: capacity 1 with 10 racers, 1 saved; capacity 3 with 12 racers, 3 saved; the same email from 8 processes, 1 saved and 7 duplicates; restore racing new registrations for one seat, exactly 1 confirmed; cancel racing registrations, consistent; per-date capacity on two dates, 1 per date (one deadlock between different dates, retried successfully). Other engines and isolation levels have not been tested.

**Mail status.** `mail_status` is `sent` when `wp_mail()` returned true (accepted for sending; delivery is not confirmed), `failed` when it returned false, `disabled` when the event's confirmation switch is off, `throttled` when it was not sent because the address already had 3 confirmations in the last 24 hours (Events → RSVPs shows "Not sent (daily limit for this address)"), `unchecked` when it was not sent because that limit could not be checked ("Not sent (the daily limit could not be checked)"), and `''` for older rows and imports. A mail failure never undoes a registration.

**Schema upgrades.** `RsvpTable::maybe_install()` runs on every load until the schema is verified: the version is recorded only after `SHOW COLUMNS` and `SHOW INDEX` confirm every column and the unique key. Version 2 widened the unique key from `(event_id, email)` to `(event_id, occurrence_key, email)` and added `mail_status` and `updated_at`; version 3 added the abuse-limit table, which is verified too. A failed upgrade is logged, shown to staff as an admin notice, and retried on the next load. Rows are never deleted or rewritten.

## Hooks and filters

| Hook | Type | Arguments |
|---|---|---|
| `skm_events_rsvp_created` | action | `int $rsvp_id, int $event_id, string $email, string $occurrence_key`. After a registration is saved (new, or a canceled one restored). Never for a duplicate or failed save. `$email` is lowercased, as stored and de-duplicated. |
| `skm_events_rsvp_confirmation` | filter | `array $mail {subject, body, headers}, int $event_id, string $email, string $occurrence_key`. The confirmation email before sending. `$email` is the address as typed. Not applied when the email is not sent (confirmation off, or the address's daily limit reached). |
| `skm_events_tec_migrated` | action | `int $skm_id, int $tec_id, string $kind, string $action, TecSource $source`. Inside the item's migration transaction, before it is marked complete. If a callback throws, the item rolls back and the next run fires it again: callbacks must be idempotent and write only to this site's database. |
| `skm_events_rewrite_slug` | filter | `string $slug, string $which` (`event`, `archive`, `venue`, `organizer`, `series`). Flush permalinks after changing. |
| `skm_events_after_toolbar_filters` | action | `ViewState $state`. Below the toolbar's filter form. |

`occurrence_key` was added as the fourth argument of both RSVP hooks in 1.9.0; existing callbacks registered with fewer arguments keep working.

## Tools

Run with `wp eval-file`. Each is a dry run unless `SKM_APPLY=1` is set. `tools/import-tec-rsvps.php` and `tools/verify-rsvp-import.php` run only from WP-CLI; requested over the web they answer 403 "This tool runs only from WP-CLI."

- `tools/import-tec-rsvps.php`: TEC RSVP attendees into the registrations table through `RsvpRepository::import_historical()` (whole-event rows, existing rows kept, no email). `tools/verify-rsvp-import.php` checks the result.
- `tools/verify-urls.php`: checks that old TEC URLs still resolve (read-only).

## Tests

**Standalone** (no WordPress, no database), from the plugin folder:

```
php tests/daterange-test.php
php tests/recurrence-test.php
php tests/viewstate-test.php
php tests/event-mapper-test.php
php tests/organizer-mapper-test.php
php tests/venue-mapper-test.php
php tests/series-map-test.php
php tests/series-mapper-test.php
php tests/tec-recurrence-parser-test.php
php tests/tec-rows-test.php
php tests/import-status-test.php
php tests/category-color-test.php
```

**WordPress-backed**, run with `wp eval-file tests/<name>-test.php`. These create and delete posts, options and table rows, so run them only on a disposable site. Tests that load `tests/support/wp-test.php` refuse to run unless both `DB_NAME` and the live connection name a database matching `^skm_(events_)?it[a-z0-9_]*$`, and refuse when a persistent object cache is active:

- `fields-native`, `admin-editor`: storage layout, legacy fixtures, ACF on/off parity, native editors and settings.
- `browse-dates`: strict dates, timezones and Today, REST 400s, multiple calendars.
- `presentation-pages`: every SKM page over real HTTP on a classic and a block theme. Needs the site's HTTP server running at `home_url()`; `SKM_IT_THEMES=classic,block` picks the themes. Its throwaway classic theme is named per database (`skm-it-generic-tax-<db>`), so suites on different databases can run in parallel.
- `front-fixes`: the public output contract (plugin excerpts, plain-text feed, published-only related posts, password-protected pages, REST of protected events, out-of-range cursors, toolbar in every archive view, the 302 archive redirect, the toolbar KSES allowance) over real HTTP on Twenty Twenty-One. Needs the site's HTTP server running at `home_url()`.
- `rsvp-repository`, `rsvp-capacity`, `rsvp-form`, `rsvp-schema`, `rsvp-concurrency`: eligibility, outcomes, scopes, cancellation, limits, schema upgrade, and the concurrency races (the concurrency test launches its own child WP-CLI processes).
- `featured-strip`: seeds and removes its own fixtures.
- `cache-flush`: writes only cache entries.

The migration tests (`tec-migration`, `migrate-cli`, `tec-source`, `term-mirror`) and `tec-urls` use throwaway databases on the same MySQL server that they create and drop: `tests/support/TecFixtureDb.php` holds TEC source data, and `tests/support/TecDestination.php` points WordPress at an empty copy of the site for the test's writes. `tec-urls` checks the TEC base slugs only: re-registering the post types within one process keeps the default slug's rewrite rules, so the full URL switch, which takes a second request, is not covered by it. `facet-filter`, `calendar-spanning` and `multiday-display` read existing content and create no posts.

### Which tests to run

Test only what a change may have affected. Look up each changed path in the table below and run those tests in one configuration (ACF absent, current WordPress). Do not run the full suite after every change: it takes about 30 minutes, and it is needed only at the points listed under **Full run**.

**For every code change:** `php -l` on each changed PHP file (`node --check` for JavaScript), plus the tests for each area touched. Search for the callers of any function you changed; if a caller lives in another area, run that area's tests too. Changes to documentation only need no tests.

| What changed | Tests to run |
| --- | --- |
| `src/Fields/`, `src/Integrations/Acf.php`, `src/Events/EventSync.php` | `fields-native`, `admin-editor`, with ACF absent, Free and Pro |
| `src/Admin/` (except `MigratePage`), `assets/js/skm-admin.js`, `assets/css/skm-admin.css` | `admin-editor` |
| `src/Events/DateRange.php`, `Occurrence.php`, `Recurrence*.php` | `daterange`, `recurrence`, `viewstate` (standalone), `fields-native` |
| `src/Events/EventRepository.php`, `Cache.php`, `Maintenance.php` | `fields-native`, `browse-dates`, `featured-strip`, `cache-flush` |
| `src/Frontend/ViewState.php`, `ViewController.php`, `Calendar.php`, `Shortcodes.php`, `templates/views/`, `templates/partials/toolbar.php` | `viewstate`, `browse-dates`, `front-fixes`, `featured-strip` |
| Other `src/Frontend/` files, `templates/content/`, `templates/partials/`, `templates/page-classic.php`, `assets/css/skm-events.css`, `assets/js/skm-events.js` | `presentation-pages`, `front-fixes` |
| `src/Frontend/TecUrls.php` | `tec-urls` |
| `src/Rest/`, `src/Feeds/` | `browse-dates`, `front-fixes` |
| `src/Rsvp/` | `rsvp-repository`, `rsvp-capacity`, `rsvp-form`. Add `rsvp-schema` when `RsvpTable` changes, and `rsvp-concurrency` when a lock, a seat-taking statement or the abuse limiter changes |
| `src/Import/`, `src/Migrate/`, `src/Cli/`, `src/Admin/MigratePage.php`, `assets/js/migrate.js` | the standalone mapper and parser tests (`event-mapper`, `venue-mapper`, `organizer-mapper`, `series-map`, `series-mapper`, `tec-recurrence-parser`, `tec-rows`, `import-status`), then `tec-migration`, `migrate-cli`, `tec-source`, `term-mirror` |
| `src/Support/Helpers.php` | `category-color`, plus the tests of the areas that call the changed function |
| `skm-events.php`, `src/Plugin.php`, `src/Autoloader.php`, `src/Activation.php`, `src/Acf/` | every test, in one configuration |
| A test file only | that test |

**ACF Free and Pro.** Add them only for the first row above, or for a change to code that reads fields through ACF or hooks into ACF. Every other area behaves the same with or without ACF, so one configuration is enough.

**WordPress 6.5 with PHP 8.1.** Run the targeted tests there too when a change uses a WordPress function, hook or argument, or a PHP feature, that may be newer than WordPress 6.5 or PHP 8.1.

**Data-dependent tests** (`facet-filter`, `calendar-spanning`, `multiday-display`) need a copy of a site with real events. Run them when a change affects which events a query returns or how multi-day events are placed.

**After a failure,** fix it and re-run the failing test, then the rest of that area's tests. Do not re-run tests that already passed against unchanged code.

**Full run:** every test with ACF absent, ACF Free and ACF Pro, on a stock classic theme (Twenty Twenty-One) and a stock block theme (Twenty Twenty-Five), plus WordPress 6.5 with PHP 8.1. Do one full run, once the work is finished, only:

- before a release, or before merging into `master`;
- when a targeted test fails in a way that suggests the change reaches beyond its area.

Changes to shared code (field storage, `EventSync`, a database table, the plugin bootstrap) are covered by their rows in the table, not by a full run.

---

## Known limitations

- **No interactive map.** The `map` view is a location list: each event with its venue and address, with coordinates in `data-lat` / `data-lng` attributes and an empty container for a map a site may add itself (`window.skmEventsMapReady`). The plugin loads no map provider and uses no API key.
- **Recurrence model.** One rule per event (daily, weekly, monthly, yearly with interval, inclusion and exclusion dates, and an end). It is simpler than some commercial calendars. The TEC migration maps what fits; unsupported extra rules are dropped with a warning in the migration report (for example a non-weekly extra rule on a weekly event, or a "fifth weekday" rule, which becomes "last"). Check representative recurring events after migrating.
- **ICS has no RRULE.** The feed lists each occurrence separately up to the horizon. Subscribers see new dates as the horizon moves.
- **Unparseable event timezones.** A stored timezone PHP cannot read (such as `UTC+8` from TEC) is ignored and the calendar timezone used instead. Choose a named zone in the editor to fix such an event.
- **"Only a few places left" threshold.** A registered address that submits again takes no place. The form's wording changes only when the places left drop to 10 and when the event or date becomes full, so someone who submits an address at exactly one of those points and compares the page before and after can still learn one bit: whether that address was already registered. For an address that is not registered, the same probe registers it (and emails that person when confirmation email is on), which leaves a trace.
- **Late stylesheet on WordPress 6.5 to 6.8.** In a classic theme, a calendar embedded after `wp_head` (a widget, a synced pattern) gets its stylesheet printed just before `</body>`, so a brief flash of unstyled content is possible. A shortcode in the page's own content and every SKM page get it in `<head>`. WordPress 6.9 and later move it into `<head>`.
- **After a timezone change**, the list view and REST can omit or misplace events near the window edges until the background re-index finishes (indefinitely with WP-Cron disabled; run `wp skm-events reindex --all`).
- **Calendar labels** (month names, weekday headings) use PHP date formatting and are not translated to the site language. Registration and email dates are localized.
- **Multiple calendars.** On ordinary pages instances are numbered in render order; if another calendar renders earlier on the request, the visible one becomes instance 2. There is no attribute to choose an instance's parameter prefix.
- **Registrations.** The per-client limit (10 submissions per 10 minutes) counts by `REMOTE_ADDR`: visitors behind one shared office connection share it, and so does every visitor on a site behind a proxy or CDN whose server does not put the visitor's address in `REMOTE_ADDR`. Different dates of one event are locked separately and can occasionally deadlock each other in InnoDB; that is retried once, and a second failure shows the visitor "could not be saved, please try again", never a false success. Actual email delivery depends on the site's mail setup; `Sent` means WordPress accepted the message. Canceled, postponed and past events with RSVP on show a "closed" notice rather than no registration section.
- **RSVPs screen.** Events → RSVPs lists all of an event's (or date's) registrations on one page; it is not paginated. Each answer is size-capped.
- **"Next date" wording.** For a repeating event, the event page's next date includes a date that already started today, while the confirmation email for a whole-event registration names the next date that has not started yet.
- **Password-protected events** still appear in calendars, REST and the feed with their title (WordPress adds "Protected: ") and dates. Their excerpt is empty everywhere, and REST leaves out their venues, organizers, series, video URL and registration URL. Their page and their list card hide the registration link; the page also hides registration, joining details and notes until the password is entered.
- **REST dates.** `from` and `to` accept only real dates (`YYYY-MM-DD`, or `YYYYMMDD`). Relative or partial values that 1.8.0 accepted (`today`, `2026-10`, `+7 days`) return 400.
- **Query cache rows.** Search queries are not cached, but each distinct combination of view, filters and page still creates a cache row, which expires after Cache duration.
- **Editing.** In the block editor, after a save in which a field was refused, the box shows the rejected value until the page is reloaded. An event whose stored End is already before its Start reports the date error on every save until the dates are fixed. Text fields and plain notes remove HTML tags and `%XX` sequences when changed. Meta-box titles are not translatable.
- **Not included:** ticketing or payments, user-submitted events, external integrations, creating Zoom or Teams meetings, a drag-and-drop admin calendar.
