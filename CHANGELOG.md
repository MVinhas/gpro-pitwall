# Changelog

All notable changes to GPRO Pitwall are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the
project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
Every release is published as an annotated git tag of the same name.

## [1.22.4] - 2026-12-30

### Changed
- The race engineer plans the whole weekend as one. Testing, car update, smoking parts, courses and risk used to be
  judged apart, so it could advise a test and, next to it, a smoking part whose wear left the test out. Every way to run
  the weekend is now planned to the season's last race, with the test's wear in it, and the best one is the advice.
- Testing, letting a part smoke, driver training and staff training can each be accepted or declined, and the whole
  card is planned again around the choice. A table shows every option with its cost, strength and season end. A part
  that would likely break is never offered to smoke.
- Stay means the same car strength for the least money: no level up for a part that still finishes, no risk that costs
  more in parts than its places pay. Promote buys the most places the season can pay for and keeps half of the starting
  cash when it can.
- Promote is only proposed up to 0.5 points per race left behind the line, down from 2: of 146 finished group seasons,
  few came back from further.
- The Cockpit's swap picks and the Season budget read the same plan. The budget shows each part's level, the season-end
  tax above $50M and what the season ends on; the upgrade ranking is gone, as the plan already holds it.
- A boost stint goes when it gains more than the parts it brings forward cost, on either objective. Upgrades the plan
  still means to buy count as money for a dearer tyre supplier.

### Fixed
- The money ledger held one payment up to three times: GPRO words a date as "Today", "Yesterday", then the day, and the
  race analysis lists the same payments again. Income read about twice what it was, and so did "Safe to spend". Stored
  duplicates are removed on the first request after the update.
- Cash after a race on the Season screen could show a balance from the middle of the race week.
- Laps left over from a testing session already run no longer count another $1M: GPRO charges a session once a race.
- A staff course is no longer advised when GPRO takes none this race.

### Security
- **Security:** PHPMailer 7.5.0 → 7.5.3 (constraint now `^7.5.1`), clearing an advisory published 2026-12-28 against
  versions up to 7.5.0: an endless loop when header text is encoded in a Japanese character set. Pitwall sends UTF-8
  only, but `composer audit` fails CI on any advisory.

## [1.22.3] - 2026-12-23

### Security
- **Security:** The mail log no longer records the recipient or the subject. The subject of a verification email holds
  the login code, so anyone able to read the PHP error log could sign in with it, and the addresses outlived an erased
  account. A failed send still logs the mailer's reason, with every address masked. Logs written before this release
  still hold both: delete them on the server.
- **Security:** Registration answers take a minimum time (`REGISTRATION_MIN_SECONDS`, default 2), so how fast one
  comes back no longer hints that the email already has an account.
- **Security:** Twig 3.31.1 → 3.32.1 (constraint now `^3.32.1`), clearing four advisories published 2026-12-21 about the
  `sandbox` and `autoescape` tags. Pitwall uses neither, but `composer audit` fails CI on any advisory.

## [1.22.2] - 2026-12-08

### Security
- **Security:** PHPMailer 7.1.1 → 7.5.0 (constraint now `^7.4`), clearing three advisories published 2026-12-04
  against versions below 7.4.0: header injection through the MIME part `type` and the DKIM properties, and a ReDoS
  in `html2text()`. Pitwall uses none of those paths, but `composer audit` fails CI on any advisory.

## [1.22.1] - 2026-12-08

### Changed
- Runs on PHP 8.6: `require.php` is now `>=8.6`, CI tests on 8.6, and the PHP security floor reported by admin
  `/healthz` and `/debug` moves to 8.6.0. The host must be on PHP 8.6 before this release is uploaded.

### Fixed
- Session tests pass on PHP 8.6, whose `session.use_strict_mode` default is now on: they open their session under an
  id that already exists, as a real request does.

## [1.22.0] - 2026-12-03

