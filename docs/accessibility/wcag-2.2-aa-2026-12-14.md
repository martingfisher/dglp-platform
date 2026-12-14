# Doing Good Leeds: WCAG 2.2 AA conformance review, 14 December 2026

How the Doing Good Leeds platform (doinggoodleeds.org.uk, plugin version 0.61.19 live,
0.61.20 with the fixes below) compares with the 55 Level A and AA success criteria of
WCAG 2.2, the standard UK public-sector and charity sites are measured against.

## What was tested

| Journey | Where | How |
|---|---|---|
| Join (both pages, all four routes, the organisation search, error handling) | Test copy and live | Keyboard only, screen-reader names and announcements read from the accessibility tree, axe-core 4.14.1 |
| Sign in, forgotten password | Live (sign-in page), test copy (reset) | Keyboard, form attributes, axe |
| Posting news, events, training and spaces | Test copy, signed in as a test member | Keyboard, axe |
| Round-up (email) preferences, profile, help | Test copy, signed in | Keyboard, axe |
| Room enquiry form | Test copy | Keyboard, error handling, axe |
| Home, news, news story, events, directory, spaces, search, funding, contact | Live, read only | Keyboard (30 Tab stops on the home page), axe on every page, 320px reflow, text spacing |
| Site search dialog, cookie preferences dialog | Live | Keyboard: focus in, focus kept inside, Escape, focus returned |

Automated checks used axe-core with the WCAG 2.0, 2.1 and 2.2 A and AA rule sets. Automated
tools find about a third of problems, so every journey was also worked through by keyboard.
What this review cannot replace is a person who uses a screen reader every day going
through the same journeys (see "Next steps").

## Summary

| Result | Now (0.61.19) | With 0.61.20 | After the site fixes listed below |
|---|---|---|---|
| Supports | 36 | 43 | 45 |
| Partially supports | 10 | 3 | 1 |
| Does not support | 0 | 0 | 0 |
| Not applicable | 8 | 8 | 8 |
| Still to check by hand | 1 | 1 | 1 |
| **Total** | **55** | **55** | **55** |

No criterion is failed outright. The problems are partial: they affect one part of a page or
one journey. The most serious was on the second page of joining, where a screen-reader user
who made a mistake was not told about it (fixed in 0.61.20).

## Fixed in plugin version 0.61.20

1. **Join, second page: errors are announced and linked.** The cursor moves to the message,
   the message links to the box to fix, the box is marked as needing attention and reads out
   the message, and the chosen organisation is kept. Before, the cursor landed on the
   "Change" button halfway down and the message at the top was never read out.
2. **Join: hints are read with their boxes** ("At least 8 characters" and others), and the
   organisation name and contact email are announced as required.
