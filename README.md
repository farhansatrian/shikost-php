# SHIKOST (雫) — Shared Kost Cashflow for the SHIZUKU Ecosystem

**SHIKOST (雫)** is a lightweight, multi-kost shared treasury web app built with **zero-dependency Native PHP 8.1+ and SQLite**, designed to deploy directly on cPanel / Apache shared hosting (`https://shikost.sitezet.com`) with 100% **`SHIZUKU ID`** ecosystem integration and 1:1 **SHIKAS (雫)** visual & UX parity.

---

## Core Design & Architecture

- **1:1 SHIKAS / SHIZUKU Aesthetic**: Full-screen pink watercolor backdrop, subtle pure-CSS ambient raindrops, sharp `0px` RPG Visual Novel double-border frames, vivid watercolor band strips, and `Cormorant Garamond · Barlow Condensed · Plus Jakarta Sans · JetBrains Mono` typography.
- **Calm 3-Tab Navigation (`MinimalNav`)**:
  - **`HOME`** (`BERANDA`) — Serene editorial landing with centered SHIZUKU artwork, quiet bottom footer, instant **Guest Local Sandbox Preview** before login, and clean Create/Join Kost onboarding for signed-in users.
  - **`CASHFLOW`** (`KAS KOST`) — Side-by-side **Kost Liquid Vessel** (2x DPR canvas with live dues water level, ripples & splash bursts) and RPG Status & Command Panel, **Residents & Dues Strip** (with 1-tap `Pay` & streaks), **Pockets Strip**, auto-hiding **Pending Reimburse Strip**, **SHIZUKU VN Dialogue Box**, and unified **Kost Ledger**.
  - **`ANALYTICS`** (`ANALITIK`) — 4-card **Period Cash Statement** (`Opening + Inflow − Outflow = Closing`), pure-SVG multi-month **Cashflow Trend Chart**, custom-colored **Expense Category Breakdown**, **Monthly Budget Liquid Bars**, and **Balance Reconciliation**.
- **1:1 `SHIZUKU ID` AuthModal & Right Slide-Over `AccountPanel`**:
  - Identical `SHIZUKU ID // 雫` AuthModal (`SIGN IN | REGISTER`, Google OAuth via SHIZUKU Hub, email/password form with Eye show/hide toggle, `#shizuku_token=` callback exchange).
  - Slide-over `AccountPanel` containing identity card, multi-kost switcher, Kost Management modal (`Members & Roles`, `Invite & Queue`, `Settings`, `Audit Log`), SHIZUKU Ecosystem switcher, RPG `ON | OFF` preferences (`Privacy Mode`, `Ambient Rain`, `Cycle Start Day`), CSV export, and 1-click **Copy WhatsApp Recap**.
- **Bilingual Static UI (`EN | ID`, Default `EN`)**: Static interface text switches cleanly between English and Indonesian, while user-editable dynamic items (Categories, Pockets, Kost Name, Resident Names, Split Bill Titles, Notes) stay plain editable strings seeded in English.

---

## Shared Kost Financial System & Accounting Integrity

- **Multi-Tenant Multi-Kost**: One `SHIZUKU ID` can create or belong to multiple kosts with strict server-side tenant scoping (`kost_id`).
- **Role Matrix & Recording Policies**:
  - Roles: `HOST`, `CO_HOST`, `MEMBER` (plus 1-click promote/demote & host transfer).
  - Join Policies: `AUTO_JOIN` (instant join via invite code or `/join/CODE` direct link) or `APPROVAL_REQUIRED` (Host/Co-Host approval queue).
  - Recording Modes: `EQUAL_ACCESS` (all active residents record directly with audit trail) or `TREASURER_MANAGED` (regular members submit `PENDING` entries for Host/Co-Host confirmation).
- **Zero Double-Counting Accounting**:
  - **Actual Cash Balance** = sum of confirmed `cash_movements`.
  - **Operating Expense** = confirmed `DIRECT_CASH` + `MEMBER_ADVANCE` expenses.
  - **Reimbursement Disbursement** (`REIMBURSEMENT_PAYOUT`) deducts actual cash and lowers liability without adding a second operating expense.
- **Multi-Pockets & Internal Transfers**: Support 1 default cash pocket or multiple pockets (`DAILY` / `RESERVE`) with internal pocket-to-pocket transfers that keep total kost cash & operating expenses invariant.
- **Monthly Dues + Per-Resident Custom Tiers + Split Bills**: Dynamic tariff history (`effective_from_period`), **optional per-resident custom monthly dues & tier labels** (e.g., `No PC Rp170.000`, `Light PC Rp190.000`, `Frequent PC Rp200.000`) that protect paid history, partial payments, anti-overpayment guard, flexible `cycleStartDay` (`1–28`), and subset Split Bills (`SPLIT_TOTAL` or `PER_MEMBER`).
- **Auditable Void, CSV Security & Concurrency**: All financial writes run in SQLite `BEGIN IMMEDIATE` transactions with idempotency keys; CSV exports include UTF-8 BOM and OWASP spreadsheet formula-injection neutralization.

---

## Local Development

1. Configure `.env` from `.env.example`:
   ```env
   APP_ENV=development
   PUBLIC_BASE_URL=http://127.0.0.1:8089
   SHIZUKU_API_URL=http://127.0.0.1:8088
   SHIZUKU_PUBLIC_URL=http://127.0.0.1:8088
   SHIKAS_PUBLIC_URL=https://shikas.sitezet.com
   DATABASE_PATH=data/shikost.db
   AUTH_SECRET=replace-with-random-64-char-hex
   COOKIE_SECURE=false
   ```
2. Start local PHP server:
   ```bash
   php -S 127.0.0.1:8089 index.php
   ```
3. Run automated verification (syntax lint + 85 accounting/security assertions):
   ```bash
   find . -maxdepth 4 -name '*.php' -not -path './data/*' -print0 | xargs -0 -n1 php -l
   php tests/run_tests.php
   ```

---

## cPanel Shared Hosting Deployment (`shikost.sitezet.com`)

1. Upload and extract `deploy-bundles/shikost-php-cpanel.zip` into the subdomain document root.
2. Create `.env` from `.env.example` with `APP_ENV=production`, `COOKIE_SECURE=true`, strong `AUTH_SECRET`, and `SHIZUKU_API_URL=https://shizuku.sitezet.com`.
3. Ensure `data/` is writable by PHP (`0755`/`0775`) — SQLite schema and additive migrations run automatically on first request.
4. Verify `GET https://shikost.sitezet.com/api/health` returns `{"status":"ok","app":"shikost-php","version":"2.0.0"}`.