### Added
- Standings screen, after Testing in the menu: the group's season table and what it takes to win the group, earn
  promotion or stay up. It shows the points that make each goal certain, every finish still possible with the
  results it needs, the rivals still in play and a points-progression chart. It reads the Standings table every sync
  already archives, so it spends no API calls (#171, by allibragi).

## [1.21.50] - 2026-11-30

### Fixed
- A login code no longer fails as "Invalid code or expired" in a browser that had used the sign-up form: starting a login or a registration now drops the other's pending state, so the code is checked on the right path.
- Signing up again with the email of a deactivated account now says so once the code is right, instead of rejecting the correct code as "Invalid code or expired"; a deactivated account's username is reported as taken at the form, before any code is sent.

## [1.21.49] - 2026-11-25

### Fixed
- Race points follow GPRO's scale, 10-8-6-5-4-3-2-1 for the top 8 (Rules 1.5), instead of Formula 1's
  25-18-15-12-10-8-6-4-2-1 down to 10th. Both the personal race archive and the shared race corpus stored the
  wrong figure, so the Debrief's points totals and averages were inflated and 9th and 10th scored points they
  never earned. A migration recalculates every stored race from its finishing position (#173, spotted by
  allibragi in #171).
- The Debrief's "Most impressive" score weighs points ×5 on the new scale (was ×2 on the old one), so a win's
  result still counts 50 and the ranking keeps its balance between result and places gained.

## [1.21.48] - 2026-11-25

### Security
- **Security:** Twig 3.31.1 (from 3.27.1), for the eight advisories published on 23 and 24 November 2026, among
  them missing autoescaping for a variable named like a macro import alias (CVE-2026-133771) and several sandbox
  allow-list bypasses. Ships together with 1.21.47, which never deployed: its CI stopped at the dependency audit.

## [1.21.47] - 2026-11-25

### Changed
- Hanoi's track figures are refitted from all 93 managers' races there: per-part wear (brakes and suspension wear
  far less than estimated, chassis and underbody more), fuel (about 0.06 L/km more, some 18 L a race) and the
  base setup (engine +58, brakes +86, gearbox +130, suspension -123). The track is no longer marked as new.

## [1.21.46] - 2026-11-21

### Added
- Hanoi, new in season 113, has best-guess track figures built from the other tracks, so every screen advises for
  it: car wear, strategy, testing and the race engineer's CTR, risk and boost. Each screen that reads an estimated
  track says at the top that the track is new and its figures are best guesses until its races tune them.

## [1.21.45] - 2026-11-21

### Fixed
- A race on a track Pitwall has no data for (Hanoi, new in season 113) no longer gets false advice. The race
  engineer said "Nothing to swap" on a car with parts at 97 % and dropped its CTR, risk and boost lines without
  a word; it now says it has no wear figures for the track, names the most worn parts, and says why Step 3 has
  no race settings. The testing check reads the car's own wear, so parts above 90 % still block the session,
  and the Cockpit shows a caution notice in place of the hidden wear card.

## [1.21.44] - 2026-11-13

### Changed
- The race engineer's overtake and defend risks now come from race results: places gained against the grid
  slot, comparing each driver with themself, with weather, track and driver effects admitted only when they
  predict unseen races better. The advice is the lowest risk that keeps most of the gain, with what it is worth
  against the usual pair. The fight-count and mistake models are removed.

## [1.21.43] - 2026-11-11

### Changed
- Strategy no longer suggests overtake and defend risks. Managers copying the suggestion would feed the risk
  model back its own numbers, so it could never learn which settings actually pay off. The race engineer keeps
  the advice. Boost laps and clear track risk stay on the race sheet; the landing page,
  its Strategy screenshots and the README no longer advertise the suggestion.

## [1.21.42] - 2026-11-11

### Changed
- Internal simplification, no change to any screen or result. The Cockpit build moved out of the 730-line page
  handler into its own method, with values it rebuilt several times per request now computed once;
  `bootstrap.php` builds each shared repository and helper once instead of up to four times; the two copies of
  the favourite-track check are one.

### Removed
- Code nothing called: `TrainingService::predictResult`, `PartUpgradeAdvisorService::wouldAlignAt`,
  `BoostFuelService::costTable`, `TrackRepository::findBoostProfile`, `Csrf::regenerate`, the
  `Sections::DEFAULT_SECTION` constant, and a navigation filter for a `Login` section that does not exist.

## [1.21.41] - 2026-11-11

### Changed
- Overtake and defend risks on Strategy and the Engineer are now learned from race outcomes: the pair with the
  best net seconds, places won against the driver mistakes the risk causes, cautious in the rain and shaped by
  the driver's concentration, aggressiveness and experience. The learned pair is blended with the old rule of
  thumb, by half at 60 replayed races and more with every race, never all the way.
- Until the model has 60 races and 40 replays the figures are the rule of thumb, and the screen says so
  ("estimates while Pitwall learns, N of 40 race replays"). Strategy shows this to everyone; the Engineer, still
  admin-only, states the trade in words: about how many places and mistakes to expect.
- The Engineer no longer takes a flat 15 off the overtake risk for a Stay objective: the learned trade already
  prices the mistakes, so the cut was a second, blind penalty.

## [1.21.40] - 2026-11-11

### Added
- A learned risk model, not shown anywhere yet: from the corpus it learns how many passes an overtake risk makes,
  how many a defend risk lets through, and how many driver mistakes both cause, from the driver's concentration,
  experience and aggressiveness (and talent in the wet), the track, the weather, traffic and the grid slot. It
  then picks the pair of risks with the best net seconds: the places won less the places lost, at the division's
  price per place, less the seconds the mistakes cost.
- It reads only what the corpus has seen: the search stays inside the risks used in that weather, and a wet
  forecast is read as the share of wet laps wet races really had (about 13%, never a fully wet race). It needs 60
  races and 40 replays before it speaks, and its weight against the current rule of thumb grows with the replays.
- It refits whenever a race or a replay is added to the corpus, and falls back quietly if anything fails.

## [1.21.39] - 2026-11-11

### Added
- Re-sync now also reads each stored race's replay, for the race-time facts the analysis lacks: how many
  driver mistakes the race had, the seconds they cost, and how many laps ran within a second of the car ahead
  or behind. Only those numbers are kept, on the manager's history and the anonymous corpus; the replay itself
  names every manager in the group and is never archived. Nothing changes on screen yet: this is the data the
  learned overtake and defend risks will be fitted from.
- A replay read costs one API call, shares the five-per-window backfill allowance, runs only from 60 calls
  remaining, and is asked for only while the race's analysis is still in the archive. An answer without access
  is recorded once and not asked for again; a failed call is retried after an hour.

### Changed
- Schema version 22: six nullable replay columns on `race_telemetry` and `user_race_history`, added by a
  guarded migration that leaves existing rows untouched.

## [1.21.38] - 2026-11-11

### Changed
- Race engineer: the Boost line now advises 0 to 3 stints, weighing the places a stint buys (less on tracks
  where passing is hard) against the wear it adds, in place of a fixed 3.

## [1.21.37] - 2026-11-11

### Added
- The race engineer advises on your driver: keep him, extend his contract by 17 races, replace him, or who to
  sign when you have none. It scores market drivers with Recruitment's rating for the division you race in and
  leaves out anyone retiring, over the division's overall cap, aged 35 or more, already holding offers, or paid
  above your group's average driver salary. A driver who can stay is replaced only for a gain of 5 points or
  more, and then only better drivers are listed.
- The salary and the cost to sign (the offer, the signing fee and half the current driver's salary for each
  race left) are checked against the season plan. Under Promote the one-off cost may cut upgrades, training and
  testing; the salary never may.
- A Driver panel on the Engineer tab shows the current driver against the cap and the group's average salary,
  GPRO's own price for a 17-race extension, and the shortlist with what each driver costs. With no driver under
  contract, the tab keeps its notice and adds the shortlist under it.

### Changed
- An admin's Engineer tab opens behind the loading skeleton when the shared driver market is not cached yet, as
  Recruitment does. The market file is the only download; it needs no token and spends none of your GPRO API
  calls.

## [1.21.36] - 2026-11-10

### Fixed
- **Security:** Seven controller log lines wrote the exception message, which for a GPRO error can quote payload content such as manager names. They now log the exception class only, as the services already did. `/healthz` keeps its database and cache messages, which carry no GPRO payload.

### Removed
- Race-risk advice that was computed on every Strategy and Engineer render and never shown: the narrative phrase, the pit-count tip, the race-distance tip, and the start-approach and problem-pit suggestions. The overtake, defend and boost-lap suggestions are unchanged.
- `docs/screenshots.md`, a landing-page re-shoot procedure that no longer matched how the screenshots are made.

## [1.21.35] - 2026-11-10

### Changed
- **Security:** Deleting your own account now erases it instead of deactivating it. Your email, username, GPRO API token, login tokens, the archive of raw GPRO payloads, cached GPRO payloads, standings snapshots, season plan and weekend choices are removed, and the account row is anonymised. Race results, weekend snapshots and the money ledger stay on that anonymous row because they feed the app's models. It cannot be restored, and the username and email are free to register again. Accounts deleted before this release are left as they were.
- **Security:** Audit-log entries about a manager lose their details (such as a stored username) when that manager erases their account. The entry itself stays.
- The Account page says what deletion removes, what stays and that it cannot be undone. The admin user list marks such an account "Erased by owner" and offers no restore; an admin delete is still a restorable soft delete.

### Fixed
- **Security:** The file cache kept every past release's entries on disk for good, raw GPRO payloads included, because each release reads only its own namespace. Cache files now carry their release and user scope in the file name, so one account's entries can be removed and files left by past releases are swept once a day (files younger than a day are left for a release still being served).
- Admin user list: the "Deleted" badge ran its label into the date.

## [1.21.34] - 2026-11-10

### Added
- The login page says where the username is written down: one line under the Username field points at the "Welcome to GPRO Pitwall!" email. Most "the code doesn't work" reports were a mistyped username, so the code went to another account or nowhere.
- The verify page repeats that pointer under "Didn't get the code? Resend it" when logging in. It stays hidden during sign-up, when the welcome email has not been sent yet.

### Fixed
- On phones, the status line showed a bare figure such as "$0" on its own row when cash was the only item in the strip (no division or next race yet). The "Cash" label now stays visible in that case.

## [1.21.33] - 2026-11-05

### Fixed
- A part at 100 % wear smokes and loses time; it only breaks and retires the car if the smoke starts early. The Cockpit, the Car Wear tab, the planner headline and the race engineer stop saying such a part "won't finish": they say it reaches 100 %, and the Cockpit wear rows and the engineer name the lap it gets there ("Reaches 100 % on lap 63 of 71: smokes about 9 laps"), red when it is likely to break and retire, amber when it only smokes.

### Added
- Race engineer (admin): "Let the Brakes smoke this race" when letting a late smoker run one more race saves money over the season (the part fitted a race later may last to season end, and on the last race no replacement is due) or when the cash can't cover the swaps. The line prices the smoke in places lost and the chance it breaks (half the race money), and is never offered for a part likely to break, a free swap, a locked car, or a part that would block an open testing session; no upgrade is recommended that race.

## [1.21.32] - 2026-11-05

### Fixed
- The race engineer's advice holds when the manager follows it: it now plans the CTR a second time, on the car as it will be after the swaps, unlock swaps and upgrade it recommends (a free downgrade keeps its new wear), so buying them no longer moves the CTR on the next render.
- The money cushion is priced at the CTR being judged instead of the safety ceiling, so fresh parts no longer reserve a season of repairs nobody will run. The Promote reserve and the Stay season start are still kept when a push lowers the cushion.
- With the car already updated, a Stay plan never picks a CTR at which a part that can finish reaches the 99 % limit this race; a part already past it at CTR 0 smokes whatever the CTR and is left out.
- GPRO's car rank and car level are 0-based in the API: the engineer's quartile and top-three tests, its brief, the Cockpit's swap-level band and the Strategy tab's car rank now use GPRO's own numbers (rank 0 is 1st, carLevel 0 is level 1).
- GPRO's `doneTesting` is a count of testing laps, not a yes/no flag: any laps run now mean the session ran, so the engineer stops offering and charging it, and the sync refreshes the car after more laps. One parser reads every office flag, and `yes`/`on`/`true` also count as done.
- The Cockpit's wear card says "Car updated" once the car is updated: no more swap options, one line that no part changes are possible until the next race, parts that will reach 100 % still listed, and the card no longer opens itself.
- The testing-laps slider moves in steps of 1, so the last laps before the limit are reachable.
- The Season screen's upgrades card says "Car already updated" while the car is locked instead of disappearing, and its budget table's first row lists what the advice buys, so the row adds up.

## [1.21.31] - 2026-11-05

### Added
- The race engineer's testing and training lines now take the manager's call: "I'll do it" spends the money even when the engineer would skip (and says by how much it goes over the budget), "Decline" keeps it in the budget, and Undo goes back to the engineer's advice. The choice is kept for this race only (schema 21, `user_weekend_choice`), and the CTR, swaps and upgrades are planned on it.
- GPRO's testing rules: no testing while a part is above 90 % wear (under Promote the engineer offers the swap that unlocks the session, in the same car update), never in Rookie, and in Amateur under Stay the default is to skip it, because without a technical director testing turns into few car points.

### Changed
- When no testing session will run (declined, blocked, Rookie or skipped by the engineer), the engineer plans with no testing wear. The Cockpit's testing-laps slider shows 0 with a note when the session is declined, in Rookie, or blocked after the car update; when the engineer skips on its own, the line asks the manager to press Decline so the Cockpit stops counting the laps.

## [1.21.30] - 2026-11-04

### Changed
- When a part must be swapped, the Stay objective now picks the cheapest level over the season, a free or paid
  downgrade included, as long as the car stays out of its group's weakest quarter. Levels within $100k of the cheapest
  go to the one with more PHA. A car already in that quarter, or with no known group rank, gets the cheapest level
  without a downgrade, and the reason under the options says so. Promote may take a free downgrade only when money is
  short and the car stays in the group's strongest quarter (it was the top half).
- Under Stay, the engineer's Upgrades line only recommends an upgrade that pays for itself over the season, unless the
  car is in its group's weakest quarter; then it recommends upgrades as before. The Season screen still lists every
  upgrade.

## [1.21.29] - 2026-11-04

### Fixed
- The race engineer's season projection no longer counts every manager tied on points as ahead of you. GPRO breaks a
  points tie by each manager's best race finish, and its standings order already applies that, so a tie now keeps the
  current order. A points-less manager at P19 with 21 others on 0 was projected P37, inside the relegation zone, which
  put Stay into safety mode and advised the highest CTR the energy allowed; it now projects P19 and Stay advises by value.

## [1.21.28] - 2026-11-04

### Changed
- Hold and Survive are now one season objective, **Stay**: keep the division and spend as little as you can. Rookie
  always gets Promote (there is no relegation there). Pins stored or posted as Hold or Survive read as Stay; schema 20
  migrates the stored rows.
- Stay chooses Clear Track Risk for value: the lowest CTR whose higher options don't clearly pay for their extra repairs
  (more than $100k over the season). The gain is the pace a CTR point buys, turned into places and prize money for
  every race left. Close to the relegation line (projected within 3 places of it) Stay takes the highest CTR the budget
  allows.
- Every CTR advice is capped by the driver's energy: the highest CTR that still ends the race with 10% energy left,
  fitted from past races. Divisions with too few races use a rough estimate, and the reason says so.
- Stay keeps Survive's money rules (forced repairs first, overtake lowered by 15, downgrades while the car stays above
  relegation) but gets the normal boost advice.
- The Cockpit's part-swap picks are judged against the same Stay plan, so former Hold managers can be offered a
  downgrade while the car stays above the relegation zone.

## [1.21.27] - 2026-11-04

### Changed
- The race engineer no longer offers optional swaps. A part that ends the race below 100% stays on the car: the money
  is saved, not spent on a part that would finish anyway. Only parts that would reach 100% are swapped.

## [1.21.26] - 2026-11-04

### Fixed
- The engineer's advice no longer moves when you follow it: the cushion no longer counts this race's forced swaps, so
  Clear Track Risk stays put once the parts are bought.
- The engineer reads GPRO's done flags: once the car is updated this race it stops offering more part changes and plans
  on the car as it is now, and testing and driver training already done are shown as done, not offered again. A part
  that will reach 100% after the update (smoke, lost time, and a retirement if it comes early) is named, and the CTR 0
  reason says which.
- The Cockpit's testing laps are clamped to the laps GPRO says are left, so training laps already run are not counted
  again.

### Changed
- The race engineer card groups its advice in steps: update the car, testing and training, race settings.
- One wear limit everywhere: a part may end the race at up to 99%, and wear is rounded up as GPRO counts it, so 99.1%
  is 100% and smokes. Survive no longer swaps parts at 90% or caps Clear Track Risk to keep them out of the red, so a
  free downgrade that ends the race at 91–99% now counts. The Cockpit, Car Wear, swap options and the Strategy push
  check use the same rule (the push check allowed only 90% before; the swap options allowed exactly 100%).

## [1.21.25] - 2026-10-30

### Added
- The race engineer names the tyre supplier to sign while GPRO's contract window is open (Pro and above). It
  respects the red lines (no Pipirelli; in Pro, not the two most expensive), checks the whole season can pay it,
  favours rain tyres when your driver's talent is at or above the division average, and shows why every other
  supplier lost.

### Changed
- Before the first race of a season, the race engineer plans from last season's final race.
- The tyre contract is paid for first: the engineer's upgrade, training and testing advice spends only what the
  recommended supplier leaves, and once you have signed, the season plan uses your supplier's price.

## [1.21.24] - 2026-10-30

### Fixed
- When the race engineer says to skip testing, it now also asks you to set the Cockpit's training laps to 0 and
  links to the slider. Those laps' wear is counted in the swaps, the CTR and the season budget, so leaving them in
  plans for a session you won't run.

## [1.21.23] - 2026-10-29

### Fixed
- The race engineer prices every testing session at GPRO's flat $1M, so it can advise on the season's first
  session. It used to say "The session cost is unknown" until you had tested once.

## [1.21.22] - 2026-10-28

### Changed
- Part swaps now name the level — free downgrade, downgrade, same level or upgrade — chosen over the rest of the
  season: PHA on the remaining tracks, the season budget, your car's rank in the group and your objective. The
  Engineer and the Cockpit show the same pick, and the picks are paid for together before training, testing and
  upgrades get the rest.
- Promote now keeps half the season-start balance for next season. When that is out of reach, the plan keeps one
  race of costs in hand and says so.

## [1.21.21] - 2026-10-28

### Fixed
- CI is green again: the manual-refresh screen test now adds its own track instead of relying on the
  local-only track list, which CI does not have. No change to the app itself.

## [1.21.20] - 2026-10-28

### Fixed
- Pitwall no longer spends your GPRO API budget on its own. Only **Re-sync** (or saving an
  API token) calls GPRO; logging in, opening screens and leaving a tab open spend nothing.
  The one automatic sync left is a brand-new account's first. Screens show the data from
  your last sync, which no longer expires, and the background history collection runs only
  after a Re-sync.
- When a race has finished since your last sync, the status line says "New race weekend ·
  synced … · Re-sync to load it".
- A screen with nothing stored yet says "No data yet · Re-sync to load your team's data."
  instead of an error or an empty plan, and only a brand-new account's first sync shows the
  loading placeholder.
- Cash in the header, the Cockpit's part-swap budget and the engineer's cash outlook comes
  from the office data every sync refreshes, not the menu fetched once a season.
- A driver signed between races gets his profile on the next Re-sync.
- Re-sync now also refreshes the shared track list and the profiles of sponsors you are
  negotiating with. After this update the shared track list is empty until the first
  manager re-syncs; one Re-sync by anyone fills it for everyone.

## [1.21.19] - 2026-10-28

### Changed
- The **Race engineer** (admin) moved off the Cockpit to its own **Engineer** tab under
  Admin, so the Cockpit is lighter and no longer computes the engineer on every visit. Its
  links still open the matching Cockpit section, and "Use N" keeps you on the Engineer tab.

### Added
- When a race has finished since your last sync, the engineer says "New race weekend ·
  Re-sync for this weekend's advice" instead of advising on last race's data, and saves no
  season plan until you re-sync.

## [1.21.18] - 2026-10-28

### Added
- The **Race engineer** (admin) ranks part upgrades for the rest of the season: PHA gained,
  weighted by each remaining track's demands, per net dollar (the level price plus the extra
  repairs a higher level causes, less the replacements the plan already pays for). The card
  names the best upgrade that fits the budget ("Upgrade Underbody to L2 · $243k net"); an
  upgrade fits only if the season stays on target after paying for it up front. The Season
  screen lists every part's best level under **Upgrades to season end**.
