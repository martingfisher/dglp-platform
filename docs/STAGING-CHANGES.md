# Staging change log

Changes made to `partnership-doinggoodleeds-org-uk-stg.wordifysites.com`
(`01KZ9TYGCG3CF0WVX8VX736BNG`). Production is untouched throughout.

| When | Change | State now |
|---|---|---|
| 14 Sep | SmartCache `exclude_urls` set to `/dashboard`, `/wp-login.php`, `/wp-admin`, `/wp-json` | applied |
| 14 Sep | Server cron enabled at 5 min | **reverted by Martin**, now off, interval left at 5 |

Reads only, no change: `wp option get theme_mods_blocksy-child` (brand palette),
`wp post list` / `wp post get` (logo attachments).

Production, for comparison: same cache exclusions applied; server cron still off
at 15 min, because enabling it was refused by the permission layer.

## Blocked (resolved 16 September, kept for the record)

**Cannot deploy the plugin to staging.** `martingfisher/dglp-platform` is private,
so the site's `wp plugin install <github zip>` gets a 404. Wordify's
`install_plugin` only accepts wp.org slugs, and `wp eval`, `wp shell` and
`wp config` are blocked, so there is no file-write route from here.

Options, all needing a decision: make the repo public, put a deploy key on the
server, SFTP a zip by hand, or use Wordify's own git deploy if it has one.
Not doing any of these unilaterally.

Until one is in place, WordPress-facing code is lint-clean but unexecuted.
Everything in `tests/run.php` is genuinely verified, because those layers are
deliberately free of WordPress.

Resolved: the repo is public and 0.2.0 is installed and active on staging. See
16 September below.

## 15 September

- Confirmed SmartCache exclusions are now set: `/dashboard`, `/wp-login.php`,
  `/wp-admin`, `/wp-json`. This was a launch blocker and is now clear.
- Installed `hello-dolly` 1.7.2 **inactive**, purely to prove that
  `wp plugin install <public zip url>` works through the hosting API. It does.
  Left in place because deleting a plugin needs a separate go-ahead. Safe to
  delete whenever: Plugins → Hello Dolly → Delete.
- System cron still **off**. Nothing needs it yet.

## 16 September

- Repository made public, by Martin on the Mac, after the API route was refused
  by the permission layer ("Repository settings writes are not permitted through
  this proxy"). Confirmed unauthenticated: repo page 200, `main.zip` 200,
  1,727,274 bytes, valid Zip archive.
- Plugin version 0.1.0 to 0.2.0, **uploaded by Martin through Plugins - Add New -
  Upload Plugin**, not installed from a URL. Carries the member-area app shell,
  the wp-admin client admin, the Organisations screen, the notifications screen,
  and the fix for an administrator being able to publish a pending submission
  with the normal save button.
- `hello-dolly` is gone from the plugin list. Nothing left over from the
  15 September deploy test.
- Mail still off. System cron still off.

Verified on the server the same day:

| Check | Command | Result |
|---|---|---|
| Version and state | `wp plugin list --format=csv` | `dgl-platform,active,none,0.2.0` |
| Dashboard route | `wp rewrite list --match=/dashboard/events` | `^dashboard/?(.*)$` present and matching first |
| Self-repair ran | `wp option list --search=dgl_*` | `dgl_platform_version,0.2.0` |
| Expiry cron | `wp cron event list` | `dgl_run_expiry_sweep` scheduled |
| Mail | `wp dgl mail status` (safe mode off) | `Sending: off (nothing will be sent)` |

`wp eval` and `wp config` stay blocked by Wordify even with safe mode off.
`wp dgl` is allowed only with `safe_mode=false`, because Console cannot vet a
plugin-provided command.

Not checked by me: how `/dashboard/` renders in a browser. This sandbox's proxy
refuses that host (`CONNECT tunnel failed, 403`), so that confirmation is
Martin's.

## 16 September, afternoon

Deploys now run from here. The route is `wp plugin install <url> --force
--activate` through the Wordify console, pointed at a zip committed to the repo
at `dist/dgl-platform.zip`, which unlike a GitHub archive has `dgl-platform/` as
its top-level folder.

**Pin the URL to a commit, not to `main`.** `raw.githubusercontent.com` caches
per CDN edge. A deploy from the `main` URL installed a build from before the
last commit, reported "Plugin updated successfully", and the missing command was
only found by running it. The version number had not moved between those builds,
which is why it was invisible. Both are fixed: the version moves per build and
`dist/README.md` says to pin.

Changes made:

| Change | Why |
|---|---|
| `dgl_mail_redirect` = `martingfisher@gmail.com` | so nothing can reach the real accounts in the user table |
| `dgl_mail_enabled` = `1` | set **after** the redirect, in that order |
| Plugin 0.2.0 to 0.4.1 | invitations, digests, index commands |
| Subscribed `martin@resultsyoucanmeasure.com` to the weekly digest | to test delivery. Remove with `wp dgl digest subscribe <user> --off` |
| Created `Demo: Armley Community Hub` (post 8438) and `Demo: Coffee morning at Armley Library` (post 8439) | the site had no DGLP content at all, so a digest had nothing to carry. Both are prefixed "Demo:" and can be deleted |
| `wp dgl reindex` run once | the index had drifted and there was no command to rebuild it until today |

Staging still has **system cron off**, so digests will not send unattended.
`wp dgl digest status` prints the next scheduled run.

The From address is still `wordpress@partnership-doinggoodleeds-org-uk-stg.wordifysites.com`.
Set `dgl_mail_from` before launch: mail from a `wordpress@` address on a
hosting subdomain is mail that trains a spam filter against the domain.

`smtp2go` is installed but **inactive**, so everything goes out through PHP
`mail()`.

### Public pages, 0.6.0

Published items now have public pages. On staging the demo event is at
`/events/demo-coffee-morning-at-armley-library/` and the listing at `/events/`.
Rewrite rules were flushed after the deploy, because archives changed.

`/grants/` and `/volunteering/` return 404, as intended for this release.

The two `Demo:` posts (8438, 8439) can be deleted whenever DGLP want the site
clean. They are the only DGLP content on staging.

### 16 September, late afternoon: 0.6.1 and 0.6.2

- **Every check before this ran on WordPress 6.7.1.** Staging runs **7.1**.
  `bin/setup-test-wp.sh` had pinned 6.7.1 when it was written and nobody moved
  it. The local install is now on the 7.1 tag with its schema upgraded, the pin
  matches, and the full set was re-run there: unit 1189, integration 430,
  contrast 451 pairs, every browser walk, the six-status leak test. All clean,
  zero PHP notices in the server log.
- `wp dgl invite` used `get_page_by_title()`, deprecated since 6.2. Replaced.
  Verified on staging by looking an organisation up by name.
- Our public breadcrumb is now off by default; Blocksy renders its own.
- Deploys: 0.6.1 then 0.6.2, both from commit-pinned URLs. Version confirmed
  from the server each time.
- Invited `martingfisher@gmail.com` into `Demo: Armley Community Hub` as owner
  via `wp dgl invite send`, so the member area can be walked with a real,
  member-only account. Accepting creates the account; nothing exists until then.
  Withdraw from the Members tab or with `wp dgl invite list` to find it.
- **Wordfence deactivated by Martin** after its brute-force lockout caught his
  own sign-in during the walkthrough. Staging only. **Reactivate before the
  client uses the site.** The lockout is per IP, so it also blocks wp-admin for
  the same connection until it expires.
- **0.6.3 deployed** from a commit-pinned URL, version confirmed from the
  server. Input outlines now 3.8:1; invitation, sign-in and archive wording no
  longer name switched-off types; passwords are eight characters typed twice.
- Martin accepted the invitation: user 11, `dgl_member`, the first member
  account on staging.
- **0.6.4 deployed**: a used invitation link showed a form that looped; it now
  shows a sign-in link and no form.
- Wordfence is **inactive** and its block page is still served, so the block
  is the firewall file (`wordfence-waf.php` via `auto_prepend_file`) enforcing
  a stored IP block on its own. Not touched from here. Clears by waiting, a
  different IP, or removing the `auto_prepend_file` line in `.user.ini`.
- **Wordfence Extended Protection removed by Martin**: the `auto_prepend_file`
  line taken out of `.htaccess` and `.user.ini`, which is what was still
  serving the block page with the plugin inactive. Staging now has no
  Wordfence at all. **Before the client uses the site: reactivate the plugin
  and let it re-enable Extended Protection.**
- **0.6.5 deployed**: a failed sign-in from the member area comes back to the
  member area with a reason, instead of WordPress's own error page; the accept
  screen says what you will sign in with. Martin's username is
  `martingfisher@gmail.com`, not his name.
- **0.6.6 deployed**: sign-in lede is now "Sign in to your admin dashboard."

- **0.6.7 deployed** (16 September, after Martin's first walkthrough): editor
  has no code view and both editor and storage allow only what the toolbar
  makes; every member image is cut to 1600px and stored without metadata;
  the organisation logo upload works (it never had); sidebar darker with
  larger type and a Sign out button; muted text darker; cards spaced;
  types ordered news, events, training. Pinned to commit `e0bcabb`.
  The dashboard.css duplicate token block is gone, so tokens.css changes
  now reach the member area. `check-contrast.mjs` reads `color(srgb)`.
- **0.6.8 deployed**: the open profile tab is a filled navy block with white
  text, not a 3px underline. Pinned to commit `7b8d41e`.
- **0.6.9 deployed**: every text control has the same 2px outline, marked
  `!important` because Blocksy's element-level input rules were beating the
  class (input faint, textarea dark, on the same form). Focus is one purple
  ring, not border plus offset outline. Pinned to commit `d4cbbd5`. The
  Blocksy interaction is NOT VERIFIED from the sandbox (wordpress.org and its
  mirrors are blocked); the fix was proved locally against an injected
  element-level rule, and Martin confirms on staging.
- **0.7.0 deployed** (Impeccable pass): `PRODUCT.md` and `DESIGN.md` now
  record the product and the design system ("The Community Office"). Links
  and focus are Council Navy; cards gently lifted; rails removed except the
  sidebar's teal mark; pending amber unified at 5.96:1; tables scroll inside
  their box on phones and the page no longer scrolls sideways. Pinned to
  commit `28d2a29`. The Impeccable skill is committed under
  `.claude/skills/impeccable/` and export-ignored from the zip.
- **0.7.1 deployed**: archive and restore on the item screen; take down
  with a reason on the review screen, and the queue names the decision just
  made; owners can remove a member from the Members tab. Pinned to commit
  `1e9b13c`. Nothing else on staging changed.
- **0.7.2 deployed**: field edges are 1px at 4.9:1 (were 2px); the file
  control is centred in its box with its button restyled. Pinned to commit
  `2475cb3`.
- **0.7.3 deployed**: the dead ends closed. Profile tabs balance; no-access
  and suspended screens have a way out; a pending member gets "saved as a
  draft" not a refusal; org-less accounts see why there are no tiles; an
  empty facts list says so. Pinned to commit `52c3af7`.
- **0.7.4 deployed**: a name or logo change emails the review team once and
  lists on the front-end queue; `/dashboard/review/org/<id>` decides it
  (accept, or refuse with a note); the sidebar badge counts it. Pinned to
  commit `85c283d`. With `dgl_mail_redirect` set, those team emails land at
  martingfisher@gmail.com like everything else.
- **0.7.5 deployed**: checkboxes and radios sit on their label's first
  line and use Council Navy. Pinned to commit `c8d05f0`.
- **0.7.6 deployed**: bare links in the content column, table cell borders
  and the html background pinned against Blocksy's rules (purple links, a
  column line through table headers, sky blue under short pages). Pinned to
  commit `bd42bb4`. Verified locally against injected theme-style rules;
  Martin confirms on staging.
- **0.7.7 deployed**: the public events listing sorts on the stored date
  key and no longer drops items without one; it had read "no events" above
  a live event. Pinned to commit `1fbaf59`. Demo event 8439 given a start
  date (`dgl_start_datetime` 2026-09-22 10:00:00) since it was created
  without one. Site cache cleared so the listing rebuilds.
- **0.7.8 deployed**: public pages read the stored meta keys, so a real
  event shows its date, venue, summary and facts. Pinned to commit
  `ffca915`. Demo event 8439 given `dgl_summary`; its bare `summary` key is
  an orphan (deleting it is blocked in safe mode, harmless). Cache cleared.
- **0.7.9 deployed**: public cards lifted, fact labels in label style with
  the date leading, "See all events" as a button. Pinned to commit
  `e02ce4e`. Demo event 8439 given a venue, address and postcode
  (`dgl_venue_name`, `dgl_address`, `dgl_postcode`) so the page has facts
  to show. Cache cleared.
- **0.7.10 deployed**: upload ceiling 20MB (was 8MB, which refused the
  phone photos the shrink is for); the 1536 and 2048 sizes are no longer
  made from a 1600px master. Pinned to commit `58f5443`.
- **0.8.0 deployed**: the joining flow. `/dashboard/join` (email, link,
  domain match or register a new organisation), the team's decision at
  `/dashboard/review/join/<id>`, the queue section, the sign-in link, and
  the Email domains box on the wp-admin Organisations screen. DB version 4
  adds `dgl_signups`; the migration now runs on the front end too. Pinned
  to commit `bf2582b`. Demo org 8438 given the domain
  `resultsyoucanmeasure.com` so any address on it can walk the match path.
  A sign-in template bug found on the way (blank screen below the top bar,
  from an unqualified class) never reached staging.
- **0.8.1 and 0.8.2 deployed**: sign-out button gets its air from its own
  margin; review-team accounts with no organisation get a "you are on the
  review team" card instead of "not linked to an organisation"; every
  button variant pinned against Blocksy's element rules (the join page's
  button was teal on staging); the shell fills the viewport so the sidebar
  reaches the bottom of a short page. Pinned to commit `d64c445`.
- **0.8.3 deployed**: a join link opened while signed in shows "you are
  already signed in" with a sign-out that returns to the link; the html and
  body backgrounds are forced cream (the sky blue band was still showing
  under short pages). Pinned to commit `1e7b8a9`.
- **0.8.4 deployed**: the "sky blue band" under short member-area pages
  was the theme's site footer, hooked into `wp_footer` on staging. The
  shell now strips any `<footer>` element from wp_footer's output and keeps
  the scripts; public pages keep their footer. The background pins in 0.8.2
  and 0.8.3 were aimed at the wrong thing. Pinned to commit `602f3c2`.
- **0.8.5 deployed**: the sent screen and the verification email say what
  happens after the two days (start again, request another; only the
  newest link works). Pinned to commit `8f92ed1`. The theme footer is
  still showing under the member area on staging after 0.8.4; the markup
  is being requested from Martin before another attempt.
- **0.8.6 deployed**: member area held to AAA (muted text, status chips,
  amber alerts, danger and teal text all at or above 7:1; `AAA=1
  node bin/check-contrast.mjs` clears 13 routes); `wp dgl mail status`
  reports whether the email logo file is on disk and whether the server
  can fetch it. On staging both pass: file present, 34 KB, HTTP 200
  image/png. The alt-text box Martin saw in one email is therefore the
  mail client not loading images, not the site. `docs/team-guide.md`
  added for the review team. Pinned to commit `ce9e88f`.
- **0.8.7 deployed**: the plugin registers with WordPress's privacy tools.
  Tools > Export Personal Data and Tools > Erase Personal Data now cover
  membership, digest preferences, invitations, joining requests, audit
  activity and authored listings; the policy guide gets a suggested
  paragraph. `wp dgl privacy export <email>` prints the same data and was
  run on staging against a joined address: membership, activity and the
  joining request came back. Pinned to commit `c831d0c`. No data changed.
- **0.8.8 deployed**: email header logo 64px instead of 40px in the same
  88px band (measured in a rendered preview: band 88 before and after).
  The build folder had been swept into git by `git add -A`, so the 0.8.7
  zip carried a stale nested copy of the plugin under `build/`; it is now
  untracked and ignored, and the 0.8.8 zip has no `build/` entries. The
  `--force` install removes the old plugin folder, so the nested copy is
  gone from staging too. Pinned to commit `0f755eb`.
- **0.9.0 deployed**: organisation profile carries Forum Central's
  directory data (fifteen new fields under five headings, fixed option
  lists generated from Jenny's export), `wp dgl org import` with a dry
  run, and the "Show us in the directory" switch any approved member can
  use. Off for everyone until switched. Command confirmed registered on
  staging (refuses a missing file). The CSV itself has not been imported
  on staging yet: it needs to be on the server first, and it is not going
  in the public repo. Pinned to commit `b13a89d`.
- **0.9.1 and 0.9.2 deployed**: `wp dgl probe page <path> <phrase>` reads
  a page from the server itself, which is how the "footer" under the
  member area was finally identified: not the theme footer but a Blocksy
  content block, post 1258, hooked into `wp_footer` and wrapped in
  `<div data-block="hook:1258">`, background `#a8c8e8`. The shell now
  strips footer elements and hook blocks whole, by counting tags. Probed
  after the deploy: `/dashboard/` has no `hook:1258` and no "Cookies
  Policy"; `/events/` still carries the block at byte 209268. Pinned to
  commit `bb86f27`. No theme or content-block settings were changed.
- **Forum Central list imported on staging** (17 September, 08:54 UTC):
  `wp dgl org import .../FC-Member-Orgs-for-DGLP-directory.csv --approve`
  after a clean dry run. 329 organisations created and verified, 0
  skipped; 224 organisations now carry a join domain (223 from the file
  plus demo org 8438); 4 rows had ward "City" and were left without a
  ward. Nobody is in the directory. Sample record 8446 checked field by
  field. The CSV sits in the Media Library at
  `wp-content/uploads/2026/09/FC-Member-Orgs-for-DGLP-directory.csv`;
  delete it once no longer needed.
- **0.9.3 deployed**: submission wizard pass. Starting a submission
  reuses an empty draft rather than adding another; Cancel on an
  untouched draft deletes it; empty drafts untouched for seven days are
  purged on the daily sweep (which needs system cron on). Text inputs
  were 24px wider than their card; fixed with border-box. On phones the
  progress list is one row and the callout waits for the review step.
  Staging had three empty drafts from yesterday's walk (8441 to 8443,
  author 11); left alone, they are reused or purged. Pinned to commit
  `6d50c35`.
