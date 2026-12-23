# Decisions

This is a short architecture decision log. Add an entry whenever a choice would
be expensive to reverse or isn't obvious from the code. Newest entries go at the
bottom. Superseded entries are marked rather than deleted.

**D1 — Extend the existing Lumen API (2026-10-06).**
New endpoints live under an `/app` route prefix, so they don't clash with the
existing `/clubs/{clubId}` EA lookup routes.
- Same MariaDB, hosting and Auth0 audience (`https://bpj.org.uk`).
- Follow the existing controller, Swagger-annotation and Bruno conventions.

**D2 — Flutter stack (2026-10-06).** Riverpod, go_router, Drift, dio,
json_serializable and auth0_flutter. Prefer plain Dart 3 features (sealed
classes, records) over freezed. See [architecture.md](architecture.md).

**D3 — Auth0 Native app with per-account credentials (2026-10-06).**
- Social and email login use Universal Login.
- Sessions last a long time via rotating refresh tokens.
- Credentials are stored per Auth0 `sub`, so several people can share a device.
- Each account gets its own SQLite file.

**D4 — Push via FCM only; the server targets; the inbox is the source of truth (2026-10-06).**
- FCM is free and is required for Android push anyway.
- No other Firebase products are used.
- Every push is backed by a `notifications` row, so missed pushes aren't lost.

**D5 — Offline-first (2026-10-06).**
- Reads: Drift streams in the UI, refreshed from the API with `?since` deltas.
- Writes: optimistic local write, then an outbox replayed with client UUIDs.

**D6 — Every new table is club-scoped (2026-10-06).**
- Rows carry `club_id`, and personal rows also carry `member_id`
  (`club_members` = user × club).
- UUID primary keys, soft deletes and snake_case columns.
- Roles live on `club_members`, not in Auth0 permissions.

**D7 — Recurring runs are materialised (2026-10-06).**
- `session_series` generates concrete `sessions` 8 weeks ahead.
- Editing a single occurrence sets `is_detached`.
- Cancelled runs keep their row with `status = cancelled`.

**D8 — Paces are stored as entered, with their unit (2026-10-06).**
- Columns are `pace_unit` + seconds.
- Values are converted only for display and matching, so 8:00/mi never comes back
  as 7:59/mi.

**D9 — Linking membership is one verified server call (2026-10-06).**
- `POST /app/clubs/{id}/link {urn, dob}` checks the details and links in a single
  step. The web flow does this in two steps, and `PUT /user` trusts any
  `athleteId`.
- Existing web links are backfilled from `users.athleteId`.

**D10 — Push and club updates come before runs and groups (2026-10-06).**
- Notifications are the infrastructure every later feature needs.
- Club updates prove that infrastructure with the least extra scope.

**D11 — Many logins can map to one member (2026-10-06).**
- `club_members` is one *person* per club, unique on athlete.
- `member_logins` maps any number of Auth0 subs to that member.
- The legacy `users` table is still written, for the web apps.

**D12 — Anyone can lead; `leader` is a badge (2026-10-06).**
- Any linked member can offer to lead a group.
- The committee awards the `leader` role to qualified leaders.

**D13 — Attendee names are for leaders only (2026-10-06).**
- Group leaders, coordinators and committee see attendee names.
- Members see counts and pace spreads.

**D14 — Members only, for now (2026-10-06).**
- Club features need a linked membership.
- Trial runners and parkrun come later.
- Sunday long runs are in scope, using the `routes` group mode.

**D15 — Firebase is configured from `config/*.json`, not `google-services.json` (2026-10-07).**
- The app builds `FirebaseOptions` at runtime from `FIREBASE_API_KEY`, `FIREBASE_PROJECT_ID`,
  `FIREBASE_MESSAGING_SENDER_ID`, `FIREBASE_ANDROID_APP_ID` and `FIREBASE_IOS_APP_ID`.
- There's no `google-services.json`, no google-services Gradle plugin and no flutterfire CLI.
  The values are public identifiers, the same as the Auth0 client id.
- While they're empty, push is skipped silently and the feed, inbox and settings still work.
- It also keeps dev and prod Firebase projects a one-line config change.

**D16 — Committee posting is online-only for now (2026-10-07).**
- Creating a post is a direct `POST` with a client UUID, not an outbox write. Offline shows a
  clear message and keeps the draft on screen.
- It's rare, small and needs the server to notify members, so queueing it buys little.
- The client UUID already makes a manual retry idempotent. Move it to the outbox if committee
  members ask to draft offline.
- Marking notifications read is the opposite: it updates locally first and retries on the next refresh.

**D17 — Session times are club-local strings plus UTC (2026-10-07).**
- Sessions carry `startsAt` (UTC) and `localDate` / `localStartTime` in the
  club's timezone. The app displays the local strings, so a 19:00 run is 19:00
  wherever the phone is, and no timezone database is needed on the device.

**D18 — Sessions regenerate from the series; edits detach (2026-10-07).**
- Editing, cancelling or restoring one occurrence sets `is_detached`, and the
  generator never touches it again.
- The generator runs hourly from the scheduler and on each series write, so no
  shell access is needed on the host to bring runs into existence.

**D19 — Runs: everyone syncs series, "today" is the device date (2026-10-07).**
- `RunsRepository.refresh` pulls sessions, venues and series for every linked
  member (the contract lets any member read them), so the session detail can
  join the series for `cmsSlug` (the "More about this run" link) without
  copying it onto the session row.
- "Today" for grouping and pruning is the device's local date compared with the
  club-local `localDate` strings. Good enough while members and the club share
  a timezone; revisit if the app is white-labelled for another zone.
- Committee run/venue/series writes are online-only, like posts (D16). A series
  write is followed by a sessions refresh because the server regenerates them.

**D20 — A group is optional pace + optional distance + kind + text (2026-10-08).**
- There's no fixed list of group formats. A group has an optional pace (single or
  range), an optional distance, a `kind` and a description, so jog/walk, efforts,
  social runs and future formats need no schema change. See `data-model.md`.

**D21 — Distance and pace units are separate preferences, shown in the viewer's units (2026-10-08).**
- Members choose a pace unit and a distance unit (mi or km) independently.
- Values are stored as entered with their unit (extends D8). The API adds derived
  canonical values (sec/km, metres) for sorting and matching.

**D22 — Groups ride along with sessions; names come from a separate online plan call (2026-10-08).**
- Session payloads embed their groups, leaders and counts, so the existing `?since`
  sync and offline cache cover the Runs list and the roster.
- Attendee names and the committee gap view come from `GET …/plan`, which is never
  synced and checks permissions on every call (D13).

**D23 — Attendance writes are optimistic with a pending retry (2026-10-08).**
- "I'm coming" / "Not coming" update the local row first and retry on the next
  refresh, like inbox reads. Creating or editing groups, and role changes, stay
  online-only (D16, D19).

**D24 — The committee manages roles from the app (2026-10-08).**
- A members search and roles endpoint replaces the `app:member-role` shell command,
  since the host has no shell. Only an admin can grant `committee` or `admin`.

**D25 — Phase 4 app data layer: shared session store, attendance revert by GET (2026-10-08).**
- Group and attendance writes edit the cached session's `groupsJson` / `summaryJson`
  through one `SessionLocalStore` (counts are best effort; the next sessions refresh
  is authoritative). A sessions refresh without `groups`/`summary` keeps stored ones.
- Pending attendance is re-applied over the server `summary` after each refresh so it
  doesn't flicker back. A 4xx on the PUT (409 `session_cancelled`/`session_past`, 422)
  drops the pending row and reverts to the server's row (`GET …/attendance`); network
  errors and 5xx keep it pending.
- Converted paces round to the nearest second: 9:00/mi is 5:36/km (not 5:35),
  matching the API's `paceFromSPerKm`.
- The running-preferences repository is `RunPreferencesRepository`, to stay apart
  from the notification `PreferencesRepository` in `features/settings`.

**D26 — Group screens: read-only once a run is closed, status changes keep the per-run pace (2026-10-09).**
- A cancelled or finished run (`endsAt` before the device clock) shows its groups
  read-only: no respond, join, lead, edit or delete controls. The server still
  answers 409 (`session_cancelled` / `session_past`), which the app maps to text.
- The server clears the per-run pace when an attendance `PUT` omits it, so every
  response change (status, join, leave) re-sends the pace override already stored
  locally. Only the pace sheet changes it ("Use my usual pace" sends none).
- Ordinary members can't turn off "I will lead this group" (the server 403s a
  leaderless create). Committee, admin and the session coordinator can; "Add route"
  opens the editor as a `route` with it off. (D86 narrows where the switch shows.) The `leader` badge grants nothing here (D12).

**D27 — Phase 4c-2 choices (2026-10-10).**
- **Last group per series** is kept in the per-account Drift DB's small key/value table
  (`sync_cursors`, keys `lastGroup:<club>:<seriesId|any>`), not secure storage: `AccountStore`
  flags are booleans, and the DB is already one per account. No schema bump.
- **Pace spread** counts a range once, in the bucket of its middle (30 s/mi or 20 s/km); the
  "usually a-b" text uses the outer ends. Spread shows on each group in the "Who's coming"
  section, and on each route card in `routes` runs.
- **Gaps:** a member is covered when some group's pace band overlaps theirs (single paces use the
  shared tolerance); groups with no pace cover nobody; members with no pace are listed apart.
- **Coordinator** is sent in the session PATCH only when changed (`null` clears it). Members and
  roles: committee toggles `leader`; only admins can toggle `committee`/`admin`.

**D28 — Committee coverage view is based on led groups, not RSVPs (2026-10-11).**
The committee's "Group coverage" card (`buildCoverage`, `logic/coverage_report.dart`) looks only at
groups that have at least one confirmed leader. A single pace covers the pace plus or minus 15 s/km, a
range covers its ends; the axis defaults to 7:00-12:00/mi (4:15-7:30/km) and widens for groups outside it.
Gaps of 20 s/km or more are listed ("No led group between 8:45 and 9:30/mi", "Nobody leading slower than
10:30/mi"); a led no-pace jog/walk group turns the slow-end gap into information. Why: members RSVP late,
while the committee plans leaders weeks ahead, so RSVPs can't be the signal. The old attendee-based gap
report stays as a secondary section ("People coming with no matching group"), shown only when there is
something to say. Groups with no leader are listed as "Needs a leader" and cover nothing. The card is
hidden for Sunday `routes` runs.

**D29 — Pace is entered as separate minutes and seconds fields (2026-10-11).**
The Android number pad has no colon, so `m:ss` can't be typed. `PaceTimeField` (two digits-only boxes,
"min" and optional "sec", seconds 0-59, empty seconds = 0) is used for the group editor, the per-run pace
sheet and the profile's usual pace. `PaceTimeController.text` gives `m:ss`, so `Pace.parse` and
`checkPaceFields` (3:00-30:00, slow not faster than fast) are unchanged. Switching min/mile and min/km
converts what is already typed.

