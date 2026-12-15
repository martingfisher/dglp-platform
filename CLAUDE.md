# Doing Good Leeds platform: rules for Claude sessions

Read this before changing anything here. It collects the rules and decisions that
earlier sessions learned the hard way, so they are not rediscovered (or broken)
again. The global rules in `~/.claude/CLAUDE.md` still apply; this file adds the
ones specific to this site.

## What this is

- The `dgl-platform` WordPress plugin behind **https://doinggoodleeds.org.uk**
  (Wordify site `01KVZAKGKNP7XYZ6Z8E50WVJ0N`, team RESULTS YOU CAN MEASURE).
  It is a live client site used by Voluntary Action Leeds, Forum Central and
  Leeds Older People's Forum. There is no staging site any more.
- Client contacts: Jenny Bull (Forum Central), Andrina Dawson (VAL).
- Records worth reading first: `docs/go-live-2026-11-13.md` (how the live site
  is set up), `docs/STAGING-CHANGES.md` (change log per release, despite its
  name), `docs/forum-central-requests-2026-12.md`, `docs/deployment.md`,
  `DESIGN.md`, and the project memory in
  `~/.claude/projects/-Users-martingfisher-Developer-dglp-platform/memory/`.

## Before you change code

1. **Check what is live first.** `wp plugin list --name=dgl-platform` on the
   site (Wordify connector `run_wp_cli`) and compare with `main`. If the live
   version came from a branch that is not merged, build on top of that branch,
   never on `main`, or the deploy undoes live work. This happened on
   18 Nov 2026 (main was 0.61.1, live was 0.61.9).
2. Work on a branch, ideally in its own worktree: other sessions use this
   checkout too.
3. `src/Access/Policy.php` is the single gatekeeper for permissions. Never
   compare organisation ids by hand. The organisation owns content, not the
   author.

## Releasing and deploying (in this order)

1. Bump the version in **both** places in `dgl-platform.php`: the `Version:`
   header and `const VERSION`. Every build gets a new number, or a stale deploy
   is invisible.
2. Run the tests: `php tests/run.php` (PHP is `/opt/homebrew/bin/php` on the
   Home Mac). For anything touching WordPress behaviour, also the integration
   suite (`bin/setup-test-wp.sh`, then `tests/integration/run.php`).
3. Add a short entry to `docs/STAGING-CHANGES.md`: what changed and why.
4. Rebuild `dist/dgl-platform.zip` with the recipe in `docs/deployment.md`
   (top-level folder must be `dgl-platform/`) and commit it.
5. Open a PR. **Merge only when Martin says so in that turn.**
6. Deploy from the zip **pinned to a commit**, never the `main` URL (the CDN
   serves stale copies):
   `wp plugin install https://raw.githubusercontent.com/martingfisher/dglp-platform/<sha>/dist/dgl-platform.zip --force`
7. Prove it: `wp plugin list` shows the new version, clear the cache
   (Wordify `clear_site_cache`), then check the changed page in a real browser.
   After anything that touches the page head, also check the member area
   (`/dashboard/`), the platform lists (news, events, training, directory) and
   both sitemaps (`/dgl-sitemap.xml`, `/sitemap_index.xml`).

## Needs Martin's explicit go-ahead

- Merging any PR.
- `wp dgl …` commands (they need `safe_mode=false`).
- Anything that deletes or rewrites production data, or sends email to members.
- Any change to a security control (Wordfence, the host firewall, Cloudflare
  rules). Never fight one from inside the account (repeated retries or writes
  against a block); escalate instead.

## Decisions already made (do not reopen)

- **No shared sign-in between DGL and VAL.** Martin, 18 Nov 2026: we would
  never get agreement. VAL bookings stay on VAL's site; DGL shows "Book on the
  VAL website" with a note that a VAL account is separate (0.61.10).
- **Cookie consent is the `rycm-consent` plugin** (github.com/martingfisher/rycm-consent).
  Blocksy's cookie banner stays switched off. GA4 (`G-3CZGE654B3`) and the
  Cloudflare Web Analytics beacon load only through rycm-consent; both WPCode
  snippets (`ihaf_insert_header`, `ihaf_insert_footer`) stay empty, and
  Cloudflare's own beacon auto-install stays off. The beacon runs by default
  and stops on Reject (Martin's decision, Nov 2026).
- **Client emails never offer Martin's personal help to members** (walking
  someone through sign-up, supporting a screen reader user). Offer platform
  fixes, record checks or data instead.
- **Design:** no curved accent bars (a thick coloured side border on a
  rounded box). The teal `#57b0b6` fails contrast, so never use it for text or
  button fills. See `DESIGN.md`.

## Traps that have cost time

- Wordify's `run_wp_cli` caps a command at **1,000 characters**: set long
  options in parts (`wp option patch`), or use SSH (see the global CLAUDE.md).
- Wordify's WP-CLI does not see GitHub release updates for plugins with an
  `Update URI` (rycm-consent): update those from Dashboard > Updates, or install
  the release zip with `--force`.
- **Wordfence** 403s a WPCode save containing cookie JavaScript (write those
  options with WP-CLI; do not tick its false-positive box), and blocks any POST
  with a blank user-agent and referer, then keeps blocking that IP.
- A bare **"403 Forbidden / nginx"** page is Wordify's ModSecurity (cPGuard IP
  reputation), not Wordfence or Cloudflare. See the `dgl-host-firewall` memory.
- **Do not load hundreds of pages from the Mac.** About 300 loads in an hour got
  this IP refused by the host. `curl` from the Mac can get a 403 even when the
  site is fine: check in Chrome instead.
- If platform pages start returning 500, deactivate Rank Math first
  (`wp plugin deactivate seo-by-rank-math-pro seo-by-rank-math`), then look.
- Never use `?m=` as a cache-buster: it is WordPress's month parameter and 404s.
- The desktop app's browser pane, when hidden, throttles timers and animation,
  so banner and modal tests stall there; Chrome DevTools sets
  `navigator.webdriver`, so cookie banners hide themselves as for bots.

## Writing for this site

UK English, no em dashes, never the word "honest" (or "honestly") in anything
users or clients read. Plain, specific wording.