- **0.9.4 deployed**: the public directory. `/directory/` (146
  organisations, A to Z, probed from the server), `/directory/<slug>/`
  (Caring Together page probed, "Get in touch" present), search plus
  filters combining (`?q=older&area=older_people` -> 12 match). Run on
  staging: `wp dgl org directory-on` switched on the 146 with Forum
  Central permission (dry run first, 146 both times); the import was
  re-run so descriptions cut at a word boundary (329 updated, 0 new).
  **Config change**: SmartCache `exclude_urls` gained `/directory`, so a
  member's switch shows at once; production will need the same. SmartCache
  purged once after. Email preferences tab reworded as asked; file control
  button centred (checked locally, not on staging's font). Pinned to
  commit `5679717`.
- **0.9.5 deployed**: owners are emailed when a name or logo change is
  accepted or refused (the refusal carries the note word for word). The
  admin notice and the queue line that claimed "the member has been told"
  are now true. Rendered both messages locally and checked the layout;
  not sent on staging yet, since that needs a real change to decide. To
  see one: as an owner, change the organisation name, then decide it from
  the queue; mail goes to the redirect address. Pinned to commit `aab52dc`.
- **0.9.6 to 0.9.8 deployed**: probe-only builds, no member-facing change.
  `wp dgl probe page --post` (urlencoded), `--multipart` and
  `--file=png|text|blob:N` exist to chase Martin's nginx 403 on POST to
  `/dashboard/edit/8442/1/`. From the server every variant reached
  WordPress with HTTP 200: plain fields, an HTML paragraph, a link, a
  `<script>` tag, an empty file part, a real PNG, 2, 10 and 16MB blobs,
  and the wizard's exact field set. So the block is not on the body's
  content or size as seen from the server. Caveat: a firewall may trust
  the server's own address, so this does not prove the firewall never
  inspects bodies. Waiting on the exact submission and the response
  headers from the browser. Pinned to commit `cd5e1ae`.
- **0.9.9 deployed**: a file over 20MB is refused in the browser before it
  is sent, with the size and the limit written under the control (checked
  with a 25MB file locally: refused, control cleared, a good file clears
  the error); the pressed wizard button reads "Saving…" or "Sending…"
  while the request runs; the organisation page keeps areas of work as
  tags and turns every other list into a labelled list. BEAT's page probed
  on staging: the new lists are in the markup. Pinned to commit `f620c4f`.
  The 403 on POST is still open: from the server every variant including a
  link plus an image reaches WordPress, so the difference is in the
  browser's request; waiting on a retry with the link alone and the
  response headers.
- **0.9.10 deployed**: organisation description allows 650 characters
  (was 400); the directory page folds a long one at about 320 with a
  More/Less button, whole text without JavaScript; a phone with no digits
  ("N/A") is not shown. The mid-word cuts on staging are in Forum
  Central's export: 72 of 197 descriptions are exactly 255 characters in
  the file. Owners will need to complete those. Pinned to commit `66b751d`.
- **0.9.11 deployed**: images are redrawn to 1600px and re-encoded in the
  browser before upload (a 7.2MB 4000x3000 JPEG left the browser at
  350KB, 1600x1200, and was stored at that size); a new or reused draft
  starts with the contact details from the organisation's last item, else
  the profile and the member's name (checked in a browser: step 3 opened
  with name, email and phone filled). The 403 was one specific 1.7MB
  phone photo; its neighbour passed, so the trigger is in that file's
  bytes. The re-encode means the server never sees the original bytes.
  Not yet retried with that photo on staging. Pinned to commit `3a026c5`.
- **403 on POST closed** (17 September): Martin retried the same 1.7MB
  phone photo after 0.9.11 and it uploaded. The trigger was in the
  original file's bytes, which the browser-side re-encode no longer
  sends. Probe builds 0.9.6 to 0.9.8 stay in the plugin as tooling.
- **0.9.12 deployed**: every coloured side rail removed (notification
  feed items, active nav item, change diff, gated-field note, public
  "date has passed" notice, email note box). AAA walk clear. Pinned to
  commit `09cad3c`.
- **0.10.0 and 0.10.1 deployed** (17 September): repeating events (one post
  per series, weekly/fortnightly/monthly, end date up to six months, skip
  dates), `/events/calendar/` day by day for eight weeks, events list
  ordered by next date, "Dates and times" card and "Keep it listed" button
  on a live event's screen, the two-weeks-before reminder with a one-click
  extend link, load-more-on-scroll on every paged list, a Review button on
  each queue row. Verified by wp-cli: version 0.10.1, `dgl_platform_db_version`
  5, `^events/calendar/?$` rule listed, `/events/calendar/` 200 with title,
  `/directory/?pg=2` carries `rel="next"`, autoload.js enqueued on
  `/events/`. SmartCache exclusions now include `/events/calendar`.
  `wp dgl reindex` run. The demo event 8439 is now a weekly Tuesday series
  ending 27 September; the "still running?" email was sent to the redirect
  address with `wp dgl series remind 8439`. The Wordify console runs
  `wp cron event run` without plugins loaded (0.003s, no listeners), so the
  hourly hook could not be exercised from here; the server's own cron will
  run it at 12:53 GMT, and `wp dgl series status 8439` shows "Reminded for"
  once it has. Pinned to commit `f823988`.
- **0.10.2 to 0.10.4 deployed** (17 September): events ask "Where it
  happens" (in person, online, both); venue, address and postcode are only
  asked and required when there is somewhere to go, online and hybrid get a
  "Link to join online"; every earlier event was marked in person by the
  schema-6 migration (`dgl_platform_db_version` 6, demo event 8439 reads
  `in_person` and its page shows "Where it happens: In person"). Review
  team gets a Decided screen (`/dashboard/review/decided/`, filtered by
  outcome) and a refusal can be reopened into the queue, an archived item
  restored from the review screen, a live one taken down as before. The
  Blocksy breadcrumb over the directory and calendar read "Home > News";
  it now reads Home > Events > Calendar, Home > Directory, and Home >
  Directory > organisation (probed on all three after a cache clear; the
  theme's filter is `blocksy:breadcrumbs:items-array`, found with the new
  `wp dgl probe grep`). `wp dgl probe file|grep` read files under
  wp-content for exactly this kind of question. Pinned to commit `ca4bc2f`.
  Known: the member-area list tables are cramped at phone width; that is
  the shared table partial and predates this release.
- **0.10.5 deployed** (17 September): member-area tables (queue, Decided,
  category lists, archive, home activity, members, invitations) turn into
  cards at phone width: title, then type, status and date on one line, then
  a full-width button. Checked at 390px on six screens locally, no sideways
  scroll; desktop rows unchanged; contrast walk clear. Verified on staging
  by version (0.10.5) and by reading the rule out of the served stylesheet.
  Pinned to commit `5ac943a`.
- **0.10.6 deployed** (17 September): an impeccable adapt pass over the
  member area at phone width. Every pressable control is at least 44px on
  a phone (checkbox and radio rows, filter chips, crumbs, text-shaped
  links, wizard steps, list-card titles); the top bar is one line (brand
  and Back, the rest is in the menu); the wizard footer stacks with
  Continue first and full width; type floors stop nested em sizing taking
  chips to 11px and help text to 12px; the sign-in lede says "member
  area" not "admin dashboard" and its Remember me box is 22px. Checked on
  seventeen screens at 390px: no sideways scroll, no target under 44px
  except the WordPress editor toolbar; unit suite and both AAA walks
  clear. Recorded in DESIGN.md. Pinned to commit `6eef41e`.
- **0.10.7 deployed** (17 September): an impeccable adapt pass over the
  public pages. On a phone the directory's four filters fold behind one
  "Filters" button (open when a filter is set, always shown without
  JavaScript), so the search box and the first results share the first
  screen; list and calendar titles are 44px rows; calendar month links,
  the calendar link, Clear and the organisation contact links are
  thumb-sized. Checked on seven public screens at 390px and 1280px
  locally: no sideways scroll, no target under 44px on the phone pass;
  contrast walk clear. Staging could not be screenshotted from here (the
  egress proxy blocks the browser), so the theme-framed result is NOT
  VERIFIED visually; the markup is confirmed served. Pinned to commit
  `8e2ccdd`.
- **Header sign-in connected** (17 September, theme setting, no plugin
  change): Blocksy's header Account element read "Register/Login" and linked
  to `#`. Set in `theme_mods_blocksy-child` (header_placements, item
  `account`): logged-out label "Sign in" linking to `/dashboard/`, logged-in
  label "Member area" linking to `/dashboard/`, and the item added to the
  mobile off-canvas menu, which had no sign-in at all. Relative URLs so the
  same setting works on production. Production needs the same five values
  set by hand in the Customizer (Header > Account), or via `wp option patch`
  as recorded here, because the plugin deploy does not carry theme settings.
- **Join button in the header** (17 September, theme setting): a Blocksy
  header button item `button~dglp-join`, text "Join", linking to
  `/dashboard/join/` in the same tab, rounded like the other header
  buttons, placed after Sign in in the desktop top row and at the end of the
  mobile off-canvas menu. Set with `wp option patch insert` on
  `theme_mods_blocksy-child`; production needs the same item added in the
  Customizer.
- **0.11.0 deployed** (18 September): every picture needs a description
  ("What the picture shows", step 1, required when there is a picture,
  written onto the attachment as alt text, warned about on the review
  screen; a stored picture now survives a failed step); news is listed for
  three months from approval and then asked about two weeks before the end
  with the same one-click extend as a repeating event (schema 7 gives every
  live story an end date, never sooner than two weeks out). Verified locally
  in the browser: picture without a description stops step 1 with the
  picture still on screen; the public img carries the alt; the news reminder
  sends, the confirm page reads "still current", the item screen's "Keep it
  listed for another 3 months" moves the date. Unit suite 1767, integration
  732. Pinned to commit `037f8ca`.
- **0.11.1 and 0.11.2 deployed** (18 September): copy to a new draft (words,
  picture, venue, contact and topics; not the dates); owners can make a
  colleague an owner or a contributor, with an email and a notification;
  System health under Organisations in wp-admin (cron, email, index, queue,
  reminders, digests, directory, in words, Fine/Look/Broken). 0.11.2 fixed
  a fault 0.11.1 shipped with: the hourly listeners now accept no arguments,
  so a bare do_action cannot break them. Verified on staging: version
  0.11.2, schema 7, the live news story now carries a listed-until date of
  16 December. Unit 1774, integration 756. Pinned to commit `588366c`.
- **0.11.3 deployed** (18 September): Feature it. Moderators pin a live event
  or news story for 7 or 14 days from its review screen; it sits first on its
  public list with a Featured stamp, drops back on its own by the hourly hook,
  the organisation is told. Ordering is a left join in SQL, not a meta_query
  clause, which kept the date order intact. Unit 1777, integration 766.
- **0.12.0 deployed** (18 September): Add to calendar. Every event page has
  "Add to your calendar" (`/events/<slug>.ics`, a series as one entry with
  its rule and skipped dates); the calendar page has "Subscribe in your own
  calendar" (`/events/calendar.ics`, every live event, refreshes twice a
  day). Unit 1794, integration 787. Staging's timezone is UTC+0, not London,
  so the files go out in UTC (correct now, an hour out in summer) until the
  setting is changed.
- **0.13.0 deployed** (18 September): Cancelled. The owning organisation
  marks an event cancelled (stays a week with a Cancelled stamp, banner and
  note on its page, struck through on the calendar, STATUS:CANCELLED in its
  .ics, then comes off) or cancels one date of a series (struck through on
  the calendar and the event page, no longer the next date). Undoable from
  the item screen. Unit 1805, integration 817.
- **Timezone set to London** (19 September): `timezone_string` was empty
  (UTC+0). Now `Europe/London`, so the .ics files carry a TZID and the
  hourly sweep reads wall-clock times in the right zone. Production needs
  the same under Settings > General.
- **0.14.0 deployed** (19 September): Topic and When filters on the public
  lists (`?topic=<slug>`, `?when=today|week|weekend|month|next-month`, the
  latter on events only). A series counts when its next date is in the
  window. Paging and autoload carry the filters. The phone fold script is
  now one partial shared with the directory. Unit 1816, integration 828.
- **0.15.0 deployed** (19 September): Help. "Help" in the member sidebar
  (`/dashboard/help/`) and "Team guide" under Review team
  (`/dashboard/help/team/`, moderators only): contents list, sections,
  questions people ask as open-and-close answers, and "Download as PDF"
  (`.../pdf/`). The PDF is built by the plugin's own writer, Helvetica, no
  library, and parses in an independent reader. Unit 1829, integration 841.
- **0.16.0 deployed** (19 September): Reports under Review team
  (`/dashboard/review/reports/?month=YYYY-MM`): the month's decisions,
  approvals by type, median time to approve, organisations and people, the
  site today; CSV of the month's decisions and of every listing per type
  (`.../csv/decisions|events|news|training/`). Same from the CLI:
  `wp dgl report`, `wp dgl export`. Unit 1829, integration 863.
- **0.17.0 deployed** (19 September): Team notes on the review screen,
  for moderators only: kept on the item through edits, counted on the queue
  rows, never in the audit trail, notifications or a copy. Unit 1829,
  integration 875.
- **0.18.0 deployed** (19 September): join form guard. Honeypot, a signed
  clock (under three seconds is a robot), and a rate limit of three links
  per address and ten per connection an hour. Robots are shown "sent" and
  nothing is sent (`join_blocked` in the audit trail). Unit 1829,
  integration 886.
- **0.19.0 deployed** (19 September): joining with an address that already
  has an account now shows "You already have an account" with Sign in (the
  address filled in) and Set a new password, instead of an error line. The
  honeypot field is renamed so no browser autofills it. New
  `wp dgl join status <email>` for "the email never came". Martin's two
  join attempts on 19 September did send: staging redirects every email to
  martingfisher@gmail.com (`dgl_mail_redirect`). Unit 1829, integration 891.
- **0.19.1 deployed** (20 September): one rule for typed web addresses.
  Every address box (wizard, organisation profile, join form, wp-admin)
  is a text box with a URL keyboard, takes "example.com" and stores
  https://example.com; http:// typed on purpose is kept. The editor's link
  button puts https:// on a bare domain instead of http://. The External
  links check reads links in the words too and flags http links where
  https works. Unit 1842, integration 899.
- **0.20.0 deployed** (20 September): plain http:// refused everywhere,
  by Martin's decision: address boxes, links in the words (a pasted
  document with an http link is sent back at save with the links named),
  and the join form's website. The editor upgrades a typed http:// to
  https://. The External links check fails an older listing that still
  carries one. `wp dgl links audit` lists stored http links. Help guides
  updated. Unit 1846, integration 905.
- **0.20.1 deployed** (20 September): security sweep. Every POST handler
  checks a nonce, every query with input is prepared, uploads go through
  WordPress's own type check with a jpeg/png/webp allow-list, tokens are
  hashed or random and compared in constant time, downloads use sanitised
  file names, rich text is filtered to the toolbar's tags. Two tidy-ups
  shipped: a direct-access guard on the 31 pure classes that lacked one,
  and one interpolated (input-free) query rewritten with prepare. Unit
  1845, integration 901.
- **0.21.0 deployed** (22 September): the topic list. Twenty-eight topics
  decided by DGLP, carried in `src/Topics/Topics.php` and seeded on the
  first load after deploy (`dgl_topics_version` now 1). `wp dgl topics
  list` on staging shows all twenty-eight present, none hand-added before
  it, every count 0. The old site's core categories are untouched; what
  happens to the legacy posts is still to be decided. Unit 1932,
  integration 879 (the same 29 environment failures as before). Merged
  from PR #1, rebased on to `main` at `8521423`.
- **0.22.0 deployed** (22 September): news stays up, imported organisations
  asked to check their details, integration suite passes anywhere. Schema 8
  ran on the first plugin-loaded command: `dgl_platform_db_version` 8, and
  the two demo stories (8441, 8443) lost `dgl_listed_until` and
  `dgl_expires_at`; none had been expired. Organisation 8768 (imported
  17 September) has no `dgl_org_checked_at`, so it carries the prompt.
  Also on staging today, by Martin's decision: 83 draft posts deleted and
  the MailChimp category (51) deleted; see `docs/topics.md`. Unit 1932,
  integration 912.
- **0.32.1 deployed to production** (23 September): the top bar reads
  "Admin area" for the review team and "User area" for members and for
  anyone signed out; the sidebar's accessible name follows it.
- **0.32.0 deployed to production** (23 September): the picture is
  uploaded as soon as it is chosen (an admin-ajax endpoint the wizard's
  script posts to, same nonce and permission as the step), so AltText.ai's
  description reaches "What the picture shows" while the member is still
  on the step; a preview appears and the hidden id is set so the save keeps
  the picture. The description is no longer demanded: `image_alt` is
  suggested from the picture, not required with it; the review team's
  checks still flag a picture with no words. Without JavaScript the old
  path is unchanged.
- **0.31.0 deployed to production** (23 September): the picture
  description in the wizard is filled from the attachment's own alt text
  (which AltText.ai writes on upload) whenever the member left it blank,
  on the step after an upload and whenever the step is shown; a typed
  description is never replaced; cut to the field's 150 characters. Also
  on production today: `wp dgl news duplicates --apply` archived 115
  spare copies (the console timed out after 60 seconds but the run
  completed: 463 live before, 348 after, a second pass finds nothing);
  an archived copy's address answers 301 to the kept story, checked on
  one. Two same-title stories on different dates were left alone.
- **0.30.0 deployed to production** (23 September): `wp dgl news
  duplicates`, and run on production on Martin's decision, dry run first.
  Same title and same publish minute means the same story twice; the
  richer copy is kept, the spare is archived with a pointer to the kept
  one so its address redirects. Numbers in `docs/legacy-news.md`.
- **Production** (23 September, afternoon): DGLP pushed the staging site
  over its parent, partnership.doinggoodleeds.org.uk. The push carried
  the plugin at 0.28.1 and every data change made on staging: the 527
  converted stories, the archive of the 66 event announcements, the three
  owner organisations and the moves to VAL, every topic (the report says
  all live news items have one), the Top Bar menu with Events, the London
  timezone, `dgl_platform_db_version` 8. Checked by wp-cli on production:
  463 live news, 133 under VAL, legacy addresses rewritten to the new
  domain. On Martin's instruction 0.29.0 was then installed on production
  and the cache cleared. Two staging leftovers are on production and need
  Martin's decision: `dgl_mail_redirect` still sends every email to his
  Gmail, and the demo and test content (demo stories, demo organisation,
  expired demo event, "TEST - IFG") is live. Staging is to be suspended
  and deleted; from here on the record is production. Production's page
  cache (SmartCache, TTL a day) excludes /dashboard, /wp-login.php,
  /wp-admin and /wp-json only; adding /directory, /events/calendar and
  the search and filter query parameters was refused by the host:
  "Cache exclusions are not enabled for this team yet, contact support".
  Also seen: a large number of the imported stories exist twice, same
  title and same date under two ids (the old site held a copy under its
  own categories and a MailChimp copy); worth a dedupe pass.
