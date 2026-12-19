# Changelog

## 1.2.1 — 2026-12-19

- Replaying an upgrade no longer resets the LAN Party score backfill.

## 1.2.0 — 2026-12-11

- List Street Deal in Harbor's app launcher and give its menu link an icon.

## 1.1.0 — 2026-12-01

- Street Deal appears in the LAN Party launcher starting with LAN Party 0.4.0 and mirrors completed runs to its Humans and Bots score lists, including negative scores from runs that finish in debt.
- App admins can copy pending scores from the Street Deal Desk in batches of up to 100. Scores from temporarily failed live mirrors stay pending for retry. LAN Party is optional.

## 1.0.2 — 2026-11-29

- Controllers are renamed `StreetDealDeskController`, `StreetDealRunController` and `StreetDealScoreController`.
  Kanboard keys access rules by the bare controller name, so `RunController` shared Gumshoe's rules and
  `ScoreController` LanParty's. The `street-deal/…` routes are unchanged; old `?controller=` links stop working.
- A test keeps every controller named with the `StreetDeal` prefix.

## 1.0.1 — 2026-11-29

- Disabling a user forfeits their open runs at once, so re-enabling them before the next sweep no longer gives
  the run back, and a run can't start for a user disabled mid-request (D16). If another plugin already supplies
  Kanboard's user model, Street Deal keeps it and the sweep forfeits instead.
- Moves with an unknown key or a string over 32 bytes are rejected before the run is looked up, on the web
  endpoint and over JSON-RPC.
- Score reads no longer write. The lifecycle sweep (idle runs, out-of-band disabled users, old receipts) runs
  when a run starts, at most once a minute, timed by the `streetdeal_sweep_at` setting.
- After a refresh with no open run, the Desk shows your latest closed run for that difficulty and its top 10
  instead of an empty lobby. `run/state` returns it as `last` next to `run: null`.

## 1.0.0 — 2026-11-29

- Street Deal: a 30-day street trading game on its own Kanboard page (`/street-deal`), reachable from the header
  menu and the dashboard sidebar. The retro Desk works phone first, in light and dark.
- The server runs every move. The browser sends intents and draws state; it never sees the RNG secret, the
  counter or other players' data. Moves are checked against the legal list, invariants are checked before commit,
  versions and request ids stop double-spends and replays, and the server RNG is a per-run HMAC stream.
- Six places, eight goods, the bank, the loan shark, the clinic and the pawn shop; patrols with pay, run and
  fight; six random events. Classic and Fair difficulty.
- Shared top-10 lists per difficulty and season (best per player), a separate Bots list for API and agent play,
  a personal best, and past seasons. Admin scores carry an "admin" mark.
- Bots play through the JSON-RPC procedures `streetDealNewRun`, `streetDealGetState` and `streetDealAct`.
- Limits: per-user rate limits on runs and moves, a 2,000-move cap per run, idle runs expire after 7 days, and
  receipts of closed runs are pruned after a day. Failures go to a minimal audit log that never holds the secret.
- Disabled or deleted users' open runs are forfeited and their scores leave the current season.
- Own tables on SQLite, MySQL/MariaDB and PostgreSQL. Bundled OFL fonts; city scenes restyled from public domain
  and CC0 photos (see README credits).
