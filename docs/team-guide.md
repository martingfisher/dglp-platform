# Review team guide

For the DGLP staff who check submissions, verify organisations and look after
members. Three places matter: the review queue at `/dashboard/review` and the
Organisations section at `/dashboard/review/orgs`, both reached through the
user area, and the Organisations screen in wp-admin.

## From wp-admin

If you land on the WordPress dashboard, the "DGLP Admin area" box at the top
takes you to the review queue, with how many things are waiting, and to
Organisations, Approved, Reports and this guide.

## Help inside the user area

The review team see the same screens under the name "Admin area"; members
see "User area". It is one place with two labels, not two places.

Members have a "Help" link in the sidebar: a guide with a contents list,
questions people ask, and "Download as PDF". You have a "Team guide" link
under Review team with the same for this document, kept in step with the
code (`src/Help/Content.php`), also as a PDF. Point people at those rather
than at this file.

## The review queue

The "Review" link in the user area sidebar carries a count. It is the number
of things waiting for a decision, not unread items. The queue has three parts,
oldest first.

**Approved.** The second entry under Review team opens what is on the site; its filters show refusals, expired and archived items too. It lists everything already
decided, newest first, filtered by outcome. Open one to check it again. What
you can change depends on where it is: a live item can be taken off the site
(it goes back in the queue), a refusal can be reopened (back in the queue,
the member is told), an archived item can be restored (back in the queue).
Nothing goes straight back on the site from here; it is decided again.

**Submissions.** News, events and training that members have sent in, and
edits to items already on the site. Open one to read it as the public would
see it, then choose:

- **Approve and publish.** It goes live and the member is emailed. For an
  edit, the button reads "Approve this edit" and the new version replaces the
  live one.
- **Send back.** Write what needs changing. The member is emailed your note
  and the item returns to them as a draft.
- **Refuse.** Write why. The member is emailed your reason. A refused item
  stays in their archive and cannot be resubmitted without an edit.

Nothing reaches the public site without one of these decisions, and the
member is told each time.

**Organisation changes waiting.** A member has asked to change their
organisation's name or logo. The listings keep the old details until you
accept. Accepting updates every listing at once. Refusing needs a note, which
the member reads by email.

**New organisations to verify.** Somebody registered with an email address
that matched no organisation on the list, proved the address by clicking the
link, and told us about their organisation. They can draft but not submit
until you decide.

- **Verify the organisation.** It becomes a member organisation, the person
  becomes its owner, and they can submit and invite colleagues. They are
  emailed.
- **Refuse.** The organisation is removed and the account closed. Your note
  goes to them by email, so say why.

## Repeating events

A weekly or monthly event is one listing, not one a week. The member says how
it repeats and until when (at most six months). It shows once on the events
list, sorted by its next date, and on every day it runs on the calendar at
`/events/calendar/`. Two weeks before its end date the organisation's owners
get one email asking whether it is still running, with a one-click button
that keeps it listed for six more months. If nobody clicks, it comes off the
site on its last date. Owners can also change a live event's dates and times
from its screen without review: the words and pictures still come to you, the
dates do not. Every event page has "Add to your calendar", which downloads
the event (a series as one entry on every date it runs). The calendar page
has "Subscribe in your own calendar": the address at `/events/calendar.ics`
pasted into Google Calendar, Outlook or Apple Calendar keeps itself up to
date. See `docs/events-repeat.md`.

If an event is off, the organisation marks it cancelled from its item
screen: the whole thing, or one date of a repeating one. A cancelled event
stays on the site for a week with a Cancelled stamp so people who saw it
know, then comes off on its own. A cancelled date shows struck through on
the calendar. Both are undoable by the organisation and show in their
notifications and the audit trail. You do not need to do anything; take it
down yourself only if it should go at once.

## The public news and events pages