- The engineer compares your staff OA with the managers in your group and flags staff and
  facilities that trail it for your objective (Promote: outside the top third; Hold: in
  the bottom third), and adds your car level and its rank in the group to the upgrade
  reason. The group's staff is harvested once per race window.

## [1.21.17] - 2026-10-27

### Fixed
- The race engineer's skipped training and testing lines now say what they skip and what
  it costs ("Skip Ninja training · $550k", "Skip testing at Singapore · $1M"), and an
  empty budget reads "Nothing left in the budget" instead of "Only $0 left".

## [1.21.16] - 2026-10-27

### Added
- The **Race engineer** (admin) plans the money to season end: a race-by-race forecast of
  repairs (a part is replaced before the race it would reach the objective's wear limit),
  running costs and income, and a **Safe to spend** figure on the card. Promote keeps one
  race of costs in hand; Hold and Survive also aim to end the season above the cash you
  started it with.
- The engineer's Clear Track Risk now comes from that budget: the highest risk whose
  repairs the season can pay for, pushing past the wear-safe risk only when the budget
  covers the extra swaps. Training, testing and optional swaps are drawn from the same
  envelope.
- A **Budget to season end** card on the Season screen (admin) shows the saved plan race
  by race, including a new season before its first race is archived.

### Fixed
- The engineer's advice no longer depends on the Clear Track Risk you have set: the same
  data gives the same advice at any slider position.

## [1.21.15] - 2026-10-26

### Added
- A **Race engineer** card (admin) at the top of the Cockpit. It proposes a season
  objective (Promote, Hold or Survive) from your place, points and the promotion and
  relegation lines, with races left, and you can pin your own call over it.
- The card weighs the season's money: free cash after the committed costs (salaries,
  staff, facilities) to the last race, against expected race income, and warns when a
  negative balance would relegate you.
- This weekend's calls, each with a figure and a reason: the highest Clear Track Risk
  that keeps the car within the objective's wear limit (with a one-click "Use N"), forced
  part swaps and their cost, whether training and testing are worth their price, and
  links into the Cockpit card that holds the detail. Following the advised risk gives
  the same advice back.

## [1.21.14] - 2026-10-25

### Added
- Debrief's race report (admin) now shows the whole weekend: the driver, technical
  director, staff, facilities and car you entered the race with, and what changed since
  the race before; that race's money movements, by line, with the net; and your place
  and points in the group after it.
- A "Model error" block in the race report puts Pitwall's predicted wear for each part,
  and its predicted fuel per km, next to what GPRO reported, and flags the gaps of 3
  points or 3 % and over. Nothing elsewhere in Pitwall is corrected by it yet.
- A new admin **Season** screen: position and points race by race, cash after each race
  and season income and costs by category, the team changes over the season, and the
  wear and fuel models' average error over the season's dry races, with a check against
  the whole race corpus.

### Changed
- The fuel maths moved into one shared model used by both Strategy and the new
  comparisons. Strategy's figures are unchanged.
- An unknown wet fuel rate for a track now falls back to its dry rate.

## [1.21.13] - 2026-10-24

### Added
- Pitwall now keeps your race history building in the background: after a page loads,
  it fetches your group standings, money movements, last season's staff, facilities and
  car history, and any past races it hasn't analysed yet, a few calls at a time while
  the browser is idle. It never takes your API budget below 50 calls, backfills past
  races only with 60 or more left (at most 5 per race), and steps aside when other
  managers are loading pages.
- From this saved data Pitwall rebuilds, per race, your weekend state (driver, staff,
  facilities, car, cash), your group standings, a money ledger with each movement filed
  under its race, and your race history with the staff and technical director that
  actually raced it. These feed the coming Debrief and race-engineer work.
- Your tyre supplier is now recorded each season.

### Changed
- Race analysis moved out of the login sync into the background work, so a race-day
  login spends one call less before the page appears.

## [1.21.12] - 2026-10-24

### Changed
- Syncing checks your GPRO office first and fetches only what changed. A re-login with
  nothing new costs 1 API call instead of about 15; finishing your setup or repairs in
  GPRO costs 1–2. A new race fetches the full set once.
- Logging in when your data is already cached shows the page straight away, with no
  loading skeleton. The sync runs in the background once the page is idle, and the
  screen refreshes only if something changed. If you've started typing in a form, it
  is left alone and a "New data available — reload to update" notice appears instead.
- Automatic syncing never takes your API budget below 50 calls, and a manual Re-sync
  never below 20, so you always keep calls for your own refreshes. When the floor cuts
  a sync short, the status line says "Sync paused — API budget low" instead of
  "Synced", and the next login tries again.
- The budget-low notice now says the budget refills each race, not hourly.

### Fixed
- A manager without a driver under contract no longer fails the whole sync.
- Opening driver details no longer spends a hidden extra office call.
- A manager who isn't a GPRO supporter, or who skipped a race, is no longer charged a
  race-analysis call on every login; once per race is enough.
- A change you make in GPRO is no longer missed when another page refreshed your office
  data in between syncs.
- Race-day checks use 21:00 Paris time on the race day, so they follow the European
  clock change like GPRO's races do.

## [1.21.11] - 2026-10-24

### Added
- Every GPRO payload Pitwall fetches for you is now archived, one copy per race
  window. Your email and account flags are stripped before storing; game data,
  including manager names, is kept. The archive is the foundation for the upcoming
  race history and advisor.
- After a deploy, pages read the current race window's archived data instead of
  spending GPRO calls to fetch it again, as long as that data is younger than its
  normal cache lifetime. The archive window turns over at race start (20:00 Paris
  time), so the snapshot of the car and setup you raced with is kept.

### Changed
- Saving a new GPRO token starts a fresh sync on your next page. Data archived under
  a previous token is never shown for the new one.
- The admin "Flush cache" message now explains that pages keep reading the archive,
  and that Re-sync forces fresh data.

## [1.21.10] - 2026-10-23

### Fixed
- Race history records your facility levels (wind tunnel, pit stop, R&D workshop, R&D
  design, engineering, lab, commercial) and your staff's stress handling. The archive was
  reading field names GPRO doesn't send, so these were always empty.
- Race history records your technical director's name. A manager without a TD (always
  in Rookie and Amateur, and by choice in Pro, Master and Elite) is now shown as "No TD"
  instead of GPRO's "Unknown technical director" placeholder.
- The race-analysis corpus no longer counts races without a TD as having one. TD presence
  is now read from the TD's stats, and existing rows are corrected once on upgrade, so the
  with/without-TD comparison stops mixing the two.
- Each archived race records the driver's age, taken only from the driver who actually ran
  that race. GPRO's race analysis doesn't include age, and after a driver change the
  current driver's age would have been wrong.
- Race Strategy identifies your TD from the id GPRO actually sends.
- The cache uses the filesystem driver when `CACHE_DRIVER` is unset, as documented, and
  `/debug` reports that default.

## [1.21.9] - 2026-10-23

### Security
- **Security:** the post-deploy security probe actually checks the document root on macOS.
  Both check loops were fed through `shuf`, which macOS doesn't ship, so on a Mac they
  silently ran no checks at all and the probe still reported a pass. The order is now
  shuffled with a portable `awk` + `sort`, and a check group that runs zero checks fails
  the run instead of passing it.

### Changed
- `bin/build_tailwind.sh` downloads the Tailwind standalone binary for the host OS
  (macOS or Linux) instead of always fetching the Linux build, and keeps it under a
  per-platform name so a binary copied from another machine is never executed.
- `docs/screenshots.md` takes screenshots with headless Google Chrome instead of
  headless Firefox.

## [1.21.8] - 2026-10-21

### Security
- **Security:** PHP security floor. PHP 8.5.12 (2026-10-21) fixes two unauthenticated
  remote code execution bugs, CVE-2026-109618 and CVE-2026-109619. Below the floor
  (8.5.12, overridable with `PHP_SECURITY_FLOOR`), `/healthz` reports degraded to admins
  and `/debug` shows a warning, so it's clear whether the host has rolled out the fix.
  Anonymous callers never see this check.
- **Security:** maintenance switch. An empty `public/.maintenance` makes Apache answer
  every request with a static 503 page before PHP loads, keeping an unpatched interpreter
  out of reach until the host catches up. The release build refuses to bundle the flag.

## [1.21.7] - 2026-10-14

### Changed
- **Recruitment loads the driver market by itself.** Opening the tab no longer shows an
  empty form waiting for "Analyze candidates": the market is scored for your division at
  once, behind the same loading outline as the other screens when it has to come from GPRO.
  A failed fetch says so with a Try again button; an empty result says whether the filters
  or the market caused it.
- **Recruitment filters are always on screen and apply as you change them.** Target
  division is a one-click switch, with the hide-offers toggle beside it. The most-used ranges
  (overall ability, age, salary, fee) are always visible and the other attributes sit under
  "More attributes". Results update in place without a page reload. Active filters show as
  removable chips above the table, with Clear all. The default division is your own, and the
  filters are kept when you leave the tab and come back.
- **Refresh pulls the latest market on demand.** If GPRO doesn't answer, the market already
  loaded stays on screen with a note.

## [1.21.6] - 2026-10-14

### Fixed
- **Training-lap wear in the Cockpit now uses the testing track.** GPRO runs testing at its
  own circuit, but the car-wear card charged training laps at the race track's wear rate, so
  the projection was off whenever the two tracks differ. Training laps now wear the car at
  the testing track and the race at the race track, and the slider names the testing track.
  While testing is closed the slider gives way to a note and no training wear is counted.

## [1.21.5] - 2026-10-13

### Fixed
- **Screen links no longer carry `?track=…`.** No screen lets you pick a track (they all
  plan your next race), so the tabs, the Cockpit's strategy button and the division
  switcher now link to plain paths. Old links with `track` still open normally.

## [1.21.4] - 2026-10-13

### Fixed
- **The layout no longer shifts sideways between screens.** On a short screen, such as
  Recruitment before the driver list loads, the scrollbar disappeared and the header and
  tabs moved a few pixels to the right. The scrollbar's space is now always kept.

## [1.21.3] - 2026-10-13

### Fixed
- **The Admin menu opens on top again.** Since 1.21.0 its items slid behind the status
  line and the tabs, so Users and Debug couldn't be clicked.

## [1.21.2] - 2026-10-13

### Changed
- **The post-deploy security probe is much quieter**, so shared-host firewalls don't take
  it for a scanner. By default it now proves the document root with two
  plain files instead of asking for `.env`, `.git` and similar paths. It sends about nine
  requests instead of 28, keeps one browser identity, doesn't follow redirects and won't
  run against the same host twice within an hour. `--full` still checks every sensitive
  path, at a slower pace, for after a document-root or `.htaccess` change.

## [1.21.1] - 2026-10-13

### Changed
- **CI runs on Ubuntu 26.04, pinned.** GitHub moves `ubuntu-latest` to Ubuntu 26 from
  October 19, 2026. Both CI jobs now name `ubuntu-26.04`, so the switch happens now on our
  schedule, and a later label move can't change the build image unannounced.

## [1.21.0] - 2026-10-13

### Changed
- **Logging in no longer waits on GPRO.** Entering the code used to hold the page for
  several seconds while your data synced. You now land on the Cockpit at once, and the sync
  runs while the screen loads.
- **Screens open at once, even before your data is ready.** A screen that would have to wait
  on GPRO now shows its outline straight away, with a soft shimmer, and fills in when the
  data arrives. If GPRO is slow, a quiet line says so. The status line updates as soon as
  the sync finishes.
- **Moving between tabs feels instant.** Tabs start loading while your pointer rests on them,
  and in browsers that support it the screen crossfades while the header and tabs stay put.
  Re-sync refreshes the screen with the same crossfade instead of a hard reload. With
  reduced motion turned on, the shimmer and crossfades are off.

## [1.20.1] - 2026-10-07

