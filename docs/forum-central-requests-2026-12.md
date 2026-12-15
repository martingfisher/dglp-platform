# Requests from Forum Central, December 2026 (versions 0.61.20 to 0.63.0)

Jenny Bull (Forum Central) sent three emails in early to mid December 2026,
copying Andrina Dawson (VAL). This page records what she asked for, what was
done, and what is left. Everything below was live by 15 December 2026.

| Release | Pull request | Merged |
|---|---|---|
| 0.61.20: accessibility fixes from the WCAG 2.2 AA review | [#78](https://github.com/martingfisher/dglp-platform/pull/78) | 14 Dec 2026 |
| 0.62.0: one reminder for sign-ups left unfinished | [#79](https://github.com/martingfisher/dglp-platform/pull/79) | 14 Dec 2026 |
| 0.62.1: run the join reminder on the hourly sweep | [#80](https://github.com/martingfisher/dglp-platform/pull/80) | 14 Dec 2026 |
| 0.63.0: training times; no booking address in the details card | [#81](https://github.com/martingfisher/dglp-platform/pull/81) | 15 Dec 2026 |

## 1. Third Sector Strategy page went to Resources

`/leeds-third-sector-strategy/` jumped to `/resources/`. At go-live that path
(with and without the slash) had been put in the Cloudflare list of old-site
redirects, `dgl_old_site_redirects` (see [go-live-2026-11-13.md](go-live-2026-11-13.md)),
while the page was still waiting to be confirmed. Both entries were taken out
of the list, so the page now opens.

The page had been built from a copy of the Volunteering Strategy page, so its
Rank Math title, description and focus keyword still said "Leeds Volunteering
Strategy". All three were rewritten for the Third Sector Strategy.

## 2. Screen reader sign-up, analytics access, one redirect

**Redirect.** `/recruit-volunteers/advertise-roles` (with or without the slash)
now goes to `/volunteering/advertise-volunteer-roles/` with a 301. It is in the
same Cloudflare list.

**Google Analytics.** Jenny and Andrina are Viewers on the GA4 property
(`G-3CZGE654B3`).

**Screen reader sign-up.** One of Jenny's members, who uses a screen reader,
could not finish joining. A keyboard and screen reader test on a local copy
found no tab dead ends but four problems on the join form, all fixed in
0.61.20:

1. Errors on the second page were not announced: the cursor landed on the
   organisation "Change" button and nothing marked the wrong box. Now the
   cursor goes to the message, which links to the box to fix; the box is
   marked and reads out the message; the chosen organisation is kept.
2. Hints under boxes (such as the 8-character password minimum) were not read
   out. They are now linked to their boxes.
3. The organisation search said nothing about how many matches it found, and
   the button after a choice said only "Change". It now announces the count and
   names the organisation.
4. Two required boxes on the "not on the list yet" route were not announced as
   required. They are now.

0.61.20 also gave the footer and home page links names a screen reader can
read, underlined links inside sentences in stories and on the sign-in and join
pages, and took the room enquiry form straight to any errors. The full review,
with a table for every Level A and AA criterion, is
[accessibility/wcag-2.2-aa-2026-12-14.md](accessibility/wcag-2.2-aa-2026-12-14.md).

**People who start joining and stop.** The live records showed 49 people who
opened their email link but did not finish the second page, and 10 who never
opened it. They were real addresses, not bots; a few may be work email
link-checkers. From 0.61.20 the audit log records why the second page sends
someone back (`join_turned_back`: the route, box and message, never what was
typed).

## 3. A reminder for unfinished sign-ups (0.62.0, 0.62.1)

Martin asked whether people who don't finish joining should get an email the
next day. A sign-up still unfinished 24 hours after it started now gets one
reminder, sent by the hourly sweep between 8am and 8pm Leeds time:

- Subject "Did something get in the way of joining Doing Good Leeds?", with a
  fresh link straight back to the second page.
- It invites a reply if anything got in the way, naming screen readers and
  keyboards. Replies go to hello@doinggoodleeds.org.uk.
- It is sent once only. Anyone who already has an account is skipped.

How it works is in [joining.md](joining.md). The catch-up command for older
sign-ups is `wp dgl join remind --days=<n> [--dry-run]`. It was run once on
14 December 2026 for the previous 10 days: 9 reminders sent (8 to people who
had opened their link, 1 to someone who never had).

## 4. Training times and the booking link (0.63.0)

Jenny's email of 15 December asked for two things:

- **A start and end time on training.** Training now has optional Start time
  and End time fields. They show as one "Time" line ("10:00 to 12:30") on the
  listing, on cards, in the weekly round-up and in the search data. Training
  imported from VAL picks up its times automatically. **Listings that already
  exist need a time added by hand**, for example the VCS Alliance webinar of
  12 January 2027.
- **No booking address in the Details panel.** The address no longer shows in
  the Details panel for training, events, volunteering or funding. The booking
  button is still there and is the link.

The team guide ([team-guide.md](team-guide.md)) covers both.

## Still open

From the accessibility review, none of them in the plugin:

- Two buttons with too little contrast: VAL in the top bar (3.15:1) and
  "Search Training" on the funding page (2.98:1).
- Links inside block-editor page text are not underlined (1.4.1).
- Home page: the typo "strat" for "start", and a link to a deleted event.
- Hand checks: the header drop-down menus with a mouse (1.4.13), and the
  signed-in member page titles on the live site (2.4.2).

For the team:

- Jenny is on leave from 17 December 2026 to 4 January 2027. Replies to the
  join reminder land in hello@doinggoodleeds.org.uk, so whoever reads that
  inbox should look out for them.
- Help for individual members having trouble signing in comes from Forum
  Central and VAL, not RYCM.