3. **Join: the organisation search says how many matches it found**, or that nothing
   matches, and the button after choosing names the organisation ("Change organisation.
   Chosen: Leeds Mind").
4. **Character counters** no longer announce every keystroke; they speak when 25 characters
   are left and at the limit.
5. **Room enquiry form:** the error summary takes the cursor, lists each problem as a link to
   its box, and hints are read with their boxes.
6. **Footer and home page link cards** (Cookies Policy, Terms of use, Complaints Policy,
   Privacy Notice, Contact us, and 15 home page cards): the links had no name, so a screen
   reader heard "link" and nothing else. They are now named from their own words, for every
   Greenshift icon list on the site.
7. **Links inside sentences are underlined** in news stories and on the sign-in and join
   pages, so they are not told apart by colour alone.
8. **Join: the reason a second page is turned back is now recorded** in the audit log (route,
   box and message, never what was typed), so drop-off can be measured.

## Site fixes outside the plugin (theme and page content)

| Problem | Where | Fix | Criterion |
|---|---|---|---|
| VAL button in the top bar: white on green #4ca42f, 3.15:1, needs 4.5:1 | Every page | Darken that button's green to #3b8225 (4.77:1), or use dark text on the current green (6.66:1). Needs VAL's agreement as it is their colour | 1.4.3 |
| "Search Training" button: black on #1d6265, 2.98:1 | /support/funding/ | White text on the same teal | 1.4.3 |
| Pink links in page text are not underlined (link pink against body text is 2.37:1, needs 3:1 or an underline) | Pages built in the block editor | Underline links in content in the theme's typography settings | 1.4.1 |
| Typo "how to strat or manage your..." | Home page | Change to "start" | Content |
| Home page links to a deleted event ("...volunteer-managers-network-2__trashed") | Home page | Point it at the live event or remove it | Content |

## The 55 criteria

Results: **S** supports, **P** partially supports, **NA** not applicable, **Check** still to
be checked by hand. "Now" is the live site today; "0.61.20" is with this release.

### Perceivable

| # | Criterion | Level | Now | 0.61.20 | Evidence |
|---|---|---|---|---|---|
| 1.1.1 | Non-text content | A | P | S | Footer and home page icon-list links had no text alternative (fix 6). Images on tested pages passed axe's image-alt check |
| 1.2.1 | Audio-only and video-only | A | NA | NA | No audio or video on the pages tested. If video is added it needs captions and a transcript |
| 1.2.2 | Captions (prerecorded) | A | NA | NA | As above |
| 1.2.3 | Audio description or media alternative | A | NA | NA | As above |
| 1.2.4 | Captions (live) | AA | NA | NA | No live media |
| 1.2.5 | Audio description (prerecorded) | AA | NA | NA | No video |
| 1.3.1 | Info and relationships | A | P | S | Join hints were not tied to their boxes and required fields were not announced (fix 2); enquiry hints likewise (fix 5). Headings, lists, labels and landmarks are otherwise correct |
| 1.3.2 | Meaningful sequence | A | S | S | Reading and Tab order follow the visual order on every journey, including at 320px wide |
| 1.3.3 | Sensory characteristics | A | S | S | No instruction depends on shape, colour, size or position |
| 1.3.4 | Orientation | AA | S | S | Works in portrait and landscape; nothing locks orientation |
| 1.3.5 | Identify input purpose | AA | S | S | Sign-in uses username and current-password; join uses email, name, new-password, url and postal-code; enquiry uses name, email and tel |
| 1.4.1 | Use of colour | A | P | P | Links in sentences relied on colour. Fixed on plugin pages (fix 7); pages built in the block editor need the theme setting in the site fixes table |
| 1.4.2 | Audio control | A | NA | NA | Nothing plays sound |
| 1.4.3 | Contrast (minimum) | AA | P | P | Two buttons fail: VAL in the top bar (3.15:1) and "Search Training" on the funding page (2.98:1). Both are theme or page content (site fixes table). Plugin text and buttons pass (for example the join button 10.8:1) |
| 1.4.4 | Resize text | AA | S | S | Content works at 400% zoom (tested as 320px wide) |
| 1.4.5 | Images of text | AA | S | S | Text is real text; the logos are exempt |
| 1.4.10 | Reflow | AA | S | S | Home, a news story, join and the directory at 320px: no sideways scrolling, nothing cut off |
| 1.4.11 | Non-text contrast | AA | S | S | Form field borders about 4.8:1, focus rings and buttons above 3:1 |
| 1.4.12 | Text spacing | AA | S | S | With WCAG's increased line, letter, word and paragraph spacing applied to the home page nothing is lost. A job card's location line is shortened by design, with the full text on the job's page |
| 1.4.13 | Content on hover or focus | AA | Check | Check | The header drop-down menus need a hand check with a mouse: they should stay open while the pointer moves onto them and close with Escape |

### Operable

| # | Criterion | Level | Now | 0.61.20 | Evidence |
|---|---|---|---|---|---|
| 2.1.1 | Keyboard | A | S | S | Every journey tested can be completed with the keyboard alone, including the organisation search, the site search and cookie dialogs, and the editors (the editor toolbar is reached with Alt+F10) |
| 2.1.2 | No keyboard trap | A | S | S | No traps. The two dialogs hold the cursor inside on purpose and release it with Escape, returning it to the button that opened them |
| 2.1.4 | Character key shortcuts | A | S | S | The site defines no single-key shortcuts |
| 2.2.1 | Timing adjustable | A | S | S | No page has a time limit. A join link lasts two days and a fresh one can be requested at any time |
| 2.2.2 | Pause, stop, hide | A | S | S | Nothing moves or updates by itself; the jobs carousel only moves when a button is pressed |
| 2.3.1 | Three flashes | A | S | S | Nothing flashes |
| 2.4.1 | Bypass blocks | A | S | S | "Skip to content" is the first Tab stop on every page; pages use header, nav, main and footer landmarks |
| 2.4.2 | Page titled | A | S | S | Every public page, sign-in and join page has a title naming the page and the site. Signed-in member pages to be confirmed on the live site |
| 2.4.3 | Focus order | A | P | S | After a join error the cursor landed mid-page (fix 1). Otherwise logical everywhere |
| 2.4.4 | Link purpose (in context) | A | P | S | Empty icon-list links (fix 6) |
| 2.4.5 | Multiple ways | AA | S | S | Menus, site search, the organisation directory and footer links |
| 2.4.6 | Headings and labels | AA | S | S | Headings and labels describe their content |
| 2.4.7 | Focus visible | AA | S | S | All 30 Tab stops on the home page and every control on the journeys tested show a clear focus ring |
| 2.4.11 | Focus not obscured (minimum) | AA | S | S | The header does not stick to the top, so nothing covers the focused item. The cookie button is small and in a corner |
| 2.5.1 | Pointer gestures | A | S | S | No path or multi-finger gestures needed; the spaces map has zoom buttons and a list view |
| 2.5.2 | Pointer cancellation | A | S | S | Standard links and buttons act on release |
| 2.5.3 | Label in name | A | S | S | Visible words start each accessible name (for example "Change" becomes "Change organisation. Chosen: ...") |
| 2.5.4 | Motion actuation | A | NA | NA | Nothing responds to shaking or tilting |
| 2.5.7 | Dragging movements | AA | S | S | No journey needs dragging; the map can be moved with buttons and has a list view |
| 2.5.8 | Target size (minimum) | AA | S | S | Targets are at least 24px or well spaced. The only smaller ones are links inside sentences (exempt) and the top-bar "Sign in" link (23px tall, with space around it) |

### Understandable

| # | Criterion | Level | Now | 0.61.20 | Evidence |
|---|---|---|---|---|---|
| 3.1.1 | Language of page | A | S | S | lang="en-GB" on every page |
| 3.1.2 | Language of parts | AA | S | S | All content is in English |
| 3.2.1 | On focus | A | S | S | Moving onto a control never changes the page |
| 3.2.2 | On input | A | S | S | Choosing a join route shows its questions in place; forms only submit from a button |
| 3.2.3 | Consistent navigation | AA | S | S | Header and footer are the same on every page |
| 3.2.4 | Consistent identification | AA | S | S | Controls with the same job have the same name throughout |
| 3.2.6 | Consistent help | A | S | S | "Contact us" is in the footer of every page and the member Help page is in the same place in the member menu |
| 3.3.1 | Error identification | A | P | S | Join errors were not tied to the box (fix 1); enquiry errors were not listed (fix 5) |
| 3.3.2 | Labels or instructions | A | P | S | Required fields on the "not on the list yet" route were marked only by a star (fix 2) |
| 3.3.3 | Error suggestion | AA | S | S | Messages say how to put it right (for example "Type the same one in both boxes") |
| 3.3.4 | Error prevention (legal, financial, data) | AA | NA | NA | No legal or financial commitments. Posts are checked before publishing and can be edited or withdrawn |
| 3.3.7 | Redundant entry | A | S | S | After an error everything typed is kept except the passwords, which are not sent back for security (allowed by the criterion) |
| 3.3.8 | Accessible authentication (minimum) | AA | S | S | Sign-in allows pasting and password managers and has no puzzle. Joining proves the email address with a link, which needs no memory test. Cloudflare's check on wp-login.php is usually invisible; if it ever shows a box, it is a tick box, not a puzzle |

### Robust

| # | Criterion | Level | Now | 0.61.20 | Evidence |
|---|---|---|---|---|---|
| 4.1.2 | Name, role, value | A | P | P | Fixed: icon-list links, the organisation "Change" button, invalid boxes now flagged. Remaining: the editor toolbar in the member area (WordPress's own TinyMCE) has 8 buttons axe reports as unnamed inside a named wrapper; screen readers read the wrapper's name, but it should be tidied |
| 4.1.3 | Status messages | AA | P | S | Search result counts and character limits were not announced (fixes 3 and 4). "Sent to the venue" and other confirmations use role="status" |

## Next steps

1. **Deploy 0.61.20** (this release).
2. **Agree the two button colours with VAL**, then make the theme changes in the site fixes table.
3. **Hand checks**: the header drop-down menus with a mouse (1.4.13) and the signed-in member
   page titles on the live site (2.4.2).
4. **A real screen-reader test.** Ask one or two people who use a screen reader every day to
   join, sign in, post a news item and send a room enquiry, ideally with someone from DGL
   beside them. The script below takes about 30 minutes. Paying a disabled user-tester or an
   accredited auditor (for example through the Digital Accessibility Centre or AbilityNet) is
   the way to get an independent statement.
5. **Publish an accessibility statement** at /accessibility/: what conforms, what does not yet
   and when it will, and how to report a problem. The GOV.UK sample statement is a good model.
6. **Repeat after big changes**: run axe on the changed pages and a keyboard pass on any
   changed form.

## Screen-reader test script

Use VoiceOver on a Mac or iPhone (built in), or NVDA on Windows (free). For each task, note
where the tester hesitates, what was read out, and whether they finished.

1. From the home page, find "Register" and start joining with your own email address.
2. Open the email, follow the link, and choose "Our organisation is on the list". Search for
   your organisation and pick it.
3. On purpose, type two different passwords and press Continue. Were you told what was
   wrong, and taken to it?
4. Put it right and finish joining.
5. Sign out, then sign in again using a password manager or pasting the password.
6. Post a news item with a title, some text and a picture.
7. Change how often you get the round-up email.
8. Find a meeting room for 20 people and send an enquiry, leaving the email box empty the
   first time.
9. Use the site search to find an event, then open it.
10. Open "Cookie settings", change a setting and close the panel.