Both open with one item large on the left and three beside it, then the
rest as rows that keep loading as the visitor scrolls. The large one is the
featured item if you have featured one (see below), otherwise the first in
the list: the newest story, or the soonest event. Every card shows the
item's first topic as a chip, its title, and one line: for news the
organisation, date and reading time; for events when, where and the
organisation. An item with no picture gets a plain navy tile, so ask for a
picture when one is missing.

## Site search

The magnifying glass at the top right of the header (and "Search" in the
phone menu) opens a search box in the middle of the screen with a row of
kinds to look in: All, Events, News, Training, Spaces to hire,
Organisations. The theme's own search box is switched off by the plugin
while this is in use; it comes back the moment the plugin is deactivated,
and the header builder still holds its settings. Search looks through
organisations, news, events, training and spaces to hire, and the results
page shows each kind in its own section, in that order, with a count and a "See all" link when there are more than six.
A word is matched in the title, the body and the summary of an item, and in
the name and description of an organisation. Only live items and listed,
approved organisations appear. Nothing found offers the four lists to browse.

## Filters on the public lists

Every public list has a Topic filter, and the events list has a When filter
too (today, the next seven days, this weekend, this month, next month). A
repeating event counts when its next date falls in the window. The filters
fold behind one button on a phone. Topics come from the ones you manage
under Organisations > Topics in wp-admin; only topics with something
published under them are offered. Both lists also have an Organisation
filter: every approved organisation with something live on that list, so a
member of the public can see everything one organisation has posted. The
address carries it (`/news/?org=123`), so it can be linked to.

## How long news stays up

Training has an optional start and end time beside its dates (from 0.63.0).
They show as one "Time" line in the Details card, on the listing cards and in
the search results Google reads. A course with no set time is listed as a day,
as before. Courses brought in from VAL's website get their times from VAL.

A booking link is not printed in the Details card: the "Book or find out more"
button under the card goes to it, which is clearer to read and to a screen
reader than a long web address.

Events and training come off the site on their dates. A news story has no
date and stays on the site until its organisation archives it or you take it
down from the review screen. Nothing comes off on its own. (Until 0.22.0 a
story was listed for three months and then asked about; Martin withdrew that
on 22 September 2026 so stories keep their long-tail search value.)

## Featuring an item

Open any live event or news story from the queue or the Approved screen. The
"Feature it" section holds it at the top of its public list for 7 or 14 days
with a Featured stamp. It drops back on its own when the time is up, hourly
by cron, and the organisation is told either way. "Stop featuring it" ends
it early. Nothing longer than a fortnight.

One featured item per list at a time, because each list has one large lead
slot. Featuring a second event takes the stamp off the first, and the first
organisation is told it is no longer featured. Before you press the button,
the card names the item it would replace and when that one was due to end.
News, events and training are separate lists, so a featured story and a
featured event sit side by side. Venues and spaces are not featured: they
have no lead slot, so neither the review screen nor wp-admin offers it.

You can also do it from wp-admin: open the item under News or Events, find
the **Featured item** box on the right, pick "Feature for 7 days" or "14 days"
(or "Stop featuring it") and press Update. Same seven or fourteen days, same
audit row, same people: moderators and administrators, on live items only.

## Reports

"Reports" under Review team shows one month in numbers, read from the audit
trail: what was sent in, approved, sent back and refused; approvals by type
and edits; the median time from submission to approval; organisations
verified and refused; people joined and removed; and the site today. Pick
any of the last twelve months. Two kinds of spreadsheet download: every
decision in the month, and every listing of a type ever sent with all its
fields. From the command line the same is `wp dgl report --month=YYYY-MM`
and `wp dgl export events|news|training|decisions --file=...`.

## Team notes

Every review screen has a "Team notes" card. Write anything the next
reviewer should know: "asked the org to confirm the venue", "second time
with no picture". Notes stay with the listing through every edit and show
as a count on the queue rows. The organisation never sees them: they are
not in the audit trail, not in notifications, and a copy of the listing
does not carry them. Any moderator can remove one.

