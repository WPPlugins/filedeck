=== FileDeck – Document Library & Download Manager ===
Contributors: josephlines
Tags: document library, download manager, document gallery, document search, client portal
Requires at least: 6.1
Tested up to: 7.0
Requires PHP: 7.4
Stable tag: 2.51.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A searchable document library & download manager — show PDFs or any files in table, grid, gallery or folder layouts, with instant search.

== Description ==

FileDeck is a WordPress document library plugin that turns file collections into a fast, searchable document library with table, grid, gallery and folder layouts. List policies, guides, minutes, forms, resources, or any downloadable files — a PDF library, an Office-document archive, a mixed media collection — with instant search that filters as you type, and have a professional document library on your site in minutes.

**See it in action:** try the [live demo](https://www.getfiledeck.com/demo/) — a real 66-document library, no signup — or read the [documentation](https://www.getfiledeck.com/docs/).

**A free version that's actually usable.** Every layout, every filter, and the Gutenberg block are free, and you can list as many documents as you like. Nothing essential is locked away just to force an upgrade.

= What you won't find elsewhere =

* **Full-text document search** – Pro searches *inside* your PDFs, Office and text files (with optional OCR for scanned documents) — on your own server, so documents never leave your site
* **One-click migration** – switching from Download Monitor, Simple Download Monitor, WordPress Download Manager, Document Library Lite/Pro, Shared Files, Simple File List, Advanced File Manager, BSK PDF Manager, Download Attachments, WP Customer Area or FileBird? FileDeck imports your whole library straight from your own database — no export files, no column mapping
* **Large file uploads** – drawings, scans and video upload in resumable chunks, so your host's upload limit is no longer the ceiling and a dropped connection resumes instead of restarting
* **Library event webhooks** – a signed JSON POST when a document is published, updated, retired or deleted; point Zapier, Make or your own system at it
* **Client areas** – give each client a private document portal with uploads and email notifications

= Free features =

* **Four layouts** – searchable table, responsive card grid, a thumbnail-forward document gallery, or collapsible folders by category
* **Instant search** – filters as you type, no page reloads
* **Filter dropdowns** – categories and tags, plus click-a-category filtering
* **Sortable columns** – title, date, size, type, downloads, and more
* **Unlimited documents** – no cap; search scales automatically as your library grows
* **Download tracking** – per-document download counts
* **Force download or open in browser** – choose per document whether the button saves the file or displays it in the browser, instead of leaving it to each visitor's browser defaults
* **Gutenberg block + shortcode + Elementor, Bricks & Divi** – native block with live preview, a `[filedeck]` shortcode, and native Document Library elements for Elementor, Bricks and Divi — all with the same layout, filter and column options
* **⌘K command palette** – site-wide quick-search overlay that jumps straight to any document
* **Sidebar widgets** – Recent Documents and Top Downloads widgets for any sidebar; access-aware, so restricted documents never show to someone who cannot open them
* **QR codes** – generate a printable QR for any document (offline, nothing leaves your site) for noticeboards and posters
* **Shareable filtered views** – search/filter state lives in the URL with a one-click “copy link”; hover previews show a thumbnail and file details
* **External links** – list documents hosted on Google Drive, Dropbox, SharePoint, or any URL
* **Custom fields & taxonomies** – add any post meta (cf:field) or taxonomy (tax:slug) as a column
* **Document previews** – lightbox preview for PDFs and images, and featured images open in a lightbox from the image column
* **Single document pages** – a clean page with file details and a download button
* **Standalone search & links** – `[filedeck_search]`, `[filedeck_login]`, and `[filedeck_download]` shortcodes
* **Styles to match any theme** – a full design-token system: a "Match my theme" preset that inherits your theme's colours, Minimal/Bordered/Compact presets, a built-in light/dark/auto colour scheme, accent + surface + text colours, plus link styles, custom download-button text, empty messages and pagination — no CSS required, and every element is a `--fdk-*` variable when you want to go further
* **Any file type** – PDF, Word, Excel, PowerPoint, images, audio, video, and more
* **Lightweight** – no jQuery on the frontend; assets load only where a library appears
* **Accessible** – keyboard-sortable columns, ARIA labels, screen-reader friendly

= Switching from another plugin? =

If you're looking for a Download Monitor alternative, a WordPress Download Manager alternative, or a Document Library Pro alternative, FileDeck Pro imports your existing library in one click — documents, nested categories, tags, files, and (where the source records them) download counts and access rules — read straight from your own database. Shared Files libraries import the same way. No export files, no column mapping, safe to re-run, and [we'll help you move free](https://www.getfiledeck.com/switch/) if you'd like a hand.

= FileDeck Pro =

Upgrade for the features organizations need — from $59/year, and your renewal never increases:

* **Full-text search inside files** – search the text inside PDFs, Office documents and text files (optional OCR makes scanned PDFs searchable too); extraction runs on your own server, and results tell you which page of a PDF the match is on so you can jump straight to it
* **Access control & protected files** – role and password restrictions (on categories or any single document) with a deny-all vault and signed, expiring download links — direct file URLs stop working
* **Client areas** – per-client private portals with front-end submission, moderation and new-document emails
* **One-click migration** – from Download Monitor, Simple Download Monitor, WordPress Download Manager, Document Library Lite/Pro, Shared Files, Simple File List, Advanced File Manager, BSK PDF Manager, Download Attachments, WP Customer Area and FileBird (see above)
* **Automatic PDF thumbnails** – plus Office, audio and video previews on top of the free PDF/image lightbox
* **Document lifecycle** – version history, supersede with evergreen links, review cycles, approval workflow and auto-expiry
* **Downloads toolkit** – email/webhook download notifications, daily quotas, per-document download limits (expire after N downloads), optional Cloudflare Turnstile bot friction, lead capture with Mailchimp/Brevo sync, and multi-select zip downloads
* **Require a form before download** – gate downloads behind Gravity Forms, Ninja Forms, WPForms, Contact Form 7 or any other form plugin you already use
* **Attach documents to a post** – tick documents in the post editor and they list automatically at the end of the page
* **Terms before download** – require readers to accept licence conditions or a disclaimer first, with every acceptance recorded in the activity log
* **Analytics & audit** – activity log with per-document history (now including country, referrer and user agent), analytics dashboard, optional GA4 events, CSV export
* **Cloud storage** – browse and attach files from Amazon S3 or any S3-compatible service (Cloudflare R2, Wasabi, DigitalOcean Spaces), plus Dropbox, Google Drive, OneDrive, SharePoint document libraries and Box
* **Publish & embed** – put your whole library on any other website (Wix, Squarespace, Shopify, Webflow, Framer, or a custom front end) with one line of code; embeds show public documents only

Plus custom fields with faceted filtering, CSV import/export, bulk add from the Media Library, change subscriptions, a library health monitor, a GDPR toolkit and more — [see every feature](https://www.getfiledeck.com/features/). An optional AI tier adds records governance — retention schedules, access certification, transmittals, acknowledgment tracking and PDF accessibility screening — plus semantic search, smart collections and "Ask this library". Full pricing: https://www.getfiledeck.com/pricing/

Download Monitor, Simple Download Monitor, WordPress Download Manager, Document Library Pro, Document Library Lite, Shared Files, Simple File List, Advanced File Manager, BSK PDF Manager, Download Attachments, WP Customer Area, FileBird, and FileBird Document Library are trademarks of their respective owners; FileDeck is not affiliated with or endorsed by them.

= Quick start =

1. Install and activate. FileDeck creates a “Document Library” page automatically.
2. Go to **Documents → Add New**, add a title, and attach a file (or paste an external URL).
3. Done — the document appears in your library instantly.

Use the **Document Library block** or the `[filedeck]` shortcode to place libraries anywhere:

`[filedeck layout="grid" category="policies" columns="title,excerpt,size,link" per_page="20"]`

= Shortcode options =

* `layout` – table, grid, gallery, or folders
* `columns` – comma-separated: id, image, title, excerpt, content, categories, tags, date, modified, author, size, type, filename, downloads, preview, link
* `category` – limit to category slugs (comma-separated)
* `per_page` – documents per page
* `sort_by` – title, date, modified, menu_order
* `sort_order` – asc or desc
* `link_style` – button, button_icon, button_icon_only, icon, icon_text, text
* `dl_text` – custom text for the download button/link (default "Download")
* `image_lightbox` – set to 0 to stop featured images opening in a lightbox
* `wrap` – set to 0 to keep every document on a single truncated row
* `scroll_offset` – pixel offset for pagination jumps, for themes with a sticky header

== Installation ==

1. Upload the plugin to `wp-content/plugins/filedeck`, or install it from Plugins → Add New in your WordPress admin.
2. Activate the plugin. A **Document Library** page is created automatically.
3. Go to **Documents** to add your files (from the Media Library or an external URL), and organize them with categories and tags.
4. Add the **Document Library** block to any page or post — or use the `[filedeck]` shortcode — to display your library.
5. Adjust layouts, columns, and styling under **Documents → Settings**.

== External services ==

This plugin can connect to these external services, all only with your opt-in:

**Freemius** — FileDeck uses Freemius to deliver plugin updates, and (for Pro customers) to activate licenses. On activation you are asked to opt in; if you decline, no data is sent and only anonymous update checks are made. If you opt in, Freemius receives basic environment data (site URL, WordPress/PHP versions, active theme/plugins) to power update delivery and diagnostics. This happens when you activate the plugin, opt in, activate a license, or check for updates.
Freemius terms: https://freemius.com/terms/ — privacy policy: https://freemius.com/privacy/

**FileDeck usage ping** — only if you opted in to usage tracking above (and never otherwise), FileDeck sends a small anonymous ping to `https://in.getfiledeck.com/telemetry` once a week to guide the product roadmap. It contains only the plugin/PHP/WordPress versions, the plan tier, a bucketed document count (e.g. "11–50"), and a handful of on/off feature flags (search index, OCR, AI mode, subscriptions). It never includes document contents, file names, URLs, emails, IP-based profiles, or any personal data. Declining or opting out of Freemius tracking disables it completely, and developers can switch it off with the `filedeck_telemetry_enabled` filter.
FileDeck privacy policy: https://www.getfiledeck.com/privacy/

**Cloud storage (Pro, optional)** — if you connect a cloud provider under Documents → Cloud storage, FileDeck contacts that provider's API using credentials you supply, only to list folders and fetch files you choose. Amazon S3 (`*.amazonaws.com`, or the S3-compatible endpoint you configure), Dropbox (`api.dropboxapi.com`, OAuth via `dropbox.com`), Google Drive (`googleapis.com`, OAuth via `accounts.google.com`), and Microsoft OneDrive and SharePoint Online (`graph.microsoft.com`, OAuth via `login.microsoftonline.com`), and Box (`api.box.com`, OAuth via `account.box.com`; terms: https://www.box.com/legal/termsofservice). Nothing is sent to these services unless you set up a connection.
Amazon S3 terms: https://aws.amazon.com/service-terms/ — Dropbox: https://www.dropbox.com/terms — Google: https://policies.google.com/terms — Microsoft: https://www.microsoft.com/servicesagreement

**Bot protection & mailing lists (Pro, optional)** — if you add Cloudflare Turnstile keys, the token from a completed check is verified against `challenges.cloudflare.com` (Turnstile terms: https://www.cloudflare.com/website-terms/). If you connect a mailing-list provider, captured lead names and emails are sent to the provider you chose — Mailchimp (`api.mailchimp.com`, https://mailchimp.com/legal/) or Brevo (`api.brevo.com`, https://www.brevo.com/legal/termsofuse/). Both are off until you configure them.

The optional Pro **AI features** (semantic search and Ask this library) are not part of this free plugin. If you upgrade and enable them with your own API key, the document text you choose to index is sent to the AI provider you pick (OpenAI, Anthropic, or Voyage) to create embeddings and answers. They are off by default and never active in the free version.

== Frequently Asked Questions ==

= Is there a document limit? =

No. The frontend automatically handles large libraries: small libraries get a zero-round-trip inline search index; larger ones paginate efficiently.

= Can I link to files hosted elsewhere? =

Yes — each document can use an uploaded file or an external URL (Google Drive, Dropbox, SharePoint, S3, YouTube, etc.).

= Does it track downloads? =

Yes, every document shows a running download count (visible in the admin list and optionally as a frontend column).

= Does it work with my theme? =

FileDeck uses minimal, namespaced styles designed to inherit your theme's typography, and works with any properly-coded theme.

= I'm on nginx — how do I protect restricted files? =

FileDeck moves restricted documents' files into `wp-content/uploads/filedeck-protected/` and drops in an `.htaccess` deny rule. Apache honours that automatically. nginx ignores `.htaccess`, so add one location block to your server config and reload nginx:

`location ^~ /wp-content/uploads/filedeck-protected/ { deny all; return 403; }`

Until that rule is in place, authorised downloads still work (they are streamed through FileDeck), but the raw files in that folder remain directly reachable. On Apache (and most managed WordPress hosts), no action is needed.

== Screenshots ==

1. Searchable document table with instant search and category filter
2. Full-text search inside your PDFs and Office files — jump to the exact page a match is on (Pro)
3. Grid layout with file type badges
4. Drag-and-drop bulk upload — drop files and each becomes a document
5. Collapsible folder layout — documents grouped by category
6. ⌘K command palette — site-wide quick search that jumps straight to any document

== Changelog ==

= 2.51.1 =
* Fixed (docs): the plugin description named only Elementor among the page builders, though native Bricks and Divi elements shipped in 2.49.0.

= 2.51.0 =
* Improved: the AI tier is now described as what it has become — records governance (retention schedules, access certification, transmittals, acknowledgment tracking, PDF accessibility screening) alongside search by meaning. No functional change; the tier's capabilities were understated everywhere it was described.

= 2.50.0 =
Security and hardening release following an adversarial review of everything added in 2.43.0–2.49.0. All findings are in Pro code; the free build is unaffected.
* Fixed (Pro, multisite): signed download links are now scoped to the site that issued them. On a network, wp_salt() is shared across every site while post IDs are per-site, so a link issued for one site's document could be replayed against another site's unrelated document with the same ID — and a signature deliberately bypasses passwords, access rules and every download gate. Single-site installs are unchanged, so existing links (including emailed transmittals) keep working; on a network, links issued before this release stop verifying.
* Fixed (Pro): restoring an earlier version could replace a document's file while another user held a check-out lock, with no warning. Restores now respect the lock and say who holds it.
* Fixed (Pro): vault offload now uses unguessable object keys, and removes the bucket copy when a file is deleted, its document is deleted or trashed, it stops being protected, or retention archives it. Previously the mirror could outlive the document — which would have made a retention "erasure" untrue.
* Fixed (Pro): the folder importer's scan can no longer be trapped by a symlink loop (a concern now that the daily re-scan runs it unattended), never descends outside its configured root, and never follows a symlinked file. A file is also re-checked immediately before it is copied, closing a swap window.
* Fixed (Pro): S3-compatible endpoints pointing at loopback, private or link-local addresses are refused, and every S3 request now rejects unsafe URLs.
* Fixed (Pro): transmittal numbers are allocated atomically in the database, so two simultaneous issues can no longer receive the same number.
* Improved (Pro): a document refused because its download limit is spent is now recorded in the activity log (once per day), so an owner sees it rather than hearing about it from a recipient.
* Improved (AI): values the model proposes for custom fields now start unticked — they are read out of the document's own text, so they are accepted deliberately rather than by a fast click.
* Improved: bot protection is now described accurately as friction rather than an access control — the grant it issues is not bound to the visitor, and the documentation says so.

= 2.49.0 =
* Added (Pro): SharePoint and Box as cloud storage providers — browse SharePoint Online document libraries (via Microsoft Graph, the same plumbing as OneDrive) and Box folders, attach files, and serve downloads through short-lived per-click links. The full cloud set is now S3 + S3-compatible, Dropbox, Google Drive, OneDrive, SharePoint and Box.
* Added (free): native Document Library elements for Bricks and Divi — the library in each builder's own palette, rendering through the same pipeline as the block and shortcode. Registration is defensive: without the builder present, nothing loads.
* Added (free): translation readiness, declared — a bundled wpml-config.xml tells WPML, Polylang and compatible plugins that documents and categories are translatable and exactly how document data behaves on translation (file references copied, counters per-language).

= 2.48.0 =
* Added (Pro): vault offload — mirror protected files into your connected S3-compatible bucket (S3, R2, Wasabi, Spaces, MinIO) and serve downloads by short-lived presigned link. Every access gate still runs on your server first; local files remain for previews, search and checksums; watermarked serving deliberately stays local so stamping is never bypassed. Requires write (s3:PutObject) credentials.
* Added (Pro): multisite shared libraries — render any network site's library on any other with [filedeck_library site="2"]. One central library, no copies: the central site's access rules, gates and activity log do the enforcing.

= 2.47.0 =
* Added (Pro): server-folder import — point FileDeck at a folder inside wp-content/uploads and every file becomes a document, sub-folders becoming nested categories. Optional daily re-scan makes it a drop folder: SFTP a file in, it appears in the library. Additive and one-way; confined to uploads by the same safety rules as the Advanced File Manager importer.
* Added (Pro): a formal developer surface — `wp filedeck status` and `wp filedeck list` join the existing import/reindex/event commands, and a new developer reference documents the REST routes, signed webhooks and the filters worth scripting against.

= 2.46.0 =
* Added (AI): smart collections — save a plain-language query ("everything a new contractor needs") as a self-updating collection and publish it anywhere with one shortcode. Matching is semantic, the document list refreshes daily and on demand, resolution runs as an anonymous visitor so restricted documents are never baked into a public page, and page views never call the AI provider.
* Improved (AI): auto-metadata extraction — the suggestions box now also proposes values for your custom fields (dates, reference numbers, document types) read from the document text. Each proposal is pre-validated against the field's type and individually approved; nothing is written without your say-so.

= 2.45.0 =
* Added (AI): retention schedules — set a period in years on a category (or per document) and documents are archived or trashed automatically when it runs out. Two locks (rule + global switch), a preview screen of what is due before anything is enforced, capped per day, trash-not-delete, and every action audited to the activity log.
* Added (AI): access certification — every restricted category and exactly who can reach it in one screen, with one-click quarterly attestations and a CSV evidence export. Records who reviewed and when; never edits access itself.
* Added (AI): transmittals — numbered document packages (TX-0001…) issued to named recipients for a stated purpose, emailed as expiring signed links, with a durable register and CSV export.
* Added (Pro): document check-out — claim a document while preparing its next revision; nobody else can replace the file until check-in. Admin release, 7-day auto-expiry, logged.

= 2.44.0 =
* Fixed (Pro): the terms gate and multi-select zip downloads now work together. An acceptance is carried by a cookie, so it covers zip archives (which previously came back empty when terms were required), later downloads on other pages, and second downloads on the same page. The terms and form-gate dialogs now also open when the zip button is clicked, instead of the archive silently skipping every document.

= 2.43.0 =
* Added (Pro): bot protection for downloads — an optional Cloudflare Turnstile check before the first download of a visit, which raises the cost of scripted scraping (it is friction, not an access control: the grant lasts an hour and is not bound to the visitor). One pass unlocks an hour; logged-in users and signed share links are never challenged, and multi-select zips are covered. Documents → Settings → Downloads.
* Added (Pro): mailing-list sync — captured download leads can be pushed straight to a Mailchimp audience or Brevo list. Double opt-in by default, existing contacts are never re-subscribed, and a "Send a test contact" button reports the provider's actual response.
* Added (Pro): S3-compatible cloud storage — point the S3 connection at Cloudflare R2, Wasabi, DigitalOcean Spaces, MinIO or any other S3-speaking service via a custom endpoint (path-style addressing, presigned links included).
* Added (Pro): per-document download limits — expire a document after a set number of downloads. Applies to everyone, signed share links included; raise or clear the limit to reopen it.
* Improved: a document protected with WordPress's own post password is now treated as restricted — its file moves into the protected vault, so the raw uploads URL stops resolving, and listings withhold its excerpt, filename and thumbnail until unlocked.

= 2.42.0 =
* Improved (free): large libraries render page 1 with far less database work. The cost used to climb both with the size of the library and with how much information each document carried, so libraries using custom fields, expiry dates and access rules paid the most. In testing on a 10,000-document library the server-side work behind page 1 fell to roughly a ninth of what it was, and the check that decides when to switch to server-side paging is now flat regardless of library size. Same documents, same order, same access rules.

= 2.41.0 =
* Added (AI): PDF accessibility screening. Documents → Accessibility scans every PDF in your library and lists the ones that fail machine-checkable tests — untagged for screen readers, no document language, no title, or a scan with no text — naming the WCAG criterion each relates to. It is a screening tool, not a compliance check: it finds documents that certainly need work, it cannot certify the rest. Runs locally in background batches; no AI provider is called and no document content leaves your server.

= 2.40.0 =
* Added (free): a one-click sample library — nine documents in three categories, with real PDFs, so you can try search, filters and every layout before adding your own files. Offered at the end of setup and whenever your library is empty, and removable in one click (your own documents, files and in-use categories are never touched).

= 2.39.0 =
* Added (Pro): one-click import from FileBird — the documents you have filed in FileBird folders become FileDeck documents, with your folder tree recreated as nested categories. Photos, video and audio are left in your Media Library rather than imported as documents. Also covers FileBird Document Library, which uses the same folders.

= 2.38.0 =
* Added (Pro): one-click import from WP Customer Area — private files, their categories and their descriptions, with each file's owners recreated as a FileDeck client area so only those customers can still see it. Files stored in its private folder are copied into your Media Library so FileDeck can serve and protect them.

= 2.37.0 =
* Added (Pro): one-click import from BSK PDF Manager — PDFs, nested categories, descriptions, download counts and expiry dates, read straight from its own tables. Documents in a password-protected category, and any marked restricted, arrive restricted to logged-in users.
* Added (Pro): one-click import from Download Attachments — the files it manages become documents with their download counts, grouped into categories named after the posts they were attached to.

= 2.36.0 =
* Added (Pro): one-click import from Simple Download Monitor — downloads, categories (with their nesting), tags, descriptions and download counts, read straight from your own site whether or not the plugin is still active. Downloads that were restricted to logged-in users stay restricted.

= 2.35.0 =
* Added: a full design-token styling system (free). New Display settings — Style preset (Match my theme / Minimal / Bordered / Compact), Colour scheme (Light / Dark / Auto), and Surface + Text colours — let you restyle a library across every dimension with no CSS. The Document Library block gains the editor's colour and border controls, and every element is now a `--fdk-*` variable for full custom control. New shortcode attributes: preset, scheme, surface_color, text_color.

= 2.30.3 =
* Security and reliability improvements. Updating is recommended.

= 2.30.2 =
* Housekeeping: added a screenshot showing full-text search inside files (jump to the matching page). No functional changes.

= 2.30.1 =
* Housekeeping: clearer plugin summary and refreshed listing screenshots. No functional changes.

= 2.30.0 =
* Added (Pro): Publish & embed — put your whole library on any other website (Wix, Squarespace, Shopify, Webflow, Framer, Google Sites, or a custom Astro/Next.js front end) with a one-line snippet from the new Documents → Settings → Publish tab. Snippets can be locked to one destination site, and embeds show public documents only, enforced on the server — restricted documents never appear in an embed's rows, search results or page counts.
* Added: a knowledge-base guide to using FileDeck with headless front ends (Astro, Next.js): the embed snippet, the JSON library endpoint, and signed download links.

= 2.29.1 =
* Fixed: watermarked and view-only PDFs now open properly in the browser's built-in viewer. Because the viewer fetches a document in pieces and each piece was stamped separately, it could stitch together parts of slightly different copies and fail to render.
* Fixed: zip downloads use each document's real filename — files kept in protected storage came through under a scrambled name. The front-end edit form showed that same scrambled name for the attached file.
* Fixed: the standalone `[filedeck_download]` button respects a document's expiry date and its view-only setting, instead of offering a Download button the download itself would then refuse.
* Fixed: a resumed upload no longer risks reassembling incorrectly when the connection drops and a piece is sent twice.
* Fixed: downloading an empty file completes cleanly instead of leaving the browser waiting.
* Security and reliability improvements.

= 2.29.0 =
* Improved: the Settings screen's tabs are now a grouped sidebar — Library, Search, AI, Workflow, and Privacy & data — instead of a row of thirteen tabs that wrapped onto three lines. Every setting is where it was; it's just easier to find. The open section is also in the page address now, so you can bookmark or share a link to it.

= 2.28.1 =
* Improved: every page of your site loads a little less of FileDeck. Around 150KB of code that only the admin screens use is no longer read on visitor-facing requests.

= 2.28.0 =
* Improved: the FileDeck admin menu is shorter and better organised. The screens that do the same job are grouped behind one menu item each — **Import & Export** (upload, bulk add & export, migrate), **Insights** (analytics, activity log, review cycles) and **People** (leads, subscribers, acknowledgments) — with tabs to move between them. Nothing was removed or renamed, and every existing bookmark still works.

= 2.27.1 =
* Improved: libraries with many documents render noticeably faster. Building the page no longer does per-document lookups for each file and thumbnail, so a page of documents now costs the same handful of database queries whether it lists ten documents or five hundred.

= 2.27.0 =
* Added (Pro): one-click import from Advanced File Manager — a managed folder becomes a document library, with sub-folders as nested categories and the files copied into your Media Library.

= 2.26.0 =
* Added: two more download link styles — a compact icon-only button, and an icon next to a plain text link — joining the existing button, button-with-icon, icon-only and text-link options. Set them under Documents → Settings → Display, or per library with `link_style` in the shortcode.

= 2.25.0 =
* Added (Pro): one-click import from Simple File List — files, folders, descriptions, dates and access restrictions, read straight from your own site whether or not the plugin is still active.

= 2.24.0 =
* Improved (AI): semantic search and "Ask this library" now consider every document in the library. On large libraries results were previously drawn from a subset, chosen by how recently a document was indexed rather than by how well it matched. Existing libraries repair themselves in the background; no reindex and no AI provider usage.
* Improved: previewed audio and video can be scrubbed, and an interrupted download of a large file resumes instead of restarting.
* Fixed: renaming (or simply saving) a document category no longer rebuilds the whole search index in the background, which left search incomplete for hours on large libraries.
* Fixed: the Filename column and search index show a document's real filename rather than an internal storage name for documents held in protected storage.
* Fixed: a category password containing a `$` symbol is verified correctly again.
* Improved: filter bars build faster on libraries with several custom-field filters.
* Housekeeping: security and reliability improvements.

= 2.23.0 =
* Added (Pro): resumable chunked uploads — large drawings, scans and video upload past your host's upload limit, and a dropped connection resumes instead of restarting.
* Added (Pro): library event webhooks — a signed JSON POST when a document is published, updated, retired or deleted.

= 2.22.0 =
* Added: search results indicate which page of the library the match is on.

= 2.21.0 =
* Added: a Gallery layout for libraries where the cover image is the point.

= 2.20.0 =
* Improved (Pro): bulk zip download now works for cloud-backed libraries.
* Added: a FileDeck button in the Classic Editor.

= 2.19.1 =
* Fixed: document titles containing an ampersand or other special characters showed the raw HTML character code in the ⌘K command palette, hover cards, upload confirmations and download-notification emails/webhooks. Titles now display as typed everywhere.

= 2.19.0 =
* Improved (Pro): migrating a library now copes with the awkward cases — files a source plugin kept in its own protected folder are copied into the Media Library instead of linked to a dead URL, "CSV UTF-8" exports from Excel import cleanly, re-running an import no longer resurrects trashed documents, and cancelling an import actually stops it.
* Improved (AI): after switching embedding provider or dimensions, "Rebuild all" now re-embeds the whole library, and semantic search ignores stale vectors while the rebuild runs.
* Fixed: "Load more" clicked twice quickly no longer skips a page; the embed-block document picker works on plain permalinks; "Ask this library" recovers instead of hanging on a slow provider; analytics date ranges respect the site timezone.
* Housekeeping: security and reliability hardening across the plugin.

= 2.18.0 =
* Added (Pro): one-click import from Shared Files — files, categories, tags, download counters and password-protected items, straight from your own database with no export step.

= 2.17.0 =
* Added (Pro): one-click import from Document Library Lite/Pro — documents, categories (with nesting), tags and files.

= 2.16.0 =
* Added (Pro): one-click import from WordPress Download Manager — packages, categories, tags, files, download counts and restricted-package visibility.

= 2.15.0 =
* Added (Pro): one-click import from Download Monitor — reads your existing library in place and brings across documents, nested categories, tags, files, download counts and members-only visibility. No CSV export, runs in the background, safe to re-run.

= 2.14.0 =
* Added (Pro): inline document embed — show a document as an always-visible viewer inside page content, via the `[filedeck_embed]` shortcode, a block, or a new Elementor "Document Embed" widget.

= 2.13.0 =
* Added: featured images in the image column now open in a lightbox (free; turn off per library with `image_lightbox="0"`).
* Added: customizable download button text — a new "Download link text" setting, or per library with `dl_text="..."`.
* Added: `wrap="0"` shortcode option to keep each document on a single truncated row.
* Added: `scroll_offset` shortcode option so pagination jumps land below sticky theme headers.

= 2.12.3 =
* Added: quick "Documentation" and "Live demo" links on the WordPress Plugins screen.
* Housekeeping: set the plugin author link.

= 2.12.2 =
* Improved (Pro): a superseded document's page now declares the current version as its canonical URL, so search and answer engines consolidate ranking signal onto the live document instead of splitting it across old versions. The old page itself stays visible with its "superseded by" notice.
* Improved: the plugin description now leads with a plain definition of what FileDeck is.

= 2.12.1 =
* Fixed (Pro): "Download selected as zip" now works with lead capture. The zip button opens the same "enter your details" form as a single download and one submission covers the whole selection; previously the zip request was refused (every document needs a lead token) and the button failed without any message.
* Improved (Pro): if a zip download does fail, the button now says so ("Download failed — try again") instead of failing silently.

= 2.12.0 =
* New (Pro): client areas — assign users to a document category (usernames or emails on the category edit screen) and it becomes their private portal: enforced everywhere (libraries, search, downloads, single pages, WordPress' own REST/sitemap surfaces), with the new `[filedeck_my_documents]` shortcode showing each visitor only their spaces. Add `uploads="1"` and clients can send files into your moderation queue. Assigned users are emailed when new documents are published for them.
* New (Pro): unlike role/password restrictions (padlocked rows), client-area documents are absent from public libraries entirely — a client's document titles are themselves private.
* Developers: `filedeck_client_notification_email` and `filedeck_client_notify` filters.

= 2.11.1 =
* Fixed (AI): watermarked downloads fataled on front-end requests (wp_tempnam is admin-only; now loaded on demand, same as the zip route) — and any unexpected stamping failure now serves the original file and logs, instead of erroring.

= 2.11.0 =
* New (AI): dynamic PDF watermarking — every served PDF is stamped at download time with who received it, from where, and when (singles, every PDF in a zip, and view-only streams). Uses the server's Ghostscript; if it's unavailable the original is served and the failure logged. Documents → Settings → Downloads.
* New (AI): view-only documents — a per-document flag that disables the download button, zip inclusion and the raw file URL (the file moves to the protected vault) while visitors read the document in the browser via a new access-checked view route. Signed share links still download, by design. Framed honestly: deterrence, not DRM.
* Developers: new `filedeck_force_stream`, `filedeck_serve_path`, `filedeck_zip_entry_path` and `filedeck_doc_row` extension points (all inert in the free build), plus `filedeck_watermark_text` and `filedeck_gs_path`.

= 2.10.0 =
* New: per-document delivery control — choose whether each document's button forces a download or opens the file in the browser (Documents → edit → Delivery). "Open in browser" documents show a View button that opens in a new tab. Free feature.
* New (Pro): per-download notifications — an email and/or JSON webhook fires for every download, with the document, the user (or "a visitor"), and the running total. Emails are flood-capped at 200/day site-wide; the webhook is uncapped and non-blocking. Documents → Settings → Downloads.
* New (Pro): download quotas — daily download limits per role, and for logged-out visitors by IP. Zip downloads count per file; signed share links are exempt. Documents → Settings → Downloads.
* Developers: new `filedeck_downloaded` action (fires once per counted download) and `filedeck_download_allowed` filter (final allow/deny gate), plus `filedeck_default_delivery` for a site-wide delivery default.

Earlier releases and the full version history: https://www.getfiledeck.com/changelog/