**D30 — Leaders attend their own group (2026-10-11).** (The last sentence, withdrawing keeps you going in the group, is superseded by D109.)
Mirrors the API (`docs/api-contract.md`, "leaders attend their own group"): creating a group with `lead`
or joining as a leader also marks the caller going in it, and withdrawing as a leader keeps them going.
`GroupsRepository` writes the local `MyAttendance` row and the cached summary straight away (a per-run
pace override is kept; the merged group already carries the server's counts). A group you lead has no
"Join this group" / "Leave group"; the card says "You're leading this group". After stepping down you
are an ordinary member of it (Leave available). Deleting a group you just created leaves you going,
unassigned, as on the server. Superseded by D109: stepping down now removes you from the group.

**D31 — Notification triggers use delayed queue jobs and one 10-minute command, not an events table (2026-10-10).**
Things that happen because of a request (group added, leader withdraws, run changed) call
`NotificationService` directly, or queue a delayed job on the `notifications` queue when a pause helps (group
match: 3 minutes, so a typo fix doesn't notify twice). Things that happen because time passes (reminders,
leaders-needed) are found by `app:send-reminders` every 10 minutes. Idempotency comes from dedupe keys (D33),
so the command can run late or twice. Why: the host only has cron + the DB queue; an outbox table would add a
moving part for no benefit.

**D32 — Reminders carry action buttons through unauthenticated one-time-per-notification tokens (2026-10-10).**
Android only shows buttons on notifications the app builds itself, so reminders are data-only messages, and the
background isolate can't easily run Auth0. Each such notification stores a random `actionToken`; the isolate
POSTs `{notificationId, token, action}` to `/app/notification-actions`. The token is scoped to one member, one
run and two answers, is only sent in the push (never the inbox API), and the endpoint refuses finished runs.
Trade-off: if an OEM kills background delivery the reminder may not appear; `FCM_ACTION_BUTTONS=false` turns
the buttons off server-side and falls back to plain notifications. Leaders get no "Not coming" button; they
step down in the app (D30 ties attendance to leading).

**D33 — Dedupe keys collapse repeats; same news is never pushed twice (2026-10-10).**
`dedupe_key` per member (see the table in api-contract.md). Identical content = no-op; `skip` keeps the first
row; `replace` updates it in place and re-pushes (always for locked categories, at most hourly otherwise). A
cancel followed quickly by a restore must both push, so `session_change` is locked and replaces.

**D34 — Daily push cap is rolling 24 h and counts only capped categories (2026-10-10).**
Default 6, member-configurable (3/6/12/none). The inbox row is always written, so nothing is lost, only the
buzz. Locked categories (`my_group_changes`) and `important` posts ignore the cap and don't count towards it.

**D35 — Reminders: auto-audience from recent attendance, per-series override, no per-weekday setting (2026-10-10).**
"Never Wednesdays" = turn off the Wednesday series (`member_series_prefs`), so one mechanism covers series and
weekday and survives a series moving day. `auto` reminds anyone who was `going` at one of the last 6 ended runs
of the series, plus everyone going to this run. Timing is fixed per club-local rule (morning of, or the evening
before for runs before 11:00); a per-member lead time is backlog.

**D36 — Leader withdrawal asks the group, then the leaders (2026-10-10).**
The group stays `needs_leader` (existing behaviour). Its attendees get a locked `my_group_changes` notice that
the group needs someone to step in; `leader`-role members whose pace fits (or with no pace set) get
`leaders_needed`. Anyone can lead (D12) so the route opens the run, where Join as leader already exists.

**D37 — First real FCM send is checked with `app:send-test-push` (2026-10-10).**
FCM auth/sending has only been tested against mocks. The command sends a real push from the host console and
reports devices and result, before any Phase 5 behaviour depends on it.

**D38 — App side of action notifications (2026-10-10).**
- A push is an action notification only if it is data-only (no `notification` block), has title, body,
  notification id and token, and at least one known action (`going`, `not_going`). Anything else is left to the OS.
- The local notification id is FNV-1a of `tag` (fallback notification id), not `String.hashCode`, which isn't
  promised to match across isolates or runs, so a re-sent reminder replaces the one on screen.
- Buttons use `showsUserInterface: false` and `cancelNotification: false`; the answer is POSTed from the
  background isolate with a bare Dio (15 s timeouts, no Auth0, no Riverpod), then the same notification slot is
  replaced by a short confirmation that clears itself after 15 s. 404/409 and network failures say so and ask the
  user to open the app. The notification payload keeps the token, so tapping the confirmation still routes.
- A foreground answer also refreshes sessions for the active account; a background answer waits for the next sync.
- Settings are online-only like the category switches (no cache); each control saves immediately, reverts with a
  snackbar on failure, and merges the server's reply per control so quick changes don't overwrite each other.

**D39 — A group's thread is a shared chat for everyone in that group, names shown as first name + initial (2026-10-12).**
Roadmap wording was "between its leader(s) and attendees". Making attendee messages visible only to leaders would
make it a help desk rather than a chat, and leaders already see attendee names (D13). **This amends D13:** people who post in a group chat are named to the others in that group; members who never post stay anonymous (counts only). Being in the group means
being in its chat; members can leave the group to leave the chat. Not shown: email, DOB, anything beyond first
name + surname initial. Committee/admin can read, post and moderate every thread (needed for moderation; said
plainly in the app).

**D40 — One thread per run-group, closes 12 h after the run (2026-10-12).**
Groups are per run, so threads are naturally short-lived; the main use is "running 5 minutes late", "meet at the
back car park", "who's got the route?". Closing stops late-night noise and stale threads; reading stays.

**D41 — Delete, no edit (2026-10-12).**
Messages can be deleted (soft, tombstone synced through `since`) by the author, the group's leaders, the
coordinator and committee/admin. Editing is left out: it would need an edited marker, a second sync path and
notification rules for little gain in short threads.

**D42 — Delivery is poll-when-open plus push, no websockets (2026-10-12).**
Unchanged from the original plan: `?since=` delta every 8 s while the screen is open and an immediate refresh on
a push for that group. Pushes collapse per thread (dedupe key, 5 min re-push window) so a lively thread is one
inbox row and at most one buzz per 5 minutes; mute is per thread and per member, enforced on the server.

**D43 — Messages are offline-first with a local outbox (2026-10-12).**
Same pattern as attendance (D23): client-generated UUID ids make retries idempotent; pending/failed state is
local only. Chat is the first feature where an optimistic write can be refused permanently (access lost, thread
closed), so failed messages stay visible with Retry/Delete instead of vanishing.

**D44 — Moderation is deletion + server-side limits, no reporting flow yet (2026-10-12).**
20 messages/min/member, 1000 characters, plain text only (no links preview, no images, no mentions). A report
button and member muting/blocking are backlog; misbehaviour is dealt with by the committee outside the app (roles
screen can't remove members yet) while leaders can delete messages.

**D45 — Chat outbox rules and local copy of a thread (2026-10-12).**
- A send is stored `pending` and POSTed at once; offline, timeouts, 5xx and 408 keep it pending and it is re-POSTed
  (same id, so idempotent) on the next refresh/open, on app resume and by the 8 s poll. Any other refusal
  (403, 404, 409, 422) makes it `failed` for good until the user taps Retry or deletes it. 429 stays pending but
  waits 20 s in memory before the next try, so a burst doesn't hammer the server.
- Local rows are the server's own once confirmed (including its `createdAt`, so ordering can shift by a moment).
  A tombstone for a message this device never had is dropped rather than shown as "Message deleted".
- When access is lost (403/404 on a refresh, or `GET /threads` no longer lists it) the thread's messages, state and
  cursor are deleted from the device.
- Delete, mute and "mark read" are not queued: delete and mute need a connection (delete shows the tombstone at
  once and reverts on failure); mark read zeroes the local count and retries on the next poll if offline.

**D46 — Open chat is a provider; polling is a screen Timer (2026-10-12).**
`openChatGroupIdProvider` holds the group whose chat screen is mounted. `PushService` reads it so a foreground
push for that group shows no notification and refreshes the thread straight away (other pushes also refresh
`GET /threads` for the unread dots). The 8 s poll is a `Timer.periodic` owned by the screen (cancelled on dispose,
interval injectable for tests), not a provider, so it only runs while the screen is visible. The "everyone can
see your name" line is dismissed once per account, stored in the small key/value table (like D27).

**D47 — A run's end time is optional; internally it still ends after 3 hours (2026-10-13).**
Many runs have no fixed end because the groups vary. Making `ends_at` nullable would touch every "is it over"
query (reminders, chat closing, past checks, generator). Instead `ends_at` stays filled (start + 3 h) and
`sessions.has_end` hides it in payloads. The app shows only the start time when there is no end.

**D48 — Times are shown 12-hour, `7pm` / `7:30pm` (2026-10-13).**
The club writes times this way. APIs keep 24-hour `HH:MM`; only display (app and server-written notification
text) changes. One formatter per side, used everywhere.

**D49 — Series images are URLs, not uploads (2026-10-13).**
Committee pastes an image URL (from the website's club-runs page) into the series, or sets the column in the
database. The app caches the image on the device (`cached_network_image`). The image appears full width above
each run card and is hidden when unset. No upload, storage or moderation to build; a broken URL just hides the
image.

**D50 — A "pick your pace group" nudge exists for people who said they're coming but chose no group (2026-10-13).**
Three touch points: the app asks right after "I'm coming" when groups exist; `app:send-reminders` nudges 3 hours
before the start (not before 08:00); and a group added after that point nudges people with no group and no usual
pace (people with a usual pace already get `group_matches`). Nothing is sent when no groups exist yet; the run
page says groups will be confirmed at the start.

**D51 — Palette: club orange (now `#FF8030`, D149) on black/white/grey, no browns (2026-10-13).**
Primary is the website's orange; the old brown tones become neutral black-to-grey. Orange is for actions and
highlights, not large fills.

**D52 — Drift schema v6; `sessions.endsAt` stays non-null, `localEndTime` is the "has an end" flag (2026-10-13).**
v6 makes `session_series.duration_min` and `sessions.local_end_time` nullable and adds `image_url` to both. SQLite
cannot relax NOT NULL in place, so the migration uses `alterTable(TableMigration(...))` (rebuild and copy rows),
only for databases from v3 up (older ones create the tables in the v6 shape). The `endsAt` instant is not made
nullable: when the payload has none, the app stores start + 3 h (the same rule as the server, D47), so every
"has it finished" check (roster, group access) keeps working untouched. Display and editors use `localEndTime`
(null = no end time) and `durationMin` (null = none).

**D53 — Series images: `cached_network_image`, and the banner only takes space once it has loaded (2026-10-13).**
`SeriesImage` resolves the image itself and renders nothing while loading, when the URL is empty, and if loading
fails, so a dead link never leaves a placeholder, error icon or gap (the cost: the card grows when a good image
arrives, softened by a 250 ms fade). It sits flush inside the top of each run card and at the top of the run page
(150 px, cover). The `ImageProvider` comes from `seriesImageFactoryProvider` so tests use an in-memory image and no
HTTP. The editor validates http/https and 500 characters like the server and previews the URL when the field
loses focus.

**D54 — Palette is a hand-written `ColorScheme`, orange text uses a darker shade (2026-10-13).**
`ColorScheme.fromSeed` from orange tints every surface brown, so light and dark schemes are spelled out (neutral
greys, orange primary with black on-primary). Orange on white is only 2.2:1, so text buttons and focused field
borders use `#c94e00` (since D150; was a darker orange) in the light theme (orange itself in dark); orange fills (buttons, selected nav item,
segmented buttons, badges, switches) carry black text. A test checks the contrast pairs and that surfaces are
neutral.

**D55 — App half of the pick-a-group nudge: ask once per run per device, only after "I'm coming" (2026-10-13).**
Right after "I'm coming" on the run page (not for the notification buttons, not after Maybe or "Can't come") the app
offers a "Pick your pace group?" sheet (heading, label, leaders, going count, Join; "I'll decide on the day"). It is
skipped when the viewer leads a group or is already in one, when the run is closed, and for `routes` runs. Only
`active` groups count (as on the server, D50): with none the app shows a snackbar instead ("Pace groups are
confirmed at the start...") and no flag is stored, so a later group can still prompt. The flag
`pickGroupPrompted:<club>:<session>` is written *before* the sheet opens, so swiping it away counts as asked and
toggling the answer never nags. It lives in the small key/value table (`SmallKvStore`, like D27), so it is per
account and device, and the server's timed push (D50) still reaches people who dismissed it. The run page also
shows a muted note under the group list on open `paced`/`single` runs, even when the list is empty, and the
runs list hides "You're going" for a leader (leading already implies going, D30).

**D56 — Lead a run: a remembered weekday filter that never hides a run you lead (2026-10-13).** (Replaced by the server-held "Days I may lead", D107/D111; runs you lead still always show.)
Chips are built only from weekdays present in the loaded runs and appear only when there are two or more (one
weekday has nothing to filter). Selection is multi-select, none = all, stored per club as `leadRosterDays:<club>`
(`1,3`, Monday = 1) in the key/value table. A remembered day that no longer occurs is ignored for filtering (so a
stale filter can't empty the page) but stays stored. Runs where the viewer leads a group are always shown, and
a small "N runs hidden by your day filter" note appears when the filter hides any, so the filter is never
silently losing information. "Show all" clears the selection and the stored key.

**D57 — "Can't attend" on the roster has no Undo because the API cannot clear an answer (2026-10-13).**
The attendance API only stores `going`, `maybe` or `not_going` (there is no delete), so a true "back to no answer"
is impossible, and quietly restoring `maybe` or `going` would tell the club something the member never said. The
card therefore collapses to one line (date and time, "Can't attend") in its normal chronological place, with a
**Change** button that opens the run page, where the three-way answer can be set again. The answer itself is the
normal optimistic write (D23). Not offered on runs you lead (stepping down is a separate action, D30).

**D58 — A group with no pace needs a label, in the editor and on the card (2026-10-13).**
The editor mirrors the server rule: with pace None the label is required ("Label (required)", inline "Add a
label, e.g. Jog/walk or Efforts"); with a pace it stays optional. A 422 with an `errors.label` entry is also shown on
the field (`ApiException.fieldErrors` keeps the first message per field). The card has one heading: `pace · distance`
with the label as a subtitle, or, with no pace, the label (then the distance) as the heading; the generic "Pace
group" text is gone (a kind name only appears as a fallback for old unlabelled groups). "Step down" sits beside
"You're leading this group" as a small error-coloured outlined button, distinct from the tonal Join.

**D59 — Photo and bio are visible to club members once set; goals are private unless shared (2026-10-12).**
Photo and bio exist only because the member chose to add them (the edit screen says who sees them), so no second
switch. Goals are personal, so they carry an explicit "Share my goals with other members" checkbox, off by
default. Everything is club-members-only and stays inside the app. Name stays first name + surname initial
everywhere (same as chat, D39); the profile page adds no further identifying data.

**D60 — Photos are stored in the database as a small JPEG, served by a signed link (2026-10-12).**
The host is shared PHP hosting deployed by FTP: no object storage, unknown file permissions, no guaranteed image
library. A 512 px JPEG (about 40 KB) in a `mediumblob` table is backed up with the database and needs no
filesystem. The phone crops, resizes and re-encodes (so location metadata is stripped); the server only validates
(JPEG magic bytes, size, dimensions). Images are fetched through an HMAC-signed, versioned link that needs no
auth header, so a normal cached image widget can load it; a new upload changes the version and kills old links.

**D61 — Member cards are one small full list, not per-member lookups (2026-10-12).**
`GET /member-cards` returns every member who is already shown by name (leaders, coordinators, committee) or has a
photo/bio, as `{id, name, photo, roles}`. The app keeps it in a Drift table and draws avatars and names from it
everywhere, so cached session and chat payloads never go stale when someone changes their photo. A full list
(tens of KB) is cheaper than a delta protocol with tombstones for this size of club.

**D62 — Tapping a name opens a pushed profile page, never a tab switch (2026-10-12).**
`/members/:memberId` is pushed onto the current navigation stack so the back button returns to the run, chat or
group the viewer came from. Names stay compact (thumbnail + name) in cards and chat; the page holds the detail.

**D63 — Committee can clear someone's photo, bio and goals (2026-10-12).**
Moderation without a reporting flow yet (D44). One action clears all three; the member can add new content again.

**D64 — Member cards and profiles live in their own `members` feature and two small tables (2026-10-12).**
`MemberCards` (one row per `GET /member-cards` item, a club's rows replaced in one transaction on every refresh) and
`MemberProfiles` (last fetched JSON per member, so the profile page works offline). The caller's own editable card is
the same table under the fixed key `me`. Avatars read one `memberCardsProvider` map with `.select` per member, so
a list of 50 names opens one query, not 50. Cards refresh at app start (AppShell), on resume, after an account switch
and after the caller saves anything; failures other than an expired session are ignored (cached cards keep working).

**D65 — Avatars never show a spinner; initials are the base layer (2026-10-12).**
`AvatarCircle` draws initials on a neutral grey disc, and the photo (cached by `CachedNetworkImage`, decoded at
display size) fades in on top only once loaded. A missing, slow or failed photo leaves the initials, so layout never
moves. A photo already in memory appears with no fade. Initials: first letter of the first and last word of the name
(`Sam B.` -> `SB`). A `null` member id renders the same avatar and name without a tap.

**D66 — Profile photos are processed on the phone, rejected under 64 px, upscaled under 512 px (2026-10-12).**
`processProfilePhoto` (pure Dart `image` package, run through `compute`): decode, bake the EXIF rotation, centre-crop
to a square, resize to 512 px, JPEG quality 85. No EXIF is written, so location data is stripped. The picker is not
asked to downscale (`maxWidth`), to avoid platform-specific double rotation. Input under 64 px on the short side (the
server minimum) or that cannot be decoded throws a `ProfilePhotoException` with a readable message; 64-511 px photos
are upscaled so the upload is always exactly 512 x 512. The member sees a round preview and confirms before upload.

**D67 — Profile page and card editor writes are online-only; reads fall back to the cache (2026-10-12).**
No outbox for these (they are rare and the server validates). `fetchProfile`/`fetchMine` return the cached copy
flagged `fromCache` on a network failure (the screen shows an offline banner), or throw `MemberOfflineException` when
there is nothing cached. A 404 for a member deletes their cached profile and shows "This member isn't available".
Saves send only the keys that changed (an empty string clears a field); 422 `errors.bio` / `errors.goals` appear under
the field. The editor keeps unsaved text if a background fetch lands meanwhile. There is no unsaved-changes prompt on
leaving the editor (the codebase has no `PopScope` pattern yet).

**D68 — `/members/:memberId` is a top-level route on the root navigator (2026-10-12).**
`context.push('/members/<id>')` from any tab, chat or editor lays the page above the bottom bar and Back returns to
where you were. If the page is opened with nothing to go back to (a deep link), the app bar shows a Home button
instead of a back arrow. Committee/admin get "Remove photo and bio" (with a confirm dialog) on other members only.

**D69 — Where a member's name is a link, where it is only an avatar, and where it stays plain text (2026-10-12).**
Avatar + tappable name (`MemberLink`, pushes `/members/:id`) on: group card and leader roster card leaders
(`LeadersLine`, a `Wrap` of 24 px avatar + name + role tag so several leaders flow onto a second line on a 320 px
phone), the run page coordinator row, who's-coming attendee rows (still only where the plan already carries names) and
the update post detail author. Avatar only (the row's own tap action wins): committee/coordinator member search rows
and the roles sheet header. Plain text on purpose: the pick-a-group sheet and coverage card (whole row is one tap
target or a dense summary), the threads list "last author", and the update list card (whole card opens the post). A
person without a member id (older cached payloads) renders as the same avatar + text with no tap.

**D70 — Chat shows the avatar on the LAST bubble of a run, names on every bubble (2026-10-12).**
For others' messages a 28 px avatar sits bottom-left of a run of consecutive messages from the same author (the last
one, like WhatsApp/Messenger; a day heading ends a run, a missing author id always shows one). Earlier bubbles in the
run get an empty slot of the same width so bubbles line up. The author name stays above every bubble (existing
behaviour, kept so a bubble read alone still says who wrote it) as a tappable `MemberNameLink` (name only, no second
avatar) next to the role badge. Own messages are unchanged (no avatar, no name). The rule lives in the pure function
`endsAuthorRun` over the reversed list, so pending/failed rows and the reverse ListView are untouched.

**D71 — Android release path: upload key + Play App Signing, Firebase App Distribution for betas (2026-10-12).**
Release builds are signed with an upload keystore (`android/upload-keystore.jks` + `android/key.properties`, both
git-ignored and backed up by the owner). On Google Play, Play App Signing holds the real signing key, so a lost
upload key can be reset by Google. Until Play approval and the 12-tester closed test, betas go through Firebase
App Distribution (same APK/AAB, tester group, email invite). Debug-signed and release-signed builds can't update
each other in place: moving to the release key needs one uninstall.

**D72 — "Delete my account" removes the app's data, not the website login (2026-10-12).**
The Auth0 login is shared with the website, and the membership/athlete records belong to the club (EA
registration). The app deletes what the app itself holds for the member: logins linked to the app, devices,
notifications and preferences, profile/photo/goals, chat messages, attendance, leader sign-ups, and the
club-member link (the member must link again to come back). Authored club posts stay but lose their author. The
screen says so plainly and points to the club for the website account and membership. The last admin can't
delete (409) so the club is never left without one. Why: satisfies the Play/App Store in-app deletion rules
without needing Auth0 Management API credentials on the host.

**D73 — Store text and policies are drafted in `docs/store/` and owned by the club (2026-10-12).**
Privacy policy draft, Play data-safety answers, listing text and a release checklist live next to the code so
they stay true to what the app does. The owner publishes the policy page on bpj.org.uk and fills in the Play
Console forms; the docs say exactly what to enter.

**D74 — parkrun and race events reuse sessions and groups, they don't add a second schema (2026-10-12).**
A series gets a `type`: `run` (today) or `events`. An events series (e.g. a Saturday "parkrun") has an optional
venue and produces ordinary weekly sessions, so the Runs tab shows one card per Saturday. Its **groups are the
individual events** (kind `event`, with a name such as "Worcester parkrun", optional place), so chat (Phase 6),
attendance ("I'm going", with a `group_id`) and counts already work. A club-managed `event_locations` list (manual
import of the public parkrun events file at first) feeds the "add an event" picker; groups are created from it.
Pace, leaders and coverage rules are switched off for events sessions, and no group-match, pick-a-group or
leaders-needed notifications are sent for them. The card summary counts people and events ("3 going to 2 events")
instead of groups. Races are ad-hoc events sessions, with or without pace groups. Built in Phase 8.

**D75 — Account deletion screen: a real route, rows emptied not file deleted, and the same sign-out as normal (2026-10-12).**
Profile > "About & privacy" (`/profile/about`) holds the version, privacy policy, club website, contact link and a
"Danger zone" with "Delete my account", which opens `/profile/about/delete` (a go_router route on the root navigator,
so the sign-out redirect replaces it cleanly). The red button needs the exact, case-sensitive text `DELETE`, and Back is
blocked while the request runs. Nothing local changes until the server answers 204. Then the app empties this
account's Drift rows (`clearAll`, while the connection is open; deleting a SQLite file under an open connection is
unsafe, and an empty file holds nothing personal), empties the downloaded-image cache (member photos), and calls the
normal `AccountsController.remove` (push token, credentials, Auth0 browser session if it was the last account). With a
second account on the device the app switches to it. 409 `last_admin` shows the server's message inline; offline says
a connection is needed; `session_expired` uses the usual expiry handler; other errors show a message and "Try again".

**D76 — Events and races are group modes, not a new series type (2026-10-13). Amends D74.**
The design in D74 holds, but the switch is the existing `groupMode` (new values `events` and `race`) rather than a
separate `type` column: both columns are plain strings, every screen already branches on the mode, and nothing in
the schema changes for sessions or series. `session_groups` gains only a nullable `location_id`.

**D77 — Event attendees can see each other's names inside their own event (2026-10-13).**
Car sharing needs names, and the chat already reveals the names of people who post (D39). Inside an `events`
group, members who are going/maybe to that event see the others going to the same event; nobody sees names for
events they are not in. Leaders/coordinator/committee keep their existing view. Counts stay public.

**D78 — Any member can add an event; parkrun locations come from an import, races from members (2026-10-13).**
Anyone can add an event to a Saturday (that is the point: tourism), from the club's location list or as free
text. The list of parkruns is imported by the committee from parkrun's public events file with a host command
(manual to start, a scheduled feed later). Members can add `race`/`other` locations themselves; `parkrun`
locations are committee-only so the official list stays clean. Duplicates on the same day collapse onto one
group per location, so there is one chat per parkrun per Saturday.

**D79 — No pace-group machinery for events (2026-10-13).**
Pace, leaders, coverage, group-match, pick-a-group and leaders-needed all stay off for `events`/`race` sessions.
Reminders only go to people who are going (the "usually comes" rule would remind the whole club about a parkrun
most of them will not run). The Lead-a-run roster skips these sessions.

**D80 — Event modes are guarded by one small helper file (2026-10-13).**
`features/runs/logic/run_modes.dart` answers "is this events/race?" (`isEventsMode`, `isRaceMode`, `isEventLikeMode`)
and "does this run use pace groups?" (`usesPaceGroups`: paced, single, open only; routes, events and race are false).
Screens ask the question instead of comparing mode strings, so the pace note, pick-a-group prompt, coverage card,
per-group pace spread and the Lead-a-run roster each have a one-line guard. The series editor offers `seriesGroupModes`
(everything but `race`, which the server rejects); the ad-hoc editor offers `adHocGroupModes`. The editors themselves
have no pace controls, so there was nothing to hide there (the group editor is the 8c agent's).

**D81 — Event locations keep tombstones, and the picker reads recents from cached sessions (2026-10-13).**
Unlike venues, `event_locations` rows deleted on the server stay in Drift with `deletedAt` set and are filtered out of
the live stream, which keeps the `?since=` merge a plain upsert (about 800 rows are written in one batch). "Recently
used by the club" is computed from the cached sessions' embedded groups (event groups with a `locationId`, one count per
run, cancelled runs ignored, last 12 weeks). The session cache is pruned after about two weeks (D17), so in practice it
ranks the last fortnight plus the runs already scheduled; that is enough to float this month's tourist parkruns to the
top and works offline. A separate kv "recents" store was not worth a second source of truth.

**D82 — The picker returns a pick, it does not write the group (2026-10-13).**
`showEventPicker` returns `EventPick(locationId?, name)`; the run page adds the group (`locationId` or free-text
`label`) and joins it, because that is a group write with its own errors. The only write the picker does itself is
"Save for next time" under "Other...", which POSTs a `race` (default) or `other` location online-only and returns it as a
normal pick; a failure keeps the sheet open with the reason and a hint to untick the box. Locations already on the run
are greyed with "Already added" but stay selectable (choosing one just joins it, as the server de-duplicates, D78).

**D83 — Event locations are managed from the Profile tab; add/edit is a bottom sheet (2026-10-13).**
The committee screen is `/profile/event-locations`, linked from the Profile tab next to "Members and roles" for
committee/admin (hidden otherwise; the screen also refuses non-committee). The list is a `ListView.builder` with a
search box and parkrun/Race/Other filter chips; add, edit and delete share one bottom-sheet form, so there are no
extra routes. Kind defaults to `race` for a new location (the import fills parkruns).
**D84 — The Runs card for events and races counts people and events, never groups (2026-10-14).**
The line is a pure function of the groups embedded in the session and the caller's `summary`
(`features/events/logic/event_summary.dart`). "Going" is the larger of `summary.goingCount` and the sum of the event
groups' going counts (so people who are going but have not picked an event still count, and a summary a moment behind the
groups never shows less than the groups). "Events" counts only event groups someone is going to, so an empty event does
not inflate it: "3 going to 2 events", "1 going to 1 event", "1 going" when nobody picked an event. With nobody going it
asks the question the series is for: "No one has picked a parkrun yet" (events) or "No one has said they're going yet"
(race). Your own chip becomes "You're going to {event}" when you are in an event group; on a race it stays "You're
going" (the race is the event). The "You're leading" chip never shows for these modes.

**D85 — Leaving an event goes back to "going, no event"; "Can't come" is the run-level answer (2026-10-14).**
"Leave" on an event card mirrors "Leave group" on pace groups exactly: `going` with no `groupId`, so you are still
counted and still get reminders, and the page shows "N going, event not chosen yet". The way to opt out is the run-level
"Can't come" (the same `RespondCard` the other runs use), which is kept on the events page for that reason. A race has no
event to leave, so its card has **I'm going** (going plus the race group's id, so you land in its chat) and **Can't go**
(`not_going`); the run-level card is hidden on an open race and only appears to explain a cancelled or finished one. If
the race group were missing from the cache, the card falls back to a plain going / not going with the run-level count.
Names under "Also going" come from the plan only while you are in that event (or you manage the run), so a plan cached
before you left an event never keeps showing its people (D77). The event note editor and "Remove event" live on the card
(creator, committee, coordinator), and the pace group editor refuses event and race runs.

**D86 — "I will lead this group" is only asked on an "add a group" action by someone who may go leaderless (2026-10-15).**
The editor has an intent (`GroupIntent`, route query `?intent=lead|add`, default `lead`). **Lead** actions ("Offer to
lead" on the roster, "Lead a group" on the run page) never show the switch: whoever presses them leads what they create
(`lead: true`), committee included. **Add** actions ("Add a group" on the coverage card, "Add route") show it only when
`canCreateLeaderless` is true (committee, admin, or the run's coordinator, the server's rule); "Add a group" starts it
on, "Add route" off (`&lead=false` only sets that start state). Anyone else arriving with `intent=add` still creates a
group they lead, because the server would 403 a leaderless one. The old always-visible switch locked on for members read
as noise ("You lead the groups you create"). "Same as last time" and the editor pre-fill follow the lead intent only
(an added group is not "mine"); editing an existing group is unchanged. The router and the tests build the screen with
`GroupEditorScreen.fromUri`, so the query parameters have one meaning.

**D87 — One clock provider; labels and filters watch it, nothing caches "today" (2026-10-15).**
`core/util/clock.dart` holds `clockProvider` (the injectable `DateTime Function()`; tests override it, replacing the old
`groupsClockProvider`), `clubTodayProvider` (the club-local date; recomputed by a one-shot `Timer` at the next local
midnight and on every app resume; equality is by date, so watchers rebuild only when the day changes) and `nowProvider`
(auto-disposed; ticks every minute and on resume, for "5 minutes ago" and "is this run still open"). The stale "Today"
had two causes: `RunsScreen` computed `DateTime.now()` in `build` and `watchUpcomingSessions` baked "today" into a Drift
query when the stream was created (and the provider family is never disposed), so past runs stayed in the list after
midnight. The query now takes `since` from `clubTodayProvider`, so the stream restarts on a new day. Day labels, grouping,
the roster, chat day headers and thread dates watch `clubTodayProvider`; open/closed checks, `relativeTime` labels and
post pin expiry watch `nowProvider`. Cached rows are untouched (offline-first); only labels and filters recompute. Time
zone: the app has no club zone setting, so "today" is the device's local date, as `localDateString` always was; it is
documented there. Left as is on purpose: `todayString()` (the default date of the run editors, read once when the form
opens), repository `_now` clocks (they stamp writes and prune old rows).

**D88 — The usual pace is saved with an explicit Save; units save at once (2026-10-15).**
The "usual pace set in Profile still says no pace" report traced to the form, not the stores: `RunPreferencesCard` kept
the typed numbers in local widget state with one generic Save at the bottom of the card, and the shell's `IndexedStack`
keeps the Profile tab alive, so typed-but-unsaved numbers looked saved when the tab was revisited while the PUT had never
been sent and the Drift row (the single source every screen watches via `runPreferencesProvider`) was unchanged. Now the
usual-pace section has its own **Save**, enabled only when the pace is valid (3:00-30:00, slow end not faster) and
different from the stored one, with "Not saved yet", a "Saved" check, and server or offline errors shown inline (typed
numbers are kept). **Clear** removes a stored pace straight away. The pace and distance units save as soon as they are
tapped (a unit change also sends the stored range converted, because the server clears a range when only the unit
changes) and revert with a snackbar if the PUT fails. Saving is online-only, as before (there is no outbox for
preferences); a successful save also invalidates the cached plan loads, so an open "Who's coming" refetches and shows
the new pace.

**D89 — The pace line in "Are you coming?" says which pace the club sees (2026-10-15).**
`MyPaceTile` shows one of: **Usual pace: 9:00-9:30/mi** + "Change for this run" (a usual pace is saved, none for this
run); **Running at 9:30/mi this run** + "Change" (a pace was set for this run); **No usual pace set** + "Set your usual
pace" (`context.go('/profile')`; the pace boxes are on the Profile tab) + "Set pace for this run". Paces are in the
viewer's units (the stored unit in brackets when it differs). Nothing shows after "Can't come", and none of it shows on
event and race runs (D84, D85). The usual pace comes from `runPreferencesProvider`, so a pace saved on the Profile tab
appears here at once. The sheet keeps "Use my usual pace" for going back.

**D90 — Club standards are one cached JSON document, revalidated with the ETag (2026-10-15).**
`standards_cache` (schema v9) holds one row per club: the response body as JSON text, the `ETag` and `fetchedAt`. The
table is small, read as a whole and never queried by column, so normalising it into Drift tables would only add
migrations. `StandardsRepository.watch` parses the row into `StandardsData` (tolerant DTOs: `distanceM` may be an int or a
double, missing optional fields get defaults, an item with neither `time` nor `timeS` is dropped). `refresh` sends
`If-None-Match`; a 304 keeps the body and only moves `fetchedAt` (dio treats 304 as an error unless `validateStatus`
allows it), a 200 replaces body and tag. It refreshes when the screen opens, on pull-to-refresh and on app resume while
the screen is open (the screen is a `WidgetsBindingObserver`, not the shell, because nothing else needs this data). The
ETag differs per caller (it covers `mine`), which is fine: there is one database per account.

**D91 — The screen opens on your own category every time; only the Time/Pace choice is remembered (2026-10-15).**
Gender (Men/Women) and the category chips come from the API; the default is `mine` (marked with a star, "Your category",
and "Showing your category"). Picking something else shows "Showing V50 women" with **Back to mine**, and the pick is
not saved: a member looking at a friend's table should not find the screen opening there next week. With `mine` null (no
date of birth or gender on the athlete record) it opens on Men SEN and says to link the membership to see your own
category. Going back to a gender lands on `mine` if it is that gender, else the open category if that gender has it, else
SEN. The Time/Pace choice is saved in the small key/value store (`standardsShowPace`, per account like the rest) and
the "How it works" card is open only the first time (`standardsIntroSeen`). Events with no standard for the open category
are hidden, not shown as blanks.

**D92 — Pace is shown instead of the time, in the viewer's pace unit, rounded to the nearest second (2026-10-15).**
Pace is `timeS / distanceM * unit.metres` (1609.344 per mile, 1000 per km) from `runPreferencesProvider`'s pace unit,
the same preference every other screen uses. It replaces the time in the tile (no second line) and the screen says
awards are based on finish times, not pace, as the website does. The website's pace pipe floors the seconds; we round.
Both give 25:48 over 5K as 8:18/mi (498.25 s) and 5:10/km (309.6 s). Race times use a small `formatRaceTime`
(`m:ss`, `h:mm:ss`), because `formatClock` is for times of day.

**D93 — Awards are tinted tiles in a 4-up row, or 2x2 on a narrow phone (2026-10-15).**
One card per event, one tile per award: bronze, silver, gold and platinum tints (pale with dark text in the light theme,
deep with pale text in the dark one; silver is neutral grey and platinum cool blue-grey so they stay apart) with a medal
icon. The tile grid is four columns when the card is at least 290 px wide and two otherwise, so 1:58:26 never has to shrink
on a 320 px phone, and the text scales down rather than overflowing at large font sizes. Claiming stays on the website:
the screen ends with "Claim an award on the website" (`https://bpj.org.uk/claim-award`, the same link the profile API
returns).

**D100 — An on-device diagnostics log that members can copy and send; what it holds and what it never holds (2026-10-17).**
Some users (a Samsung S25 after a Play update) ended up with every API-backed screen failing, nothing in the server or
Auth0 logs, and only Android's "Clear data" fixed it. Nobody can run `adb logcat`, so the app keeps its own short log
(`core/diagnostics/`): a ring buffer of the last 100 events in one small JSON file in the app support directory (no new
package). It is loaded lazily, written about 2 s after the last change, and a corrupt file is discarded silently.
Each entry is a UTC time, level, area (`api`, `auth`, `db`, `startup`, `ui`, `push`), a short message and optionally an
HTTP status and a path. Repeats of the same event within 60 s become a counter on one line. Logged: failed requests
(method, path WITHOUT its query string, status, a label such as timeout / network / bad certificate / server error),
the first success after a failure ("recovered"), `session_expired` and token-read failures, sign-in outcomes, uncaught
Flutter and async errors, providers that fail with a local error, database open / upgrade (from and to versions) /
failure, and one line per cold start (version and build). **Never logged:** request or response bodies, headers, tokens,
emails, names, login ids, query strings, record uuids (replaced by `:id`). Everything passes through `redact()`
(bearer tokens, JWTs, emails, `provider|id` logins and any 32+ character opaque string become `[redacted]`), and error
messages are only kept for a few types that never quote user content (a `FormatException` quotes its input, so only its
type is logged). The log leaves the phone only if the member taps "Copy report" and pastes it into an email
(`/profile/about/diagnostics`, linked from About & privacy as "Diagnostics"). The interceptor sits before the auth
interceptor so it sees raw errors; failures the auth interceptor creates itself are reported to it directly, because a
reject in `onRequest` skips every error interceptor. Why "Copy" and not "Share": `share_plus` is not a dependency.

**D101 — Self-heal for an unusable local database, and two manual resets (2026-10-17).**
*Automatic.* The router waits for `dbGuardProvider` before showing any screen for a signed-in user. It opens the active
account's database and reads the `memberships` table. If that throws, the failure is logged, the account's
`bpj_<hash>.sqlite` (plus `-wal`, `-shm`, `-journal`) is deleted after the connection is closed, and the check is tried
ONCE more. If it fails again the router shows `/recover`: "The app couldn't load its saved data", with **Reset and try
again** and **Copy diagnostics**, outside the shell and without opening the database. The cost is the cache plus any
unsent outbox rows; everything else is re-downloaded. The guard only ever touches the active account's file.
*Manual.* Diagnostics > **Reset local data** (confirm, then rows cleared if the file opens, file deleted, image cache
emptied, credentials kept, `/app/me` refresh re-run, back to `/`) is also offered from the "Couldn't load your
membership" screen. **Sign out and clear everything on this phone** does that for every account and then signs each
out with `AccountsController.sessionExpired`, the local-only removal: unlike `remove` it makes no push-token call to the
server and doesn't open the Auth0 browser sheet, which is the point when the app can't reach either. Deleting files under
an open SQLite connection is unsafe, so both paths invalidate and close `appDatabaseProvider` first
(`closeAndDeleteDatabase`). A database that never opened can throw when closed, so the provider swallows that error.

**D102 — "Something's not working" banner: when it appears (2026-10-17).**
`HealthTracker` (plain Dart, injectable clock) watches outcomes and `HealthBannerScope` shows a non-blocking banner at
the top of the app shell, "Something's not working. Tap to fix", which opens the diagnostics screen (it has a close
button). It trips when, inside 2 minutes, either (a) 4 or more consecutive requests fail with the SAME class, where the
classes are `5xx` and a local exception raised inside the HTTP layer, or (b) 3 or more local exceptions (TypeError,
database errors, uncaught errors, failed providers) are seen. It never trips for plain offline or timeouts (network
errors), for 401s (normal token renewal) or for ordinary 4xx answers (404, 409, 422 are the server working). A request
that succeeds resets (a); only a successful database open or Reset clears (b), because "the request worked but the
screen still can't read it" is exactly the failure this exists to catch.

**D103 — Token renewal can no longer wait on itself, and failures are classified (2026-10-17).**
*Root cause of "every API-backed screen fails, nothing in the server or Auth0 logs, Clear data fixes it".*
`AuthService.getValidAccessToken` shared one renewal per account with
`_renewals[sub] ??= _renew(..).whenComplete(() => _renewals.remove(sub))`. The callback returned the map entry, which is
the very future `whenComplete` was about to complete; `whenComplete` waits for a future its callback returns, so it waited
for itself and never settled. Any request that needed a renewal (stored access token expired or about to expire) hung
inside the auth interceptor before reaching the network, whether the renewal would have worked or not, and the
`session_expired` error that sends the user back to sign-in was never raised. When the account has no refresh token, no
Auth0 request is even attempted, so nothing shows in Auth0's logs either. It was present since the first release (`c197b6f`)
and shows after the stored access token has expired, which is why it looks like "after an update": the app is reopened
after a gap. Signing in again (or Clear data) stores a fresh token, which hides it for a day. Fix: `_renewShared` removes
the entry in a separate `then` with block bodies, and the Auth0 call has a 30 s timeout. Also: a renewal failing with no
answer (network, statusCode 0, Auth0 5xx or 429, timeout, or any local exception) now throws `AuthRenewalException`
(retryable, account kept, "offline" wording only for real network errors) instead of an anonymous error or a sign-out;
only a 4xx answer (invalid_grant and friends) or a missing refresh token ends the session. A new token that cannot be
saved is still used for the request. `AuthService` takes `isConfigured` so tests can drive the renewal path (the build-time
`AUTH0_CLIENT_ID` is empty in tests).

**D104 — Unreadable secure storage means "signed out", never an error state (2026-10-17).**
flutter_secure_storage on Android defaults to `resetOnError: true`: when an operation fails it wipes the store and
`result.success("Data has been reset")`, which the Dart side returns as the VALUE of a `read`; reads that fail outright
throw `PlatformException`. `AccountStore` now funnels every read through `_read`, which maps a throw, an empty value and
that sentinel to null; credentials or an accounts list that are valid JSON of the wrong shape (a `TypeError`, not the
`FormatException` the old code caught) are discarded and the key deleted; one bad account entry no longer hides the
others. `AccountsController._load` never ends in an `AsyncError` (the router waits on `/splash` for a value, so an error
there was a permanent spinner): it falls back to a signed-out state, which routes to `/sign-in`. We did not turn
`resetOnError` off: after a Keystore key change the data is unrecoverable and a clean reset is the right outcome.

**D105 — Real on-disk upgrade fixtures; every schema bump adds one (2026-10-17).**
Migrations had in-memory tests built from hand-written SQL. `test/fixtures/db/v4|v6|v7|v8.sqlite` are files written by the
OLD code of each shipped schema (commits `c197b6f`, `b65ca58`, `139282a`, `8cd3e50`, in throwaway `git worktree`s) with
every table populated (recipe: `test/fixtures/db/generate_fixture.dart.txt`). `test/db_upgrade_fixtures_test.dart` copies
each, opens it with the current `AppDatabase`, and checks the version, `integrity_check`, a `select` over every table,
row counts, a clean second open, and one `watch*` + `refresh()` of every repository. No commit ever wrote schemaVersion 5
(Phase 6 went straight to 6), so there is no `v5.sqlite`; v4 exercises the same `alterTable` steps. The last test of the
file fails when `schemaVersion` moves past 9 without a fixture for the previous version, so a bump cannot be forgotten.
Result: all four fixtures migrate cleanly, so the schema is NOT the cause of the reported failure.

**D106 — "Leaders needed" asks people who have said they might lead that day, not every leader (2026-10-17).**
Marking someone a `leader` (committee badge) should not mean being prompted about every run. The audience is: an
explicit "days I may lead" choice if the member made one, else people who have led that series before, else
brand-new leaders who have never led anywhere (so a newly badged leader still hears about gaps). The day choice
lives on the server (`member_preferences.lead_days`) because the server sends the notifications; it is set from the
Lead a run screen.

**D107 — Days I may lead replaces the roster's day filter (2026-10-17).** (Refined by D115/D116: days I run sit beside it and both screens get Show N more.)
The filter chips looked like a view setting. It is now a one-time commitment ("select the days you may be able to
lead") that collapses to a single "Days you may lead: Tue, Thu - Change" line, drives which runs the roster lists
and who is asked to lead. "None" is a valid explicit choice and silences the prompts.

**D108 — A leader leads one group per run, and only one group has the leader role (2026-10-17).**
Two groups led by the same person on the same run is a mistake, so the server refuses it (`already_leading`) and the
app hides the offers. Within a group there is one `leader` plus optional co-leaders and backmarkers
(`leader_exists`).

**D109 — Stepping down removes you from the group, and an unused group disappears (2026-10-17). Supersedes D30's
"withdraw keeps attendance".**
People step down because they cannot come or want another group, so they are removed from the group (still going,
or not going if they say so). If they created the group and nobody else joined, the group is deleted instead of
being left as "needs a leader", which also covers accidental sign-ups.

**D110 — Android notification icons: a pear silhouette small icon plus the logo as large icon (2026-10-17).**
Android draws the small icon as a white silhouette from the alpha channel only, so the coloured launcher icon showed
as a white square. A monochrome pear (from the round club logo, thickened so thin lines survive at 24 px) is the
status-bar icon, tinted club orange, and the round logo is the large icon on notifications the app builds.

**D111 — "Days I may lead" is cached as a nullable text column on `preferences`, schema v10 (2026-10-17).**
The server owns the choice (it decides who gets "leaders needed" pushes), so the app only caches it next to the other
preference fields: `preferences.lead_days` text, `null` = never chosen, `''` = chose none, `'2,4'` = Tue and Thu (ISO
weekdays, Monday = 1). There is no JSON column on that table, and a plain column is the same shape as `paceFromS`. The
v9 to v10 step adds the column with `addColumn` for databases from v4 up (older ones create the table with it), and
first looks at `PRAGMA table_info(preferences)` so a half-built file can't abort the upgrade. `test/fixtures/db/v9.sqlite`
was generated by the v9 code (D105). `PUT /preferences` for this field sends only `{leadDays: [...]}` (omitted keys mean
unchanged on the server), is online-only like every preference write, and the response (which echoes `leadDays`) is
what gets cached. The panel waits for the first preferences refresh before offering the prompt, so a saved choice
never flashes as "Which days could you lead?". The old local `leadRosterDays` key is only read to pre-select chips
while the server value is null; it is removed after a successful Save. An explicit empty choice shows only the runs you
lead (plus the hint) because "none" is a real answer, unlike the old filter where none meant all.

**D112 — The notification small icon is generated from the logo by `tool/make_notification_icon.dart` (2026-10-17).**
The script (the `image` package, no Photoshop step) thresholds the logo at luminance 128, labels the white blobs
(8-connected, breadth-first) and keeps the biggest blob whose bounding-box corners are within half the image width of
the centre: the pear, leaf and stem outline. The white square and outer ring have box corners about 640 px out and the
lettering is far smaller, so the rule needs no coordinates. The outline is thickened by 22 px (1000 px scale) so it
survives at 24 px, cropped, centred with 12% padding and area-averaged down to 24/36/48/72/96 px as pure white with
coverage in alpha. The large icon is the logo with the white corners made transparent (background found by flood
fill from the border, rim pixels get alpha from their darkness). The colour is a manifest/`@color/notification_accent`
(the club orange, `#FF8030` since D149) and the same orange is passed to notifications the app builds; `res/raw/keep.xml` stops release resource
shrinking from removing `ic_notification_large`, which only Dart refers to. Re-run the script if the logo changes.

**D113 — Leader roster, role sheet and step-down details (2026-10-17).**
The "How will you help lead?" dialog does the join itself, so a 409 `leader_exists` stays visible inside it, refreshes
the run and removes "Leader" (co-leader and backmarker remain); with no `leader` in the group all three roles show.
The step-down dialog says the group will be deleted when the viewer created it, no other leader remains and
`goingCount + maybeCount - 1 <= 0` (maybes count as people in the group, and the server deletes only when nobody else is
in it); the checkbox "I can't make this run at all" sends `notGoing`. After the call the repository drops a deleted
group or merges the returned one, clears the viewer's attendance group and sets `not_going` only when ticked, which
replaces D30's local "keep going in the group" mirror. A leader who steps down is then an ordinary non-member, so the
group card needs no special case.

**D114 — One group per leader is enforced in the UI first, the server second; the editor can't double-submit (2026-10-17).**
Other groups of a run you lead show "You're already leading the {heading} group" instead of Offer to lead / Join as
leader / "I'll lead this group too" (and "Lead a group" is hidden), the editor refuses a second led group with "You're
already leading a group on this run" plus **Open it** (the editor of the group you lead; there is no group page), and a
server 409 `already_leading` (body `groupId`, kept in `ApiException.body`) is shown the same way. Leaderless adds
(`lead: false`) and event or race runs are not affected. The same screen gets a fix for a reported duplicate: the new
group's client UUID is made once per editor and reused by every save or retry, Save ignores taps and shows a spinner
while a request runs and re-enables only on failure, and a 200 (the server replaying that id) closes as a success, so
pressing Save twice can never create two groups even before the server's 409 backstop.


**D115 — Days I run, next to days I may lead; both narrow their screen and the unasked-for notifications (2026-10-18).
Refines D107.**
The Runs tab listed every run, including ones a member never does, and the Lead a run choice read like a notification
setting. Members now choose two things. **Days I run** narrows the Runs tab. **Days I may lead** narrows Lead a run.
Someone who leads Mondays and runs Wednesdays sees both days on Runs and only Mondays on Lead a run.
- **Stored on the server** (`member_preferences.run_days`), because the server decides who is notified.
- **Lead days stay inside run days.** Leading a day means being there. The server enforces it, so the two lists can
  never disagree on another device: saving lead days adds them to the run days, and narrowing run days drops lead days
  outside them. The editors say so before Save.
- **Notifications** follow the days only where the member gave no answer for that run: new matching groups, the series
  "usually comes" reminder and the leaders-needed fallback. Going, maybe or leading on a run always wins. An explicit
  series "always" or explicit lead days also still win. A member who is going on a day they don't lead is not asked to
  lead, because lead days are an explicit choice.
- **Fallback:** Lead a run uses the run days when no lead days are chosen (nobody leads on a day they don't run), and
  so does the server's leaders-needed fallback.

**D116 — One compact days panel for both screens, with a per-visit Show all (2026-10-18).**
`MyDaysPanel` (`features/runs/ui`) serves both kinds.
- **Once chosen** it is one line, "Run days: Mon, Wed", with **Show N more** and **Change**, not a row of chips.
- **Show N more** is screen state, not saved. It is a peek, and saving one would quietly undo the choice. It turns
  into **Just my days**.
- **Before a choice:** the Runs tab stays quiet ("Showing every day", **Choose days**, hidden with fewer than two
  weekdays). Lead a run keeps asking up front, as in D107, because the answer matters for leader prompts.
- **Run days** need at least one day. "None" would empty the tab, and **Show every day** is the way back to no
  filter. Lead days may still be none.
- **The Runs tab** hides "can't come" runs on other days, but runs you are going to, might go to or lead always show.
  The old "N runs hidden by the days you chose" note and the "Only runs you already lead" hint are folded into the
  Show N more button.

**D117 — One saved choice per series drives My runs and reminders; days become a shortcut (2026-10-19). Replaces
D115's "days I run" and D35's reminder-only override.**
Members could not tell which controls saved and which only changed the view, and the feed (days) and reminders (per
series Always/Automatic/Never) disagreed: Perdiswell on Never still showed, and a day filter could not show "only the
runs I picked".
- **The series is the unit:** `member_series_prefs.mode` is `follow`, `auto` or `hide` (no row = `auto`). The old
  `reminders` value maps to it (Always = follow, Automatic = auto, Never = hide); there is no second copy.
- **One resolver**, written twice and pinned by one shared case table: RSVP yes shows; hide never; follow always; auto
  when the member usually comes (D35's history rule, still off for events and races, D79). One-off runs always show
  but are never followed. The reminder job, the group-match notice and the leaders-needed fallback use it on the
  server; the Runs tab uses the Dart copy.
- **The feed stays on the device.** The plan suggested a `view` parameter on the sessions feed; the app is
  offline-first (it renders the Drift cache), so it caches `GET /follows` and resolves locally. The shared table is
  what keeps the two sides equal.
- **Open questions, answered with the plan's assumptions:** (1) an RSVP beats Hide, in the feed and for that run's
  reminder; (2) the view resets to My runs on every start; (3) members who never chose days get auto everywhere and
  start on All runs until they make any choice; (4) "usually comes" is D35's rule, exposed per series as
  `usuallyComes`; (5) one-off runs always show in both views; (6) Maybe gets a tonal chip with a question-mark icon;
  (7) the empty state uses the suggested copy. Change any of these if the testers disagree.
- **Migration** (`app:migrate-follows`, dry run first): Never = hide even on a selected day, Always = follow,
  Automatic on a selected day (run or lead day) = follow, otherwise auto. Unmigrated members are read through the same
  mapping and any write migrates them first, so deploying the server before running the command changes nothing.
  It keeps the old data and skips migrated members, so it is safe to run twice. Side effect worth a release note:
  members who chose days now get reminders for every run of those series, not just ones they usually attend.
- **Older apps keep working:** notification settings read and write the mode, and saving run days follows the auto
  series on those days (hide is left alone, like the migration).

**D118 — Settings look like settings, views look temporary (2026-10-19).**
- **My runs | All runs** is a 48dp pill with the selected side orange and checked; switching is instant, writes
  nothing and is not stored. All runs carries a dashed "Just looking" banner; dashes mean temporary.
- **Runs I follow** (`/follows`, above the shell like a member profile) is the only place modes are edited: a
  Follow | Auto | Hide control per series with a status line that makes Auto readable, Follow all per day and Follow
  everything. Every tap saves; the two bulk buttons offer Undo through the restore form of `PUT /follows`, and any
  later change dismisses it. The cache is updated optimistically and put back on failure, with a snackbar.
- **The three-way control is 44dp**, not the 42dp the mockup drew, because the plan also requires every control to
  be at least 44dp. Its outline (and the view switch's) is painted as a foreground decoration so each segment's tap
  area is the full height. Each segment is a selectable button in a mutually exclusive group for screen readers.
- **Cards** carry one status chip (Going, Maybe, Can't come, Following, Not following, Hidden) and a trailing
  **Manage** or **Follow**. "Can't come" stays (the old Runs tab showed it). The response chip moved out of the
  summary row; "You're leading" stays there. Hidden cards in All runs use the dimmed fill and border.
- **Feed colours** that the `ColorScheme` has no slot for live in a `RunFeedColors` theme extension, with the plan's
  dark values and matching light ones.
- The days-I-run panel and its Show N more / Just my days peek are gone; `MyDaysPanel` remains for Lead a run, which
  now falls back to every day instead of the run days.

**D119 — Review tweaks, round 1 (2026-10-21).**
- **"Can't come" leaves My runs.** A run the member has answered "can't come" to (series or one-off) drops out of My
  runs and stays in All runs, always badged "Can't come" (never "Following"). This is client-side only in `feedRun`:
  `resolveFollow` is shared with the server's reminders and its case table is unchanged.
- **Runs-tab banners are half height** (75dp, `runCardImageHeight`) so more runs fit on screen. The run page and
  series preview keep the full 150dp.
- **Leader first on group cards (D69 follow-up).** `sortedLeaders` orders leader, co-leader, backmarker. The card's
  "Led by" line shows the leader and co-leaders only; backmarkers show as "(backmarker)" against their name in the
  "Who's in this group" list (`AttendeeList.roles`), where leaders also sort to the top.
- **Join / Leave and Group chat share a row** on group cards.
- **D108 reworked:** no "You're already leading…" note on the other groups. Joining one instead opens a dialog that
  says so and offers **Step down** from the group they lead (`showLeadingElsewhere`).
- **Error snackbars with an action time out** (`errorSnackBar`, 6s). Flutter keeps a snackbar with an action on
  screen until dismissed, so the "already leading" one stayed over the group editor's Save button. The editor also
  clears snackbars when it opens.

**D120 — Nudge for a usual pace (2026-10-21).** Members with no usual pace see a "Set your usual pace" card at the top
of the Runs tab (`PacePromptCard`): **Set pace** opens Profile, **Not now** hides it for 7 days (`SmallKvStore`
`pacePromptSnoozedUntil:<club>`), then it returns. It waits for a cached preferences row (the Runs tab now refreshes
them) so it never shows for someone whose pace is saved but not yet fetched. Paces drive group matching and leader planning.

**D121 — Inbox smart views (2026-10-21).** The Inbox has tabs, like Gmail's: **All**, **Chats** (group chats and their
notifications), **Updates** (`club_updates`) and **Runs** (reminders, group matches, group changes, leaders needed).
They filter the notifications the server already sends by category (`InboxFolder`); nothing is stored and the choice
isn't remembered. A tab shows a dot when anything in it is unread, and **Mark all read** only marks the open tab.

**D122 — Coverage as a pace ladder (2026-10-21).** The committee's coverage card is a list in pace order, fastest first:
a row per group (pace, label, leaders, going count; red edge and "Needs a leader" when unled) with each uncovered
stretch as a dashed row between them, and the groups with no pace under "No set pace". A header chip says "Covered"
or "N to fill" (`coverageToFill`: problem gaps plus unled groups). It replaces the bar chart and the fastest/slowest
lines; `buildCoverage` is unchanged. Messaging leaders from a gap needs server work and is in the ROADMAP.

**D123 — Read receipts on club updates (2026-10-21).** Every phone reports, with no setting to turn it off, when an
update reached it (delivered, one tick) and when the member opened it and read to the end (read, two ticks). Only the
committee can see who; members never see each other's state, and it is in the privacy policy and data-safety notes.
- *Delivered* is the earlier of the app's report and the push being accepted by Firebase (`notifications.pushed_at`,
  found through the `post:<id>` dedupe key). It is a weaker signal than a WhatsApp tick: the OS shows the push without
  our code running, so the app can only report once it next opens.
- *Read* needs the update open for 2s (`PostDetailScreen.readDwell`) and scrolled to the end (a short one counts after
  the 2s). A member's own updates aren't tracked.
- The phone remembers per update what the server has already been told (`SmallKvStore`, `postReceipt:`/`postReadAt:`),
  so an offline phone sends the rest after the next refresh. No new local table.
- The committee card (`PostReceiptsCard`) is fetched live on the update's page, not cached.

**D124 — Coverage: window ends are information (2026-10-21).** "No group faster than X" / "No group slower than Y"
(the stretch beyond the fastest and slowest led group, inside the arbitrary 7:00-12:00/mi window) are always grey
notes. They no longer count towards "N to fill" and no longer say "down to 12:00". With one 8:45/mi group the card
says "Covered". Real gaps (between two led groups) and unled groups still count, and anyone actually waiting at an
uncovered pace is listed under "People coming with no matching group". A leader's **Step down** now sits beside
**Group chat** on the group card, like Leave group does for a member.

**D125 — Leaders thread and "Can anyone lead?" (2026-10-21).** One chat per run between the committee and the people
who lead, or have been asked to lead, it, so a reply never depends on which committee member asked.
- **Same screens, no new local tables.** The app addresses it as `leaders:<sessionId>` where a group id goes, so the
  message and thread caches, `ChatScreen` and the repository serve both (the repository only switches its base path,
  `/sessions/<id>/leaders-chat`). Route `/runs/:id/leaders-chat`; every push for it opens that.
- **An ask** (committee only, "Ask leaders" on a coverage gap or an unled group) is a message of kind `ask` with a pace
  range in seconds per km. It goes by `leaders_needed` push to the members who may lead at that pace (the
  leaders-needed audience, so the same days, history and pace-fit rules) and adds them to the thread. Members see
  "Can anyone lead 8:25-10:05/mi?" in their own units and **I can lead** opens the group editor with the lead intent.
- **Repeat:** a day on, once, to the people asked who haven't posted and aren't leading, while the run is 2+ hours
  away, nobody leads a group at that pace and it is between 08:00 and 21:00 local.
- **Local storage shortcut:** the local message table has no columns for an ask, so it is stored in `body` behind a
  U+241E mark (`AskBody`) rather than adding columns. This avoids a schema bump and its upgrade fixture; do it
  properly at the next bump.
- **Inbox:** a **Leaders** tab holds the thread and its notifications (by `/leaders-chat` route, so an ask's
  `leaders_needed` category doesn't put it under Runs).
- Only the committee moderates it (deletes others' messages); the author can delete their own.

**D126 — Comments on club updates (2026-10-21).** A Q&A thread under each update, where members ask and the committee replies.
- **Same screens, no new local tables** (as D125): the thread id is `post:<postId>`, so the message and thread caches and
  `ChatScreen` serve it, with its own title, hints and closed wording. Route `/updates/:id/comments`.
- **Everyone it is for sees everything**; it is a Q&A, not private. Committee and admin replies are badged "Committee"
  whether or not they wrote the update.
- **Who hears:** the committee, everyone who has commented and everyone who has opened the thread (not merely the
  update), minus the author and anyone who muted it. `club_updates` category, one inbox row per member per update,
  one push per 5 minutes.
- **Closing:** the committee's switch (`PATCH /posts/{id} { commentsClosed }`, menu item "Comments closed") stops
  members posting; the committee can still reply and see a notice. The server reports the real flag to everyone and
  the app decides who may post, so the committee's menu always shows the true state without a new local column.
- A **Comments** card on the update shows the count from the cache (refreshed quietly on open) and hides itself on a
  closed update with no comments, unless you are committee.
- Privacy: comments are written by members and shown to everyone the update is for (privacy policy and data-safety
  notes updated).

**D127 — The committee picks who to ask for a leader (2026-11-07).** "Ask leaders" no longer goes to a computed
audience the committee can't see. The ask sheet lists the people who could lead and the committee ticks who to ask.
- **The pool** (`GET /sessions/<id>/leaders-chat/pool`, committee only) is exactly who `LeaderAudience` says might
  lead the run, each with a reason: `chose_day` (their lead days include it), `led_series` (led this series in the last
  26 weeks), `led_day` (led another series, or a run with no series, on the same weekday in that window) and
  `new_leader` (holds the `leader` role, never led). Each has how often they led (confirmed rows only; a withdrawn
  sign-up still makes someone a candidate but isn't a led run), when they last led and the group they last led, at
  its exact pace. Nobody outside it is offered, so Monday leaders are never asked about a Tuesday unless they chose
  Tuesday.
- **`led_day` is new.** The winter Thursday run and the summer Mug Run are different series on one weekday, so Mug Run
  leaders had no history on the winter run at the start of a season. It slightly widens the audience of today's
  "leaders needed" alerts too, on purpose (D106: the alerts and the pool must never disagree).
- **Ordering:** people who can be asked first, then those whose usual pace fits the stretch being filled (within
  30 s/mi of it), then regulars (most led runs), then the most recent. Nothing is pre-ticked, so the committee can't
  mass-nudge by accident.
- **Targeted ask:** `POST /ask` takes `memberIds` (max 30). It goes to exactly those people minus anyone leading, not
  going, asked in the last day or no longer active (returned as `skipped`); the message keeps who it really went to
  (`askedMemberIds`, `askedNames`, shown as `@Anna @Ben` chips). Without `memberIds` the older audience path still
  runs, for app versions already installed; the app never sends that form. The pace on an ask is now a **stretch of
  the axis** (150 and 900 s/km mean open ended), or `kind: jog_walk`, not a pace the leader must run.
- **The leader's own pace wins** on the lead form. "I can lead" carries the stretch (`fast`, `slow`, `kind`) only as a
  hint ("The committee is looking for a group between 9:30 and 10:15/mi"); pace, distance and name come from their
  last group. The device keeps that per series (`LastGroupStore`); with none (a new phone, or a group they joined as
  co-leader) the app asks `GET /members/me/last-led` and caches the answer.
- **Local storage:** an ask's kind and names ride in `body` behind the same U+241E mark as D125 (`ask2` form, the older
  `ask` form still decodes), so there is still no schema bump.
- Account deletion drops a deleted member's id from other people's asks.

**D128 — The target spread of paces: gaps and open ends, not slots (2026-11-07).** The committee aims for groups from
about 8:00 to 12:00/mi plus jog/walk, with some flexibility and no big hole between neighbours.
- **Real paces, no grid.** Each led group stays at its own pace (9:15, 10:30, 7:45-8:00); a single pace is that pace and
  a range is its two ends, with no tolerance padding. A single pace and a range are labelled ("Single pace",
  "Range", a dot or a bar) but every rule treats them the same.
- **Gap (red):** two neighbouring led groups 45 s/mi or more apart, nearest edge to nearest edge. A new group would
  fit 15 s inside each edge, so 9:15 and 10:30 leaves "9:30 to 10:15" and 8:00 and 8:45 leaves "8:15 to 8:30". A range
  inside a wider group hides nothing.
- **Open end (amber):** nothing led starting by 8:30 (8:00 + 30 s), or reaching 11:30 (12:00 - 30 s). 7:45-8:00 meets
  the fast end. **Jog/walk (amber):** no led jog/walk group without a pace. With no led group at all the whole target is
  one red item.
- Only `paced` runs get the spread. A `single` or `open` run just lists its groups.
- **Replaces D122 and D124 on the coverage card:** the ladder's 7:00-12:00/mi window, its 20 s/km minimum and its grey
  "No group faster/slower than" notes give way to the rules above, so the card and the Leader cover screen agree.
  `buildCoverage` stays for the led/unled split and for the people-coming section.
- One rule in two places: `buildSpreadTarget` (app) and `PaceSpread` (API), both tested against
  `api/tests/fixtures/spread_target_cases.json`, whose expected values are worked by hand. It does not use
  `buildCoverage`'s tolerance or 20 s/km minimum; the old report stays for the people-coming section.
- **Seen in two places:** the run page's coverage card and Profile > **Leader cover** (the next four weeks, from the
  cached sessions, so it works offline) draw the same vertical list: pace on the left, a dot or bar on a rail, a red
  gap row or amber row with an **Ask** button between groups. Runs that need attention open first.
- **Early nudge:** `app:send-reminders` also looks at runs 3 to 7 days out (the last 72 hours stay with the existing
  alert). For each red gap it asks up to 2 previous leaders whose usual pace fits it, once a day per run, never
  someone the committee already asked, one nudge per person per rolling week, between 09:00 and 19:00 local. Open ends
  and jog/walk are only asked about once no red gap is left. It climbs down the list across days rather than asking
  everyone at once. The push opens the lead form with the stretch.

**D129 — A group can link to its route (2026-11-10).** `session_groups.route_url` (varchar 500, nullable) holds the full
`http(s)` URL as entered, usually plotaroute.com but any site a leader prefers. Leaders and the committee set it in the
group editor; **every** member sees a "View route" button on the group card, going or not, so they can look in advance.
The app opens it with `LaunchMode.externalApplication` (via `openLink`), so it lands in the device's default browser
and never an in-app web view: the member needs a full browser to download the GPX for their watch. No scheme other
than http/https is stored or opened. Host SQL `api/database/manual/2026_11_group_route_url.sql`.

**D130 — Routes set for a run, which groups can pick (2026-11-10).** A run (e.g. a Sunday long run) can have routes of its
own: `session_routes` (label, `http(s)` url, optional distance), set per session by the committee, admins or the run's
coordinator. A group has `route_id` **or** its own `route_url` (D129), never both, and the API resolves the effective
`routeUrl` plus `routeId`/`routeLabel` on the group so the "View route" button works the same either way. Everyone sees the
run's routes and each group's link, going or not. In the editor a run with routes shows a Route picker (the routes, "Other
link…", "No route"); picking one with a distance fills the distance if it is empty. Deleting a route leaves its groups with
none (no notification). Kept simple for now: routes are per session, not copied from the series or last week. The app
caches them as `sessions.routes_json` (Drift v13). Host SQL `api/database/manual/2026_11_session_routes.sql`.

**D131 — Sign in with Apple through Auth0 Universal Login (2026-11-06).** Apple guideline 4.8 expects it because the app
offers Google and Facebook. The login already uses Universal Login with no `connection` parameter, so enabling the Apple
connection on the Native app adds the button with no app change.
- Apple side: a Services ID (return URL `https://blackpearjoggers.us.auth0.com/login/callback`) and a Sign in with Apple
  key, separate from the APNs key. Steps are in setup.md.
- An Apple login is a new Auth0 login, so the person links their membership as usual (`member_logins` is many-to-one).
- Apple sends name and email only on first authorisation, and may send a private-relay address. Nothing in the app
  or API relies on the email being real.

**D132 — Per-run picture and race website (2026-11-17).** A session can have its own `image_url` that overrides the series
image (ad-hoc runs have no series), plus an optional `website_url` shown as a "Race website / Enter" button that opens the
external browser. The server's `imageUrl` stays the *effective* image (own, else series) so old apps keep working;
`sessionImageUrl` is the run's own image (what the editor reads and clears) and `websiteUrl` the race link. Both are
http(s) only, max 500 chars, validated like the group `routeUrl` (D129). Writes are online-only like other session edits.
Drift v14 adds `sessions.own_image_url` and `website_url`. Migration `2026_11_17_090000_add_image_and_website_to_sessions_table`.

**D133 — Event details on parkrun/event cards (2026-11-17).** The card shows a collapsed "Details" row built from the cached
`event_locations` row (looked up by `group.locationId`; refreshed once if missing): region/country, "parkrun page" link
(stored `url`, else `https://www.parkrun.org.uk/{slug}/` for GB parkruns, as `app:import-event-locations` does), "Open in Maps"
(Google Maps directions link from lat/lng) and a small hand-drawn Great Britain outline with a dot (CustomPaint; no map SDK,
tiles or API key; GB coordinates only). No API or schema change. The outline is rough: check on a device.

**D134 — Gap rule on the coverage card and Leader cover (2026-11-17), supersedes D128's numbers.** A gap is more than 30 s/mi
(~19 s/km; exactly 30 is not a gap) between one group's slow edge and the next group's fast edge, or between a target end
(8:00 / 12:00 per mile) and the nearest group. Open ends are measured from the nearest group's edge and only show when that
edge is more than 30 s/mi inside the target end: "Need a X/mi or faster group" (X = fast edge − 30 s) and "Need an X/mi or
slower group" (X = slow edge + 30 s). Between groups: 30–60 s reads "Need a X/mi group" (mid-point), over 60 s reads
"Need groups between A/mi and B/mi". Rounded to 15 s in the viewer's unit; "an" before 8, 11, 18. Ask targets carry the
same stretch. **Aligned (2026-11-17):** the API's `PaceSpread` (and so the `app:send-reminders` early nudge) now follows the same rule, and
the shared fixture `api/tests/fixtures/spread_target_cases.json` was rewritten (gaps/ends as whole seconds in the viewer's unit); both
test suites read it again. Early-nudge text now reads e.g. "between 8:30 and 10:00/mi" and "a group slower than 11:00/mi".
The Ask buttons are compact (min height 36, compact density). Inbox tabs are scrollable with 12 px label padding, one line each.

**D135 — Data freshness (2026-11-17).** `RefreshCoordinator` (`core/notifications`) is the one place deciding when run data is
pulled. A foreground push or notification tap force-refreshes the sessions feed (`since` cursor, which carries embedded groups)
and the plan of the push's `sessionId`; a tap waits up to 3 s before navigating, then the page fills from the Drift stream.
Resume and a 75 s poll (foreground, Runs tab only) are throttled to 60 s per club/run. Nothing runs in the background.
Root cause of "had to pull to refresh": pushes/taps/resume never refreshed sessions, and plain FCM data lacked `sessionId`/
`groupId` (now always added by `FcmClient`).

**D136 — Event location line and map fidelity (2026-11-17), refines D133.** The Details row shows the API's `region`
(e.g. "Worcester, West Midlands"), and appends the country only outside the UK; a UK event with no region shows just
"Details". `region` was never filled by the parkrun import, so `app:import-event-locations` no longer writes it (a re-import
won't wipe it) and the new `app:backfill-event-regions {clubId} [--dry-run]` sets it from lat/lng using the free postcodes.io
bulk reverse-geocode (county or district, then region; UK only, no key). The Great Britain outline is now a ~170-point
coastline at 110x150. "Race (one event)" is now just "Race" everywhere.

**D137 — Seen-by order and website-only members (2026-11-17).** "See who" lists Read, then Delivered, then Not yet. The API
now marks `hasApp` on each receipt member and on `GET /members` items (new `Services/AppUsage`: a member has the app when one
of their `member_logins` has a row in `devices`; a delivered/read receipt also counts). Members with no app are shown apart
("Not on the app", own count, not counted in "not yet") and get a "Not on the app" chip on Members and roles. Old servers
omit the field, which reads as true. No schema change.

**D138 — Report and block (2026-11-20), supersedes the "no reporting flow yet" part of D44.** Apple rejected the first review
asking for the content reporting and blocking mechanisms (guideline 1.2: the app has chat, update comments, photos and bios).
- **Report:** long-press someone else's message (group chat, leaders thread or update comments) or open the menu on their profile
  page -> pick a reason (spam, abusive, inappropriate, other) and optional details. `POST /reports` stores a `content_reports`
  row with a copy of the text (the author may delete it) and puts a "Content reported" inbox row (category `club_updates`,
  forced push) in front of every other committee member and admin, linking to the thread. Ten reports an hour per member.
  There is no in-app list of reports yet: the committee acts from the thread (delete message, Remove photo and bio).
- **Block:** personal, one-way, silent. `POST/DELETE /blocks`, `GET /blocks`. The phone hides blocked members' messages and
  profile card; the list is kept in `sync_cursors` under `blockedMembers:<clubId>` (id -> name JSON, so no schema change) and is
  re-pulled when a chat opens or Blocked members opens. Managed in Profile > About & privacy > Blocked members.
- **Not done:** pushes and inbox rows for a blocked person's messages still arrive (the server does not filter by block);
  names in "who's coming" lists are not hidden. Committee can still delete messages and remove members' content.
- Both new tables are in `AccountDeletion`. Host SQL `api/database/manual/2026_11_reports_blocks.sql`.

**D139 — Admin-only features are marked, not headed "Committee" (2026-11-20).** The server lets committee members and admins do the
same things, and some admins are not on the committee, so the app says "Admin only" for either role. `core/ui/admin_only.dart`
holds the marker: `AdminBadge` (shield icon, tooltip "Admin only"), `AdminTrailing` (badge + chevron for list tiles),
`AdminLabel` (button/menu label + badge), `AdminAppBarAction` (whole admin screens) and `AdminPanel` (bordered, lightly shaded
panel with an "Admin only" tag, used for the run page's edit/cancel/delete block, which replaces its old "Committee" heading).
Applied to the Profile links (Members and roles, Leader cover, Event locations), the Runs "Manage" and Updates "New update"
buttons, the "Leaders thread" button, the update "Seen by" card, the run coordinator field and "Remove photo and bio". Messages
that said "Only the committee can…" now say "Only committee members and admins can…". The role names in the roles editor and the
audience labels on new updates stay as they are: they name roles, not features.

**D140 — Runs with no groups, optional routes, and visible attendees (2026-11-26).** Feedback from a tester round.
- **`everyone` group mode, shown as "No set groups or leaders"** (track night, Mug Run): no pace groups and no leaders. Whoever says "I'm coming" (or maybe) joins the run's one
  shared group, which the server creates on first use (`AttendanceService::everyoneGroup`, kind `other`, label "Run chat") and which holds
  the group chat. The run page shows "Who's coming" and a Group chat button instead of the Groups section. It sends no leaders-needed
  alerts and is left off the leader roster (`ClubSession::isEveryoneMode()`).
- **`uses_routes`** on `session_series` and `sessions` (default true, copied by the generator, editable on a series and on a run). Off hides the
  Routes box. `routes` mode always shows it. The series and run forms have a "Has set routes" switch.
- **Attendees are visible to every member.** `GET …/plan` now returns `attendees` for every group (and `unassigned.members`) to any member, as
  first name and last initial ("Sam B.") with each person's pace for the run. Leaders of the group, the coordinator and committee/admin still
  get full names. Event groups (D77) are unchanged: only members of the same event see each other. Reason: seeing who is going and at what
  pace encourages others to come.
- **Group cards carry their own list.** The "N going" text on a group card is now an expandable list (photo, name, pace), open by default,
  replacing the per-group boxes under "Who's coming". "Who's coming" keeps the people with no group yet (names and paces shown), and the
  committee's coverage card. It also holds the shared list of an `everyone` run.
- **Who is in a chat:** `GET …/groups/{groupId}/members` returns the thread's participants (leaders, coordinator, going/maybe members) as
  short names with a role. The chat screen has a "Who's in this chat" button.
- **Ask leaders sheet:** Send is a full-width button above Cancel, so it can't be mistaken for missing.

**D141 — Group card tidy-up (2026-11-26), adjusts D140.** Feedback on the first D140 build.
- **No pace chart.** The spread strip and its "usually 8:51-10:44/mi" line are gone from group cards, "Waiting for a group" and the shared
  list of a no-groups run; the paces next to each name are enough. (`PaceStrip` is removed; the coverage card's `CoverageStrip` stays.)
- **Going count on the leader's row.** The group card shows the leaders on the left and "3 going, 1 maybe" with a chevron on the right. It
  expands the list of people (photo, name, pace), open by default. The leaders are left out of the list because they already show on the card
  (backmarkers stay in it, tagged). With nobody else going it is plain text with no chevron.
- **Buttons side by side on every card.** Event cards (parkrun events and the race card) now put "I'm going" / "Leave" / "Can't go" and
  "Chat" on one row, like the pace group cards.

**D142 — Chats close 48 hours after the run, not 12 (2026-11-28), supersedes the timing in D40.** Requested by the
club (reason not recorded). The rule lives only in the API: `ThreadAccess::CLOSES_AFTER_HOURS` (48), which the leaders thread (`LeaderThreadAccess`) reuses so the two cannot
drift apart. The app just follows the `closed` flag; its "Posting stops 48 hours after the run" notice is the one
hardcoded copy. To make it configurable later, replace the constant with a club setting and send the hours alongside
`closed` so the notice is no longer hardcoded.

**D143 — "Did you make it?" is a check-in, separate from the RSVP (2026-11-28).** Signing up (`session_attendees`) is an
intention; attendance is only what the member confirms afterwards, one tap: "Yes, I made it!" / "No, I didn't". It is a new
table, `session_check_ins` (one row per member and run, unique), rather than a column on `session_attendees`, because people may
come without signing up (no RSVP row), the RSVP rules (409 `session_past`) are the opposite of the check-in rules, and a check-in
must not change the run's going/maybe counts or bump its `updated_at` for everyone. It still hangs off the existing runs: it
stores the session, its club-local date, the member's group (their RSVP group, or the group they lead) and `led` (a confirmed
leader of a live group when they answered). Open from the run's start until 7 days later
(`AppCheckInController::WINDOW_DAYS`, `checkInWindow` in the app); answers can be changed in that window; cancelled runs never.
The Runs tab asks (`CheckInPrompts`, at most two) about runs you said you were going/maybe to, or led, once they have ended (an
hour after the start when there is no stated end); every run page shows the card in the window, signed up or not. No registers,
QR codes or leader input. `source` is always `member` for now. Offline: stored locally as pending and re-sent (like D23).

**D144 — Achievements are data, awarded only by the server (2026-11-28).** `achievements` (per club: code, name, description,
category, badge glyph, level ribbon, `rule` + `params`, `claimable`, `repeats`, `requires`, `active`) is the catalogue;
`member_achievements` is what members hold. The starter set lives in `Services/Achievements/AchievementCatalogue` and is upserted
by code by the migration and `php artisan app:seed-achievements {clubId}`; the app and the engine never name a code. Clients never
write awards: `AchievementEngine::handle($club, $member, $trigger)` re-checks the rules that listen to that trigger
(`attendance_confirmed`, `achievement_submitted`; `group_leadership_confirmed` and `volunteer_activity_recorded` are declared for
later) and inserts what is met. Idempotent by `unique(member_id, achievement_id, award_key)` with `award_key` = `once`, the year,
`e:<sha1 of the normalised event name>` or a random key for repeatable claims. Synchronous: one or two indexed counts per rule,
no queue. Rules today: `claim`, `attended_sessions`, `attended_sessions_year` (yearly), `led_sessions`, `claims_count` (distinct
claims of another code, e.g. 5 different parkruns). **Awards are never taken back automatically** (changing a yes to a no keeps abadge already celebrated); revisit if it is abused. Inactive achievements stay visible to those who earned them. Named
"achievements"/"badges" because "awards" already means the club standards (`awards`, `award_claims`).

**D145 — Members claim their own milestones, no approval (2026-11-28).** `POST /achievements/mine` with a client UUID, one or more
claimable achievement ids and optional event name, date, finish time, results link and notes. Only the type is required, plus the
event name where a badge needs it (`requires`, e.g. a new parkrun location, so repeats can be told apart). Retrospective dates are
fine (not in the future). "This also counts as" lets one entry earn several (first marathon + first overseas race), and the engine
then checks counting rules (the fifth new parkrun also earns "5 parkrun locations"). Already-held one-off badges come back in
`already` (not an error). Members may withdraw their own claims (soft delete, tombstone via `?since=`), never app-awarded ones.
Notes are private to the member; the other details show on their profile. Offline claims are queued (`pending_claims`) and sent
with the same id. **No photo evidence** (decided 2026-11-28: not needed; a results link and notes are enough).

**D146 — Thanking leaders (2026-11-28).** After a yes, a sheet offers to thank the leaders of your group (else every leader of the
run, then the coordinator), all ticked, with an optional note. "Not now" is one tap; the run page keeps a "Thank Lee" button.
`leader_thanks` is one row per run, member and leader (saying it again updates the note, no second notification). The leader
gets an inbox row and push in a new category `thanks` ("Thank-yous", on by default, can be turned off) linking to My
achievements, which lists the notes. Only the leader sees notes; other members see a count ("thanked 4 times for leading") on the
profile. Thanking needs a yes check-in on the server (409 `not_checked_in`) and a connection (a thank-you that arrives days later
is odd), so it is not queued.

**D147 — Badge art: one frame per category plus a glyph, SVG via flutter_svg (2026-11-28).** A badge is composed at runtime:
`assets/badges/frame_<category>.svg` (participation = round medal with a dashed "footsteps" ring, distance = hexagon,
exploration = shield, contribution = rosette; all black with a white ring and a BPJ orange edge), `glyph_<badge>.svg` (14 line
glyphs in white and orange) and an orange level ribbon drawn in Flutter. Not-yet-earned badges are greyscale, faded and show a
padlock. A definition naming a glyph the app doesn't ship falls back to its category's glyph, so the server can add achievements
before an app update. `flutter_svg` is the one new package: Flutter has no SVG renderer, and the brief asked for SVG art. Badges
use the club orange (`badgeOrange` = `BpjColors.orange`, #FF8030 since D149).

**D148 — Celebrate each award once (2026-11-28).** `member_achievements.celebrated_at` is the "shown" flag. `CelebrationHost`
(around the app shell) watches awards with no `celebrated_at` and shows one pop-up at a time (three or more together: one summary
with a grid), with confetti drawn by a small painter (no package, skipped when the OS asks for reduced motion) and the badge
popping in. It marks the award celebrated **locally before showing it**, then posts `…/mine/celebrated` (retried when offline), so
it never repeats on this phone and other devices skip it after their next sync. It waits while the thanks sheet is open
(`celebrationPauseProvider`) and until the catalogue has the badge.

**D149 — The club orange is Pantone 1575 C, `#FF8030` (2026-11-28), supersedes the colour in D51 and D147.** The old `#f89829`
(and the badge brief's `#f95108`, and the icon stripe's `#ff7e32`) were all approximations. Paul gave Pantone 1575 C as `#FF8030`,
and every use in the repo now has it: the app theme (`BpjColors.orange`, `ClubConfig` primary/seed), badges (`badgeOrange` is now
the theme colour) and their SVGs, the notification accent (Dart and `colors.xml`), the app icon stripe (`scripts/build-icons.mjs`,
icon PNGs and launcher icons regenerated), the Next.js Tailwind `primary` DEFAULT/500 and favicon theme colours, and the legacy
Angular SCSS. The derived shades (`orangeText`, `orangeTint`, `orangeDeep`, Tailwind's other `primary` steps) were left as they
are: they are contrast variants, and the theme tests still pass. Orange text on white needs `orangeText` (the orange is 2.5:1).

Also decided the same day: whether answering "no" after "yes" should take back attendance badges (D144) is **deferred**, and
photo evidence on claims (D145) is **not needed**.

**D150 — Orange shades recalculated from #FF8030 (2026-11-28), follows D149.** The old shades were the base colour with the same
hue and saturation and the lightness moved +8% per tint and −10% per shade (worked back from the old Tailwind scale). The new ones
use the same rule on Pantone 1575 C (hue 23°, saturation 100%, lightness 59%). Tailwind `primary` in all 10 Next.js apps:
50 `#FFF1E8`, 100 `#FFE4D3`, 200 `#FFCBAB`, 300 `#FFB282`, 400 `#FF9959`, 500 `#FF8030`, 600 `#FB6101`, 700 `#C94E00`,
800 `#963A00`, 900 `#632600`. App: `orangeText` `#C94E00` (700; 4.6:1 on white, so it now passes AA, where the old one was 4.4:1),
`orangeTint` `#FFE4D3` (100), `orangeDeep` `#6C2C05`; run feed dark `followingOutline`/`bannerBorder` `#A2541F` (lightened past the
rule to reach 3:1 against its banner and dark cards), `bannerFill` `#26170A`, `bannerText` `#EDD6C5`; light `bannerFill`
`#FFF3EA` (kept its old lightness: the rule pushed it to near-white). Every contrast pair the theme tests check still passes.

**D151 — Committee and admin can name a group's leader (2026-12-01).** For a leader who is not on the app yet (or not yet linked to the
run), `POST /groups/{id}/leaders` takes an optional `memberId` and `DELETE /groups/{id}/leaders/{memberId}` takes one off; both are
committee/admin only (403 otherwise, the run coordinator included), and any club member can be named, on the app or not. The named member
is marked going in the group, the one-leader-per-run and one-`leader`-per-group rules still apply (409 `already_leading` names them),
and removing never deletes the group (it becomes `needs_leader`). No notification is sent to the named member. In the app it is the
"Leaders" card on Edit group (`GroupLeadersCard`, reusing the member picker). Hand SQL for the same job: `api/database/manual/2026_12_set_group_leader.sql`.

**D152 — A leader can be picked who has never linked (2026-12-01), extends D151.** "Set leader" also searches current members who have no
`club_members` row yet (`GET /members?q=&unregistered=1`, name search of 2+ characters, any athlete with current ones first, 20 at most,
opt-in so installed apps are unaffected). Naming one sends `athleteId`; the server then makes the member row (no roles, no login) as part of
saving the leader, so nothing is left behind when the request is refused. When that person later links, `POST /link` finds the row by athlete
and reuses it, so they are already leading. Lapsed athletes are offered too, marked "Lapsed" (2026-12-01 follow-up): `Athlete::active` only
looks at the first payments row and a registered competitive membership, so filtering on it hid real members.

**D153 — Coverage gap tolerance widened to 45 s (2026-12-05), replaces D134's numbers.** `MAX_GAP_PER_MI` (`PaceSpread` and
`spreadMaxGapPerMi` in `buildSpreadTarget`) goes from 30 to 45: a committee member flagged genuinely well-spread runs (e.g.
10:30/11:15/12:15-12:30/mi) as red for gaps nobody actually needed filling. `RANGE_GAP_PER_MI`/`spreadRangeGapPerMi`, the
point above which a gap is worded as a range rather than one pace, must stay exactly twice `MAX_GAP_PER_MI` (now 90, was 60)
or the suggested stretch for a wide gap inverts (fast end past its slow end); this was already documented in the Dart source's
own comment and is now called out in the PHP docblock too. The faster/slower open-end thresholds move with it (8:00±45=8:45,
12:00∓45=11:15). Both sides' shared fixture (`api/tests/fixtures/spread_target_cases.json`) was regenerated case by case, and
the app's own hardcoded "what the screens read" tests (`spread_target_test.dart`) were recomputed by hand against the new
constants, since they exercise a separate round-to-nearest-15-seconds display path the fixture doesn't cover.

**D154 — Run routes (D130) are committee/admin only, not the coordinator (2026-12-05).** Adding, editing and deleting a
run's routes (`AppSessionRouteController`) now checks `isManager()` instead of `isManagerOrCoordinator()`: a flagged review
of who can write what found no reason a coordinator, who is often just that week's nominated leader, should be able to set
the routes other leaders' groups then pick from. The app drops the matching clause in `_everyoneRoutes`
(`session_detail_screen.dart`), so `RoutesCard`'s "Add a route" and its per-route edit/delete menu now show only for
`canManageRunsProvider`. Everything else about D130 (every member can view and open routes, a group has a route or its own
link never both) is unchanged, and so is every other coordinator permission (adding a leaderless group, chat, attendance) —
this reaches only the dedicated routes feature.

**D155 — Achievements for a profile photo and a 40-character bio (2026-12-05).** Two new `AchievementEngine` rules,
`profile_photo_set` (code `profile_photo`) and `profile_bio_length` (code `profile_bio`, `count` 40, the member's own
choice of a round number rather than anything from the product brief), both category `participation`. `AppMemberProfileController`
raises the matching trigger after a successful `PUT …/member-profile/photo` or a `PUT …/member-profile` that sets a non-null
`bio`; clearing the bio again does not take the award back (no rule ever does, D144). Deliberately **not** threaded into
either write's response as `awarded`, unlike check-ins and claims: `AppMemberProfileTest` asserts the card returned by a
write is byte-identical to a plain `GET`, in several places, and retrofitting that would touch more of that test file than
this small feature is worth. The award is still recorded immediately and reaches the member at the next achievements
refresh (app start, resume, or opening My achievements) via the existing `watchUncelebrated`/`CelebrationHost` mechanism,
same as it would for any other award earned while that screen is closed. Badge glyphs `camera` and `quill` are not yet
shipped SVGs, so both draw the `participation` category's default (`shoe`) until an app release adds them — exactly the
fallback `badgeGlyphs` documents for this reason.

**D156 — A coached session (`single`) reads as an attendee list, not a pace-group search (2026-12-05).** A member reported
the run page still talking about "groups" and pace-group confirmation for a run that is just one coach and everyone
together. Pure app-side wording and layout; no server or contract change. `showsPaceGroupsNote` drops `single` (one group,
not several, so there is no "other" group to wait for); the post-"I'm coming" prompt (`maybePromptPickGroup`) now skips
`single` too, same as routes/events/races, since there is nothing to pick between. The empty-groups card's text is now
mode-aware (`noGroupsYetText`): "Nobody has offered to coach this session yet." for `single`, the old generic wording
elsewhere; "Lead a group" still shows (someone genuinely does need to volunteer to coach it), only the framing changes.
`WhosComingSection` hides `CoverageCard` for `single` (a pace spread makes no sense for one group) and, since a coached
session has no auto-created group the way `everyone` does (`AttendanceService::everyoneGroup`), still shows the
unassigned bucket for people who said "I'm coming" before a coach exists — but as `_Unassigned(coached: true)`, headed
"Who's coming" with the group list titled "Coming" rather than "Coming, no group yet" / "Waiting for a group". The
leader/committee roster (`leader_cover_screen.dart`) is untouched: a coach genuinely not having signed up is exactly what
that screen is for.

**D157 — Add a venue inline from the run/series editor, no trip to Manage locations first (2026-12-05).** A member
reported ad-hoc events whose location is never saved as a reusable venue, since the only way to add one lives behind a
separate committee screen. `VenueDropdown` gets a `+ Add new location` item alongside its venues and `No venue`; picking
it opens a small dialog for a name and an optional address (the full `Venue` form's notes/coordinates fields are left for
Manage locations, since neither is needed to make the location pickable next time), then calls the existing
`RunsRepository.createVenue` — already idempotent on a client id and already committee/admin-gated server-side
(`AppVenueController::store`), the same gate as the run/series editors this dropdown lives in — and selects the result.
No server or contract change. The dropdown became a `ConsumerStatefulWidget` keyed with a `GlobalKey<FormFieldState>` so
the newly created venue can be pushed into the field's display after the fact: `DropdownButtonFormField` only reads its
`initialValue` once, on creation, so a plain rebuild with a new value would not otherwise show up. It also keeps the
created `Venue` in a local `_justAdded` field and folds it into the dropdown's own item list if the cached `venuesProvider`
stream hasn't caught up with the write yet by the next rebuild — otherwise the field could briefly hold a selected value
with no matching item, which `DropdownButton` treats as an assertion failure rather than a no-op.

**D158 — A run's format can change after creation, guarded by its existing groups (2026-12-05).** `groupMode` on
`PATCH …/sessions/{id}` was validated but silently never applied (`AppSessionController::update` had no column for
it at all). `paced`, `single`, `open` and `routes` share the same `session_groups` shape — leaders, optional pace,
optional route — so a run can move freely between them, except into `single` with 2+ active groups (a coached
session allows only one; the app already enforces that for a run created straight into `single`, this is the same
rule reached from the other direction). Moving into or out of `events` or `everyone` is only allowed with **no**
active groups, since their groups mean something structurally different (event-kind, leaderless-shared) and nothing
converts one into the other. `race` can never change to or from, in either direction: its one event-kind group is
created once, with the session (`AppSessionController::store`), and nothing else ever sets one up or tears it down,
so there is no safe "existing groups" story for it at all — simpler to rule out than to build. All of this lives in
one new `groupModeChangeError()`, called from `update()` before any field is touched, returning the same 422 shape
other validation already uses. A series occurrence's `groupMode` now joins `title`/`startTime`/`durationMin`/`venueId`
as a change that detaches it (`SessionGenerator::fieldsFor` regenerates `group_mode` from the series on every
non-detached row, so skipping this would have let the next hourly run silently revert a one-off format change back).
Series-level `groupMode` edits (`AppSeriesController`, cascading to every future occurrence) already had no such
guard before this change and still don't: that is a materially bigger problem (checking across many generated
sessions at once) and out of scope here — the member's report was about one run, not a series.
App-side: `SessionEditScreen` shows `GroupModeDropdown` on an existing run too (previously creation-only), restricted
to `editableGroupModes` (every mode but `race`) unless the run is already a race, when a plain, unpickable "Race"
field with an explanatory `helperText` replaces it — offering `race` as a destination would always 422, and a current
value of `race` outside its own mode list would hit the same no-matching-item assertion D157 guards against in
`VenueDropdown`. The app does not duplicate the server's existing-groups rule client-side (unlike `PaceSpread`,
which genuinely needs a local copy for offline display): the 422's message is specific enough to act on, and a round
trip is the simpler, single-source-of-truth choice for something checked only on an explicit committee save.

**D159 — A `social` groupMode for one-off, non-running get-togethers (2026-12-05).** A member reported that adding a
chip night or the Christmas party as an ad-hoc run was odd: the editor let you pick parkruns as its groups, and
every piece of copy around it ("you're going", pace prompts, "Lead a group") talks about running. Rather than a new
entity, `social` is added as a thin `groupMode` variant that reuses the existing `everyone` mechanism end to end:
server-side `ClubSession::isEveryoneMode()` now returns true for `social` too, so `AttendanceService::everyoneGroup()`
creates the same one shared, leaderless group on first attendance, with no other code path to update (confirmed by
grepping every literal `'everyone'` reference across `api/app/` and `mobile/lib/`). Like `race`, it's ad-hoc only:
`AppSeriesController::checkMode` rejects it on a series with its own message ("Social events are one-off, not a
weekly series"), since a chip night does not repeat weekly. On the app side `run_modes.dart` gets `isSocialMode()`
and folds it into `isEveryoneMode()`, which flows automatically into every place that already branches on
"everyone mode" (`GroupModeDropdown`'s lists, `session_detail_screen.dart`'s routes-card/no-groups-section branch,
`SessionEditScreen`'s format picker). What doesn't follow automatically, and needed its own fix, is anywhere that
assumed "everyone mode" still means running: `RespondCard`'s `showPace` was `usesPaceGroups || isEveryoneMode`,
which would have shown a pace-entry prompt on a chip night RSVP; it now reads the new `showsOwnPace()`, which keeps
`everyone` (still a run, just without formal groups) but drops `social`. The edit/add screen's title also now reads
"Add/Edit social event" instead of "Add/Edit ad-hoc run"/"Edit run" while `_groupMode` is `social`, computed live off
the dropdown so switching format updates it before save. Labels and explainer text are the other half of "copy not
mentioning a run": `groupModeLabel('social')` is "Social event (not a run)", and its explainer spells out that it's
not a run, has one shared list and chat, and an optional coordinator (the existing `coordinatorName` field, already
on every run, needed no change). The "Has set routes" switch is left showing for `social`, same as `everyone`:
unlike `events`/`race` its stored value has a genuine effect (the routes card under "Who's coming"), so hiding it
would remove real functionality a committee member might still want for a venue-based social.

**D160 — A run can opt out of counting towards club-run achievements (2026-12-05).** A member confirmed attendance
at a parkrun (listed in the app for car-sharing/visibility, not a real club event) and was told it would count
towards a club-run badge, which it shouldn't: parkrun tourism isn't "a club run". Rather than hard-coding the
`events` groupMode as never counting (the member might reasonably want some events-mode listings, or a one-off
social that is genuinely club-organised, to count, and might equally want to exclude an ad-hoc pace-group run that
turned out not to be a real club outing), a new `countsForAchievements` boolean (default true) is added to both
series and ad-hoc runs, settable by the committee independently of groupMode — mirroring `usesRoutes` (D140)
field-for-field: same default, same inheritance from series to generated occurrences via
`SessionGenerator::fieldsFor`, same per-occurrence-edit-detaches-it rule (added to the same `$before`/`$after`
diff in `AppSessionController::update` that D158 introduced for `groupMode`, to avoid repeating that exact
silent-revert bug for a second field). The check-in itself ("did you make it?") is unaffected either way — only
`AchievementEngine::attended()`, the query every attendance-based rule is built on, additionally requires
`sessions.counts_for_achievements = true`. An award already earned is not clawed back if the flag is switched off
later, consistent with the rest of the achievements system never taking an award away automatically. The local
Drift cache needed the same new column on both tables (schema v16 → v17) to carry the field through the app's
offline-first `Session`/`SeriesRow` providers, exactly as `usesRoutes` already does, since the committee-facing
toggle in the run/series editors reads and writes through those streams like every other field there.

**D161 — Event-group attendee names are no longer restricted to the same event (2026-12-05).** Since Phase 4/8
(D77), `GET sessions/{id}/plan` gave a non-admin caller full visibility of who was going to a pace group and at
what pace (masked to "Sam B."), but for an `events`/`race` run's groups (which parkrun, the one race group) it
showed names only to members already in that same event, or to committee/admin/coordinator — everyone else got
counts only. The member who owns this club's admin role asked for that restriction removed: an event group should
work exactly like a pace group, visible to every member regardless of which event (or none) they picked
themselves, with the same first-name/last-initial masking. The fix collapses `AppAttendanceController::plan()`'s
three-way branch (`seeAll` / "same event" / "ordinary group") into two (`seeAll` / everyone else gets the masked
`names()` shape), for every group regardless of `kind`, and drops the `isEventMode()` exception that withheld
`unassigned.members` on an event run from non-managers. The now-unused `eventNames()` helper (short names, no
pace, event-only) is deleted. App-side, `EventCard`'s "Also going" row is no longer gated on `mine || showNames`
(a client mirror of the old server restriction, now meaningless) and is rendered with the shared `AttendeeList`
widget instead of a bare `Wrap` of name chips, so it reads as a person-per-row list — avatar and name on the
left, pace (or "no pace set") on the right, exactly like a pace group's list — matching the member's explicit ask
for consistent presentation, not just consistent visibility.

**D162 — A series has a coordinator, and a coached session's coordinator is its coach (2026-12-23).** The Wednesday track
night is a coached (`single`) session, yet the committee got "Leaders needed" alerts for it, the run page said "Nobody has
offered to coach this session yet", and the series editor had no way to set a coordinator (only a single run's editor
did). Three changes. (1) `session_series.coordinator_member_id` (host SQL `api/database/manual/2026_12_series_coordinator.sql`),
accepted by `POST/PATCH …/series`, returned with `coordinatorName`, and copied by `SessionGenerator` onto each run it
creates; when the series coordinator is later changed, runs still on the old one (or none) follow it, while a run
given its own coordinator by hand keeps it, and the hourly regeneration never touches a run's coordinator. Allowed for
every format, committee/admin only, like the run-level field. (2) `ClubSession::hasCoach()` is a `single` run with a
coordinator; `expectsLeaders()` is false for it, so its group is never marked `needs_leader`, `RunReminderService` sends no
leaders-needed alert, and a leader stepping down asks nobody. A coordinator on any other format is only a coordinator.
(3) App: the series form gets the coordinator picker (Drift v18); a coached run with a coach shows just "Coached by
<name>" instead of the empty-groups card, hides "Lead a group" from everyone but the coach, and drops out of the committee's
Leader cover list. A coached run with no coordinator behaves exactly as before.