## Moving an item to another organisation

Every item belongs to one organisation, and that name is what the public
see on it and what the organisation's members see in their dashboard. The
old site's stories came over under Forum Central or Voluntary Action Leeds
by their old category, which is not always right. On any item's review
screen, the "Who sent it" card has "Move it to another organisation": pick
the right one from the list of approved organisations and press "Move it".
The item keeps its status (a live story stays live), the new organisation's
dashboard lists it and the old one's does not, and the audit trail records
the move with both names. Moderators and administrators only.

## Taking something off the site

Open any live item from the queue or from the member's list. The last section
on the page is "Take it off the site". A note is required. The item comes off
the public site, goes back into the queue as needing changes, and the member
is emailed your note.

Members have their own pair on a live listing: "Take off the site", which
archives it at once, and on the archived listing "Put back on the site",
which sends it to your queue rather than straight back, so a listing that
has been off for months is read again before it shows.

A live venue or space has a Visible or Hidden choice under "On the site" as
well, saved with a button, for a refurbishment or a room out of use:
Hidden takes it off at once, Visible brings it back at once, no review
either way. You see a "Hidden" chip in the lists
and on its review screen. It is still live; the organisation brings it
back themselves. Enquiries stop while it is hidden.

## Spaces to hire

Member organisations list venues (a building at one address) and the
spaces inside them (a hall, a room, a kitchen, a garden or the whole
building) from the dashboard, and the public find them at `/spaces/` and
send an enquiry from the venue's page. Both kinds come to the queue like
anything else. Approve the venue first: a space under a venue that is not
live stays pending and its checks say so. A venue's page shows only its
live spaces. Archiving, taking down, rejecting or restoring a venue does
the same to its spaces in one go, with one email to the member; moving a
venue to another organisation moves its spaces too. A space cannot be
moved on its own.

Enquiries go by email to the venue's contact address (or the
organisation's owners when it has none), never to you, and are not kept
on the site; the audit trail records that one was sent. The map places a
venue from its postcode when it goes live. A venue without a pin is not
wrong, just not placed yet: `wp dgl spaces geocode` from the console
places every live venue. The full account is in `docs/spaces.md`.

## Organisations: trust, people and details

Organisations, under Review team in the user area, lists every organisation
on the platform with its verification state, its trust setting and how many
people it has. Search by name. Open one to see its trust switches, its
details and its people (with their role and account state), its email
domains and how many listings it has live.

**Details** is the organisation's own profile: name, logo, overview,
contact details, address, what they do and who for. It is the same form
the owners see on their Organisation tab, and what the public directory
shows. You can change any of it and it is live at once, recorded in the
audit trail against your name. If the organisation has asked to change its
name or logo, decide that request first, or set the field yourself and the
request is answered by what you save.

**Trust this organisation** is off for every organisation to start with:
everything it submits comes to the queue. Switch it on and four more
switches appear.

- **Trust News**, **Trust Events**, **Trust Training**. Tick one and new
  items of that type, and edits to them, appear on the site as soon as they
  are submitted. Untick it and they come to the queue again.
- **Trust edits to already approved items**. An edit to anything the team
  has already approved goes live straight away, whatever its type. New
  items still come to the queue unless their type is ticked.

Any review team member can change these. Every change is recorded on the
organisation's page, under Trust changes, and its owners are emailed the new
setting. Refusing or taking down anything from a trusted organisation
switches all of it off again, so trust has to be given back on purpose. An
unverified organisation's switches are kept but do nothing until it is
verified in wp-admin. Something already waiting in the queue when you change
trust stays there: the decision is made when an item is submitted.

**Directory**, under Trust, says whether the organisation is in the public
directory at `/directory/`. Organisations put themselves in from their
Organisation tab; you cannot add one for them. You can hide one: "Hide from
the directory" takes it off at once, whatever it chose, and is recorded.
"Stop hiding it" puts things back as the organisation had them. The
organisation's Organisation tab tells them the team have hidden it.