- **0.29.0 deployed** (23 September): five things from Martin's list.
  (1) Site search: a `?s=` request now renders the plugin's results page,
  organisations, news, events and training in their own sections with
  counts and "See all" links; matches title, body and summary (name and
  description for an organisation); live and listed only. The header
  search box needs no change for the results page; its live dropdown is a
  theme setting (see the note in the reply). (2) "Member area" is "User
  area" in the user-facing strings: the top bar, the sign-in and join
  pages, the help pages, the privacy policy text. Roles and the Members
  tab keep their names. (3) The review team's "Decided" screen is
  "Approved": it opens on what is on the site, and its filters (All,
  Refused, Expired, Archived) still reach the rest. (4) The organisation
  form's ward question reads "What ward is your primary location in?".
  (5) Two partials extracted so the lists, the directory and the search
  render the same rows and cards: `public/card-row`, `public/org-card`.
- **0.28.1 deployed** (23 September): `wp dgl news set-topics`, a by-hand
  topic change with an audit row, because the console cannot run core
  taxonomy commands with the plugin loaded. Used to correct the four guessed
  topics flagged on 22 September (see `docs/legacy-news.md`).
- **0.28.0 deployed** (22 September): `wp dgl news move-legacy` (converted
  stories whose old categories were only the given ones, to another
  organisation) and `--first` on `suggest-topics`; the phrase rules
  reordered so subject topics outrank the broad ones and Men's Health is
  on the list. Run on staging on Martin's decision, dry runs first: see the
  two entries below this one's date in `docs/legacy-news.md`. Unit 1963,
  integration 965.
- **0.27.1 deployed** (22 September): `wp dgl probe page` accepts an
  absolute https address, so the server can read a partner site the
  console's operator cannot reach. Used to compare the topic-less stories
  with their sources: forumcentral.org.uk files its news under the same
  subject categories the old partnership site had (Health and Care 679,
  Communities of Interest 237, Mental Health 124, and so on), so Forum
  Central's stories arrived with topics; doinggoodleeds.org.uk (VAL) has
  only News (1786), Blog (196) and Good news (8), so VAL's stories arrived
  with none. "Volunteer Drivers Needed", "Jimbo's Fund" and the Bramley
  Baths stories are all on doinggoodleeds.org.uk under News or Blog, and
  none is on forumcentral.org.uk. The 67 topic-less stories whose only old
  categories were news or blog are therefore VAL's, and the import gave
  them to Forum Central by default. Not yet moved; Martin's call.
- **0.27.0 deployed** (22 September): `wp dgl news suggest-topics`, a
  keyword pass over the topic-less stories' headlines and summaries against
  DGLP's topic list; report by default, `--apply --actor=<id>` sets them
  with a "worth a check" audit row each. Unit 1960, integration 964.
- **0.26.2 deployed** (22 September): `wp dgl news topicless`, a report of
  the live news items with no topic and the old categories each carried,
  for the review team to work through. Unit 1932, integration 963.
- **0.26.1 deployed** (22 September): `wp dgl news archive-legacy`, and run
  on staging on Martin's decision: the 66 imported stories that the old
  site filed under its Events categories (event announcements, all past)
  archived through the ordinary transition as user 1, so each has an
  `archived` audit row and can be restored from the Decided screen. Live
  news on staging: 529 before, 463 after. Details in `docs/legacy-news.md`.
- **0.26.0 deployed** (22 September): an Organisation filter on /news/ and
  /events/ beside Topic (and When): every approved organisation with
  something live on that list, from the index in one query; `?org=<id>`
  in the address, combinable with the other filters. Checked in a browser
  locally: filtering /news/ to one organisation shows only its rows and
  the heading counts them. Found and fixed on the way: the archive query
  hook returned early for news (no date field to sort on) before applying
  the filters, so ?topic= on /news/ changed the heading and nothing else,
  and a featured story was not ordered first there either. Events were
  unaffected. Unit 1932, integration 957.
- **0.25.0 deployed** (22 September): the review screen's "Who sent it"
  card gains "Move it to another organisation": a list of approved
  organisations and a "Move it" button, moderators and administrators, any
  status. The item keeps its status, the index row follows so the new
  owner's dashboard lists it, and the audit row names both organisations.
  Driven in a browser locally: moved a story from one organisation to
  another, the alert and the audit row agreed. Unit 1932, integration 953.
  Also on staging today, on Martin's go-ahead: three organisations created
  (Forum Central 8802, Voluntary Action Leeds 8803, Leeds Older People's
  Forum 8804; approved, not in the directory), a backup taken, then
  `wp dgl news import --org=8802 --owner=forumcentral:8802,val:8803,lopf:8804`:
  527 old posts converted in place (Forum Central 435, VAL 92), none
  skipped, 71 without a topic (retired categories only), 1 without a
  picture. `dgl_news` live count 529; the `post` type has one row left, a
  Yoast Duplicate Post rewrite draft (5831), untouched. Details in
  `docs/legacy-news.md`.
- **0.24.0 deployed** (22 September): four things. (1) The rows under the
  featured block on /news/ and /events/ are open, not boxed: square picture
  left, chip, title, a summary line, then the slash-separated meta, a
  hairline between rows; the side cards beside the featured item lose their
  boxes too. The summary is the one the member wrote, else the story's first
  words. Autoload unchanged. (2) A **Featured** box on the wp-admin edit
  screen of any item: "Feature for 7 days", "14 days" or "Stop featuring
  it", applied on Update, same rule as the dashboard (moderators and
  administrators, live items only), same audit rows. Driven in a browser
  locally: feature, then stop, both reflected in the box and the audit.
  (3) `wp dgl news import`: converts the old site's published posts into
  news items in place, keeping id, slug, dates, author, picture and words;
  categories become topics by DGLP's mapping; owner from `--org` and
  `--owner`; old `/category/story/` addresses answer 301. Doc:
  `docs/legacy-news.md`. Not yet run on staging: the owning organisations
  need deciding first (see the note below). (4) A bug found on the way and
  fixed: the item page never showed the story body. The template read a
  meta key the wizard never writes (the story lives in post_content), so
  every item page on staging rendered with `dgl-pub__layout--nobody`.
  Verified on /news/demo-story-three/ before the fix. Unit 1932, integration
  945. Dry run of the import on staging after the deploy (owner set to the
  demo organisation only to make the run possible; nothing was changed):
  527 posts would convert, 71 with no mapped topic (their old categories
  are all on the retired list), 1 without a picture; health-and-social-care
  389, communities-of-interest 142, mental-health 69, featured 58, the rest
  under 50 each. The real run waits on Martin naming the owning
  organisations.
- **0.23.1 deployed** (22 September): the featured block on /news/ and
  /events/ now appears from two live items (one large, up to three
  beside), not four; staging has two live stories, so the pattern was
  invisible there. With it, a latent loop bug fixed: with fewer than four
  items the side loop probed `have_posts()` past the end, WordPress
  rewound the loop and the featured items repeated as rows. Checked
  locally in a browser with 2, 3, 4 and 5 stories (lead 1; side 1, 2, 3,
  3; rows 0, 0, 0, 1). Unit 1932, integration 920. Pinning is unchanged:
  moderators and administrators use "Feature for 7 days" or "14 days" on
  the item's review screen; a featured item takes the large slot.