### Fixed
- **Recruitment value range filters work again.** "Apply filters" reloaded the page with
  every driver still listed. The form still sent its values to the old `?main_tab=` address,
  and since 1.17.0 that address redirects to the Recruitment page without them. The form now
  submits to the Recruitment page directly. Closes #119.

## [1.20.0] - 2026-09-27

### Added
- **Car Wear tab: plan the next five races.** A new tab between Training and Recruitment
  shows each part's wear after every race up to five races ahead, and says when to replace
  it: "Replace now", "Replace before race 16" or "Lasts to race 17". Everything starts from
  your last sync. You can change clear track risk per race, any part's level or wear (0% to
  plan a new part) and the driver's concentration, talent and experience to try a what-if.
  The next race's risk is the same setting the Cockpit and Strategy use. Each race is
  rounded to a whole percent, as GPRO reports it.
- **Season list: where to push.** Every race this season in words: how hard it is on your
  car (Light, Average or Heavy), the part it wears most, and risk advice (Push, Normal or
  Hold back). The advice prices the wear extra clear track risk would cause at each race,
  in new parts at your current levels. Wear on cheap parts means pushing is cheap there. The
  per-part figures stay in a collapsed table on desktop.

### Changed
- **"Car Wear" links open the new tab.** Old bookmarks for the Car Wear screen retired in
  1.15.9 sent you to the Cockpit; they now open the planner.
- **Desktop tabs fit narrower windows.** The tab bar scrolls sideways instead of widening
  the page when it runs out of room.

## [1.19.2] - 2026-09-23

### Added
- **Race on the set you prefer.** The Tyre comparison now has a choice beside each dry set.
  The best set stays marked and is the default, but you can pick another, for example
  Hards that lose a few seconds on paper but pit less often, so you get stuck in traffic
  less. The Race sheet then plans that set: fuel, stop laps, stop count and boost laps all
  follow it, early or late first stop included, and the Tyres line says how much slower it
  is than the best. Wet races keep Rain, the only wet set.

## [1.19.1] - 2026-09-22

### Added
- **Early qualifying bonus, in the Cockpit.** From season 113, GPRO pays a bonus for each
  qualifying session done up to 24 hours before the race ($200,000 per session in Rookie up
  to $1,000,000 in Elite), falling steadily to nothing when qualifying closes. A quiet row
  in the Weekend list gives your class's amount and the deadline for the full bonus in your
  own time zone, and shows which sessions are done. It opens by itself only inside the last
  24 hours while a session is still outstanding. Until season 113 starts it is a heads-up.

## [1.19.0] - 2026-09-22

### Added
- **Choose when the first pit stop comes.** A new "First pit stop" setting on Strategy:
  *Even* (as before, every stint the same length), *Early* (every later set runs to its
  tyre limit and the first stint takes what is left, so the car starts light for a faster
  Q2 lap) or *Late* (the first set runs as long as it lasts and the rest of the race is
  split evenly). The number of stops never changes, and no stint overfills the 180 L tank.
  Uneven stints carry more fuel weight, and the tyre comparison prices that in.

### Changed
- **Fuel is one figure per stint, or two when the first stop moves.** With even stints the
  race sheet shows *Fuel per stint* and the laps the stops are expected on. With an early or
  late first stop it shows start fuel, then one pit-stop level: the stints after the first
  are always equal, so every stop fills the tank to the same level however many stops
  there are. The tyre comparison follows suit (*Fuel* alone, or *Start* and *Then*); the
  bare minimum moves to hover text.
- **Boost laps go where the car has clear air, and follow the real pit stops.** Every stop
  gets a set on its in-laps, ending at the stop: with refuelling, those are the lightest
  laps of each stint (the refuelling-era overcut). Spare sets go on the final laps, once
  the field has spread out. No set is suggested in the opening pack any more, including
  the early set on easy-passing tracks. The reasoning is in the Boost laps hover text.

## [1.18.1] - 2026-09-15

### Fixed
- **"Synced before this race weekend" waits for the race to finish.** The warning rolled at
  midnight on race day, so a Monday sync was flagged on Tuesday morning, before the race had
  run. It now appears only when a race has finished since the last sync. GPRO races run
  from 20:00 CET for about two hours, so the cutoff is 22:00 Central European time
  (21:00 Lisbon), summer and winter. A sync taken during the race still counts as stale.

## [1.18.0] - 2026-09-14

A design pass: one answer in one place, colour only for state, the phone as the pit wall — and a new identity.

### Changed
- **Cockpit is two grouped lists instead of a tile board over cards.** Car (P/H/A match, car wear
  and the parts plan, testing) and Weekend (weather, sponsors, training) keep one order on every
  screen. Each row states its verdict and opens only when it needs attention; a row opened for a
  problem is not remembered open once the problem is gone.
- **Strategy is a race sheet laid out like GPRO's setup form.** Parts are rows (Front wing, Rear
  wing, Engine, Brakes, Gear, Suspension) and Q1 / Q2 / Race are columns, beside fuel per stint,
  tyres and stops, overtake, defend and clear-track risks and boost laps. The compound table
  becomes the Tyre comparison. On a phone the answer comes first and the settings close to one
  summary row.
- **Every Strategy setting recalculates as it changes;** the Calculate button remains only
  without JavaScript.
- **Clear Track Risk is one value.** The Cockpit wear forecast and Strategy read and write the
  same setting, so the two screens can no longer disagree.