On a review screen, the Trust line under "Who sent it" shows the
organisation's setting and, for a live item that never came to the queue,
which switch let it through.

## The Organisations screen in wp-admin

Each organisation has a box on the right with two settings, and shows its
trust setting with a link to change it in the user area.

**Verification.** Pending means nobody at the organisation can submit yet.
Approved means they can. Suspended stops submitting and editing but leaves
their live listings up. Verifying from the review queue sets this to Approved
for you.

**Email domains.** One per line, for example `leedscommunitytrust.org.uk`.
Anyone who joins with an email address at that domain is offered this
organisation and, if it is Approved, joins straight away as a colleague. The
first person to join an organisation becomes its owner. Public providers such
as gmail.com and outlook.com are never matched, whatever you type here. A
person at one of those addresses picks the organisation from the list instead
and the request comes to you to check.

A pending name or logo change also shows on this screen with the same accept
and refuse choices as the queue.

## The home page blocks

The home page is an ordinary page in the block editor. The lists on it
that change by themselves (what's on, latest news, training, funding, the
directory search and the join call to action) are shortcodes: add a
Shortcode block and type, for example, `[dgl_home_events count="6"]`.
Everything else on the page, the hero, the photos, the copy and the
testimonials, is yours to edit as you would any page. Featuring an item
(see above) puts it first in its block.

Jobs from Voluntary Action Leeds can go on any page the same way:
`[dgl_val_jobs]` for a carousel that people scroll sideways, or
`[dgl_val_jobs layout="feed"]` for a list. The jobs update by themselves
every night, and each one opens the full advert on VAL's website in a
new tab. If the
update stops working, System health says so under "Jobs from VAL".

VAL's training courses come onto `/training/` by themselves too, as ordinary
Training items owned by Voluntary Action Leeds. They are read from
val.org.uk/training every night. Each course is one item, starting on its next
date; VAL's page is the source for dates, price, venue and booking link, so
those change on their own and are overwritten every night. The words
(summary, description, who it is for, topics) are written once when the item
is made, so you can edit them and the edit stays. A course VAL takes off its
page comes off ours at the next hourly expiry. `wp dgl training pull --dry-run`
shows what would change; `wp dgl training status` says how the last night went.
If a night fails, the site administrator address gets an email saying so, once; the
courses already on the site stay as they were.

## Listing pages: title and introduction

`/news/`, `/events/`, `/training/`, `/funding/` and `/volunteering/` are
drawn by the plugin, so they are not pages in the block editor. Their title
and the introduction under it are set in **Settings, Listing pages**: a title
box and a small editor for the introduction, one pair per page. Leave a box
empty to keep the standard wording. The title is also the page's browser title
and its name in search results; the introduction is its description in search
results.

## Dates on events and training

An event or course now says when it happens, in words, and no longer shows when
it was posted:

- A one-day event: "Tue 20 Oct 2026, 10:00" (or "Today, 18:30" on the day).
- A course over several days: "Thu 15 to Thu 22 Oct 2026". The badge shows the
  start day with "to 22 Oct" under it.
- A course that has started and not finished: "Running now, until Thu 22 Oct
  2026", so it never reads as a date in the past.
- A repeating event keeps its pattern ("Every Tuesday, 13:00") and its next date.

News still shows when it was posted.

## The topic feed block

A network's page can show its own news, events or training. In the block
editor add the **Topic feed** block (under Widgets) and choose two things in
the sidebar: the **content type** (News, Events or Training) and the
**topic** (for example Children and Young People). Add a second or third
block to the same page for the other types. Each block shows four items by
default, picture on top, then the title, the date and the organisation.

Prefer a shortcode? The same block is
`[dgl_feed type="news" topic="children-and-young-people"]`. The other
options are `count` (1 to 12), `heading` (empty for none) and `link="no"`.