- **0.23.0 deployed** (22 September): the news and events pages restyled
  to Martin's pattern: one featured item large (pinned, else first in the
  list) with three beside it, then rows of a square rounded picture, topic
  chip, title and a slash-separated meta line (news: organisation / date /
  reading time; events: when / where / organisation); filters as one quiet
  line under the featured block; autoload unchanged; a navy tile where
  there is no picture. `src/Frontend/Cards.php`. AAA contrast walk clean.
  Theme, staging only: the Top Bar menu (23), which already had "News"
  (5056, to /news/) and "Jobs", gains "Events" (8801, to /events/) between
  them; Jobs moves to third. That is where Martin wanted the two lists.
  Earlier the same day a "News and Events" item with a mega menu had been
  added to the main menu by mistake and rendered wrongly (the Blocksy
  content-block option only applies to items below the top level); those
  three items (8798, 8799, 8800) were deleted. The "News and Events" mega
  menu block (1323) is a Blocksy content block the content tools refuse
  to edit, so on Martin's go-ahead its links were changed by scoped
  `wp search-replace` on `wp_posts.post_content` (regex lookaheads,
  because the console blocks `<`, `>`, `\` and `$` in commands): All News
  and Forum Central News to /news/, Events to /events/, in both the block
  markup and the block's JSON attributes. Each pattern matched exactly two
  rows: the block and its one revision (8235). "Newsletter Sign up" still
  links to "#": it has nowhere to go yet. The block is attached to no
  menu item.
- **0.33.0 deployed** (23 September, production): joining redesigned so
  anyone with a proven address can pick their organisation from the list,
  and so the same organisation can never be recorded twice. After the link
  is used the page offers three routes: the domain match (as before, straight
  in), an organisation picked from the full list with a search-as-you-type
  picker over a plain select (a claim: pending contributor, queue row "Wants
  to join X", the team approve as owner if nobody is in it or contributor
  otherwise, or refuse without touching the organisation; owners emailed),
  or a registration for one not on the list. A registration is checked by
  the new pure `Org\Duplicates` against every live and binned organisation
  before anything is created: the same name once The, Ltd, CIC and the like
  are set aside, the same website or email domain, the same charity number,
  or the same postcode with a similar name is refused and offered as a
  claim instead ("Join X instead"); a similar name or the same postcode is
  shown once as "Is it one of these?" and the answer recorded. The same
  check runs while the person types (`MatchEndpoint`, keyed to the sign-up
  token, 60 asks an hour), refuses an approved name change that would
  duplicate, stops `wp dgl invite org` and warns on the import. The review
  screen shows a claim's note, how close the address is to the organisation
  and who is in it; a registration's likely matches with reasons, the bin
  included, and an Attach action that moves the person into the existing
  organisation, fills gaps in its record, records the domain and deletes the
  empty duplicate. Sign-ups carry a `kind` column (schema 9, backfilled on
  migrate). Four new emails, report counters, help and team guide copy,
  `docs/joining.md` records the reversal of the 16 September must-match
  rule. This replaces "ask a colleague to invite you" everywhere.
  Unit 2038, integration 1063. Walked locally in a browser: the picker
  (keyboard and mouse), a claim through to the pending dashboard, a hard
  block by website with "Join instead", a soft "Is it one of these?" with
  "No, none of these", the live check while typing, JavaScript off (the
  select carries 365 names and a claim submits), the queue rows, the claim
  review screen and approve, the registration review screen with likely
  matches, "It is this one" and Attach; AAA contrast walk clean over 13
  routes. A fresh backup was requested before the install but sat queued
  for seven minutes without starting, so the install went ahead on the
  manual backup of 15:48 the same day (1.1 GB, ready) plus the nightly
  automatic one; the change is one added column. Production after: version
  0.33.0 (`wp plugin get`), `dgl_platform_db_version` 9 (`wp option get`,
  written only after dbDelta and the backfill ran), the join page serving
  "Join the user area", cache cleared. The `kind` column itself is NOT
  VERIFIED directly on production: the console blocks `wp db` and no
  plugin command prints table columns. The same dbDelta added it on the
  local site, and the first real claim or registration will show it in
  the review queue.
- **0.33.3 deployed and run** (23 September, production): dead links taken
  out of the content. Martin exported the Broken Link Notifier results (780
  rows, 1 July to 31 August, front-end visits to the old pages): 552 were
  empty anchors, 77 pointed at Forum Central's old hosting address
  forumcentral.wordifysites.com (no longer resolves), 71 were 404s on other
  sites, 4 were 404s on this site, the rest timeouts. The plugin only scans
  posts and pages, so the migrated stories were never checked; its settings
  still need the platform's post types ticked. New `wp dgl links unlink
  --from=<url> [--apply] [--empty] [--actor]` reads a list of dead
  addresses (dist/dead-links-2026-09-23.txt, 164 addresses; the 4
  Cloudflare email-protection ones are skipped because they work), unlinks
  each one in every story, event, training item, page and post with the
  text kept, and treats every link to the dead host as dead whether listed
  or not: pointed at the migrated story here when there is one (legacy
  slug, de-duplicated survivor, or any live story), unlinked otherwise.
  Pure stripper `Tools\DeadLinks` with unit tests (2053 passed). Seeded
  local story proved unlink, rewrite and leave-alone. Production dry run
  then apply: 193 links in 103 posts, 5 rewritten, 188 unlinked, an audit
  row `links_unlinked` per post with each address. Four stories still
  carried the dead host afterwards as plain text in the body (an address
  written out, not a link), and a dry run showed 58 occurrences across
  `wp_posts.post_content` counting revisions and image or document paths,
  so `wp search-replace https://forumcentral.wordifysites.com/
  https://forumcentral.org.uk/ wp_posts --include-columns=post_content`
  swapped them for the live Forum Central domain: 58 replacements. Stories
  containing the dead host afterwards: 0 (was 50). 0.33.1 and 0.33.2 were the same
  command before two fixes found by the local seed test; 0.33.3 is what
  ran. Three partner records (Forum Central 8802, VAL 8803, LOPF 8804)
  filled earlier the same day from their own websites, fetched through the
  site's probe because the sandbox proxy blocks them: website, description,
  email, phone, address, postcode, email domain; LOPF's charity and company
  numbers; the other two print none.
- **0.34.0 deployed** (24 September, production): trust per organisation,
  per content type, set by the review team from the Admin area. New
  Organisations section under Review team (`/dashboard/review/orgs`): every
  organisation with its verification state, trust setting and member count,
  searchable by name, 24 a page. Open one for its trust switches, people,
  details, live and refused counts and a Trust changes history. "Trust this
  organisation" is off for all to start; on reveals Trust News, Trust
  Events, Trust Training and Trust edits to already approved items. The
  decision is made at submit time from the item's type and whether it is an
  edit; a refusal or take-down switches everything off; an unverified
  organisation's switches are kept but do nothing. Every change is audited
  (`trust_changed`, note is the new setting) and the owners are emailed.
  Schema 10 migrates the old level into the new `dgl_trust` meta (2 becomes
  everything, 1 edits only, 0 off) and keeps `dgl_trust_level` in step for
  the index; moderators gain `grant_dgl_trust`. The wp-admin Organisations
  box shows the setting read-only with a link to the new page. Review
  screens show the setting and, for a live item that skipped the queue,
  which switch let it through. Unit 1998, integration 1095, contrast AAA
  clear on the two new routes.
- **0.34.1 deployed** (24 September, production): cards stacked in the main
  column of a review page (the organisation page's Trust and People cards)
  had no gap between them. They now keep the same spacing as the side column.
- **0.35.0 deployed** (24 September, production): the review team edit an
  organisation's details from its page in the Organisations section, and
  the section sits directly under Review queue in the menu. The Details
  card holds the same form the owners see on their Organisation tab,
  folded until opened (and open after a failed save); every
  field, name and logo included, is written at once with a duplicate-name
  check, audited as `org_updated` against the team member with the note
  "Updated by the review team.", and a member's waiting name or logo
  request is answered by whatever the team save. The side card keeps what
  is set in wp-admin only: email domains, plus the live and refused counts.
- **0.35.1 deployed** (24 September, production): on the organisation page
  the details card comes first and is titled "Organisation details"; Trust
  is second.
- **0.35.2 deployed** (24 September, production): a "DGLP Admin area"
  widget at the top of the WordPress dashboard for the review team: a
  button to the review queue with the waiting count, links to
  Organisations, Approved, Reports and the team guide. Members never see
  it.
- **0.35.3 deployed** (24 September, production): on the review screen the
  External links check is the last row, directly above "Check the external
  links now", so the result of pressing it is where the eye is. A pending
  story or event shows a "Feature it" note saying the buttons appear once
  it is live; the card itself is unchanged and still live-only.
- **0.36.0 deployed** (24 September, production): the review team can hide
  an organisation from the public directory. A Directory card under Trust
  on the organisation page says whether it is shown, asked to be shown, or
  not switched on, with "Hide from the directory" / "Stop hiding it". Hiding
  writes `dgl_org_directory_hidden`, which the directory query and the
  single entry both honour; the organisation's own switch is untouched, so
  stopping restores what it chose. Audited as `directory_hidden` and
  `directory_unhidden`; the member's Organisation tab says the team have
  hidden it. Also: the empty list sentence on News, Events and Training
  is now "Nothing is listed here at the moment." (Training read "There are
  no training").
- **0.37.0 deployed** (24 September, production): a head for every public
  page the plugin owns (`src/Frontend/Seo.php`): meta description, canonical,
  Open Graph and Twitter tags, and JSON-LD. NewsArticle for news; Event with
  dates, venue, online location, organiser and offer for events; Course or
  EducationEvent for training; Organization with address and contact for a
  directory entry; CollectionPage with an ItemList for the lists and the
  directory; BreadcrumbList throughout. Filtered and searched lists are
  noindex. The social image is the item's picture, else its organisation's
  logo, else a card made on the server (`src/Frontend/OgCard.php`, GD,
  Montserrat, 1200 by 630, saved under `uploads/dgl-og/`, remade when the
  words change). If Rank Math is printing the head the same values go to it
  through its filters and only the schema is printed here; on production
  Rank Math prints nothing at all today (no title, tags or sitemap: Martin
  to look in Rank Math > Dashboard), and the site is set to discourage
  search engines, so every page still carries core's noindex until that is
  switched off at launch.
- **0.37.1 deployed and run** (27 September, production): `wp dgl demo
  events` (`src/Demo/Command.php`), which makes seven varied live events in
  one call and removes them in one: a weekly Tuesday coffee morning
  (series), the autumn fair (featured for 14 days), a hybrid volunteer
  induction with a booking link, an online paid money workshop with no
  picture, a wellbeing walk with an accessibility note, a trustee evening
  with a capacity, and a family craft afternoon that is then cancelled.
  Every one carries `dgl_demo`, is indexed with a next date, and is
  audited as `seeded`. Run on production for Demo: Armley Community Hub
  (8438) with `--images`, so Martin can see the Events page render;
  `wp dgl demo events --remove` takes them away. Integration 1148.
- **0.37.2 deployed and run** (27 September, production): `wp dgl demo
  training`, seven demo training listings for Demo: Armley Community Hub:
  safeguarding level 1, fundraising for small groups (online, paid), first
  aid at work (three days, paid), mental health first aid (blended, two
  dates, funded), trustee essentials (online evening), Canva for charity
  comms (donation) and volunteer management (blended, paid with
  bursaries). Same marker, same `--remove`. Integration 1155.
- **0.37.3 deployed** (27 September, production): a calendar leaf on every
  event row and on the three cards beside the featured event: month over
  day, white card, left of the picture (`Cards::date_block()`). A series
  shows its next date; a cancelled event's leaf is faded. Events only for
  now, training to follow once Martin has seen it. AAA contrast walk clean.
- **0.37.4 deployed** (27 September, production): the calendar leaf on
  Training too, and on the featured item, with the start time under the
  day when there is one. The meta line no longer repeats the date of the
  thing: it says where, who, and "Posted: <date>", so the date of the
  event or course (on the leaf) and the date it was listed are never
  confused. A series says its pattern in the line and its next date on the
  leaf. Martin's feedback, 27 September.
- **0.38.0 deployed and run** (27 September, production): the weekly
  round-up as Martin intended it. Every approval subscribes the member
  (`Store::subscribe_default()` from the five approval paths: join
  approval, claim approval, domain join, merged registration, invitation),
  and `wp dgl digest subscribe-approved` backfilled members approved before
  this. Send slots are fixed in the site's timezone (`Frequency`): Tuesday
  08:00 weekly, 08:00 daily, the 1st at 08:00 monthly; a digest covers the
  one period before its slot; a quiet period sends nothing but is stamped,
  so the next one still covers one period. This also fixes the first-send
  bug: "never sent" used to be worked out from the current clock, so cron
  never sent anyone their first digest. Subject "Your weekly round-up: N
  new things from ...". `List-Unsubscribe` and one-click POST headers on
  every digest; the unsubscribe page shows one button on a visit and acts
  on the POST, so link scanners cannot unsubscribe people. The join form,
  the approval email and the Email preferences tab say the round-up comes
  with membership and how to stop it. Wordify server cron switched on
  (every 15 minutes): every WordPress scheduled job had been overdue since
  23 September. Mail redirect to Martin kept until launch. Unit 2019,
  integration 1174.
- **0.38.1 deployed** (27 September, production): the round-up is laid out
  in sections, Events then News then Training, each with a heading, and
  every event or course carries the calendar leaf from the site (month
  over day) beside its title, with the weekday, time and place under it;
  a story shows the day it was posted. Soonest first within a section.
  The heading reads "Your weekly round-up" rather than "New from
  DGL.org.uk". The plain-text alternative carries the same sections and
  dates. Martin's feedback on the first two digests he received.
- **0.38.2 deployed** (27 September, production): the digest job runs every
  five minutes on its own interval instead of hourly, sends 400 per cadence
  per run, and holds a lock so two runs can never send the same digest
  twice; an hourly schedule left by an earlier version is replaced on
  upgrade. 5,000 subscribers due at 08:00 are away by about 09:05. Every
  digest also carries `Precedence: bulk`. For Martin's question about 5,000
  sends a week.
- **0.38.3 deployed** (27 September, production): `wp dgl digest send <user>
  --again` resends the whole of the last period, for checking the email's
  look; a manual send no longer stamps a quiet slot. Sent to Martin.
- **0.38.4 deployed** (27 September, production): the Choose file button on
  the Logo and picture fields sits centred in the 45px field box. The file
  input is now a flex row, and its rule carries `.dgl-dash` so it is not
  outranked by the shared field rule, which had left the button at the top
  of a box grown to the theme's line-height.
- **0.39.0 deployed** (27 September, production): a working sample of the
  agreed home page at `/samplehome/`, built from the wireframe with live
  content: hero, quick links, what the partnership does with the three
  partners, the next six events and three courses with calendar leaves,
  the newest five stories with the featured one large, the directory
  count with a search box into the directory and area-of-work chips,
  three testimonial placeholders, and the weekly round-up call to action.
  Funding is a labelled placeholder until the Grants type is switched on.
  The hero photo and the testimonials are options (`dgl_home_hero`,
  `dgl_home_testimonials`), so the team can fill them without a release.
  The page is `noindex` while it is a sample. `src/Frontend/Home.php`,
  `templates/public/home.php`, home styles in `assets/public.css`,
  integration tests, docs.
- **0.40.0 deployed** (27 September, production): the home page's live
  sections as shortcodes, so the front page is built in Blocksy on the
  theme's own page: `[dgl_home_events]`, `[dgl_home_news]`,
  `[dgl_home_training]`, `[dgl_home_funding]`, `[dgl_home_directory]`,
  `[dgl_home_roundup]`, with `count`, `heading`, `link`, `areas` and
  `text` attributes. The sections are partials under
  `templates/public/home/`, shared with `/samplehome/`, which stays as the
  reference. The public stylesheet loads only on a page that uses one, and
  the grids use container queries so they adapt to the theme's column.
  `src/Frontend/HomeBlocks.php`, docs, integration tests.
- **0.41.0 deployed** (30 September, production): spaces to hire. Two
  post types, `dgl_venue` (a building at one address, public page at
  `/spaces/<slug>/`) and `dgl_space` (a hall, room, kitchen, garden or the
  whole building, fixed to its venue at creation, no page of its own),
  both ordinary submittable items with the wizard, revisions, review,
  trust, audit and checks unchanged; a space has three wizard steps and
  no topics. `parent_id` on the index (schema 11). A venue's archive,
  take-down, reject and restore carry its spaces with it as one action
  with one email; moving a venue moves its spaces. Find a space at
  `/spaces/` with search, people, ward, kind, price band and access
  filters, priced venues first, and a List / Map toggle (Leaflet
  vendored, OpenStreetMap tiles, drawn only when asked). A venue page
  with a gallery, quick facts, one card per space, an enquiry form that
  emails the venue's contact (honeypot, signed stamp, origin check, rate
  limits, no nonce because the page is cached), a "Where and who" card,
  a map with one pin and a sticky Enquire bar on phones. "Spaces to hire
  at N venues" on the organisation's directory page; a search group;
  `EventVenue` schema. Postcodes placed on postcodes.io when a venue goes
  live or an edit lands, cached per postcode; `wp dgl spaces geocode` and
  `pins`. `wp dgl demo spaces`. Two fixes found on the way: a space with
  no rate read back as the registered 0.0 default and said "Free" rather
  than "Price on request" (space meta is read raw now), and a phone
  number with spaces was hidden on venue and organisation pages and in
  schema. `docs/spaces.md`, team guide, help pages, DESIGN.md,
  PRODUCT.md, the proposal from PR #3 under `docs/wireframes/`. Unit
  2219, integration 1341.
- **0.41.1 deployed** (30 September, production): the demo seeder makes
  five venues and fourteen spaces (a scout hut and a sports pavilion
  added) so the client can see a fuller list. Seeded on production under
  the demo organisation 8438 with `wp dgl demo spaces --org=8438
  --images`; `wp dgl demo spaces --remove` takes them away.
- **0.41.2 deployed** (30 September, production): the demo church hall's
  postcode was one postcodes.io does not know (LS12 1SR), so it had no pin
  until corrected by hand to LS12 1SF and re-placed with `wp dgl spaces
  geocode`; the seeder carries the real one now. The spaces commands
  print raw titles, not `&#8217;`.
- **0.41.3 deployed** (30 September, production): `wp dgl probe page
  --post=... --referer=<url>` sends a Referer, so the enquiry form can be
  posted from the console the way a browser posts it. A test enquiry about
  the Main hall at Westside Community Centre was posted from the server
  and answered 302 to `?sent=1`, which the code reaches only after the
  message is handed to `wp_mail()` and the audit row is written. Mail is
  still redirected to martingfisher@gmail.com, so that is where it lands.
- **0.42.0 deployed** (30 September, production): the header's search box
  is replaced by a magnifying glass that opens a search dialog in the
  middle of the screen with a row of kinds to look in (All, Events, News,
  Training, Spaces to hire, Organisations). The theme's Blocksy Pro "Search
  Input" element is dropped from the header layout as it is read
  (`theme_mod_header_placements`), so nothing stored changes; the button
  joins the Top Bar menu and, for the phone drawer, the Main Menu
  (`wp_nav_menu_items`); the dialog is printed once on `wp_footer`. The
  results page carries the same chips and offers the spaces list when
  nothing matches. "Spaces to hire" added to the main menu before Contact
  (`wp menu item add-custom`). `src/Frontend/Finder.php`,
  `templates/public/finder.php`, `assets/finder.css`, `assets/finder.js`,
  tests, docs. Unit 2235, integration 1352.
- **0.42.1 deployed** (30 September, production): the search boxes on the
  results page and in the dialog keep a white ground and one navy ring on
  focus. The theme's own search-input rules had outranked the plugin's
  class, so the box was invisible until clicked and then wore a teal double
  ring.
- **0.42.2 deployed** (30 September, production): the magnifier sits in a
  Council Navy disc with the icon in white, and the theme's fill on menu
  svgs is turned off, which had painted the lens as a solid disc.
- **0.42.3 deployed** (30 September, production): the member's pair on a
  listing reads "Take off the site" and, once archived, "Put back on the
  site", with the confirm, the archived note, the flash, the help page and
  the activity line all saying that putting it back goes through the
  review team first. "Restore" was hiding that. Martin asked whether a
  Show-on-the-site toggle would be better; decided against, because off is
  instant and on is a request, which a toggle cannot show. The review
  team's own "Restore and review again" is unchanged.
- **0.43.1 deployed** (30 September, production; 0.43.0 was built and not
  installed): on a venue page the
  summary moves into the main column so the enquiry card starts level with
  it, the card stays in place as the page scrolls (scrolling inside itself
  when taller than the window), and a "Bigger map" button on the small map
  opens it in a dialog about 60% of the screen wide with dragging, zoom
  and a popup. "Spaces to hire" moved from the Main Menu to the Top Bar
  after Jobs (`wp menu item add-custom top-bar`, main-menu item 9497
  deleted).
- **0.43.3 deployed** (30 September, production; 0.43.2 built, not
  installed): every public field
  (directory search, Find a space filters, the enquiry form) keeps a white
  ground and one navy ring on focus. The theme's teal focus border and
  glow had shown inside the plugin's ring as a double edge.
  Leaflet's attribution links read in navy rather than its own blue,
  which was 4.65:1 on the map's ground.
- **0.43.4 deployed** (30 September, production): the enquiry card is no
  longer clipped to the window and scrolled inside itself. It sticks only
  when it fits in the window (measured by the script, re-measured on
  resize); otherwise it sits in the flow and the page is at least as deep
  as the card. Martin saw the card cut off at the foot of a short venue
  page.
- **0.43.5 deployed** (30 September, production): Martin found the bigger
  map opened once in Chrome on the live site and not again after closing
  by clicking outside; not reproduced locally (opens and closes repeatedly
  in Chromium). The "Bigger map" button moves to the top corner of the
  small map above every Leaflet layer (it sat partly under the attribution
  strip, which is layered higher), the open and close clicks are delegated
  at document level in the capture phase, the hidden attribute is set and
  removed explicitly, and the button no longer carries aria-expanded.
  Martin confirmed on the live site in Chrome that it opens again after
  closing.
- **0.43.6 deployed** (30 September, production): on a venue's dashboard
  page the "Spaces at this venue" card sat flush on top of the two columns
  below it (0px above, 24px between). It keeps the same 24px below.
- **0.44.0 deployed** (30 September, production): an "On the site" switch
  on every live venue and space for the organisation (and the team). Off
  hides it at once: off Find a space, the search, the organisation's page
  and the map, its page answers 404, enquiries stop, a hidden venue takes
  its spaces with it; on brings it back at once. No review either way.
  Audited as hidden/shown; a "Hidden" chip in the dashboard lists and on
  the review screen; the checks warn on a space under a hidden venue.
  On venues and spaces the archive button reads "Archive" with a confirm
  that points at the switch for a temporary closure. Martin's case: a
  venue shut for a refurbishment, and members not knowing how to get it
  back from the archive. `src/Spaces/Visibility.php`, help, docs, tests.
- **0.44.1 deployed** (30 September, production): the switch card reads
  "Visible on the site" / "Hidden on the site" with Martin's wording at
  full text strength, the switch's own word is On/Off, and the whole
  button is 48px tall with a hover fill so it is easy to hit.
- **0.44.3 deployed** (30 September, production; 0.44.2 built, not
  installed): the switch becomes two
  radio choices, Visible on the site and Hidden on the site, with a Save
  button, because the change reloads the page and the wait made people
  press the switch again. On submit the Save reads "Saving…" and the form
  locks until the page returns; choosing what is already chosen says so.
- **0.45.0 deployed** (10 October 2026, production): the mail settings
  (sending, From address and name, team inbox, redirect) on the System
  health page in wp-admin with a Save button, and as WordPress abilities
  `dgl/get-mail-settings` and `dgl/update-mail-settings`, so the team
  never need the console. New `dgl_mail_team` option: with an inbox set,
  the review team's notifications go there and not to each moderator.
  Martin's instruction, done the same day: `dgl_mail_redirect` deleted,
  `dgl_mail_from` and `dgl_mail_team` set to hello@doinggoodleeds.org.uk.
  Venue enquiries still go to the venue's contact and members to their
  own addresses. Unit 2235, integration 1375.
- **0.45.1 deployed** (10 October 2026, production): `wp dgl mail trace
  <address>` asks SMTP2GO's activity log, from the server with the
  SMTP2GO plugin's own key (never printed), what became of mail to an
  address: processed, delivered, bounced, deferred. For "did it arrive?"
  when nobody has sight of the inbox.
- **0.45.2 deployed** (10 October 2026, production): the trace reads the
  SMTP2GO plugin's own key the way the plugin stores it (AES-256-CTR under
  AUTH_KEY, from the plugin's open source), so nothing has to be pasted
  anywhere; a read-only reporting key can still be saved under Email
  settings and is preferred when present. 0.45.1 sent the stored
  ciphertext and SMTP2GO refused it.
- **0.46.0 deployed** (12 October 2026, production): one featured item per
  list at a time (news, events, training, grants, volunteering each have
  their own). Featuring an item takes the pin off any other of the same
  type, with an audit row and the "No longer featured" notice to that
  organisation. The review card shows a warning box naming the item that
  would be replaced and its end date, and the Feature buttons ask to
  confirm; the wp-admin box shows the same warning and is retitled
  "Featured item". The box is no longer on venues and spaces, matching the
  review screen, and the rule refuses them by any route. Unit 2248,
  integration 1388.
- **0.47.0 deployed and run** (14 October 2026, production): jobs from
  Voluntary Action Leeds. `[dgl_val_jobs]` (carousel) and
  `[dgl_val_jobs layout="feed"]` list VAL's vacancies, read nightly at
  about 2am from WP Job Manager's feed on val.org.uk, with logos copied to
  `uploads/dgl-val-logos/`. `wp dgl` needs the console's safe mode off, so
  the first fetch was run through the plugin's own cron event instead:
  `cron event run` skips plugins on this console and did nothing, then a
  page load rescheduled it and a request to `wp-cron.php` ran it. Live: 24
  jobs, 21 logos as 17 files, all served. Server cron is on at 15 minutes,
  so the nightly run lands between 02:00 and 02:15. Unit 2325,
  integration 1420.
- **0.47.1 and 0.47.2 deployed** (14 October 2026, production): the icon
  lists in the header's mega menus read wrapped lines as separate items
  (line height and gap both about 2); now 1.3 and 12px apart, measured
  live in Volunteering, Support and Resources, lists with their own
  spacing unchanged. The rule Greenshift writes per block to make an item's
  link cover the item now ships sitewide in `finder.css`, with a focus
  ring. `[dgl_val_jobs]` takes a count up to 100. Every link out of the
  jobs block opens VAL in a new tab and says so to screen readers.
  Unit 2325, integration 1423.
- **Jobs page restored** (14 October 2026, production): "Search Jobs"
  (page 1738, trashed 3 October) republished at `/search-jobs/` with
  `[dgl_val_jobs layout="feed" count="100" heading=""]` under its hero,
  added by Wordify `replace_in_post` (one revision). Its Top Bar item
  (1741) shows again. SmartCache cleared after. Checked live: 24 jobs.
- **Not done, needs the editor**: the "Megamenu | Volunteering" content
  block (1367) has no links on any item. Wordify's console caps a WP-CLI
  command at 1,000 characters and its content tools refuse
  `ct_content_block`, so the links are to be added in the Greenshift
  editor (list in PR #5). "Trustee Recruitment" and "Corporate
  Volunteering and Social Value" have no matching page yet.
- **Not done, blocked** (resolved 15 October, below): clearing SmartCache
  after each nightly jobs update.
- **0.47.3 deployed** (14 October 2026, production): the jobs block has
  24px above and 32px below, so on the jobs page the All link no longer
  sits hard under the hero nor the credit on the footer (0px each before,
  24px and 32px after, measured live at 1440px and 390px). The page is
  renamed "Jobs" (title and the hero's saved heading, two revisions by
  Wordify); its address stays `/search-jobs/`, which the Top Bar item
  follows by page ID.
- **0.47.4 deployed; jobs page moved to `/jobs/`** (14 October 2026,
  production): renamed pages now redirect from their old address (301),
  as WordPress already does for posts; old slugs are kept in
  `_wp_old_slug`. `/jobs/` was the old-site "Jobs" category (52, empty,
  on the plugin's retired list), so its slug became `jobs-retired`
  (`wp term update`), then page 1738 took `jobs` and `search-jobs` was
  added as its old slug by hand (the console skips plugins, so the hook
  that records it did not run). The deploy rebuilt the rewrite rules with
  every plugin loaded (version stamp 0.47.4, triggered through
  `wp-cron.php`); `wp rewrite flush` from the console was deliberately not
  used, as it would drop every plugin's rules. Checked live: `/jobs/` is
  the page (24 jobs), `/search-jobs/` 301s to it, the Top Bar links to it,
  `/news/`, `/events/`, `/dashboard/`, `/directory/`, `/spaces/` all 200.
- **Found, not caused by this, fixed in 0.47.5 below**: every page under
  `/volunteering/` except the parent redirects to the home page
  (`x-redirect-by: WordPress`). The disabled Volunteering type is still
  registered with the slug `volunteering` (since at least 30 September),
  and its rules outrank the pages', so `/volunteering/find-a-volunteer-role/`
  and its siblings resolve to a missing listing. Needs a decision on how to
  free the address.
- **SmartCache cleared nightly** (15 October 2026): Cloudflare Worker
  `dglp-smartcache-clear` (RYCM account) runs at 02:30 UTC and calls
  Wordify `POST /api/v1/sites/01KVZAKGKNP7XYZ6Z8E50WVJ0N/cache/clear`
  with the Secrets Store key "Wordify" (bound, never returned). Found and
  tested through a temporary keyed test route, which was then removed:
  the call returned `smartcache: ok` (it clears object cache and CDN too;
  a layers parameter is ignored). No web route, workers.dev off, logs on.
  First scheduled run 16 October 02:30 UTC, to be checked in its logs.
- **0.47.5 deployed** (15 October 2026, production): a switched-off type
  (Volunteering, Grants) registers no rewrite. Its rules had served
  nothing but outranked the site's pages, so every page under
  `/volunteering/` except the parent was sent to the home page. Rules
  rebuilt on deploy with all plugins loaded (stamp 0.47.5), SmartCache
  cleared. Checked live: all 11 pages under `/volunteering/` return 200
  with their own titles; the three addresses that were under
  `help-to-recruit-volunteers/` yesterday 301 to where they now live;
  `/`, `/jobs/`, `/news/`, `/events/`, `/dashboard/`, `/directory/`,
  `/spaces/` 200, `/search-jobs/` 301, `/grants/` 404 as before (switched
  off, no archive). Integration 1432 (the new test failed before the fix).
- **0.47.6 deployed** (15 October 2026, production): one footer for
  every email. Small print under a thin line instead of a grey panel:
  "Sent by the Doing Good Leeds Partnership team because ...", for members
  a linked "email settings", "Questions? Reply to this email and the review
  team will get back to you." where a reply reaches the team (not in email
  to the review team or in venue enquiries), and "How we use your
  information: privacy notice." linked to the interim privacy notice PDF
  (new option `dgl_mail_privacy_url`, set on production). Every email goes
  out with Reply-To the team inbox, except a venue enquiry, which replies
  to the person enquiring. Dates in emails read "15 October 2026".
  Checked: plugin and stamp 0.47.6, the option holds the PDF address, the
  PDF, `/`, `/jobs/` and `/dashboard/` 200, SmartCache cleared. Approval,
  review-team and digest emails rendered locally from the same code and
  checked in HTML and plain text. Not yet checked: a real email from
  production. Unit 2344, integration 1432.
- **0.47.7 deployed** (16 October 2026, production): four fixes from the
  security review, plus the build. JSON-LD is hex-encoded so member text
  cannot end its script element, and values are made safe before Rank
  Math prints them. A claim on a listed organisation no longer links the
  account until the team approve it (schema 12 unlinks claims still
  waiting). Through WordPress's own routes (REST, XML-RPC) only the team
  may edit or delete an item, and members cannot create one over REST.
  The picture upload refuses live listings, so a new picture goes
  through Edit and review. Docs, tests, bin and repo files are left out
  of the zip. Checked: plugin 0.47.7, schema 12, `/`, `/jobs/`,
  `/dashboard/`, `/directory/`, `/events/`, `/news/` 200; the plugin's
  `docs/`, `tests/` and `README.md` 404; JSON-LD on an event, the
  directory and events parses; SmartCache and CDN cleared. The new tests
  failed on 0.47.6 and pass now. Unit 2344, integration 1454.
- **0.47.8 deployed** (16 October 2026, production): the rest of the
  security review and two re-check rounds. Members hold only `read`
  (no upload_files and no WordPress item capabilities: XML-RPC and the
  media route are closed to them; schema 13). Listing REST routes, in
  any letter case, answer only the team; REST search and users leave
  listings out. A member's restore is checked like a submission and
  cannot resurrect a refusal; venue restores leave incomplete spaces
  archived. Image fields take only the organisation's own pictures, and
  others' alt text is never rewritten; pictures over 40 megapixels are
  refused. The venue map popups set the title as text (it ran script
  before). Moving an item discards the old organisation's unsent edit,
  and an edit's trust is its item's current organisation's. Leavers are
  not emailed; cancellation notes are one line of 200 characters;
  hidden venues are out of feeds and sitemaps. Invitations: an existing
  account accepts signed in; a lapsed inviter's invitation is refused;
  a waiting claim closes when its person accepts one. Rate limits use a
  fixed window, the visitor's address behind Cloudflare (IPv6 by /64)
  and a per-venue cap; the audit log hashes the real address. Calendar
  CRs and more CSV formula forms are neutralised. Checked live: plugin
  0.47.8, schema 13, `dgl_member` caps `read` only; `/`, `/jobs/`,
  `/dashboard/`, `/directory/`, `/events/`, `/news/`, `/spaces/`,
  `/dashboard/join/` 200; `/wp-json/wp/v2/dgl_event`, `DGL_EVENT` and
  `dgl_venue` 404 (200 before), `/wp/v2/pages` 200, `/wp/v2/users` 401;
  REST search returns pages only; JSON-LD parses on two venues, two
  events and the directory; the venue "Bigger map" and the Find a space
  map open in Chromium with their popups as text and a link, no script
  errors. Unit 2374, integration 1498 (twice in a row). Member flows
  checked over HTTP on the local copy: dashboard, new listing, edit
  draft, edit live (opens a pending edit), uploads on a draft and a
  pending edit (accepted) and on a live item (refused), core media
  upload (403).
- **0.47.9 deployed** (16 October 2026, production): only administrators
  use wp-admin, DGLP's call. Every account without `manage_options`
  (members, the moderator role, the one editor account, user 5) is sent
  from any wp-admin screen to the member area and does not see the admin
  bar; WordPress's own item routes follow the same line (admins only).
  The review screens show their wp-admin links to administrators only.
  Production has no moderator-role accounts: the review team are the
  administrators, and one administrator (user 9) is also in an
  organisation, so administrators work both sides. Checked on the local
  copy over HTTP: an administrator gets wp-admin's index, profile,
  post-new and upload screens (200) and the admin bar; an editor is sent
  to /dashboard/ from each (302) with no admin bar. Live: plugin 0.47.9,
  public pages 200, listing REST 404. wp-login.php and wp-admin answer
  automated requests with Cloudflare's challenge (`cf-mitigated:
  challenge`), before WordPress; a real browser passes it.
- **AltText.ai** (16 October 2026): on, with a key, generating on upload.
  1,324 images, 956 with no alt text (55 of them SVG, which the AltText.ai
  account has switched off). `wp alttext generate --dry-run` counts 953
  to process. Not run: it spends one credit per image.
- **Theme colours and page fixes** (18 October 2026, production, no plugin
  change): the top-menu buttons (Forum Central, VAL, LOPF) had stopped
  showing. Seven Blocksy palette colours (2, 4, 5, 6, 7, 9, 12, stored in
  `theme_mods_blocksy-child` under `colorPalette`) were saved with a
  trailing space. Blocksy's colour check rejects such a value, so it left
  those colours out of its generated `global.css`. The spaces were
  removed with `wp option patch update`. Blocksy only rewrites
  `global.css` on a Customizer save, so the saved version in
  `blocksy_db_versions` was set one step back (2.1.59, no migrations
  between it and 2.1.60) to make it rebuild; caches were then cleared.
  The live CDN file carries all seven colours and the three buttons
  render in a browser. A site-wide scan of 250 pages found six more
  contrast problems; all were fixed with page-scoped rules in the child
  theme's Additional CSS (`custom_css` post 11, previous content kept at
  the top): palette colour 11 does not exist and is now mapped to
  colour 10; headings and buttons on pages 3825, 3697, 2791, 2129 and
  9548 use palette colours 3, 10 or 14. Block IDs are reused between
  pages by Greenshift, so every rule is scoped with `body.page-id-N`.
  The proper long-term fix is in the page builder; remove each rule when
  its block is corrected. A six-page re-check shows no text below 3:1.
  Project setting: `mcp__Wordify__*` is allowed in `.claude/settings.json`.
- **0.47.10 deployed** (20 October 2026, production): Jenny Bull's
  "Platform amends" email. Wording: join page (heading, lede, link line,
  "Already got an account?", "Your email address is confirmed: ... Use this
  to sign in.", the claim line, the sentence about checking what you type
  removed, "Re-type password"); email preferences text; the event finish
  time help; "Note to the user" on the item and organisation review
  screens; "Culturally Diverse Communities" (topic list version 2 renamed
  the term, slug and its 3 items untouched); "Organisation Directory"
  heading, title and intro; the spaces intro and footer; Office/hot-desking
  as a type of space; enquiry form (date optional, "The venue replies to
  this email address.", Phone as a plain heading with "If you'd like them
  to be able to call you" underneath, "Within a week" no longer shown);
  approval email says "The DGL team" and "doinggoodleeds.org.uk" (option
  `dgl_mail_site_domain`, set on production, which every email's "the
  site" now uses). Behaviour: the round-up is a tickbox at registration,
  unticked by default; the choice is kept in user meta
  `dgl_digest_optin` and approval subscribes only people who ticked (an
  account with no recorded choice is treated as before, because it was
  told the round-up came with approval); the approval email mentions the
  round-up only to people who asked. The organisations list in the review
  area now loads more (its table had not opted in to the "load more"
  script, and the shared pager is hidden when that script runs, so the
  list stopped at the first 24). wp-login.php screens (sign in, forgotten
  password, reset) are styled as the site, with its logo. Directory:
  `wp dgl org directory-off-all` took all 146 listed organisations out
  (members' own switch; the list of who was in is kept in option
  `dgl_directory_unlisted_backup`; `wp dgl org directory-restore` puts
  the same ones back); the directory page says organisations are being
  added when nobody is listed. Tests: unit 2376, integration 1516.
- **Email was being rejected** (found 20 October 2026): SMTP2GO refused
  every platform email ("From header sender domain not verified
  (doinggoodleeds.co.uk)") because the SMTP2GO plugin's own
  `smtp2go_from_address` was `hello@doinggoodLeeds.co.uk` and
  `smtp2go_force_from_address` was on, so it overrode the platform's
  `.org.uk` address. Set to `hello@doinggoodleeds.org.uk`. Sample email
  to martin@resultsyoucanmeasure.com: processed and delivered. Password
  resets, the team inbox (hello@) copies and the 15-minute round-up retry
  were all failing before this.
- **0.47.11 deployed** (20 October 2026, production): Jenny Bull's 16:07
  replies. "DGLP team" is now "DGL team" in every message and screen (her
  call: "everywhere"); no reply time is promised anywhere, so the venue
  form's "How quickly do you usually reply?" field, its options and the
  note on the enquiry card and the sent confirmation are gone (values
  already stored on venues are left in the database, unused); the welcome
  email's sentence is hers word for word; the sign-in page link and the
  help say "Join the Doing Good Leeds platform". Settings changed on
  production, not in code: `dgl_mail_from_name` and the SMTP2GO plugin's
  `smtp2go_from_name` are "Doing Good Leeds" (a delivered sample shows
  `From: Doing Good Leeds <hello@doinggoodleeds.org.uk>`, with DKIM, SPF
  and DMARC passing). Not changed, asked about: the welcome email's
  subject still says "DGLP user area", the organisation-owner email
  footers say "DGLP member area", and the directory's "Become a member"
  has no link until the About us anchor exists. Tests: unit 2375,
  integration 1516.
- **0.47.12 deployed** (20 October 2026, production): the welcome email's
  subject is "Confirm your email address for the Doing Good Leeds
  platform" and the three organisation-owner email footers say "on the
  Doing Good Leeds platform" instead of "in the DGLP member area". Staff
  labels (admin dashboard widget, role names, privacy tool names, staff
  help) still say DGLP, by Martin's decision. Live: plugin 0.47.12 (plugin
  list and stored version agree), home, join and cron answer 200, cache
  cleared. Tests: unit 2376, integration 1516.

- **0.48.0 deployed** (19 October 2026, production): the Topic feed block,
  `[dgl_feed]` and "Topic feed" in the editor. See `docs/feed-block.md`.
  Installed from the commit-pinned zip with `wp plugin install ... --force`;
  the restore point was the nightly automatic backup of 19 October 01:21.
  Three feed blocks added to the Young Lives Leeds page (7968), between "How
  we work" and "Contact" (one revision; restore it to take them out). Live
  check: three sections with ids `dgl-feed-1` to `-3`, three `ItemList`s with
  their own ids, 4 columns at 1280px and 1 at 390px, no horizontal overflow.
- **0.48.1** (19 October 2026): the search magnifier is no longer added to
  the Top Bar menu, DGLP's request. The phone drawer's Main Menu still has it
  and the theme's own search box stays dropped. Wiring: `Finder::menu_items()`.
- **0.48.2** (19 October 2026): on every listing page (news, events, training,
  funding, volunteering) the filters now sit directly under the page title,
  above the featured block. The "All training" / "3 training" heading moved
  with the list it describes. Template: `templates/public/archive.php`.
- **0.49.0** (19 October 2026): dates on events and courses say the whole span
  and whether it is running (`DateSpan`), the badge shows "to 22 Oct" for a
  span and sits on the picture in a topic feed, and events and courses no
  longer show a posted date. Listing pages (news, events, training, funding,
  volunteering) have an editable title and introduction under Settings,
  Listing pages (`ListingIntro`); the title feeds the browser title and the
  introduction the meta description.
- **0.49.1** (19 October 2026): the filter's Show button on the listing pages
  is a solid navy button (white on navy, 10.8:1), the same height as the
  dropdowns, instead of a white outlined box that read as another field.
  The same session added the three topic feed blocks to ten network pages
  (Young Lives Leeds, Culturally Diverse Hub, Funding, Health and Care
  Leaders, Local Care Partnerships, Mental Health, Physical Sensory
  Impairment, Representation, Support, Volunteering); each is one revision.
- **0.49.2** (19 October 2026): the stand-in picture (Settings, Topic feed
  pictures) now applies wherever a news, event or training card is drawn, not
  only in topic feeds, and also when an item's own picture file has gone
  missing (the imported stories often point at deleted files, which showed the
  plain tile). No stand-in pictures are chosen on production yet. Learning
  Disability (page 3427) got its three feed blocks.
- **0.49.3** (19 October 2026): the filter row is truly aligned on the live
  theme. Blocksy gives every label a 7.74px bottom margin, which pushed the Show
  button about 4px below the dropdowns' centre line, and makes selects 45px
  where the button is 44px. The label margin is reset and the dropdowns and
  button are both 44px. Ships with 0.49.2 (stand-in pictures everywhere), which
  had been built but not deployed.
- **0.49.4** (19 October 2026): on the Events page the three dropdowns filled
  the row and left the Show button alone on a second line. The dropdowns are now
  capped at 260px (a dropdown is as wide as its longest option), so Topic, When,
  Organisation and Show sit on one row on a desktop. On a phone they stay full
  width behind the Filters button.
- **0.49.5 deployed** (20 October 2026, production): main's 0.48.0 to 0.49.4
  (topic feed block and shortcode, listing filters and intros, stand-in
  pictures) merged with this branch's 0.47.10 to 0.47.12 (Jenny Bull's
  platform amends). **Why:** the amends branch was started on 18 October,
  before 0.48.0 existed, and its three releases (0.47.10, 0.47.11, 0.47.12)
  were installed with `--force` over a production that was already on
  0.49.x. That removed the topic feed sections from the 11 network pages
  for about seven and a half hours (they are page content and stayed in the
  pages, so installing a 0.49.x plugin brought them back with no page
  edits). The branch should have been checked against main's version
  before each deploy; `git fetch origin main` and a look at its
  `dgl-platform.php` is now part of the deploy routine. The merge touched
  four files: the plugin header, the two changelogs' tails and the
  integration tests' tail (all appended on both sides, both kept). Tests on
  the merged code: unit 2459, integration 1561.
- **Physical Sensory Impairment page (3385)** (20 October 2026, production,
  content only): its three topic feed blocks had gone from the page by the
  revision saved on 19 October 15:47 (site time) by user 2, which also held
  other edits to the page (renamed heading, a rewritten list, a new
  Resources section), so the revision was not rolled back. The three
  `dgl/feed` blocks (news, event, training; topic
  `physical-and-sensory-impairments`) were put back in their old place,
  before the "International Day of Disabled People" row, with
  `replace_in_post` (one match, one revision, so it can be rolled back).
  Live: three sections ("Latest news", "What's on", "Training and
  learning"), three `ItemList`s, no raw shortcode text, the later edits
  intact. All eleven feed pages now show their three sections.
- **0.50.0** (21 October 2026): the directory's Service and Who they work
  with filters take any number of ticks (`?service[]=a&service[]=b`; an
  organisation matches if it has any of them; filters still combine with
  AND across fields; an old one-value link still works), as a panel of
  checkboxes grouped by their "Care:", "Age Groups:" prefixes behind one
  button that says how many are ticked, with a type-to-narrow box; without
  JavaScript it is a native disclosure that opens the list in the page. The
  filters in use show as chips above the results, each a link to the same
  search without it. The Area of work filter is gone, DGLP's call; the
  field stays on the record, the edit form, the cards and the organisation
  page (`DirectoryQuery::filters()` says why). The home page's "Browse by
  area of work" chips are now "Browse by who they work with"
  (`[dgl_home_directory chips="6"]` or `chips="age_older_people,circ_carers"`;
  the old `areas=` attribute is read as `chips=`). New:
  `Options::grouped()`, `DirectoryQuery::query_string()`, `without()` and
  `search_url()` (the page's URLs are built by hand because
  `add_query_arg()` writes a list as `service[0]=`), `assets/directory.js`.
  Fixed in passing: the wp-admin organisation screen printed "Array" for
  every several-of-a-list field; it now lists the labels. The record side
  needed nothing: these fields were already several-of-a-list
  (`Field::CHOICES`) on the form, in storage and in the import. Tests: unit
  2478, integration 1568. Checked on the local copy in Chromium at 1300
  and 390 wide and with JavaScript off.
- **0.50.0 deployed** (21 October 2026, production): installed from the
  pinned zip at `babf1d1` with production on 0.49.5 and main at the same
  commit the build came from. Checked live: the directory page carries the
  two checkbox panels (17 groups), the chips and `assets/directory.js`,
  `?area=older_people` returns 200 with the full list, and `/home/` (the
  page that carries `[dgl_home_directory]`; the front page itself does not
  use it) shows six "Browse by who they work with" chips linking to
  `?for=`. With two approved organisations (Hamara, LASSN) listed for a
  minute: `service[]=community_befriending&service[]=food_bank_parcels`
  found both, `service[]=education&for[]=circ_refugees_asylum_seekers_and_migrants`
  found only LASSN, `for[]=age_older_people` only Hamara. Both taken out
  again (0 listed) and every cache layer cleared. In Chromium at 1440 wide
  on production: the panel floats, the find box takes focus, "walk" narrows
  to 1 of 52, the button reads "2 selected", chips read Education and
  Training.
- **0.50.1** (24 October 2026): the home page dated rows (events, training,
  funding) stack the calendar leaf above the picture in one 64px column,
  so the title and the where/organisation line get the rest of the card;
  before, leaf, picture and text sat in three columns and the text was
  squeezed. The news list rows are untouched. The home blocks' links now
  read "View all events", "View all training", "View all funding" and
  "View all news" (were "All events" and so on). Both asked for by Martin
  after seeing the events block on the new front page.
- **Site changes, 24 October 2026** (configuration only, no release):
  the "DGL Partnership" Blocksy header (`ct-custom-NWQeb6Oy8c1stUf33NoG4`,
  the mega menu) now shows everywhere: Blocksy Pro keeps custom header
  conditions in the theme mod `blocksy_premium_header_conditions`, and
  its entry changed from `page_ids: 9548` to `everywhere` (`type-1` stays
  as the fallback). The front page is now `/home/` (page 9548,
  `page_on_front` was 8132); the old "Home - DGLP" page 8132 stays
  published at `/home-dglp/` because the top bar's About item (menu item
  10025) points at it, but it is `rank_math_robots: noindex`.
  `[dgl_home_events count="6" heading="What's on"]` added to 9548 inside
  a full-width core group between the Sector News row and the FAQ row.
  New "Mobile Menu" (menu 172): Volunteering, Support, Networks and
  Forums, Resources, News, Contact with the mega panels' linked items as
  children (unlinked panel entries left out: Trustee Recruitment, Funding
  Support and Network, Search for Training, VAL Training, Workforce HR
  Network, Workforce Wellbeing, Age Friendly Leeds, Health and Care
  Leaders Network, Third Sector Strategy, Volunteering Strategy); the
  custom header's drawer `mobile-menu` item (`items[5]`) now uses it (was
  menu 22) with navy text, accent hover, 19px/16px type, dividers and
  left alignment on the pale teal drawer.
- **0.50.2** (24 October 2026): the home page dated rows carry a line or
  two of the summary (`Cards::summary()`, 22 words) under the
  where/organisation line, now the stacked leaf and picture leave room
  for it. Martin: "we can now afford to have a bit more content".
- **0.50.2 deployed** (24 October 2026, production), with 0.50.1 before
  it the same morning. Checked live in Chromium: the "What's on" block on
  the front page shows the leaf above the picture and the summary line;
  the drawer shows navy 19px items, left aligned, with dividers. The demo
  event "Community coffee morning" (9448, `dgl_demo`) and its picture
  (attachment 9338, also referenced by the expired demo training 9455 and
  the pending demo event 9335) were deleted at Martin's request; the
  Forum Central AGM is the one live event. Lesson: Blocksy writes its
  dynamic CSS to `uploads/blocksy/css/global.css` and caches a descriptor
  in the transient `blocksy_dynamic_styles_descriptor`; a theme mod
  changed by WP-CLI does not rebuild it. Setting `blocksy_db_versions`
  one version lower and loading a page makes the theme fire
  `blocksy:dynamic-css:refresh-caches` and restore the version.
- **0.51.0 deployed** (25 October 2026, production): Jenny Bull's amends of
  25 October. Organisation details form: "Services you provide" leads
  What you do; "Areas of work" is off the form (the record stays on
  organisations that had one; the directory card, the organisation page
  and the form no longer show it); "Type of organisation" is now "Leeds
  schemes you're part of", under Who you help after accessibility, with
  "Tick any that apply. Leave it blank if none do." A contributor (not an
  owner) now sees the details in a disabled form with a note to ask an
  owner or the DGL team: before, the fields were live and there was no
  Save, which read as broken (Jenny was on her contributor test account,
  jennybullworks@gmail.com). Item pages: the "Posted by" card shows the
  organisation's logo when it has one, links the name to its directory
  page when it is listed, and no longer says "A member of the Doing Good
  Leeds Partnership"; the organisation page's fallback description says
  "on the Doing Good Leeds platform" instead. Events list intro set (a
  setting, not code): "What's happening across Leeds' VCSE sector. Posted
  by and for the community." New `wp dgl news fetch --since=<day>
  --org=<id> [--owner=] [--limit=] [--dry-run]` reads the old site's
  public REST API and brings over stories not already here (by the old
  id, old address or slug), picture and all, through the same
  LegacyImport path as the first import. Run on production for Jenny's
  range, 10 September 2026 onwards. NOTE for the client: the old site has
  228 more stories, 25 September 2025 to 9 September 2026, that the
  platform does not have; the same command with `--since=2025-09-25`
  brings them if wanted.
- **0.51.1** (25 October 2026): from Jenny Bull's list of 25 October
  ("Re: DGLP website tasks"). The topic feed's link reads "All news
  relevant to topic: Children and Young People" (and "All events ..." /
  "All training ..."), was "All news on ...". New
  `wp dgl content replace <post-id> (--search=<text> | --from=<text>
  --to=<text>) [--replace=] [--expect=1] [--apply]`: swaps exact text, or
  a span from one marker to the first closing marker after it, inside one
  post's content; refuses unless it occurs exactly the expected number of
  times; dry run unless `--apply`. It exists because the hosting tools
  cannot edit theme content blocks (the mega menu panels) or the
  Additional CSS post, cannot match a backslash (block settings are full
  of `\u002d`), and a command line is capped at 1000 characters. It saves
  with the content filters off (WP-CLI has no user, so they would strip
  the blocks' SVG, styles and iframes) and checks the stored text matches.
- **0.51.2** (25 October 2026): every What's on block (the home events
  rows and the topic feed set to events) keeps 3rem above and below,
  was 16px / 24px. Where the block is the only thing in a Greenshift row
  or a group, the page has already spaced it (the Culturally Diverse Hub's
  Events row is 3rem, the home group 54px, which is 3rem at this site's
  18px root), so there the block and its column add nothing and the
  spacing never doubles. Checked on all 11 pages that carry one.
- **0.51.3** (25 October 2026): `wp dgl content restore <post-id>
  --revision=<id> [--apply]` puts a post's content back to one of its own
  revisions (dry run unless `--apply`; the restore is a revision of its
  own; refuses a revision of another post; checks the stored text matches).
  Needed because the hosting console blocks `wp eval` and has no revision
  restore, and page content is over its 1000-character limit.
- **0.52.0** (25 October 2026): the wellbeing board. `[dgl_padlet]`
  shows Leeds Health and Care Academy's Padlet board (Health and
  Wellbeing Support, padlet.com/lhca1/3sjincg4tfx4hxlm) as this site's own
  cards, in groups, in place of Padlet's iframe. Read nightly at 03:00
  from Padlet's two RSS feeds, which are joined by title and time posted
  (by title alone when an edit changed the time); the last good board is
  kept if Padlet is down, and one over 30 days old is withdrawn.
  Left out: posts linking to Amazon (9 book recommendations on 25
  October) and posts with no title (the board's 7 column introductions,
  plus a Citizens Advice benefits link and a menopause training event
  posted without one). A post's picture is copied into uploads
  (`dgl-padlet/`, 720px wide), because Padlet signs some upload links with
  an expiring token; on 25 October that was 1 picture of 10. The feeds
  do not say which column a post is in, so the grouping is seeded from
  the board's columns and edited under Settings, Wellbeing board, which
  also lists what is left out and why and has a Fetch now button. New
  posts show under More support until placed. `group="men"` shows one
  group; `heading=""` and `link="no"` as for the other blocks.
  `wp dgl padlet refresh|status`. Health screen row.
- **0.53.0** (25 October 2026): the wellbeing board now reads the board's
  own data, the public answer Padlet's board page loads in a visitor's
  browser (`/api/10/wishes` and `/api/10/wall_sections`). Padlet's RSS
  feeds carry neither the columns nor the thumbnails; this does. Every card
  now has Padlet's own thumbnail (55 of 55 on 25 October), the groups are
  the board's 7 columns in its order with each column's header post as the
  line under its heading, and a post with no words of its own shows its
  linked page's summary. The two links posted without a title now take
  their page's title (Citizens Advice "Benefits", "Menopause Awareness at
  Work"), so 55 are shown and 16 left out (9 Amazon, 7 column headers).
  Padlet does not document that data, so if it stops answering the RSS
  feeds are read instead: posts keep their last known column and picture,
  new ones show under More support, and Health goes amber. The seeded
  grouping is gone; Settings, Wellbeing board now renames a column,
  changes its line, or moves a post, on this site only. Column ids for
  `group=` are shown there (e.g. `s137217582`, Men's Wellbeing). The nightly
  run spends at most 15 seconds on new pictures and carries the rest over;
  `wp dgl padlet refresh` fetches them all.
- **0.54.0** (25 October 2026): a wellbeing card whose page has gone is
  hidden. Each card's link is checked (safe fetch, first 64 KB) once a week,
  oldest first, inside the nightly time limit; a card is hidden only after
  two clear answers in a row of "not found" (404), "gone" (410) or a name
  that no longer resolves, and comes back when the page answers again. A
  refusal (401, 403), "too many requests", a server error or a timeout
  never hides a card: in testing several healthy sites (Bupa, Energy Saving
  Trust, Trash Nothing, Health Service Discounts) refused a server. A
  "gone" answer is re-checked on the next run to confirm. Hidden cards are
  listed under Left out on Settings, Wellbeing board.

### 25 October 2026, evening: production site changes (Jenny's list)

Made with `wp dgl content replace` (exact match count, dry run first) or
Wordify's `replace_in_post`; every page edit left a revision.

- **Wellbeing board live:** `wp dgl padlet refresh` run twice on production
  (the second confirms dead links). 48 cards in Padlet's 7 columns, 47 with
  Padlet's thumbnail (Leeds Mind's only thumbnail is an SVG logo, which is
  never copied). Hidden as gone (404/410 twice): Women's Wellbeing Club,
  Compassion Circles, Barca Leeds, BAME Sisterhood, Blue Light Card (the
  board links /index.php), Mentally Healthy Leeds, the Menopause video.
- **Desktop mega panels** (ct_content_block 1367, 1292, 1299, 1348): six
  items linked, block setting and saved link both: Trustee Recruitment
  (/support/trustees/), Funding Support and Network (/support/funding/),
  Search for Training (/training/), Workforce HR Network, Health and Care
  Leaders Network, Volunteering Strategy. VAL Training, Age Friendly Leeds
  and Third Sector Strategy stay unlinked (no page yet).
- **Menu links fixed** in panels and mobile menu: How to start and run your
  group was a 404 (now /support/governance-how-to-start-and-run-your-group/);
  Advertise Volunteer Roles, Inclusive Volunteering and Local Care
  Partnerships pointed at old addresses that only worked by redirect.
- **Mobile menu 172:** the ten missing desktop items added (10420 to 10429),
  all 54 items renumbered to the desktop order; the three without pages are
  labels (`dgl-menu-label`, href `#`), muted and not tappable via Additional
  CSS (post 11): `#offcanvas .dgl-menu-label>a{opacity:.65;cursor:default;pointer-events:none}`.
- **Culturally Diverse Hub (7226):** the three recent projects (Police Race
  Action Plan, Shifting Perspectives, Race Equality Progress Report) moved
  onto the page as plain sections under "Recent projects", after the pink
  band, with the "Visit recent activity" button removed. Page 7235 left
  published for Jenny to draft or redirect.
- **Synced patterns:** "Contact | Volunteering Team (phone and email)"
  (wp_block 10433, 0113 244 6050 and volunteering@val.org.uk, copied from
  Corporate Volunteering) now used on Corporate Volunteering (3863);
  "Sign up | Network mailing lists" (wp_block 10434, VAL and Forum Central
  buttons) ready to insert. Not swapped: Volunteer Centre Leeds (3825) shows
  a different number (0734 032 3190); Leeds Skills Share (3874) hides the
  phone; Contact (16) has no such block.

## 26 October 2026: files from the old sites, pasted styling, Jenny's queue error

- **0.55.0 to 0.55.1 deployed: every file now lives here.** The news fetch had
  copied a story's featured picture but left every picture and document in
  its words loading from doinggoodleeds.org.uk (being switched off), and the
  earlier import had left Forum Central and old-CDN files the same way.
  `wp dgl media audit` found 154 references to the old sites (doinggoodleeds.org.uk
  90, cdn-doinggood.b-cdn.net 29, forumcentral.org.uk 35) in 104 posts, plus
  third-party pictures. `wp dgl media localise --apply --feature-news` (run in
  batches of 10) copied each file into the library once, full size, with
  `dgl_media_source` recording where it came from, and rewrote every
  reference (the escaped form in block settings too; img tags retagged with
  the new attachment, old srcset dropped). Seven fetched stories with no
  featured picture took the first picture in their words. Left, and why:
  six TSL newsletter `.html` files on page 7839 (WordPress refuses HTML
  uploads) and one Trello attachment on 6647 (needs a Trello login), both
  for Martin to decide; 67 links to other organisations' own documents
  (NHS, WYCAS and others), which are ordinary links and are listed, not
  copied. The news fetch now copies a new story's files as it arrives.
  Hard rule saved to memory: imports always bring their assets.
- **0.55.1:** clicking a news or event card no longer draws a 3px navy frame;
  hover and keyboard focus tint the card instead.
- **0.56.0 to 0.56.1 deployed: pasted styling taken out.** `wp dgl content tidy`
  (stories, events, training, volunteering and old posts only; pages and
  page-builder content untouched) unwrapped the spans and fonts that Word
  Online, Google Docs and the old Avada theme left, kept bold and italic as
  strong and em, kept alignment, and removed spacer lines. 318 posts on the
  dry run; applied in batches of 40 until a run found none. Each change is
  a revision and a `content_tidied` audit row (undo with `wp dgl content
  restore`). 0.56.1 fixed a bare tag gaining a space on every pass.
- **Alt text:** `wp dgl media alts --apply` gave 105 pictures in 60 posts the
  alt text their library entry already had. 33 pictures shown in posts had
  none anywhere; AltText.ai generated nothing (likely out of credits until
  next month; 750 credits a month), so a Haiku agent wrote them from the
  pictures. Martin's rule for the rest of the library: only images attached
  to a post and uploaded in the last 18 months (from 26 April 2025): 187,
  done the same way. Unattached and older images are left.
- **TSL newsletters (draft page 7839, "TSL's recent activity"):** the six
  `.html` newsletters were printed to PDF from their Mailchimp pages (every
  picture loaded), imported (attachments 10990 to 10995) and the page's
  links pointed at them. The old addresses survive only in an earlier
  revision.
- **Trello image removed** from 6647 (24 June | Age Friendly Grant Funding);
  it needed a Trello login to show.
- **0.56.2 deployed: Jenny's 26 October email.** The review queue and
  Approved lists showed "Something went wrong" (`dashboard/list-table`): the
  index held rows for an event and a space whose posts were gone, and their
  empty rows broke the template. Empty rows are now left out, and `wp dgl
  reindex` removes rows for posts that no longer exist (2 removed; `wp dgl
  index status` now in step, 596 items). The 42 fetched stories moved from
  Forum Central to Doing Good Leeds Partnership (10445) with `wp dgl news
  move-legacy --fetched`. The member dashboard's "New submission" button,
  which only jumped to the links below it, is gone. The menu change she
  asked for is left with Manuel.

## 27 October 2026: main and production brought back together

- **What happened.** Two sessions worked in parallel on 26 October. One
  shipped 0.56.3 (a fetched story's main picture no longer shows twice:
  `ExternalMedia::drop_image`, `wp dgl media dedupe`) straight to production
  from a branch whose pull request had already been merged, so the fix never
  reached main. The other merged 0.57.0 (member area kept out of search,
  `/dgl-sitemap.xml` for the plugin's own routes, offer prices, description
  length) but did not deploy it. Main sat at 0.57.0 without the picture fix;
  production sat at 0.56.3 without the SEO work.
- **0.57.1 deployed.** Main plus the 0.56.3 commit, nothing else. Unit 2656
  passed; integration 1654 passed. Production now matches main.
- **Rule, saved to memory:** a branch whose pull request has merged is
  finished. Further work starts a new branch from main, and nothing is
  installed on production that is not on main.
- **0.57.2 deployed: help brought up to date.** Member help now says only an
  owner can change the Organisation tab (a contributor sees it greyed out),
  that an owner switches the directory on, and that the logo shows in the
  directory and the "Posted by" box; one new question covers the greyed-out
  tab. Team help gains: add listings through the user area, not wp-admin
  (a wp-admin draft never enters the queue); the Wellbeing board settings
  screen; stories from the old site; unticking "Discourage search engines"
  at go-live. The team guide gets the same, a correction ("any approved
  member" could never switch the directory; owners do) and a list of the
  command-line tools added since 0.51.0. Jenny's Doing Good Leeds
  Partnership organisation (10445) now carries the site roundel (7156) as
  its logo and is in the directory, both set directly.
- **0.57.3 deployed: the header search box shows again.** The new header
  (26 October) put the theme's Search Box in the middle row, but it never
  appeared: since 0.42.0 the plugin dropped that element from the header
  layout as it was read, because its magnifier stood in for it, and 0.48.1
  took the magnifier off the top bar, leaving desktop with no search at
  all. The filter is gone; the box renders where the layout puts it and
  lands on the plugin's results page as before. The magnifier stays in the
  phone drawer. `Finder::strip()` remains, unused.
- **0.57.4 deployed: the header search bar opens the site search dialog.**
  0.57.3 brought the theme's Search Box back, but that is a plain form: one
  word, no kinds. Martin wanted the pop-out (All, Events, News, Training,
  Spaces to hire, Organisations) back in the header. The plugin now
  registers its own `search-input` header element in place of the Blocksy
  Pro one (`blocksy:header:items-root-paths`, `Finder::own_search_item()`),
  so the layout and Customizer keep the element where the team put it, and
  what renders is a bar that looks like the theme's box and opens the
  dialog on press. Without JavaScript it is a plain search form.
  `templates/blocksy/search-input/{config,options,view}.php`, `finder.css`.
- **0.57.5 deployed:** the theme's Search Box stylesheet still loads for the
  element id and painted a teal inner ring and a square button inside the
  bar. `finder.css` now overrides it: one 2px navy edge, a plain field, the
  magnifier in a navy disc.
- **0.57.6 deployed: just the disc.** Martin's call: the header search
  element is the magnifier in a navy disc (the same button the phone drawer
  has), not a bar. The bar's styles are gone; the element keeps the theme's
  `search-input` id so the layout and Customizer are untouched.
- **0.57.7 deployed:** the main menu hugs the right of the header's centre
  column, next to the search disc, instead of spreading across it and
  leaving a gap before the disc (`finder.css`, overriding the theme's
  stretched-menu rules on the middle row only).
- **0.57.8 deployed:** 0.57.7 did not move the menu because the theme's
  middle row is a 1fr / auto / 1fr grid: the menu column was only as wide
  as the menu, and the gap was the end column's spare width. The row is now
  auto / 1fr / auto on the middle row, so the menu column takes the width
  and the menu sits at its right edge beside the disc.
- **0.58.0 deployed (as 0.58.2): a small square picture on digest rows.** Alex Cant
  (Voluntary Action Leeds) asked for pictures in the weekly round-up so it
  reads less like a list; Jenny Bull agreed on 28 October. Each row whose item
  has its own picture now shows a 96px square on the right, cut from the
  member's upload (192px file, centre crop, `uploads/dgl-email-thumbs/`, made
  once per picture and edit time). Items with no picture of their own show
  none, not the site stand-in. The alt text is the member's own description,
  else the one stored on the file, so a client that blocks images shows words.
  The upload field is unchanged: any ratio, 1200px wide or more. Plain-text
  digests are unchanged. Unit suite 2677 passed (17 new). The crop itself
  (`Thumb::url`) runs WordPress's image editor and is not covered by the unit
  suite; check it on staging with `wp dgl digest preview <user>`.
- **0.58.1 deployed (as 0.58.2): an event's picture sits under its date.** Martin
  asked for it on mobile, where a picture on the right left the text in a
  narrow middle column. On an event the picture is now in the left column
  under the date box, the same 56px width, so the text takes the rest of the
  row. News rows, which have no date box, keep the 96px picture on the right.
  Unit suite 2687 passed (10 new).
- **0.58.2 deployed to production, 28 October: the event date box and its picture are 80px.** At
  56px the picture under the date was too small to read as a picture. Both
  are now 80px wide, drawn from one constant (`Thumb::SHOWN_UNDER_DATE`) so
  the date box and the picture cannot drift apart. The text column on a
  375px phone is still about 190px.
  Merged as `dd55ae5` (PR 26) and installed from the commit-pinned zip with
  `wp plugin install ... --force`. `wp plugin list` reads 0.58.2, active, no
  update pending. There was no staging site: the old staging address and ID
  no longer exist in Wordify, so this went straight to production, after
  merge, as the rule above requires. `wp dgl digest status`: sending on,
  nothing due; the first weekly slot with pictures is Tue 3 Nov 08:00 GMT, to
  10 weekly and 1 monthly subscriber. A test digest (`wp dgl digest send
  martin@resultsyoucanmeasure.com --again`, 7 items) was handed to WordPress
  on 28 October; that moved the test account's last-sent date to now. **Not
  verified from here:** that the cropped files were written under
  `uploads/dgl-email-thumbs/` (the crop returns nothing on failure rather
  than an error) and how the email renders in Outlook and Gmail. Both are
  settled by looking at that test email.
- **0.58.3: a blocked picture reads as empty, and the upload help says what the
  email does.** The thumbnail box was tinted with the strong rule colour, so a
  client that blocked images showed a solid teal square that looked like a
  design choice (seen 28 October). It is now the pale surface colour. The image
  field's help gains a line: emails show the middle of the picture as a small
  square, so keep the main subject in the centre. The square shape stays, as
  Martin decided, after the crop was seen cutting the words off a wide banner.
  Unit suite 2693 passed (6 new). Deployed to production the same day, below.
  **0.58.3 deployed to production, 28 October, 11:20 UTC.** Merged as
  `b3411c9` (PR 28) and installed from the commit-pinned zip with `wp plugin
  install ... --force`. `wp plugin list` reads 0.58.3, active, no update
  pending; the public site's stylesheet version stamp matches the install
  minute. `wp dgl digest status`: sending on, nothing due; the first weekly
  slot with pictures is Tue 3 Nov 08:00 GMT. System cron is on at a 15 minute
  interval, so that digest goes out by about 08:15; a next-run time a few
  minutes in the past on `digest status` is normal.
  - **Seen working.** Martin viewed a test digest in his mail client: the
    square pictures load and crop as designed, events show the picture under
    the date box, stories with no picture show none, and a story with a
    picture set but none to show reads as pale empty space, not teal.
    Test digests (`wp dgl digest send <user> --again`) went to the test
    subscriber twice, to Jenny Bull (25 items) and to Alex Cant at her
    subscribed address alex@thehighriseproject.co.uk (7 items). Each moved
    that person's last-sent date to now, so their next digest carries only
    items posted after 28 October.
  - **Bunny.** Martin switched the CDN Optimizer on at about 11:06. It does not
    touch the thumbnails: the emails use the site's own address, and a
    thumbnail fetched through the Bunny address was the same size as the
    original.
  - **Content, not code.** The "Mission Christmas" story has a Smarta Energy
    fundraising graphic attached (attachment 10365). Flagged to Martin; not
    changed.
  - **Not verified:** how the digest renders in Outlook and Gmail.
- **0.58.4 (deployed since; production runs 0.59.5 on 13 November): the digest's own words, and summaries at last.**
  Jenny Bull, 28 October. (1) The line under the heading is now "Here is
  what's been added to the DGL Platform in the last week." (last day, last
  month for the other cadences). When the subscriber has chosen topics or only
  some kinds of item it ends "that matches your choices.", because a narrowed
  list should not read as everything. Jenny floated dropping the line instead;
  this keeps her sentence and the honesty. (2) **Bug:** the summary line under
  each row was read from the meta key `summary`, but the field stores
  `dgl_summary`, so no digest ever carried one even though the text is on the
  stories. It now goes through the field registry. (3) Answered, no change: a
  digest holds what was added since the subscriber's last digest, not what is
  coming up; the heading already changes with the cadence. Unit suite 2710
  passed (17 new). Not covered by unit tests: `Runner::summary` itself reads
  WordPress; check the next test digest shows summaries.
- **0.58.5 deployed to production, 12 November, 16:33 UTC: Jenny Bull's amends.** From her
  "DGL website amends" document; Martin approved on 12 November.
  (1) **Sign-in note**: "Note: Logins from our previous site won't work.
  Please create a new account." under the Sign in heading, linked to the join
  page by the site's own address. (2) **Digest subject**: "Your weekly round-up:
  8 new things added", no site name. (3) **Listing intros**: News, Events and
  Training open with Jenny's wording and end "Sign in to add your own", linked
  to the member area by the site's own address (training wording suggested by
  Claude and approved by Martin). Built in as defaults; the live Events page
  has a custom intro set in Settings, Listing pages, which has to be replaced
  by hand (`wp option update dgl_listing_intro_dgl_event` or the screen).
  (4) **Own organisation included by default** in new digest subscriptions and
  on the preferences form. Cause of her "different numbers in two digests":
  one of her accounts was linked to Forum Central, which is excluded from
  the owner's own digest, and the missing item was a Forum Central training.
  Not confirmed on her second account (the lookup by address failed); existing
  subscribers keep their setting. Integration test updated to the new default
  and not run (needs WordPress). Unit suite 2731 passed (21 new).
  **Site Title:** the old name in other emails comes from the WordPress Site
  Title, currently `DGL.org.uk`. Martin agreed to change it to
  `doinggoodleeds.org.uk` at the switchover on Sunday 15 November. Not done.
  Manuel's items (Contact us page, colour glitches) are not in this release.
  **Deployed:** merged as `a6a1637` (PR 32), installed from the commit-pinned
  zip. `wp plugin list` reads 0.58.5, active, no update pending. The live
  Events intro (a custom option) was replaced with Jenny's wording and a
  site-relative `/dashboard/` link. Seen on the live site: the News, Events and
  Training pages show the new intros; the sign-in page shows the note with a
  link to `/dashboard/join/`; the served stylesheet has the note without an
  accent line (Martin asked for it off: "we don't use those"). Not verified:
  the new digest subject (needs the next digest or a test send), and the
  second Forum Central account. Not done: the Site Title change (15 November)
  and switching existing subscribers to include their own organisation.
- **0.58.6 deployed to production, 12 November: `wp dgl digest own-org`.** Martin asked on 12
  November to switch existing subscribers to include their own organisation
  (new ones have since 0.58.5). `wp dgl digest subscribe <user> --own-org`
  cannot do that safely: it rebuilds the row from defaults and would reset
  types, topics and cadence. The new command flips only `include_own_org`,
  skips anybody who has unsubscribed, writes an audit row per person, and is a
  dry run unless `--apply --actor=<id>`. Unit suite unchanged (2731); a new
  integration test checks that types, topics, cadence, consent, link and last
  send survive the flip. Not run (needs WordPress).
  **Deployed and run:** merged as `8966686` (PR 34), installed from the
  commit-pinned zip; `wp plugin list` reads 0.58.6, active. `wp dgl digest
  own-org` dry run listed 22 subscribers; `--apply --actor=1` changed 21 (one
  row, user 15, belongs to an account that no longer exists and has no email;
  left, then removed by 0.58.7's tidy). A second dry run lists only that row. Jenny's two accounts keep their
  types, cadence and last-sent dates. Her `forumcentral.org.uk` account has no
  organisation linked; her `hotmail.co.uk` one has, which fits the missing
  Forum Central training (not proven: the earlier digest cannot be rebuilt).
- **0.58.7 deployed to production, 12 November: a deleted account takes its digest row with it.**
  Martin asked on 12 November how a digest row could have no email (user 15).
  The table stores no email; it is read from the account, so a row with a blank
  one has no account behind it, and the sender already skips such rows. Cause:
  nothing removed the row when an administrator deleted an account in wp-admin.
  The privacy eraser already did, for an erasure request (Claude first said it
  did not; that was wrong). Now `deleted_user` calls `Store::forget()`, and `wp
  dgl digest tidy [--apply --actor=<id>]` removes rows left by earlier
  deletions (dry run by default; audit row each). Not touched, on purpose: the
  join-request table (`dgl_signups`) keeps each request's email and reason after
  its account is deleted, possibly as a record of the approval; Martin to
  decide. Audit rows keep the actor's id by design. Unit suite 2731; a new
  integration test (delete an account, row gone; a planted orphan is found and
  removed) not run, as it needs WordPress.
  **Deployed and run:** merged as `51a9141` (PR 36), installed from the
  commit-pinned zip; `wp plugin list` reads 0.58.7, active. `wp dgl digest tidy`
  dry run found one row, user 15 (no account); `--apply --actor=1` removed it,
  and a second dry run finds none. `wp dgl digest own-org` now finds nothing
  to change. `wp dgl digest status`: 28 weekly and 1 monthly subscribers; 8
  approved members have no row (not looked at: they may have declined at
  registration).

### 12 November 2026: stories from the old site, cleaned, with topics

- **Fetched** the 10 stories the old site published between 28 October and 12
  November (`wp dgl news fetch --since=2026-10-23 --org=10445`, ids 11359 to
  11398). The call timed out at Wordify's 60 seconds but finished on the
  server: a dry run afterwards showed all 13 since 23 October present.
  Nothing runs this on a schedule. After Sunday 15 November the old site is
  behind a login and the command cannot read it, so run it again on 14 or 15
  November.
- **Tidied** the 8 that needed it (`wp dgl content tidy --apply --post=`, one at
  a time, so three older member items it also found were left alone). No
  `mso-` or `xmlns` markup in any news story; `MsoNormal` remains in two older
  ones (5537, 6289). `wp dgl media dedupe --apply` removed a doubled main
  picture on 11392; `wp dgl media alts --apply` gave 3 pictures in one post
  their library alt text. No files needed copying.
- **Topics** set by hand with `wp dgl news set-topics`, audit row each, on
  those 10 only. `suggest-topics --apply` was not used: it cannot be limited
  to new stories and would also have set topics on 42 older ones. The
  keyword suggestions were changed where they looked wrong (the Poppy Run was
  "Children and Young People", now Health and Social Care and Wellbeing).
  11392 (Christmas Appeal) is a low-confidence "Wellbeing".
- **No picture:** 11359, 11379, 11381 and 11386 have none (the old site had
  none) and show the plain placeholder tile; no News stand-in picture is set.
  For the team to add.
- **0.59.0 (deployed since; production runs 0.59.5 on 13 November): VAL's training courses are pulled in.** Andrina
  Dawson asked on 12 November for VAL's training page to come through "like we
  do with jobs". VAL has no feed and its REST API is closed (401), so
  `val.org.uk/training/` is read as served: 19 courses, 22 dated sessions on 13
  November. Unlike jobs, each course becomes a real Training item owned by
  Voluntary Action Leeds, live at once, so it shows in the Training list, its
  filters and the digests. One item per course, starting on its next session.
  Nightly (03:00), and `wp dgl training pull [--dry-run] [--org] [--actor]`,
  `wp dgl training status`. VAL is the source for dates, price, venue and
  booking link, refreshed nightly; the words are written once, so a team edit is
  never overwritten. A course already added by hand with the same title is
  adopted, not copied (the platform has "Meet the Funder"). A course gone from
  VAL's page is expired at the next sweep; a page that fails or has under 5
  courses changes nothing. The listing leaves the venue off some courses (
  Professional Boundaries), so the course page is read for it. Assumption to
  watch: a course with no venue anywhere (Meet the Funder, Conflicts of
  Interest) is treated as online. No pictures on VAL's course pages, so none
  here. Unit suite 2809 (78 new); the importer's WordPress side is not covered
  by it, and is checked on the live site with a dry run first.
- **0.59.1 (deployed since; production runs 0.59.5 on 13 November): VAL training, first live run fixed up and made
  safe.** The first real run (13 November, 18 new items) showed three poor
  summaries: a bare heading ("Learning Outcomes"), a one-line tag-line (Lone
  Working) and the venue line (Professional Boundaries). A summary is now the
  first block of words of 60 characters or more that is not a heading or the
  venue line, including words sitting outside a paragraph tag. Martin asked
  whether it needs to run slowly and whether he is told when it fails. Slowly:
  yes, a one-second pause before every course page after the first. A burst of
  19 page fetches from this session's address had 3 refused; the same pages
  fetched two seconds apart all answered. A normal night is one listing fetch
  plus a page only for a course whose venue the listing omits. Failure: a night
  that fails, or cannot read some course pages, emails the site administrator
  address (`admin_email`) once, and not again until a night has worked. The
  courses already on the site are untouched. Not covered: WordPress's own
  cron not running at all, which no code inside the plugin can report; `wp dgl
  training status` shows the last run. Unit suite 2819.
- **13 November, live site by hand (no code change).** After 0.59.0 and 0.59.1
  went live: (1) the first real `wp dgl training pull --actor=1` created 18
  Training items for Voluntary Action Leeds and adopted the hand-added "Meet the
  Funder"; a dry run straight after showed 19 unchanged. (2) Three summaries
  from that first run were poor and were corrected by hand with `wp post meta
  update` (summary and who-for): Designated Safeguarding Lead (11445),
  Professional Boundaries (11451) and Lone Working (11457; who-for was already
  right). 0.59.1 fixes the cause for new courses. (3) The home page (page 9548)
  gained two sections after "What's on", each with the same 40px spacer: `[dgl_feed
  type="training"]` (Training and learning, four courses) and `[dgl_val_jobs
  layout="feed" count="6"]` (Jobs in the sector). Each edit is one page revision
  and can be restored from the page's history. Caches cleared (object, SmartCache,
  CDN). Open: VAL's pages have no pictures, so its courses show the navy
  "TRAINING" tile; Martin is deciding between one default training picture
  (Settings, Topic feed pictures), VAL's logo on the 18, or a picture per topic.

- **0.59.2, 13 November.** Two fixes. **(1) Rank Math no longer takes the
  platform's pages down.** When Rank Math's setup was completed on the live
  site, every page the plugin owns (`/news/`, `/events/`, `/training/`,
  `/directory/`, `/spaces/` and their items) answered HTTP 500 until Rank Math
  was deactivated a few minutes later. Cause, reproduced on a local WordPress
  with Rank Math 1.0.x and the trace read: `Seo::page()` describes the page,
  describing it calls `wp_get_document_title()`, Rank Math answers that and
  asks `rank_math/frontend/title`, the plugin's bridge answers by calling
  `Seo::page()`, which had not finished, so it described the page again, until
  PHP ran out of memory. `Seo::page()` now refuses to be entered twice, and
  the title is read with Rank Math's own title hooks lifted for that one call,
  so the plugin's titles (the directory's included) are the ones that reach
  the page. Also fixed: with Rank Math printing schema, the plugin's schema
  went out twice, once inside Rank Math's graph and once in its own block; it
  now goes out once. Checked locally with Rank Math on: the five lists and a
  WordPress page answer 200 with one description, one canonical, one
  `og:title` and one JSON-LD block each. Not checked: Rank Math Pro, which is
  not installable locally, and single news, event and organisation pages with
  real content. **(2) The home page's directory search box.** The theme
  clears a focused field's background and turns its text black, so on the
  navy "Find an organisation" band anyone typing saw black on navy, at every
  screen width. The field now stays white with the plugin's own text colour
  while focused. Measured on the live page before (background transparent,
  text black) and with the new rule applied in the browser (white, text
  `rgb(30, 50, 50)`). Unit suite 2826; integration suite 1670 passing, with
  three failures that also fail on 0.59.1 on the same local set-up and are
  not about this change. The integration suite has a new check that imitates
  an SEO plugin asking for the title from inside its own title filter.