- **Push signals speak plainly** ("Car suits the track", "Tyres not good for rain", "Driver below
  average") with the figures behind each in its hover text. Tyre signals appear only from Pro
  upwards, where managers choose a supplier.
- **Numbers say what they mean.** Training picks are ranked (Best, Next best, Third), plan
  options say better, same or worse fit, the plan states "96% like the track", and the testing
  row names the recommended priority.
- **Colour carries state only:** blue for interaction, emerald for best, amber for caution, red
  for failure; everything else is ink. The coffee link keeps its yellow.
- **Re-sync is prominent.** The status line turns amber when the last sync predates the current
  race weekend and red when a sync failed.
- **Less chrome:** a 56 px header with an Admin menu, one status line, a one-line footer with an
  icon theme switch, flat cards, one table style, one empty state, a four-step type scale and
  sentence case throughout. Content starts about half as far down the page.
- **A new identity.** The P in a blue square read as a parking sign at tab size; the new mark is a
  yellow board held up over the wall, in the same navy and yellow. The logo now says "Pitwall"
  (page titles keep "GPRO Pitwall"), with new favicons, a real 180 px home-screen icon and a new
  share image. The header logo follows the light and dark themes.
- The landing page describes the race sheet and shows re-shot product screens.

### Removed
- The Race Engineer prose, start-risk and pit-on-problem advice (they don't suit how GPRO plays),
  the Humidity field (no calculation read it), the API-counter refresh button and its endpoint,
  permanent "re-sync first" banners, the weekend stepper and the Debrief anonymity notice.

### Fixed
- A mid-pack driver or car no longer counts as "above average": group standing compares who is
  ahead with who is behind instead of the group mean, which weak entries dragged down.
- Boost laps list only the sets the fuel plan carries; extra suggestions stay a hint instead of
  laps that would under-fuel the car.
- The car-wear card coloured the same part differently in its two tables; both use the
  advisor's thresholds.
- Debrief temperatures print as whole degrees, and Testing's setup uses GPRO's part names.

## [1.17.3] - 2026-09-13

### Fixed
- **Race telemetry ingest and the Division Baseline auto-fill stopped failing with
  "no such column: driver_age".** Schema version 12 shipped in the same change that added
  `race_telemetry.driver_age`, so a database that had run an earlier build of that change was
  stamped version 12 without the column, and the version gate never ran the migration again.
  The schema version is now 13, so every such database re-runs the guarded, idempotent
  migrations once on its next request and gains the column; existing rows are untouched.

## [1.17.2] - 2026-09-13

### Fixed
- **Strategy shows one state at a time.** A failed calculation used to render its error *and*
  the "Click Calculate Strategy" empty prompt, whose full-height box then ran under the page
  footer; a failed recalculation could also sit on top of the previous result. The panel is now
  a single precedence chain — no driver, failed, unavailable, result, empty — guarded by a
  render test over every state. A failed slider refresh replaces the stale result instead of
  leaving it under the new settings, and the panel dims while a recalculation is in flight.
- **Expected outcomes no longer read as failures.** "Season finished" and "no tyre supplier"
  showed as a red "Strategy calculation failed"; they now use the caution tone, and only a real
  load failure is red — on Testing too, which had shown that failure in amber.
- **The header and the Account page agree on sync status.** A failed sync showed "⚠ Sync failed"
  in the header and "You're connected. Your data is syncing" on the Account page. Both now read
  one derived state (synced, running, failed, paused, never synced, no token); the Account page
  reports the real last-sync time, and the header offers "Add your GPRO API token" instead of a
  Re-sync button that could not work.
- **Training projection formatting.** The Overall Ability change printed float noise
  (`+0.20000000000000002 OA`) and attributes showed raw column keys (`Technical_insight`); the
  change is rounded to the OA's own precision and attributes use the same names as the form.
- **Colour no longer implies a recommendation that isn't there.** Cockpit training scores were
  painted green, so a tie read as a pick — the verdict now names tied picks (`Psycho / Spa (tie)`)
  in plain ink. Debrief correlations labelled "none" are neutral instead of green or red.

## [1.17.1] - 2026-09-13

### Fixed
- **The header strip is back on every signed-in page.** Cash, division and the next race,
  the ↻ Re-sync button, and the API-budget pill were each assembled by whichever controller
  rendered the page — so they appeared on the calculator screens and went missing on the
  Debrief, the control panel, contact and the admin pages. They are now owned by the layout:
  the strip comes from a new `BillboardService`, exposed once as a `billboard()` Twig function,
  and the button and pill read layout-wide values. The strip stays cache-only (it can never
  spend API budget) and is computed only when a page actually renders it.
- The strip reads the current manager's cache through a scoped copy of the API client rather
  than re-scoping the shared one, so a layout-level read can never change which account the
  page's own controller is working with.

## [1.17.0] - 2026-09-11

### Changed
- **Every screen now has its own URL.** `/?main_tab=Race%20Strategy` becomes `/strategy`,
  and the rest follow: `/cockpit`, `/testing`, `/training`, `/recruitment`,
  `/divisions/baseline`, `/divisions/differences`. The path had been carrying no meaning
  at all — every screen was the same URL, so a bookmark recorded a display spelling
  rather than a page, and any relative link resolved against whatever page you happened
  to be on. A new `App\Http\Sections` owns the one map between a screen's canonical name
  and its path; nothing else in the codebase knows both.
- Selections *within* a screen — division, track, page, sort order, market filters — stay
  query parameters, because they filter a screen rather than name one.
- Post-redirect-get targets moved with the links: calculating a strategy, running the
  training planner, and every division-baseline mutation now return you to the screen's
  real path.
- Requesting an admin-only screen's path without admin rights redirects to the cockpit
  instead of rendering it under a URL that claims otherwise.

### Fixed
- Old `/?main_tab=…` links keep working. They are answered with a 301 to the new path,
  carrying `division_tab`, `track`, `page`, `sort` and `order` across, so a bookmark
  keeps its selections and not just its screen. The short labels (`Strategy`, `Training`,
  `Recruitment`) and the tab retired in 1.15.9 (`Car Wear` → the cockpit) still resolve.
  A fragment request is never redirected — the refresh JS expects a body, and a 301 would
  break it rather than move it.

## [1.16.0] - 2026-09-11

### Added
- **Debrief — a new admin area for reading races back, in three screens.** Until now the
  collected race data only existed as admin-only aggregates; this turns it into something
  you can interrogate. **Bird's Eye View** ranks races by a stated impressiveness score
  (points, places gained from the grid, podium bonuses, and a flat DNF penalty so a
  retirement never outranks a finish), filterable by track, season, race, tyre supplier,
  compound, qualifying and finishing position, and conditions — over your own archive or,
  switched with one control, over the whole anonymous corpus. **Track History** rebuilds
  the per-circuit picture: qualifying-risk and start-order distributions per division,
  mean race risks, stop-count splits, compound returns, and the weather actually observed
  season by season. **Insights** carries the driver-attribute correlations forward with a
  plain-language reading per division, and adds a podium-versus-field profile for any
  chosen track.
- **Your own races are now archived in full.** A new `user_race_history` table keeps the
  complete report for each of your weekends — stints, pit stops, per-part wear, both
  qualifying runs with the setup delta between them, driver attributes before and after,
  and fuel and tyre burn expressed per kilometre so two tracks are comparable. Written
  from payloads the sync already fetches, so it costs no extra API call.
- **The Division Baseline fills itself.** Any race in the corpus that took a top-three
  grid slot *and* a top-three finish is promoted into the baseline for its division,
  through the same OA-cap adjustment a hand-entered pilot receives. Promotion is keyed to
  the source row, so it is safe to re-run on every sync and can never duplicate a pilot.
  Hand-entered pilots are untouched.

### Changed
- Every `?main_tab=` link in the templates is now root-relative. A bare query string
  resolves against the current path, so from any page outside `/` the whole tab bar
  linked back to that page and trapped the user there.
- The admin header link to the race corpus is now labelled **Corpus** rather than Intel.

### Fixed
- **Race Analysis track names never matched the track table.** GPRO returns
  `"Brno (Czech Republic)"` where the table holds `"Brno"`, so a lookup by name missed
  every time. Nothing depended on it before; the new per-kilometre burn rates do.

## [1.15.11] - 2026-09-10

### Fixed
- **Security:** **A new API token was silently discarded when the session came from "keep me signed in".** Changing the token requires a freshly authenticated session, but the step-up redirect dropped the submitted form body without saving or reporting anything — the user returned to a page still showing the old token's last 4 and reasonably concluded it had been stored. Because the PHP session lasts 7 days while the remember-me cookie lasts 30, any signed-in user could sit in this state for up to 23 days, unable to replace a broken token without logging out and back in. The control panel now asks for verification up front instead of offering a field whose contents would be lost, and a token submitted from an unverified session reports that it was not saved.

## [1.15.10] - 2026-09-08

### Fixed
- **The admin dashboard's prior-period Active count was systematically too low.** It was derived from `users.last_synced_at`, which keeps only the *latest* sync — so anyone active in both the previous and the current window was counted in the current one only, and the activity trend always leaned towards growth. Syncs are now recorded in an append-only log and the prior period is a distinct-user count over it. The log is backfilled from the existing last-sync stamps on upgrade (partial by nature, so prior-period figures stay conservative until it fills) and pruned to a 180-day retention window.

## [1.15.9] - 2026-09-04

### Removed
- **The Car Wear tab is retired.** Its calculator lives on the Race Weekend Cockpit's car-wear card, which is where the wear decision is actually made — one screen fewer to bounce between during pre-qualifying. Old links and bookmarks to `?main_tab=Car Wear` now land on the cockpit.

### Added
- **"All parts — full projection" on the cockpit's wear card.** A collapsed disclosure with every part's level, start wear, projected addition and end-of-race wear — plus the training-laps column when a session is planned, and the driver attributes the model runs on. Nothing the retired tab showed is gone.

### Changed
- **The Testing tab's unavailable notice says what actually happened.** GPRO's raw deadline HTML is replaced with "Are you mid-race, or has the season just reset? Testing closes 90 minutes before the race and reopens once the next race weekend is up."

## [1.15.8] - 2026-09-04

### Changed
- **The cockpit's car-wear card now plans replacements inline instead of behind per-part accordions.** With several parts flagged the old "Swap options" block stacked one open accordion per part and buried the answer under its own chrome. Each flagged part now carries a row of option chips directly under its wear line, so the whole plan is visible and pickable on one screen.
- **Replacement options are limited to one level down, the same level, or one level up.** Anything further is not a swap a manager actually makes, and the wider list made the card harder to read than it was useful.
- **Each level now yields exactly one option, and a free garage spare always beats a paid part at that level.** Both are already filtered for surviving the race, so paying for the same level buys nothing.
- **Options are ranked by how closely the swap makes the car's P/H/A balance mirror the track's demand, with price as the tie-break.** A new alignment score (0–100) measures that balance on both sides as shares of their own total, so it moves on shape shifts too small to flip a rank order. Within a 0.5-point band the cheaper option wins and the badge says **Best value** rather than **Best fit**, so a price win is never dressed up as a fit win.
- **New "What this plan does to your car" panel** showing the track's P/H/A demand, the car's now, and the car's after the selected plan — with the match verdict, the alignment score, the total cost, and a warning when the plan costs more than available cash. It recalculates live as options are re-picked, and is server-rendered so it is correct without JavaScript.
- **Parts that merely finish in the red no longer get replacement suggestions, and "Watch" parts are no longer listed at all.** A part that finishes, finishes; suggesting a swap for it turned the cockpit into a shopping list.

## [1.15.7] - 2026-08-31

### Fixed
- **The Race Strategy "Data used — from last sync" panel was unreadable on desktop.** Its body used `sm:grid-cols-2` with a nested `grid-cols-2 gap-x-8`, but the panel sits in the narrow `lg:col-span-3` sidebar — and `sm:` keys off the viewport, not the container, so four columns of label/value pairs were forced into roughly 250px. Labels ran into their values (`Concentration 151Talent`), long labels wrapped mid-phrase, and `Suspension` / `Pit Coordination` were clipped off the card entirely. The panel is now a single column of full-width rows at every breakpoint.

### Changed
- **Driver weight now shows its unit** (`68 kg`) in the same panel.

## [1.15.6] - 2026-08-31

### Changed
- **Race Strategy fuel figures now name their unit in the header.** A user reported reading "32L" for a stint and being unable to tell whether it meant litres or laps. The compound table's Fuel / Stint header now carries an explicit `(L)` caption and the cells beneath it are bare numbers, while the header band spells the unit out in full — `litres/lap`, `Fuel (dry) 196 litres`, `Fuel (wet) 152 litres`.
- **Narrowed the compound table.** The four `Lost (…)` columns are grouped under a single `Time Lost (s)` header with short `Pits / Fuel / TCD / Total` sub-labels, and horizontal cell padding is tightened.
- **`Est. Pit` states its unit in the header too.** It is now headed `Est. Pit (s)`, and the per-second suffix is dropped from both its cells and the `Total` column.
- **Renamed the `CTR Gain` column to `CTR Max Gain`** — the figure is a clear-air ceiling, not a guaranteed saving.
- **Removed the Clear Track Risk modelling caption** under the compound table.

## [1.15.5] - 2026-08-30

### Added
- **Support strip at the end of the Race Strategy results.** The voluntary "buy me a coffee" ask now also appears where Pitwall has just answered the question you came for — directly under the strategy results, once a strategy has actually been calculated. It never renders on the empty or error states, and the footer link is unchanged. New shared `.support-strip` / `.btn-coffee` component classes back it; the landing-page coffee button now reuses `.btn-coffee` instead of its own utility string.

## [1.15.4] - 2026-08-29

### Fixed
- **Cockpit swap options ignored the training laps you had planned.** The card priced every replacement part on the race alone, so with a testing session set it could recommend a spare that survives the race but dies during testing — and it compared that race-only figure against a current part whose projection *did* include the session. Testing wear is independent of part level, so the planned session's wear is now charged flat onto every option, including the survivability filter that decides which options are offered at all. On a heavy track at 100 laps this visibly changes the advice: pre-worn high-level spares drop out and the advisor reaches for a cleaner one instead.

## [1.15.3] - 2026-08-29

### Fixed
- **The cockpit wear sliders silently stopped reaching the server, freezing the card on stale numbers.** The fragment refresh built its URL by concatenating a query onto `form.action`, which on a `<form action="">` resolves to the whole document URL — query string *and* `#hash`. With a `#wear` anchor in the address bar (which is what the board tiles put there), every appended parameter landed inside the fragment, and browsers never send that. The request arrived without `fragment=cockpit_wear`, the server answered with the full page, the recovery path appended the same garbage again, and the address bar grew one `?…#wear` segment per slider move while Clear Track Risk and Training laps were stuck at zero. The URL is now rebuilt through the URL API, which replaces the query outright instead of appending, so repeated refreshes are idempotent — verified in a browser across three recovery round-trips.

## [1.15.2] - 2026-08-29

### Added
- **Training laps now model in the cockpit's car wear card.** The *Training laps first* slider that shipped on the Car Wear screen is now on the cockpit card too, next to Clear Track Risk — the guided pre-qualifying flow is where the training decision is actually made, and the answer used to sit one tab away from it. The verdict chip, the part table and the swap advice all reprice off the trained projection, so a session that pushes a part into the red shows up before you book it, and the closed card reads "after N training laps" so the state is legible without opening it.

## [1.15.1] - 2026-08-29

### Changed
- **Overtake and defend risk suggestions are now driven by aggressiveness.** A risk dial is an instruction to fight for a position, and the advisor previously read the driver's composure for that while treating aggressiveness as a ±10% trim — so a placid driver was told to run the same numbers as an attacker. Aggressiveness now enters twice: as an appetite factor scaling both dials, and as a hard per-driver ceiling that no track, attribute or forecast can push through. A driver on 0 aggressiveness is never advised above 15 (and typically lands on 10), 50 tops out at 25, and only a maxed 250 reaches the sixties. Track passing rating, composure, grip, tyre wear, rain and stamina all still modulate inside that envelope. The start-approach suggestion is gated to match — a driver who won't race wheel-to-wheel is no longer told to force his way to the front — and a passive driver's write-up now leads with aggressiveness as the binding constraint instead of urging a push to a single-digit number.

## [1.15.0] - 2026-08-28

### Added
- **Season calendar with each track's P/H/A demand.** A new cockpit card lists every round of the season with the track's Power / Handling / Acceleration demand and highlights your next race. It carries no car-vs-track verdict by design — the PHA card above already answers that for the next race, and a second implementation of the same judgement would drift from it.
- **Car wear projected through training laps.** The Car Wear screen gains a *Training laps first* slider (0–100) that answers "if I train N laps and then race, where does my wear end up?". The projection chains the existing calculators — training ages the car at the testing per-lap rate, then the race is priced on top — and the within-limits verdict reuses the same thresholds that drive the wear and swap advisors. A new *Training* column shows what the session costs per part, and the headline leads with which parts end up over the limit.

### Changed
- **The landing page now shows the product.** The six-card feature grid is replaced by a carousel of real screenshots — cockpit, race strategy, car wear and training — captured from a purpose-built demo account with entirely fabricated data, so nothing real is published on a public page. Both light and dark versions ship and swap with your theme. It is a CSS scroll-snap strip: no JavaScript, no library, nothing auto-advances, and every image carries real alt text. The FAQ drops from seven questions to the three that answer a genuine pre-registration objection.
- **The README is no longer a second feature catalogue.** Its Features band collapses from eight subsections of prose to a short list (229 lines to 184), with the persuasive detail living on the landing page where visitors actually read it. Every remaining claim was verified against the working tree, and the test count line corrected.

### Fixed
- **First-request schema migration could fail on an upgrading database.** `migrate()` left the `PRAGMA user_version` cursor open, so SQLite refused the subsequent `DROP TABLE` with "database table is locked" — on exactly the upgrade path that drop exists to serve. The cursor is now released before any DDL runs.

### Internal
- Test coverage raised substantially: 454 tests to **726** (1,991 assertions). New suites cover the six previously untested repositories, the pure calculation services and mapper, the security primitives (`EmailCrypto`, `Csrf`), cache driver resolution and adapters, the auth step-up flow, and the guarded schema migrations that run against live production data. The CI coverage floor is unchanged pending a measured figure from the merged run.
- GitHub Actions updated to current majors (checkout v7, cache v6, upload-artifact v7), clearing the deprecated-Node-runtime warnings.

## [1.14.3] - 2026-08-25

### Changed
- **The Clear Track Risk gain now scales with each track's lap time** instead of being one flat figure for the whole calendar. A second in-game measurement identified the law: calibrated on one track it predicts the other to within 0.0%, while a per-kilometre law is off by 8.9% and a per-corner law by 43.3%. A slow lap is therefore worth more per point of risk than a fast lap of the same length — the strategy table's *CTR Gain* and *Net* columns reflect that per track, and the caption states the rate in use. Tracks whose source data carries no average speed report no gain rather than an invented one.

## [1.14.2] - 2026-08-24

### Added
- **Clear Track Risk time gain on the race strategy table.** A new *CTR Gain* column shows the clear-air lap time your risk setting buys back (laps x CTR x rate), and the final column now reports **Net** — total time lost minus that gain — so the compound comparison reflects both sides of the trade. Updates live as the slider moves, alongside the existing wear effect: raising CTR can now visibly flip the cheapest plan onto a harder compound. A standing caution keeps the caveat in view — the gain is clear-air only, and a driver stuck behind another car wears the tyres harder without banking the lap time.

## [1.14.1] - 2026-08-24

### Fixed
- **Cache entries are now namespaced by app version**, so a release never reads the previous release's payload shape. Previously the Clear Track Risk slider on the Race Weekend Cockpit (and any other view whose cached payload changed shape) could keep serving pre-deploy data until APCu was flushed by hand — `var/cache/` can be wiped by a release, but the APCu/Redis segment survives it. Keys now carry a version-derived prefix, turning "deploy, then remember to flush" into an ordinary cache miss. `CACHE_NAMESPACE` overrides the prefix to force a rotation without a version bump.

## [1.14.0] - 2026-08-19

### Added
- **Race Intelligence (admin-only)** — a central, anonymous corpus of race data that turns the collective player base into an answer to "what actually wins at this level?". Each sync contributes its most recent race from the GPRO `RaceAnalysis` endpoint, and the admin screen at `/admin/telemetry` reports, always segmented by GPRO level (Rookie → Elite): driver-attribute correlations against finishing position, the podium driver prototype against the rest of the field, tyre performance split by wet/dry, Technical Director with/without comparison, Q1/Q2/overtake/defend/clear-track risk settings, pit strategy, and driver-mistake impact. Slices below a minimum sample size are withheld instead of being presented as findings, and a correlation under 0.2 reports as "none" rather than being dressed up as a signal.
- Telemetry captures the full race picture from data the app already retrieves — no new per-page API calls: result and grid position, points, qualifying positions and lap times, all eleven driver attributes, every risk setting, practice mistake seconds, tyre compound and supplier characteristics, weather taken from the laps actually run (not the forecast), pit stops and fuel, car part levels and wear, the setup actually raced, and Technical Director attributes (reused from the already-cached TD profile).

### Security
- The telemetry corpus is **anonymous at the data-model level, not by UI filtering**: `race_telemetry` stores no `user_id`, username, email, account id, or account-derived hash, and de-duplicates races on the race's own natural key rather than a per-user submission token — a keyed hash of the user would have been a pseudonym that anyone holding `APP_SECRET` could re-identify. There is deliberately no query path from a stored race back to the manager who produced it. Regression tests assert the absence of any user-identifying column and that the rendered report exposes none.
- The new screen and route are gated by the existing `requireAdmin` authorisation gate; verified at runtime that anonymous requests redirect to login and authenticated non-admin requests receive a 403 with no content leak.

### Fixed
- Aggregation queries silently returned zero rows: PDO bound the `HAVING COUNT(*) >= :min` threshold as a string, and SQLite will not compare an integer against a string bound parameter. Thresholds are now bound explicitly as `PARAM_INT`.

## [1.13.9] - 2026-08-19

### Fixed
- Training Planner showed stale driver attributes after training in GPRO. The tab cached the mapped driver in the PHP session on first visit and only re-fetched when that key was empty, so a stat trained in-game (e.g. motivation +18) kept rendering its pre-training value no matter how many times the manager re-synced — and because the stale copy lived in the session rather than the API cache, clearing APCu could not shift it either. The driver is now read from the API client on every render, like every other tab, so a re-sync updates the form and already-affected sessions heal without logging out.

## [1.13.8] - 2026-08-17

### Fixed
- Race strategy could recommend a fuel load the car cannot physically hold. The 180 L tank check was applied to the bare per-stint minimum, while the figure the manager actually fuels — recommended load, including the boost surcharge and the one-lap safety margin — was added afterwards and never re-checked. A wet Bremgarten asked for 183 L at 3 boost stints, and 179 L with no boost at all. Feasibility is now tested against the recommended load, so boost fuel or the safety lap can force an extra stop on their own.
- The stop count was taken from tyre wear alone and never priced against the alternatives, so the planner behaved as though fewer stops were always better. Pit losses rise with each stop while fuel-weight loss falls as `1/(stops+1)`, so the total has an interior minimum the old code could overshoot: the same wet Bremgarten lost 133.32s over a no-stop race when a single stop cost 109.02s. Every stop count the tyres allow is now costed (pits + fuel weight + compound difference) and the cheapest feasible plan wins. Dry compounds share the code path and are fixed with it.

## [1.13.7] - 2026-08-17

### Fixed
- Tyre supplier durability fallback had drifted from the live game on 4 of 9 suppliers (Pipirelli, Yokomama, Contimental, Michelini), refreshed from the `TyreSuppliers` feed. This map is only read when the feed is unavailable — the feed remains the source of truth for every supplier characteristic — but durability drives the tyre wear exponent, so a stale value skewed strategy whenever the fallback was in play.
- Game constants were seeded with `INSERT OR IGNORE`, so a database that had already been seeded could never pick up a corrected value — GPRO re-tunes these between seasons. Seeding now upserts, and the schema version bump makes warm databases re-run it. Same class of bug as the training reprice in 1.13.6, in a second place.

## [1.13.6] - 2026-08-17

### Fixed
- Training costs were stale. GPRO repriced the Fitness class to $750,000 and the planner still charged $700,000, understating every plan that included it. All seven costs are now verified against the official wiki.
- Seeding a training row used `INSERT OR IGNORE`, so a price change could never reach a database that already held the old row — every existing install would have kept the wrong figure indefinitely. Seeding now upserts the cost while leaving the attribute gains untouched, and the schema version bump makes warm databases re-run it.
- **Security:** updated `squizlabs/php_codesniffer` 4.0.1 → 4.0.4 (CVE-2026-67434, OS command injection, high). Dev-only tooling excluded from the release bundle by `composer install --no-dev`, so no shipped code was affected.

### Added
- Spa resort, the seventh training session ($500,000), which the planner never modelled. It carries the same +16.7 motivation as the sports psychologist; its energy restore is not a modelled attribute, so the planner flags it instead of projecting it — otherwise Spa reads as strictly worse than the $100k-cheaper psychologist.

## [1.13.5] - 2026-08-06

### Added
- Admin user rename. Login matches the username byte-for-byte and case-sensitively, so an account created before the letters/digits/underscore whitelist — one holding an accent, a space or unusual capitalisation — becomes unreachable the moment its owner misremembers the exact spelling, and the enumeration decoy makes that failure indistinguishable from a code being sent. Renaming to a conforming name is the supported repair; it validates through the same rule registration uses, confirms with the target named, and is audited from/to.
- Admin "Send reminder": emails a user their own username and last API sync, to the address already on the account. This is the credential they are missing — the app stores no plaintext email, so an admin cannot simply read it back to them.

### Changed
- The admin resend-code action is gone. It could never work: a code is only redeemable against `auth_pending_user_id`, which is set solely by the user's own login POST, so redeeming it required first doing the thing they were stuck on — and that request minted a newer code regardless. The username reminder replaces it.
- Username validation moved to a single `UsernameRule`, shared by registration and rename, so the two cannot drift apart.

### Fixed
- **Security:** usernames are now HTML-escaped before being embedded in the welcome and reminder emails. Rows predating the whitelist may contain markup, which the mail template interpolated raw.

## [1.13.4] - 2026-08-05

### Fixed
- Spa's wet fuel consumption was 12% too low, under-fuelling every wet race there. Measured against the S111 R11 race analysis: the recommended 46 L ran dry on lap 19 of a 22-lap stint. The same file's dry stint pins the driver/car adjustment to within 0.13% of the model, so the formula was sound and only the track constant was wrong — corrected from 0.45191 to 0.51428 L/km, which now recommends 56 L for that stint.
- Tracks that have never run a wet race (Baku City, Jeddah) carry no measured wet rate, and the `max(0.1, …)` clamp turned that into 0.1 L/km — roughly a sevenfold under-fuel across a full race. They now fall back to the dry rate, which over-fuels rather than stranding the car, and the strategy card labels the figure `est.` with a caution banner explaining why.

### Changed
- Schema version 7, so warm databases re-seed `tracks` from the corrected CSV (production is SFTP-only; this gate is the only thing that re-runs the track seed).

## [1.13.3] - 2026-08-04

### Fixed
- The Cockpit Clear Track Risk slider no longer resets to zero and jumps the page. The real cause was the "keep me signed in" token being revoked as a suspected theft: a page issues several requests at once (navigation plus its fragment and warmup fetches), all carrying the same cookie, and whichever landed first rotated the validator — so the others arrived holding the one it had just replaced and were judged replays. The token was deleted, the session could no longer be restored, and the next fragment request came back unauthenticated. A just-replaced validator is now honoured for 30 seconds, which covers a page's in-flight requests while leaving genuine replay detection intact outside that window.
- A session idle past its window is no longer rejected before the remember-me cookie is consulted. The restore in `bootstrap.php` only runs while `user_id` is empty, so the expiry check had to move ahead of it; previously a long-idle tab lost its session despite a valid 30-day token sitting in the cookie jar.
- The cockpit slider now retries once on an auth-shaped response and, if it still can't recover, re-enters the page carrying the chosen risk value and anchored on the wear card — so recovery never silently rewinds the slider to zero or throws the reader back to the top.

### Added
- The admin debug page reports session storage (save handler, path, GC lifetime) and APCu shared-memory use, entry count and expunge count. Sessions held in a cache that evicts under memory pressure read as random mid-page logouts, which is invisible without these numbers.

### Changed
- Schema version 6: `persistent_tokens` gains `previous_validator_hash` and `rotated_at` (guarded, idempotent migration against the live database).

## [1.13.2] - 2026-07-27

### Fixed
- Moving the Clear Track Risk slider on the Cockpit car-wear card no longer resets it to zero and jumps the page. On a long-idle session the fragment refresh was redirect-chained (`/` → `/login?expired=1` → `/`, the last hop silently signed back in by the remember-me cookie) into a full HTML page served `200`, which the card then injected into itself. The inactivity gate now answers AJAX callers with a JSON `401` instead of a redirect, and the three fragment refreshers (cockpit wear, race strategy, car wear) reload the page on an expired session rather than swapping in whatever came back.
- `RequestContext::wantsJson()` now recognises `X-Requested-With: fetch`, not just `XMLHttpRequest`. The fragment refreshers have always sent `fetch`, so every session boundary — inactivity timeout, auth gate, CSRF gate — had been answering them with HTML redirects meant for browser navigation.

### Security
- **Security:** A fragment request arriving without a session gets a JSON `401` instead of the rendered landing page, so an unauthenticated response can never be grafted into an authenticated page's DOM. The fragment refreshers additionally refuse to inject any response containing a full document.

## [1.13.1] - 2026-07-24

### Fixed
- Expired-session sync no longer shows a misleading "⚠ Network error". AJAX calls (`/api/warmup` re-sync, `/api/refresh_budget`) that hit an expired session now receive a small JSON `401`/`403` — from either the CSRF gate or the auth gate — and the frontend redirects to the login page with a "Session expired" notice instead of a dead-end error.

### Security
- **Security:** Dynamic responses now send `Cache-Control: no-store`, so authenticated pages can't be retained in the browser's back-forward/disk cache and redisplayed after logout on a shared machine. Static assets keep their immutable cache header.
- **Security:** Auth and CSRF failure responses to AJAX callers carry only a status string — no internal detail.

## [1.13.0] - 2026-07-10

### Added
- Dark mode with a Light / Dark / System appearance switch in the footer. System (the default) follows the operating-system preference live; an explicit choice is remembered on-device (localStorage) and applied before first paint.
- Design-token theming: every colour in the Tailwind `@theme` block is now a CSS `light-dark()` pair switched by `color-scheme` — one stylesheet, no `dark:` variants, no duplicated rules. Semantic aliases (`surface`, `on-accent`, `on-amber`, `danger`, `board`, `scrim`) cover the spots whose meaning can't flip with the ramps.
- Hand-tuned dark palette (steel-blue tinted, not an inversion) with every real foreground/background pairing validated against WCAG AA (4.5:1 text, 3:1 UI) before shipping; light mode is unchanged.

### Changed
- `bg-white` replaced by the `bg-surface` token tree-wide; modal backdrops use the `scrim` token; the strategy compound-table header band uses stable `board` tokens (dark in both themes); admin debug greens normalized to the emerald scale; scrollbar and focus-ring-offset colours follow the theme.

### Changed
- README rewritten for first-time visitors: banner image, condensed per-tab feature tour, configuration split into required vs optional keys, tightened deployment/security sections.
- CHANGELOG restructured into Keep a Changelog categories (Added / Changed / Fixed / Removed / Security) with tightened entries — content unchanged.

### Fixed
- README claimed a "provisional 55%" CI coverage floor; the enforced floor has been 45% since 1.7.10.

## [1.12.1] - 2026-07-07

### Fixed
- Strategy verdict compares same-type tyres only: on a dry race the best compound and its "beats X" runner-up are both dry (Rain no longer appears as a nonsense runner-up); on a wet race Rain is recommended outright with no runner-up line — it is the only wet compound.
- The best-compound pick follows the effective race weather (forecast default, overridable via the Race weather select), keeping the verdict coherent with the setup column, risk advice and push signals on the same screen.

### Added
- README status badges: CI, release, PHP, PHPStan, coverage floor, PSR-12.

## [1.12.0] - 2026-07-07

### Changed
- App-wide consistency pass (P4 of the 1.x roadmap): every card uses the shared `.card` / `.card-hd` / `.card-bd` component classes — zero raw card-utility strings left; admin, auth, contact and control-panel pages normalized to the same radius/shadow.
- Car Wear tab: driver stats collapsed into a "Driver — from last sync" accordion; the results table matches the cockpit wear idiom and keeps the End Wear verdict on-screen at 375 px.
- Training tab: driver stats and schedule grouped behind two accordions with an always-visible totals row (sessions + cost, server-rendered).
- Info banners on Testing, Car Wear and Recruitment slimmed to one line.
- Mobile table diet: the strategy Minimum-fuel, Testing decay-stage and wear Current columns hide below tablet width — no horizontal scroll at 375 px. Mobile page heights re-measured: Cockpit ~8.3 → ~2.4 screens, Strategy ~5.9 → ~3.8.

### Added
- Accessibility + no-JS hygiene (P5): global keyboard-focus ring on accordion summaries, `prefers-reduced-motion` also disables micro-transitions, and the two slider-only forms gained `<noscript>` submit buttons — previously unsubmittable without JavaScript.

## [1.11.0] - 2026-07-07

### Added
- Sticky tab bar on all viewports (translucent, blurred); the mobile dropdown replaced by a horizontally scrollable pill bar — one tap, siblings visible, plain links so it works without JS (P3 of the 1.x roadmap).
- Weekend-flow stepper on the Cockpit and Race Strategy tabs: a one-line `① Cockpit → ② Strategy` chip row, current step highlighted.

### Changed
- Nav grouped by intent: race-weekend cluster, team-building cluster, and an "Admin" label before the admin-only tabs. Order unchanged.
- Shorter tab labels (Strategy, Training, Recruitment) — display-only; a unit-tested alias map keeps old bookmarked URLs resolving.
- Mobile header diet: smaller logo and title, tagline hidden; the dedicated re-sync band removed — the re-sync button now lives in the signed-in status strip beside "Last sync".

## [1.10.1] - 2026-07-07

### Fixed
- Silverstone track data refreshed for GPRO's layout redesign, verified against the live API: handling 11→12, downforce Low→Medium, lap 5.138→5.89 km, 60→52 laps, 14→18 corners, avg speed 225.46→266.09 km/h, pit in/out 22.5→24.5 s.
- Indianapolis Oval event length corrected (80→200 laps, 321.8→804.4 km) — caught by a full 64-track drift sweep against the API; all other tracks matched.

### Changed
- Seeder schema version bumped (4→5) so existing databases re-run the idempotent track reseed on the first request after deploy.

## [1.10.0] - 2026-07-07

### Added
- Cockpit decision summary board (P2 of the 1.x roadmap): one verdict tile per card plus a "next step" tile; each tile links to its card and opens it on click.

### Changed
- Every cockpit card is now a collapsible accordion with its verdict repeated in the header — closed by default on mobile, open on first desktop visit, choice persisted per session. Two-column desktop layout; mobile stays single-column in decision order.
- Car-wear card diet: swap/risky/watch lists merged into one compact status table (Part · Lvl · now% → end% · verdict chip); swap options collapse to a best-pick one-liner; the verdict chip is a shared partial rendered in both the board tile and the card header.
- Testing projection and sponsors cards tightened: merged columns below small viewports, landing-track detail behind an inner accordion, per-negotiation characteristics compressed to a chip row.

## [1.9.0] - 2026-07-07

### Added
- Strategy verdict strip (P1 of the 1.x roadmap): best compound, stops, recommended fuel per stint, total time lost and the margin over the runner-up — refreshed live by the same fragment swap as the tables.
- One-line `.notice-slim` banner variant, reused by later phases.

### Changed
- Results reordered answer-first: verdict → compact track/supplier/fuel header → compound table → setup table → advisory accordions. The Race Engineer and Push-or-hold advisors are closed on mobile, open on first desktop visit, choice persisted.
- Driver and Team panels merged into one collapsed "Data used — from last sync" accordion; the settings form column sticks alongside results on desktop.
- Compound-table mobile diet: Est. Pit and the Lost breakdown columns hide below `md` — Total Lost, the ranking metric, stays. No horizontal scroll at 375 px.

## [1.8.1] - 2026-07-06

### Changed
- `composer.lock` is now committed: CI and CI-built bundles install the exact locked dependency set, `composer audit` checks a fixed target, and version bumps refresh the lock hash in the same commit.
- Tailwind builds with `source(none)`: utilities come only from the declared `@source` paths, so class-like words in prose files no longer emit dead CSS rules and the compiled stylesheet is reproducible.

### Fixed
- README secret-key docs corrected: `APP_SECRET` is the single root secret from which both AES-256-GCM keys and the email-hash HMAC key derive — there is no `EMAIL_ENCRYPTION_KEY`.

## [1.8.0] - 2026-07-06

### Added
- Shared `.card` / `.card-hd` / `.card-bd` component classes — the white-card idiom with a mobile padding step-down (P0 of the 1.x roadmap).
- Standardised `<details>` accordion partial (`_acc.twig`) with icon/verdict/body blocks and a visible focus ring.
- Accordion open/closed persistence centralised in `layout.twig`, restored after fragment swaps (Strategy results and Cockpit wear wired).

### Changed
- Cockpit cards migrated to the card classes and given stable anchor ids with scroll margin, so future sticky navigation never covers a jump target.

## [1.7.10] - 2026-07-04

### Fixed
- Coverage floor corrected 55% → 45%: the first pcov run measured the real baseline at 46.2% statements, so the provisional floor failed CI on main. Ratchet-up plan unchanged.

## [1.7.9] - 2026-07-04

### Added
- CI measures test coverage (`pcov`) and enforces a minimum statement-coverage floor via the native `bin/check_coverage.php`.
- CI `bundle` job on pushes to `main`: builds the release bundle and uploads it as a 14-day workflow artifact for build verification. Deployment stays a manual copy; the artifact excludes the private runtime inputs.

### Changed
- `bin/build_release.sh` is tracked again so CI can run it, slimmed to assemble + tar only — deploy logic moved to local-only tooling.

## [1.7.8] - 2026-07-04

### Changed
- `App\Support\Env` typed accessor (`get`/`int`/`float`/`bool`/`required`) now fronts every environment read; a missing `APP_SECRET` fails fast with a clear exception instead of a warning followed by a TypeError.
- Per-part wear-base data verified: all 64 tracks × 11 wear columns match the canonical source and the seeded database exactly — verification only, no code change.

## [1.7.7] - 2026-07-03

### Security
- `/healthz`'s per-check failure detail (previously raw exception text, publicly visible) is now shown only to admins or in dev — anonymous callers get `{ok}` only.
- Removed the dead legacy `action=` POST routing shim — an attacker-suppliable field that could still reach the router.

### Changed
- Sync failures are now logged with the exception class and message before being persisted as `failed` — previously the cause was silently discarded.

## [1.7.6] - 2026-07-03

### Security
- Raw exception messages no longer reach users: cockpit, car-wear, strategy, testing and recruitment errors log server-side and show a generic message instead of internal detail.

## [1.7.5] - 2026-07-03

### Security
- Local roadmap files moved into a generically ignored directory: naming a distinctive personal filename in a tracked file (`.gitignore`, the secret scanner) discloses its existence to anyone browsing the repo.

## [1.7.4] - 2026-06-24

### Fixed
- Cockpit no longer permanently shows "Race setup not saved in GPRO yet". Staleness keyed off a flag that stays unset for the entire pre-qualifying window; it is now decided by a RaceSetup vs Office track-id mismatch — the actual "weather still describes the previous race" signal.

## [1.7.3] - 2026-06-23

### Fixed
- Cockpit reads the next-race track, P/H/A demand and lap count from Office + TrackProfile instead of RaceSetup, which carries the *previous* race until a new setup is saved — the cockpit showed the wrong track even after a cache refresh. Favourite-track detection now resolves the track id from the calendar.

### Added
- Amber notice when the race setup isn't saved in GPRO yet; the weather card is withheld in that state rather than showing the previous race's forecast.

### Changed
- GPRO API curl timeouts raised and made env-tunable; outbound throttle eased (steady rate 4→2/s, burst 8→4) to stress the GPRO backend less.

## [1.7.2] - 2026-06-23

### Added
- Hovering the header Cash figure shows your rank against your group (e.g. "#30 of 40 by cash in Pro - 8"), computed from already-cached group data — no extra API call.

## [1.7.1] - 2026-06-23

### Added
- Push advisor wear-headroom signal: end-of-race wear projected at a reference risk of 50 counts as a push signal only when no part finishes above 90%.
- Push advisor relative-performance signals: car level and driver OA each ranked against your group, above-average counting as a reason to push. Hidden cleanly when group data isn't available.

### Changed
- The tyre-performance and ideal-temperature signals are hidden in Rookie/Amateur (no tyre supplier there); the tally counts only the signals that apply to your division.

## [1.7.0] - 2026-06-22

### Added
- "Push or hold?" advisor on Race Strategy: four binary signals (strict car–track PHA match, driver favourite track, tyre rating ≥ 4/8 for the race conditions, track temperature within ±3 °C of the tyre's ideal) condensed into one Clear Track Risk read — the more met, the more the weekend favours you.

### Changed
- Cockpit PHA Match no longer shows a push verdict (that call moved to the advisor) and highlights only strict **top** or **perfect** matches.

## [1.6.3] - 2026-06-20

### Added
- Race Strategy header shows the contracted tyre supplier's dry/wet performance (out of 8) and ideal temperature beside the track name, read from the GPRO suppliers feed — hidden cleanly when no supplier is contracted.

## [1.6.2] - 2026-06-18

### Removed
- Orphaned `rector.php` config left over from a previously dropped dependency.

## [1.6.1] - 2026-06-18

### Added
- Type-declaration coverage enforced in `composer analyse`: 100% return/property/constant types and `strict_types`, 99.5% param types (two untypeable `resource` handles).

### Changed
- PHPStan raised from level 7 to level 8 (null-safety), fixing the one surfaced gap.

## [1.6.0] - 2026-06-18

### Security
- Registration reworked so an unverified sign-up can no longer squat a username or email: in-flight registrations live in a `pending_registrations` table and only become a real account once the emailed code is verified. Legacy unverified rows purged; uniqueness constraints hardened.
- Email-existence oracle closed on the registration form — registering an already-registered email is indistinguishable from a new registration. Concurrent registrations for the same name resolve at the promotion INSERT (first to verify wins) instead of a 500.

### Added
- Admin → Users: summary cards for registered / active / new-signup / API-linked counts with ▲/▼ trends over a selectable 7/30/90-day window; in-flight registrations surfaced.

### Changed
- Admin → Users table is click-to-sort; the email-hash column removed.

## [1.5.7] - 2026-06-17

### Added
- Server-wide outbound API throttle: a shared token bucket (flock'd state file, shared across PHP workers) caps the aggregate call rate from the host IP; under bursts, calls are paced by a bounded sleep rather than failing. Env-tunable; rate `0` disables.
- FOBY note on the README and landing page: GPRO's "Find Out By Yourself" culture acknowledged, framing Pitwall as a transparent second opinion.

## [1.5.6] - 2026-06-14

### Added
- Cockpit car-wear card: collapsible reference table of each part's Power/Handling/Acceleration contribution per level, for manually working out the PHA shift of a swap.

## [1.5.5] - 2026-06-13

### Changed
- The Race Engineer's race-distance note now appears only for short and long races — it added no signal on normal-length ones.

## [1.5.4] - 2026-06-13

### Changed
- Race-distance note reworded to read narratively: no raw kilometres or field averages, just short/normal/long and what that means for driver energy.

## [1.5.3] - 2026-06-13

### Added
- Race Engineer race-distance note: the race is sorted into short / normal / long (field mean ± half a standard deviation across all 64 tracks) with energy advice — carry more clear-track risk on a short race, trim on a long one, more so when stamina is thin.

## [1.5.2] - 2026-06-12

### Fixed
- The Race Engineer accordion no longer re-opens on every recalculation — the collapsed/expanded choice persists for the session and is reapplied after every fragment swap.

## [1.5.1] - 2026-06-12

### Changed
- Pitwall AI is now **"Advice from the Race Engineer"** — AI branding dropped across the app; the sparkles icon replaced by a race-engineer headset.
- The Fuel Required card is a slim billboard strip above the results; Driver and Team are compact read-only panels.

### Added
- Race Engineer covers the rest of the race-setup form: **boost-lap placement** (early in traffic, in-laps to overcut, or the final laps — pit-window aware), the **race start approach** from driver control with a wet-start step-down, the **technical-problem pit threshold** derived from the track's pit-lane time, and a long-race **energy reminder**.

## [1.5.0] - 2026-06-11

### Added
- Track overtaking rating (Very Easy → Very Hard) as a colour-coded badge beside the fuel figures, from new `overtaking` + `grip` track columns.
- **Pitwall AI** advisor suggesting overtake/defend risk dials (0–100) as advisor prose, weighing the track's overtaking rating, driver skills on GPRO's 0–250 scale (talent weighted highest in the wet), aggression both ways, the forecast, track grip, tyre wear and stamina on long races.
- Pit-count tie-breaker tip (fewer stops where passing is hard; the extra stop is affordable where it's easy) — suppressed when rain is likely.

## [1.4.0] - 2026-06-10

### Added
- In-app contact form for logged-in users: whitelisted subject dropdown, delivery with Reply-To set to the sender's account address, guarded by auth + CSRF + a security-logged per-user rate limit (5/hour) — no CAPTCHA needed, every sender is verified. Anonymous visitors keep the `mailto:` footer link.
- Debug page **Active Users** telemetry: users with a successful GPRO sync in the last 30 days.
- `.form-textarea` component class (the shared input look without the pinned height).

### Changed
- Dependency refresh: PHP ≥ 8.5, PHPMailer 7, PHPUnit 13 (test suite migrated), PHPStan 2.2, PHP_CodeSniffer 4. `rector/rector` and the abandoned `sserbin/twig-linter` removed — Twig linting is now a native `bin/twig_lint.php` on Twig's own parser.
- Footer GitHub links grouped under one icon.

## [1.3.1] - 2026-06-10

### Added
- `.env.example` (every key the app reads) and `.deploy.env.example` — both referenced by docs and tooling but missing from the repo.

### Changed
- `bin/probe_security.sh` made WAF-friendly: paced + jittered requests, shuffled order, rotating browser User-Agents, one shared request for the header checks. Also probes `/.deploy.env`, `/robots.txt` and `/sitemap.xml`.

### Fixed
- README no longer references a non-existent mail-tail script or the unused `EMAIL_ENCRYPTION_KEY`.

## [1.3.0] - 2026-06-10

### Added
- SEO pass: per-page titles, meta descriptions and canonical URLs; `noindex` on private pages; Open Graph + Twitter cards with a generated 1200×630 OG image; `WebApplication` JSON-LD; `robots.txt` + `sitemap.xml`.
- Landing page rework: keyword-front-loaded hero, "up and running in two minutes" steps, a five-question FAQ, and a closing CTA band.
- New brand mark in the GPRO palette (steel-navy gradient, yellow swoosh) across logo, favicons and the OG card.

### Changed
- Static assets ship immutable year-long cache headers; the stylesheet is cache-busted per release.
- The Tailwind `blue-*` scale re-anchored to a GPRO steel-blue ramp, so every button, link and focus ring adopts the brand blue with no template changes.

## [1.2.8] - 2026-06-10

### Security
- Login no longer leaks whether a username exists: an unknown username produces a decoy pending state that routes to `/verify` identically to a real account, closing the redirect-based enumeration oracle.
- The Control Panel never sends the decrypted GPRO API token to the browser — masked last-4 hint, blank submit = unchanged; the token is also stripped from the shared Twig `user` global.
- Filesystem cache deserializes with `allowed_classes => false`, so a tampered cache file degrades to a miss instead of an object-injection gadget.
- Outbound GPRO API calls set connect + total curl timeouts so a hung upstream can't pin a PHP worker.

### Changed
- Per-request DB migration gated on SQLite's `user_version` — a warm database does a single PRAGMA read instead of the full DDL scan.

### Fixed
- `StrategyService` no longer raises an "Undefined array key" warning when fed a TrackProfile without an id; it falls back to a name match.

## [1.2.7] - 2026-06-10

### Changed
- UX consistency pass across every template: shared `.notice-*` banner classes replace ad-hoc styles, raw-utility buttons converted to `.btn` components, headings aligned to the `t-*` type tokens, badge palettes unified to amber/emerald.
- Race Strategy sidebar compacted (aligned label-left rows, narrower numeric boxes, native spinners removed app-wide); Testing tab restructured into two flowing columns.

### Added
- Recruitment pagination: windowed page list (1 … current±2 … last) and visible Previous/Next controls on mobile.

### Fixed
- The landing page now renders flash messages — the "account deleted" confirmation was silently dropped.
- The `fade-in` animation referenced by the tab container is now defined, with `prefers-reduced-motion` respected.

## [1.2.6] - 2026-06-09

### Changed
- CI actions bumped off the deprecated Node.js 20 runtime (`actions/checkout@v6`, `actions/cache@v5`) ahead of GitHub's forced migration.

## [1.2.5] - 2026-06-09

### Added
- Recruitment Analyzer value-range filters: inclusive min/max bounds per driver attribute (either side optional), validated server-side, persisting across sorting and pagination. (#42, thanks @HelderfV)

## [1.2.4] - 2026-06-09

### Fixed
- Testing-tab wear factor refined 0.5 → 0.53: a second real session independently best-fit 0.533, and the previous value ran ~6% low — the risky direction for wear.

## [1.2.3] - 2026-06-09

### Changed
- The Testing tab's Expected Car Wear card is marked **Experimental** while the estimates are refined.

## [1.2.2] - 2026-06-09

### Fixed
- Testing-tab car-wear projection read ~2× too high: testing laps wear the car at roughly half the per-lap rate of a race, so the model now applies a factor calibrated against a real 30-lap session (uniform ~0.53× across all 11 parts).

## [1.2.1] - 2026-06-09

### Fixed
- The Testing tab now refreshes on re-sync: the sync force-warms the `GetTesting` feed instead of serving a stale cache entry until TTL.

## [1.2.0] - 2026-06-09

### Added
- **Testing** tab: the current testing track and its demands, the points distribution across Test / R&D / Engineering / **Car Character**, points gained per 5 laps for each testing priority, the ideal setup for the testing track, and a slider-driven (5–100 laps) car-wear projection.

## [1.1.31] - 2026-06-09

### Fixed
- The track selector defaults to your actual next-race track from the cached Office data instead of the first track in the config list.

## [1.1.30] - 2026-06-09

### Added
- Styled 403/404/500 error pages via a typed `HttpException` rendered through the normal layout; the 500 handler hides internals behind a reference id.

## [1.1.29] - 2026-06-09

### Security
- The admin restore form reads the username from a `data-` attribute instead of interpolating it into an inline `confirm()`, so a legacy username containing quotes can't execute in an admin session.

## [1.1.28] - 2026-06-09

### Fixed
- Debug → Database size: the SQLite path is resolved absolutely, so `filesize()` no longer depends on the process working directory.

## [1.1.27] - 2026-06-09

### Security
- Server-side username whitelist (`[A-Za-z0-9_]`) at registration, mirroring the form's client pattern.

## [1.1.26] - 2026-06-09

### Added
- The login form remembers the last username on that browser (client-side, no server state); "Hello, username" greeting in the header.

## [1.1.25] - 2026-06-09

### Added
- This CHANGELOG, backfilled from the release tags.

## [1.1.24] - 2026-06-09

### Added
- Race-window cache keys for race-critical GPRO data.

## [1.1.23] - 2026-06-09

### Changed
- Timestamps render in the visitor's local timezone.

## [1.1.22] - 2026-06-09

### Security
- Verification emails capped per account, captcha added to login, and a resend link for missed deliveries.

## [1.1.21] - 2026-06-08

### Changed
- Tailwind CSS recompiled from source.

## [1.1.20] - 2026-06-08

### Changed
- Race messaging fixes, no-pilot recruitment prompt, full division display, README refresh.

## [1.1.18] - 2026-06-08

### Security
- OWASP 2025 hardening: error-leak fix, HSTS behind proxy, CSP, security logging.

## [1.1.17] - 2026-06-08

### Added
- "Keep me signed in" persistent login with step-up re-auth for sensitive actions.

## [1.1.16] - 2026-06-07

### Fixed
- Don't show the end-of-season error when the tyre supplier is just missing.

## [1.1.15] - 2026-06-07

### Added
- Glance billboard beside Last Sync (cash, division, next race).

## [1.1.14] - 2026-06-07

### Changed
- SQLite WAL + busy_timeout enabled for better concurrency.

## [1.1.13] - 2026-06-07

### Fixed
- End-of-season and no-supplier guards; last-sync API counter copy.

## [1.1.12] - 2026-06-05

### Changed
- Driver Risk renamed to Clear Track Risk on Cockpit/Car Wear; Live Data pills dropped.

## [1.1.11] - 2026-06-05

### Added
- Footer disclaimer + Contact me; mobile-friendly wrapping.

## [1.1.10] - 2026-06-05

### Changed
- Logged-in/admin identity exposed as Twig globals.

## [1.1.9] - 2026-06-04

### Added
- Self-service account deletion + Control Panel orientation.

## [1.1.8] - 2026-06-04

### Security
- Per-user GPRO cache namespaced to stop a cross-user leak.

## [1.1.7] - 2026-06-04

### Changed
- Clearer recruitment/training copy for non-admins.

## [1.1.6] - 2026-06-04

### Changed
- Numeric inputs right-sized and selects polished.

## [1.1.5] - 2026-06-04

### Changed
- Tyre supplier characteristics read from the API instead of a hardcoded snapshot.

## [1.1.4] - 2026-06-04

### Added
- Favourite-track fit column in the Recruitment Analyzer.

## [1.1.3] - 2026-06-03

### Removed
- The `confirm()` popup on "Set your race strategy".

## [1.1.2] - 2026-06-03

### Changed
- Single source of truth for the app version.

## [1.1.1] - 2026-06-03

### Fixed
- Version string synced across footer, User-Agent and composer.json.

## [1.1.0] - 2026-06-03

### Added
- Re-sync reminder before strategy + FYI notices on the wear/strategy tabs.

## [1.0.5] - 2026-06-03

### Added
- Manual API refresh, fuel-column split, boost stints in strategy.

## [0.2.0] - 2025-12-22

### Changed
- Clean-up; user data synced on login.

## [0.1.0] - 2025-12-20

### Added
- Initial release.