Things worth knowing:

- Events and training show the soonest first. News shows the newest first.
- If the topic has nothing yet, the block shows the newest of that type
  instead, under the plain heading ("Latest news"), so a story is never
  presented as belonging to a network it does not.
- An item with no picture, or whose picture file has gone missing, shows the
  picture chosen for its type under **Settings, Topic feed pictures** (one each
  for News, Events and Training; administrators only). That applies everywhere
  the item is shown as a card: topic feeds, the News, Events and Training pages,
  the featured block, the home page lists and search results. With none chosen
  it shows a plain coloured tile, so choose all three.
- Search engines read the block as ordinary page text, and each block also
  states its list as data.
- Which topic belongs to which page is in `docs/feed-block.md`.

## The directory

Every organisation's profile carries the details from Forum Central's list:
address, ward, type, services, who they work with, size, accreditations.
Owners edit them. The public directory at `/directory/` shows an
organisation when it is verified and its switch is on. Visitors filter by
ward, by service and by who the organisation works with; the last two take
any number of ticks, and an organisation matches if it has any of them.
The home page's "Browse by who they work with" chips open the directory
with one of those ticked (`[dgl_home_directory chips="6"]`, or name the
keys: `chips="age_older_people,circ_carers"`). The 146 that gave
Forum Central permission to publish were switched on at the start; the
rest appear when a member of that organisation presses "Show us in the
directory" on the Organisation tab. An owner switches it on or off (the
Organisation tab is read-only for contributors), it takes effect at once,
and pending or suspended organisations never show whatever the switch
says.

## How people join

The sign-in page links to "Join the Doing Good Leeds platform". The person gives their email
address first and nothing else. We send a link. It works once and for 48
hours; after that they ask for another. When they click it:

- If the address matches an organisation's domain, they are offered that
  organisation and can join with one click. The owner is emailed that
  somebody has joined.
- Otherwise they pick their organisation from the list, searching by name.
  That is a request: the account is made, pending, and it lands in your
  queue as "Wants to join X".
- Only if their organisation is not on the list do they register it. What
  they type is checked against the list before anything is created: the
  same name once "The", "Ltd", "CIC" and the like are set aside, the same
  website or email domain, the same charity or company number, or the same
  postcode with a similar name is a clear match, and they are offered that
  organisation instead of creating a second one. A similar name, or the same
  postcode alone, is shown as "Is it one of these?" and they can say it is
  not. A registration lands in your queue as "Registered X".

If somebody starts joining and has not finished a day later, they are sent
one reminder between 8am and 8pm with a fresh link. It says the link may have
gone to a junk folder (if they never used it) or that they did not get to the
end (if they did), and asks them to reply if something got in the way,
including with a screen reader or the keyboard. Replies come to the team
inbox. Nobody gets a second reminder, and nobody who already has an account
gets one. `wp dgl join status <email>` shows whether one went
(`join_reminded`).

Owners invite and remove colleagues themselves from the Members tab of their
organisation profile. An invitation skips the check. A removed colleague is
signed out everywhere and emailed.

The email form has three quiet defences: a hidden field robots fill and
people never see, a signed clock that drops a submit made within three
seconds of the form being drawn, and a limit of three links per address and
ten per connection an hour. A robot is shown "sent" and nothing is sent
(the audit trail records `join_blocked`); a person over the limit is told
to wait an hour.

## Checking a joining request

Both kinds sit in the review queue under "Joining requests to check", oldest
first, and open to one screen with a decision at the bottom.

**Somebody wants to join an organisation on the list.** The screen shows
what they said about how they are connected, and one line about their email
address: on a subdomain of the organisation's domain (probably genuine, and
worth adding that domain in wp-admin), matching the organisation's website,
a public address such as Gmail (nothing to go on but what they said), or
nothing like anything recorded. It lists who is already in the organisation
with their emails, so you can ask. Approve adds them as a contributor, or as
owner if nobody is in it yet; an owner can promote them later. Refuse closes
the account and emails them your note; the organisation is untouched. The
organisation's owners are emailed when you approve.