- **0.59.3, 13 November.** The member area keeps its own head when Rank Math
  is on. With 0.59.2 live and Rank Math switched on, the lists and item pages
  were right, but `/dashboard/` and `/dashboard/join/` came out with Rank
  Math's `index, follow`, the news list's canonical address and title, and
  sharing tags. Rank Math takes WordPress's own robots tag away, so the
  plugin's `wp_robots` filter never reached the page. The `X-Robots-Tag:
  noindex, nofollow` header and the `Disallow` in robots.txt were still in
  place throughout, so the member area was not opened to search engines; the
  page's own tags were wrong. Now, on member-area requests, Rank Math is given
  `noindex, nofollow`, no canonical, no schema and the screen's own title, and
  its sharing tags are lifted before they print. Checked locally with Rank
  Math on: `/dashboard/` and `/dashboard/join/` print `noindex, nofollow`, no
  canonical, no `og:` or `twitter:` tags and no JSON-LD, with the header still
  sent; `/news/`, `/directory/` and a WordPress page are unchanged. Not
  checked locally: the title in the browser tab, because the test theme
  prints no title tag in the member-area shell. Also in 0.59.3: the home
  page's directory search box showed two teal lines when focused, the theme's
  1px focus border and its 3px ring 2px further out. The ring now sits flush
  against the border, so it is one 4px teal line. Measured on the live page
  at 390px and 1280px with the rule applied in the browser. The dark-text fix
  from 0.59.2 was confirmed live at both widths after that release went out:
  white field, text `rgb(30, 50, 50)`, focused and not. Unit suite 2826;
  integration suite as 0.59.2.
- **0.59.4, 13 November.** The platform's sitemap answers again with Rank
  Math on. Rank Math's rewrite rule matches any address ending
  `-sitemap.xml`, `/dgl-sitemap.xml` included, and is tried before ours, so
  the plugin's query var was never set and the address answered 404 on the
  live site as soon as Rank Math was switched on. The plugin now also
  recognises the request by its address. Reproduced locally: 404 with the
  0.59.3 file and Rank Math on, 200 with 15 addresses with this change, and
  still 200 with Rank Math off. Rank Math's own `/sitemap_index.xml` is
  unaffected. Unit suite 2826; integration suite as 0.59.2.
- **0.59.5, 13 November.** Old stories that were never brought over go to the
  news list. The old site's stories lived at `/news/story-name/`,
  `/blog/story-name/` and `/good-news/story-name/`. A converted story already
  redirects to its new address; one that was never converted answered 404.
  Now a 404 with that shape (one of those three sections, then exactly one
  more segment) is sent to `/news/` with a 301. `/news/` itself, a page of
  the list such as `/news/page/9/`, and 404s anywhere else are untouched.
  Checked on the local WordPress: the three shapes redirect, `/news/` answers
  200, `/news/page/9/`, `/events/not-a-real-event/` and `/nothing-here/` stay
  404. Side effect to know about: a mistyped address under `/news/` now lands
  on the news list instead of the 404 page. Unit suite 2833; integration
  suite as 0.59.2.
- **0.60.0, 13 November. Grants and Funding is switched on and filled every
  week by an automated import.** It replaces the "Sources of Grant Funding" Word
  document that VAL put together by hand (around 15 pages, about 140 funder links,
  days of one person's time each edition). A Cloudflare Worker (`workers/funding`)
  reads the funders' own pages every Monday through TinyFish and has Claude Haiku
  turn each changed page into a fund: funder, amounts, deadline, who can apply,
  what it pays for, who it is for, area, topics, all in our own words with a link
  to the funder. It posts the week's results to
  `/wp-json/dgl/v1/funding/sync` (bearer token, hash stored). New funds go live at
  once (DGLP's choice; `wp option update dgl_funding_autopublish 0` sends them to
  the review queue instead) and one email lists them. Facts are refreshed weekly,
  words are written once so the team's edits stand, funds gone from a funder's
  page are withdrawn, and an open-all-year fund always carries a deadline six
  weeks after it was last seen, so if the import stops the list empties itself
  instead of going stale. An email goes out if no run arrives for ten days.
  The type is labelled "Grants and Funding" (decided 13 November). The list at
  `/grants/` gains filters for kind of funding, who can apply, what it pays for,
  who the work is with, area, amount band and closing date, and signed-in members
  get "Only funding my organisation can apply for", worked out from their
  directory profile (legal status and who they work with). Cards show the funder,
  the amount range and the closing date or "Open all year". The categories live in
  `src/Funding/vocab.json`, shared by the plugin and the Worker. Approving an
  imported fund sends no email to the organisation that owns it. Details in
  `docs/funding.md`. Unit suite 2899; integration suite 1695 passing, with the
  same three failures as `main` before this change.
- **13 November, evening, live site (no code change).** The domain switch is
  live: `partnership.doinggoodleeds.org.uk` answers 301 to
  `doinggoodleeds.org.uk`. Breadcrumb bar colour made the same at every width;
  Blocksy phone H1 36px; Workforce HR Network page (2233) published so its
  menu links stop giving 404; Rank Math schema and meta box turned off for
  the four platform post types. Details and checks in
  `docs/mobile-audit-2026-11-13.md`.

- **0.60.1, 13 November. Funding on the home page.** `[dgl_home_funding]`
  lists funds like the events block, but each row carries a closing leaf on
  the right ("Closes / DEC / 15", in the alert colour when it closes within a
  fortnight) instead of the calendar leaf on the left, and a fund open all year
  says "Open all year" rather than showing its six-week refresh date. Funds with
  a real closing date come first, soonest first, then the open-all-year ones.
  The line under the title is the funder and the amount; a funder written as a
  sentence is cut back to its name. A fund with no picture of its own shows
  none, so the words get the width. Also in this release, outside the plugin:
  the weekly Worker now sends a user-agent with its post to the site, because
  Wordfence refuses a POST with neither user-agent nor referer (the first run on
  13 November was blocked by exactly that rule); 21 trusts' sources now point at
  their apply pages; Arts Council England's two open funds are written up by hand
  in `workers/funding/manual.json` because its site blocks automated reading.
  Unit suite 2905; integration suite 1701 with the same three failures as `main`.
- **0.60.2, 13 November.** The home page funding row's line under the title is
  the funder and the amount only. With no amount it used to fall through to the
  closing date, which the leaf on the right already shows. The first real
  import ran the same evening: 116 funds from 118 sources (Co-op Local Community
  Fund's page could not be read), and `[dgl_home_funding count="6" heading="Grants
  and Funding"]` now sits under "What's on" on the home page.
- **0.60.3, 13 November. Item pages: the details beside the headline.** Every
  item page (news, events, training, funding) is now one left column of a
  single width, from the kicker through the standfirst to the description, with
  the Details column beside it from the headline down, so a fund's amount,
  deadline and link are in view without scrolling. On a phone it reads headline,
  standfirst, details, description. Funding pages also: an imported fund's
  kicker names its funder rather than the organisation that owns imported funds,
  and it has no "Posted by" card; an amount that was never given no longer
  shows as £0.00; a fund whose page gives no closing date is listed as open all
  year (the Details card says "Open all year: no closing date") instead of
  showing the six-week re-check date as a deadline. Unit suite 2906; integration
  suite 1701 with the same three failures as `main`.
- **0.60.4, 13 November. Funding held back until signed off; infinite scroll on
  topic pages.** One switch, `wp dgl funding public on|off|status`, decides
  whether the public sees funding. Off (set on production the same evening, to
  wait for DGLP's approval on Tuesday): `/grants/` and fund pages answer 404 and
  are noindex, funding blocks and feeds draw nothing, funds are left out of topic
  pages, search, organisation pages, sitemaps and the digest. Signed-in
  administrators see it all, marked "Preview for administrators". Any block with
  the class `dgl-funding-launch` is held back with it (the topic feeds on
  `/support/funding/`). `/support/funding/` gains two rows of funding
  (`[dgl_home_funding count="6"]`) above its feeds, and the home page block is
  back in place; both stay hidden until the switch. Topic pages
  (`/topic/<slug>/`, the theme's archive) now load the next page as the reader
  reaches the end, using the plugin's autoload script pointed at Blocksy's grid
  and pager; the numbered pages remain without JavaScript.
- **0.60.5, 13 November. The funding switch in wp-admin.** Settings > Grants
  and Funding: one button to show funding to the public or hide it again, the
  current state in words, links to the funding list and home page, and how the
  weekly import last went (pages read, new, updated, taken off, funds listed,
  waiting for review). Administrators only; each press goes in the audit log.
  Tested on the local WordPress through the real form: Show made `/grants/`
  answer 200 to a signed-out visitor, Hide put it back to 404.
- **0.60.6, 13 November. No funding in round-up choices until it is switched
  on.** Somebody who joins and accepts the weekly round-up is signed up for
  every type the public can see; while funding is held back that no longer
  includes funding, so nobody joining before the launch gets funds unasked
  afterwards. The same for `wp dgl digest subscribe` without `--types`, and a
  round-up no longer calls itself "narrowed" for leaving out a hidden type.
  Existing subscriptions are untouched (DGLP to decide after approval).
- **0.61.0, 13 November. The team manages the funding sources.** Review team >
  Grants and Funding in the dashboard lists every funder's page the weekly run
  reads, with how many of its funds are on the site (linking to the list
  filtered to that funder), what the last run found there, Add (name and page
  address, checked for a real https host and duplicates) and Delete (takes that
  funder's funds off the site at once, after a confirmation), funds from
  elsewhere (the hand-written Arts Council entries), and the Show / Hide switch
  for administrators. The list now lives on the site (`dgl_funding_sources`);
  the Worker reads it at the start of each run and seeded it from its own list
  the first time. Each run records per-source results for the screen. Adds and
  deletes go in the audit log. Unit suite 2920; integration suite 1724 with the
  same three failures as `main`. Checked through the real dashboard on the local
  WordPress: 118 sources listed, add and delete both work, no sideways scrolling
  at phone width.
- **0.61.1, 13 November. Funding routes are never cached.** Every answer from
  `/wp-json/dgl/v1/funding/*` now says `Cache-Control: no-store, private`. Found
  deploying 0.61.0: Wordify's SmartCache cached the token-only source list for
  five minutes and served it to a request without the token, and the Worker read
  that stale copy. The site's SmartCache exclusions (`/wp-json`, `/dashboard`,
  `/wp-admin`, `/wp-login.php`) are listed in Wordify but show
  `exclusions_applied_at: null`, so they are not in force; applying them is a
  hosting change waiting for Martin's go-ahead. The Worker also adds a unique
  query string to its read of the list.
- **0.61.2: the member area is no longer blocked in robots.txt.** Search
  Console (16 November) reported "Indexed, though blocked by robots.txt";
  its performance data showed `/dashboard/join/` in Google results. Cause:
  `Disallow: /dashboard/` stopped Google fetching the member pages, so it
  never read their `noindex` (in the page and the `X-Robots-Tag` header) and
  indexed the address from the Sign in and Join links on every page. The
  plugin no longer adds the Disallow (`Crawl::robots_txt_extra()` now only
  adds the sitemap line), and the line was removed from Rank Math's
  robots.txt editor (`rank-math-options-general` `robots_txt_content`), which
  is where the live file came from. The noindex header and tag are
  unchanged. Unit suite 2921.
- **0.61.3: the Join page appears in Google.** Martin asked (16 November) for
  `/dashboard/join/` to be findable. It now says `index, follow` (Rank Math
  and core), has a canonical to itself and a 149-character description, and
  is listed in `/dgl-sitemap.xml`. Only the bare page: a join link with a
  token (`/dashboard/join/<token>/`) or any query string, and every other
  member-area route, keep `noindex, nofollow` in the page and the header.
  `Crawl::is_public_route()` decides, and is unit-tested. Unit suite 2929.

- **0.61.4: the review team's Grants and Funding screen is hidden.** Martin
  asked (16 November) for it to be hidden from everyone but him while funding
  waits for DGLP's approval, other administrators included. While
  `dgl_funding_public` is off, the "Grants and Funding" item in the review
  menu and `/dashboard/review/funding/` (404) are open only to the user ids in
  the new option `dgl_funding_screen_users`. Switching funding on opens the
  screen to the whole review team again with no other step.
  `Visibility::screen_open_to()` is
  unit-tested. Unit suite 2935.
- **0.61.5: `wp dgl funding screen`.** Read only. Lists every administrator
  and moderator and whether the live code lets them see the Grants and
  Funding screen, so the 0.61.4 hiding can be checked without signing in as
  each person.
- **0.61.6: funding hidden everywhere from all but Martin.** Martin asked
  (16 November) for it to be hidden from everyone but him, not only the
  review screen. While funding is off, anyone not in
  `dgl_funding_screen_users` gets no wp-admin Funding opportunities screens,
  menu, admin-bar "New" or REST route (`register_post_type_args`); is refused
  edit, delete and read on a fund through WordPress (`map_meta_cap`); no
  Settings > Grants and Funding; no funds or pending edits to them in the
  review queue, its count, the Approved list or organisation lists
  (`dgl_items_hidden_types` in `ItemsTable`); a 404 on a fund's review or
  edit address; no "Funding opportunities" submit tile; and a 404 on
  `/grants/` and fund pages (the preview is now the listed people only, not
  every administrator). The monthly report's "waiting" figure and the
  wp-admin dashboard widget count leave funds out too while it is off.
  `held_admin_args()` and `blocks_cap()` are unit-tested. Unit suite 2948.
- **0.61.7: `wp dgl funding screen --user=<id>`** also prints what that
  person gets: review queue count and how many of those are funds, whether
  wp-admin shows fund screens, whether they can edit a fund and whether the
  Settings page is theirs. Read only.
- **0.61.8:** the same command also prints the Approved list's count and how
  many of those are funds. Correction to the 0.61.4 note: the review queue
  holds no funds (0 waiting); the 119 funds are 116 live, 1 expired and the
  rest drafts or trashed, and the live ones are what the Approved list showed.
- **0.61.9: Reports too.** Martin confirmed (16 November) "everybody
  everywhere". The review team's Reports screen leaves funds out of the
  approved-by-type and on-the-site-now figures and the decisions spreadsheet,
  and offers no funding download (`Visibility::enabled_here()`), for anyone
  not listed while funding is off. The public site was checked anonymously:
  no link to `/grants/` on the home, support, news, events, training or
  search pages. Left as they are, because they are not the funds list:
  the `/support/funding/` page (VAL's funding advice service), the "Grants
  and Funding" topic on news, events and training, and the index-drift line
  on the wp-admin Health page, which names a type only if it is out of step.

## 18 November: VAL booking note (0.61.10)

Andrina Dawson (18 November): people booking VAL training from DGL were asked
to sign in to VAL, tried their DGL password, and some then saw "event isn't
available". DGL only links to VAL's public course page; the sign-in request
comes from VAL's booking form, which asks anyone whose email already has a VAL
account to sign in first (member discounts). The VAL-side fixes (clearer
message, Log in returning to the same booking, the error after sign-in) were
passed to Liam Pedley Design.

- **0.61.10:** on any item whose booking link goes to val.org.uk, the button
  reads "Book on the VAL website" and the note says booking uses a VAL
  account, separate from a Doing Good Leeds sign-in, with a link to sign in to
  VAL first (`ValTraining::books_on_val()`, `ValTraining::SIGN_IN_URL`). Other
  organisations' items keep "Book or find out more" and the old note.

## 15 December: VAL credit on the jobs page (0.64.0, 0.64.1), on staging for sign-off

Lynette Green (VAL, 10 December) asked for VAL to get clearer credit for the
jobs service on DGL. Martin's reply (15 December, after talking it through with
Andrina Dawson) proposed the items below and keeping the feed. VAL's team asked
for it on a staging copy first, to sign off before it goes live.

- **Credit panel** on the jobs page (`[dgl_val_jobs ... credit="yes" logo="<id>"]`):
  "Jobs from Voluntary Action Leeds" with VAL's logo (media item 7310), a line
  saying VAL runs the board, and two buttons, "Browse all jobs on VAL" and
  "Advertise a job with VAL". The same two buttons follow the list.
- **"Advertise a job with VAL"** goes where VAL's own "Submit A Job" button
  goes: `https://val.org.uk/account/?tab=job_dashboard` (`ValJobs::ADVERTISE_URL`).
- **Campaign tags** on every link to VAL from any jobs block (listings, buttons,
  the All link, the credit line): `utm_source=doinggoodleeds&utm_medium=referral&utm_campaign=dgl-jobs`
  plus `utm_content` naming the placement (`listing`, `browse-top`,
  `browse-bottom`, `advertise-top`, `advertise-bottom`, `all-link`,
  `credit-line`). `ValJobs::tracked()`; only VAL's own https links are tagged.
- Without `credit="yes"` (the home page) the block looks as before; only its
  links gain the tags.
- Staging: `dgl-val-jobs-stg.wsite.dev` (Wordify staging of the live site,
  created 15 December). Production unchanged until VAL signs off and Martin
  says go.
- **0.64.1:** the two buttons lost Blocksy's link underline (its content-link rule outranks the plugin's button rule).

## 17 December: numbered copies of a page go back to the page (0.64.2)

Bing Webmaster Tools reported "a large number of pages pointing to the same
canonical URL" for the site. Cloudflare's logs for bingbot (16 to 17 December,
1,065 requests) showed why: it is still crawling the old site's blog list at
`/page/<n>/` (pages 2 to about 830). WordPress answered every one of those with
the home page itself, status 200, so hundreds of addresses served the same page
and named the home page as their canonical.

- Any single page or post asked for with a page number it does not have
  (`/page/733/`, `/about/page/3/`, `/?paged=4`) is now sent, with a 301, to the
  page itself. On the static front page WordPress moves the number to the
  `page` query var, so both `paged` and `page` are checked.
- A post split with `<!--nextpage-->` keeps its real parts (`/guide/2/`); only
  numbers past its last part are sent back.
- Lists (news, events, training, jobs) are archives and keep their own
  numbered pages.
- `PageRedirects::paged_target()`, tests in `tests/test-page-redirects.php`.
  Checked over HTTP on a local WordPress with a static front page.

## 17 December: a "Member area" box on Edit User, so staff keep the member role (0.65.0)

wp-admin's Role dropdown on Edit User replaces every role a person holds. Saving
that screen calls `WP_User::set_role()` with the dropdown's value, so an Editor
or Administrator who was also a DGL member lost `dgl_member` on any save, even
with the dropdown left alone, and with it the member dashboard
(`Policy`/`UserContext::is_member()` needs the role; only administrators are
exempt). This mattered once VAL's administrators were told they could change
roles themselves.

- New `Admin\MemberAccess`: a "Member area" tick box on Edit User and Add New
  User, shown to anyone with `promote_users`, ticked when the person holds
  `dgl_member`. It is applied on `profile_update` / `user_register`, after
  WordPress has set the dropdown's role, so the two roles sit side by side.
  Left as found, the box changes nothing; unticked, it removes the member role,
  unless that is the person's only role.
- Checks the screen's own nonce and `promote_user` again rather than trust the
  order of hooks; a form without the box never removes the role.
- Not covered: the Users list bulk action "Change role to…" still replaces all
  roles. Use Edit User for someone who needs both.
- Rejected: treating editors as members in `Policy` (an editor has no
  organisation, and it would tie a WordPress role to member-area rights), and a
  blanket `set_user_role` hook (it would stop a role change being used to take
  someone out of the member area).
- Tests: `tests/test-member-access.php` (the decision) and 10 integration checks
  through WordPress's own `edit_user()` and `wp_insert_user()`. Also checked in
  a browser on a local WordPress: editor + member, Role changed to
  Administrator, saved, both roles kept.

## 17 December: review team guide explains the Member area box (0.65.1)

Martin asked for the dashboard help to cover 0.65.0's Member area box, so
administrators know how to give someone an Editor or Administrator role and keep
their member dashboard.

- New section "Staff accounts: roles and the member dashboard" in the review
  team guide (`/dashboard/help/team/` and its PDF), between the Organisations
  screen and the directory: what Role and Member area each do, the three steps,
  how to remove access, and the "Change role to..." exception.
- New question: "I changed someone's role and they lost the member dashboard."
- Help text only; no behaviour changes. Checked on a local WordPress: the
  section renders on the team help page and is in the PDF (integration test).