**Somebody registered an organisation.** The screen shows what they typed,
and "Likely matches on the list": every organisation this could be, with the
reason (same website, similar name, same charity number, same postcode) and
whether it is verified, awaiting verification, or a previously refused
registration in the bin. If they were shown near matches before registering
and said none was theirs, it says so.

- If it is one of the listed organisations, press "It is this one" (or pick
  it in the attach box) and "Attach and remove the duplicate". The person
  joins the existing organisation with the usual rules, their typed details
  fill any gaps in its record without overwriting anything, their email
  domain is recorded on it if you leave the box ticked, the duplicate record
  is deleted, and the person and the organisation's owners are emailed. If
  the duplicate already has a listing or another person in it, attach
  refuses; verify or refuse it instead.
- If it matches a registration in the bin, that was refused once. Restore it
  from wp-admin if the refusal was a mistake, then attach the person to it.
- Otherwise verify it: the organisation becomes a member with this person as
  its owner. Or refuse it with a note, which removes the organisation and
  closes the account.

The attach box also works on a request to join, for the case where the
person picked the wrong organisation. Then nothing is deleted.

A name change an owner asks for is refused automatically if it would make
two organisations the same once suffixes are set aside; the same check runs
on `wp dgl invite org` and warns on the import. The one place it does not
run is the title box on an organisation in wp-admin, so leave that alone
unless you have checked the list.

## What members are emailed

Every decision above sends one email to the member: approved, sent back with
your note, refused with your reason, organisation change accepted or refused,
organisation verified or refused, and removed from an organisation. The
review team is emailed when an organisation change is waiting. Every approved
member gets a weekly round-up of new news, events and training on Tuesday
mornings at 08:00, covering the previous week; they can narrow it, make it
daily or monthly, or stop it from Email preferences or the link in the email,
and nothing goes out in a quiet week. `wp dgl digest status` shows how many
are subscribed and when the next slot is.

## System health

In wp-admin, under Organisations, "System health" is one screen that says
whether the site is doing its job: cron running, email on, the listings index
in step, what is waiting for a decision, digest subscribers, the directory.
Every row is Fine, Look or Broken and says what to do. It changes nothing.

## If something looks wrong

- A member says they cannot submit: check the organisation's Verification is
  Approved and the member's account is not pending or suspended.
- A member cannot see a colleague's listing: they are in different
  organisations. Listings belong to the organisation, not the person.
- An email did not arrive: ask the site administrator to run the mail status
  check. It reports whether sending is on, where mail is being redirected on
  staging, and whether the logo in the email header can be fetched.
- Somebody says the join email never came: `wp dgl join status <email>`
  says whether an account already exists, where mail is going (on staging
  every email is redirected to one test inbox), how many links were sent
  this hour, each signup and whether its link was used, and the audit rows.
- Somebody who already has an account tries to join: the join page tells
  them so and sends them to sign in with the address filled in, or to set a
  new password. Nothing is sent and no signup is created.

## Web addresses

Every box that takes a web address accepts "example.org.uk" and stores it
as https://example.org.uk. Plain http:// is refused everywhere, in the
address boxes, in the words and on the join form: DGLP decided on 20
September 2026 that the site links to nothing served without a
certificate, and offers to help a group secure its hosting instead. The
editor's link button turns a typed http:// into https://. The External
links check reads the links inside the words too and marks any http link
on an older listing as a fail. `wp dgl links audit [--live]` lists every
stored http link so they can be chased before go-live.

## Images and contact details on submissions

A photo is shrunk to 1600px and stripped of its camera data in the
member's browser before it is sent, and anything over 20MB is refused
there with a message. A new submission starts with the contact name,
email, phone and website the organisation used last time; every one can
be changed on the Contact and links step.

**The picture's description.** A picture goes up the moment a member
chooses it, before they save the step. The AltText.ai plugin describes it
on the way in, and that description appears in "What the picture shows"
within a few seconds, for them to keep or change. A description they typed
is never replaced. The box is not compulsory: a member can leave it and the
picture keeps AltText.ai's words. The review screen's checks still flag a
picture with no words at all. Without JavaScript the file goes up with the
step as before and the box is filled when the step reloads.

## Adding things from wp-admin

Don't. Add news and events through the user area, signed in as the
organisation posting them. Something added under News or Events in
wp-admin stays a draft: saving there only saves the fields and never
changes the review status (the Publish box says so), so it never enters
the queue and cannot reach the site. If one has been made that way, set
its organisation (`dgl_org` on the post) to the right organisation and run
`wp dgl reindex`; it then appears as a draft in that organisation's
dashboard, where they can submit it as normal.

Two organisations the team use themselves: Forum Central, and Doing Good
Leeds Partnership (signed in as hello@doinggoodleeds.org.uk), which owns
the stories brought over from the old site and anything neutral.

## Other screens

**Wellbeing board** (wp-admin, Settings, Wellbeing board): the cards on the
Workforce Wellbeing page come from the Padlet board every night. Rename a
column, change its intro, move a post to another column, see what is left
out and why, fetch from Padlet now. Cards whose page has gone are hidden
until it comes back.

**Going live with search engines** (wp-admin, Settings, Reading): untick
"Discourage search engines from indexing this site". The member area is
`noindex` whatever that box says. Once it is unticked the platform adds its
own sitemap, `/dgl-sitemap.xml` (directory, organisation pages, calendar
and listing pages, which no SEO plugin lists), to robots.txt. Submit the
sitemap once in Search Console. Do not block `/dashboard/` in robots.txt
(including in Rank Math's robots.txt editor): search engines must be able to
fetch those pages to read their noindex, or they list the address anyway.
The one member-area page search engines do list is the Join page,
`/dashboard/join/`: it says index, has its own description and canonical,
and is in `/dgl-sitemap.xml`. A join link with an invitation token or a
query string, sign in, invitations, unsubscribe and every member screen stay
noindex.

## Command-line tools

Run through the host's console or WP-CLI; each one has `wp help dgl ...`.
Every one that changes content keeps a revision and writes an audit row,
and runs as a dry run unless told to apply.

- `wp dgl news fetch --since=<day> --org=<id> [--owner=] [--limit=] [--dry-run]`:
  bring over stories published on the old site since a day. Safe to run
  twice; a story already here is skipped.
- `wp dgl digest own-org [--apply --actor=<id>]`: include every subscriber's own
  organisation in their digest, changing nothing else about their subscription.
  A dry run unless `--apply`.
- `wp dgl digest tidy [--apply --actor=<id>]`: remove digest rows whose account
  no longer exists. A dry run unless `--apply`.
- `wp dgl news move-legacy --to=<org-id> --actor=<user-id> [--fetched] [--only=]`:
  move imported or fetched stories to another organisation.
- `wp dgl news suggest-topics [--apply] [--first]`: suggest topics for
  stories that have none.
- `wp dgl media audit [--detail]`, `wp dgl media localise [--apply] [--feature-news]`:
  find and copy in files still loading from the old sites.
- `wp dgl media dedupe [--apply]`: a story whose main picture also sits in
  its words shows it once.
- `wp dgl media alts [--apply]`: give pictures the alt text their library
  entry has.
- `wp dgl content tidy [--apply] [--post=]`: take pasted Word, Google Docs
  and old-theme styling out of stories. `wp dgl content restore <post-id>
  --revision=<id> --apply` puts a revision back. `wp dgl content replace
  <post-id> --from= --to= --apply` changes exact text.
- `wp dgl index status` and `wp dgl reindex`: the listings index. Reindex
  also removes rows for posts that no longer exist.
