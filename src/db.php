<?php
declare(strict_types=1);

$GLOBALS['__shikost_pdo'] = null;

function db_reset_connection(): void
{
    $GLOBALS['__shikost_pdo'] = null;
}

function db(): PDO
{
    if ($GLOBALS['__shikost_pdo'] instanceof PDO) {
        return $GLOBALS['__shikost_pdo'];
    }

    $path = db_file_path();
    if ($path !== ':memory:') {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
    }

    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 5,
    ]);

    $pdo->exec('PRAGMA busy_timeout = 5000;');
    $pdo->exec('PRAGMA foreign_keys = ON;');

    // Use WAL when supported; fall back gracefully on shared-hosting NFS mounts
    if ($path !== ':memory:') {
        try {
            $pdo->exec('PRAGMA journal_mode = WAL;');
        } catch (Throwable) {
            try {
                $pdo->exec('PRAGMA journal_mode = DELETE;');
            } catch (Throwable) {
            }
        }
    }

    shikost_ensure_schema($pdo);
    $GLOBALS['__shikost_pdo'] = $pdo;
    return $pdo;
}

/**
 * Executes a financial mutation inside an explicit SQLite BEGIN IMMEDIATE transaction
 * to serialize concurrent writers and prevent race conditions / over-settlement.
 */
function db_transaction_immediate(callable $fn): mixed
{
    $pdo = db();
    $alreadyInTx = $pdo->inTransaction();
    if (!$alreadyInTx) {
        $pdo->exec('BEGIN IMMEDIATE');
    }
    try {
        $result = $fn($pdo);
        if (!$alreadyInTx && $pdo->inTransaction()) {
            $pdo->exec('COMMIT');
        }
        return $result;
    } catch (Throwable $e) {
        if (!$alreadyInTx && $pdo->inTransaction()) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable) {
            }
        }
        throw $e;
    }
}

function shikost_ensure_schema(PDO $pdo): void
{
    $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS "users" (
    "id" TEXT NOT NULL PRIMARY KEY,
    "shizuku_user_id" TEXT NOT NULL UNIQUE,
    "email" TEXT NOT NULL UNIQUE,
    "display_name" TEXT NOT NULL,
    "created_at" TEXT NOT NULL,
    "updated_at" TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS "kosts" (
    "id" TEXT NOT NULL PRIMARY KEY,
    "name" TEXT NOT NULL,
    "cash_account_name" TEXT NOT NULL DEFAULT 'DANA Kas Kost',
    "cash_provider" TEXT NOT NULL DEFAULT 'DANA',
    "monthly_dues_default" INTEGER NOT NULL DEFAULT 150000,
    "join_policy" TEXT NOT NULL DEFAULT 'AUTO_JOIN' CHECK ("join_policy" IN ('AUTO_JOIN', 'APPROVAL_REQUIRED')),
    "invite_code" TEXT NOT NULL UNIQUE,
    "invite_enabled" INTEGER NOT NULL DEFAULT 1,
    "currency_code" TEXT NOT NULL DEFAULT 'IDR',
    "created_by_user_id" TEXT NOT NULL,
    "created_at" TEXT NOT NULL,
    "updated_at" TEXT NOT NULL,
    FOREIGN KEY ("created_by_user_id") REFERENCES "users" ("id") ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS "kost_members" (
    "id" TEXT NOT NULL PRIMARY KEY,
    "kost_id" TEXT NOT NULL,
    "user_id" TEXT NOT NULL,
    "display_name" TEXT NOT NULL,
    "role" TEXT NOT NULL DEFAULT 'MEMBER' CHECK ("role" IN ('HOST', 'CO_HOST', 'MEMBER')),
    "joined_at" TEXT NOT NULL,
    "left_at" TEXT,
    "created_at" TEXT NOT NULL,
    "updated_at" TEXT NOT NULL,
    UNIQUE ("kost_id", "user_id"),
    FOREIGN KEY ("kost_id") REFERENCES "kosts" ("id") ON DELETE CASCADE,
    FOREIGN KEY ("user_id") REFERENCES "users" ("id") ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS "kost_join_requests" (
    "id" TEXT NOT NULL PRIMARY KEY,
    "kost_id" TEXT NOT NULL,
    "user_id" TEXT NOT NULL,
    "display_name" TEXT NOT NULL,
    "email" TEXT NOT NULL,
    "status" TEXT NOT NULL DEFAULT 'PENDING' CHECK ("status" IN ('PENDING', 'APPROVED', 'REJECTED')),
    "decided_by_member_id" TEXT,
    "decided_at" TEXT,
    "created_at" TEXT NOT NULL,
    FOREIGN KEY ("kost_id") REFERENCES "kosts" ("id") ON DELETE CASCADE,
    FOREIGN KEY ("user_id") REFERENCES "users" ("id") ON DELETE CASCADE,
    FOREIGN KEY ("decided_by_member_id") REFERENCES "kost_members" ("id") ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS "contribution_policies" (
    "id" TEXT NOT NULL PRIMARY KEY,
    "kost_id" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "amount_per_member" INTEGER NOT NULL CHECK ("amount_per_member" > 0),
    "effective_from_period" TEXT NOT NULL,
    "effective_to_period" TEXT,
    "is_active" INTEGER NOT NULL DEFAULT 1,
    "created_at" TEXT NOT NULL,
    "updated_at" TEXT NOT NULL,
    FOREIGN KEY ("kost_id") REFERENCES "kosts" ("id") ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS "contribution_charges" (
    "id" TEXT NOT NULL PRIMARY KEY,
    "kost_id" TEXT NOT NULL,
    "member_id" TEXT NOT NULL,
    "policy_id" TEXT,
    "period" TEXT NOT NULL,
    "kind" TEXT NOT NULL DEFAULT 'REGULAR' CHECK ("kind" IN ('REGULAR', 'ADDITIONAL')),
    "sequence" INTEGER NOT NULL DEFAULT 1,
    "title" TEXT NOT NULL,
    "amount" INTEGER NOT NULL CHECK ("amount" > 0),
    "allocated_amount" INTEGER NOT NULL DEFAULT 0 CHECK ("allocated_amount" >= 0),
    "status" TEXT NOT NULL DEFAULT 'UNPAID' CHECK ("status" IN ('UNPAID', 'PARTIALLY_PAID', 'PAID', 'CANCELLED')),
    "paid_at" TEXT,
    "idempotency_key" TEXT UNIQUE,
    "created_at" TEXT NOT NULL,
    "updated_at" TEXT NOT NULL,
    UNIQUE ("kost_id", "member_id", "period", "kind", "sequence"),
    FOREIGN KEY ("kost_id") REFERENCES "kosts" ("id") ON DELETE CASCADE,
    FOREIGN KEY ("member_id") REFERENCES "kost_members" ("id") ON DELETE RESTRICT,
    FOREIGN KEY ("policy_id") REFERENCES "contribution_policies" ("id") ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS "payments" (
    "id" TEXT NOT NULL PRIMARY KEY,
    "kost_id" TEXT NOT NULL,
    "member_id" TEXT NOT NULL,
    "amount" INTEGER NOT NULL CHECK ("amount" > 0),
    "status" TEXT NOT NULL DEFAULT 'CONFIRMED' CHECK ("status" IN ('PENDING', 'CONFIRMED', 'REJECTED')),
    "paid_at" TEXT NOT NULL,
    "paid_date" TEXT NOT NULL,
    "confirmed_at" TEXT,
    "idempotency_key" TEXT NOT NULL UNIQUE,
    "note" TEXT,
    "recorded_by_member_id" TEXT,
    "created_at" TEXT NOT NULL,
    FOREIGN KEY ("kost_id") REFERENCES "kosts" ("id") ON DELETE CASCADE,
    FOREIGN KEY ("member_id") REFERENCES "kost_members" ("id") ON DELETE RESTRICT,
    FOREIGN KEY ("recorded_by_member_id") REFERENCES "kost_members" ("id") ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS "payment_allocations" (
    "id" TEXT NOT NULL PRIMARY KEY,
    "kost_id" TEXT NOT NULL,
    "payment_id" TEXT NOT NULL,
    "charge_id" TEXT NOT NULL,
    "amount" INTEGER NOT NULL CHECK ("amount" > 0),
    "created_at" TEXT NOT NULL,
    UNIQUE ("payment_id", "charge_id"),
    FOREIGN KEY ("kost_id") REFERENCES "kosts" ("id") ON DELETE CASCADE,
    FOREIGN KEY ("payment_id") REFERENCES "payments" ("id") ON DELETE CASCADE,
    FOREIGN KEY ("charge_id") REFERENCES "contribution_charges" ("id") ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS "expense_categories" (
    "id" TEXT NOT NULL PRIMARY KEY,
    "kost_id" TEXT NOT NULL,
    "slug" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "is_active" INTEGER NOT NULL DEFAULT 1,
    "sort_order" INTEGER NOT NULL DEFAULT 0,
    "created_at" TEXT NOT NULL,
    "updated_at" TEXT NOT NULL,
    UNIQUE ("kost_id", "slug"),
    FOREIGN KEY ("kost_id") REFERENCES "kosts" ("id") ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS "expenses" (
    "id" TEXT NOT NULL PRIMARY KEY,
    "kost_id" TEXT NOT NULL,
    "category_id" TEXT NOT NULL,
    "title" TEXT NOT NULL,
    "amount" INTEGER NOT NULL CHECK ("amount" > 0),
    "funding_source" TEXT NOT NULL CHECK ("funding_source" IN ('DIRECT_CASH', 'MEMBER_ADVANCE')),
    "status" TEXT NOT NULL DEFAULT 'CONFIRMED' CHECK ("status" IN ('PENDING', 'CONFIRMED', 'REJECTED')),
    "advanced_by_member_id" TEXT,
    "recorded_by_member_id" TEXT,
    "expense_date" TEXT NOT NULL,
    "confirmed_at" TEXT,
    "idempotency_key" TEXT NOT NULL UNIQUE,
    "note" TEXT,
    "created_at" TEXT NOT NULL,
    "updated_at" TEXT NOT NULL,
    FOREIGN KEY ("kost_id") REFERENCES "kosts" ("id") ON DELETE CASCADE,
    FOREIGN KEY ("category_id") REFERENCES "expense_categories" ("id") ON DELETE RESTRICT,
    FOREIGN KEY ("advanced_by_member_id") REFERENCES "kost_members" ("id") ON DELETE RESTRICT,
    FOREIGN KEY ("recorded_by_member_id") REFERENCES "kost_members" ("id") ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS "reimbursements" (
    "id" TEXT NOT NULL PRIMARY KEY,
    "kost_id" TEXT NOT NULL,
    "expense_id" TEXT NOT NULL UNIQUE,
    "beneficiary_member_id" TEXT NOT NULL,
    "total_amount" INTEGER NOT NULL CHECK ("total_amount" > 0),
    "settled_amount" INTEGER NOT NULL DEFAULT 0 CHECK ("settled_amount" >= 0),
    "status" TEXT NOT NULL DEFAULT 'OUTSTANDING' CHECK ("status" IN ('OUTSTANDING', 'PARTIALLY_SETTLED', 'SETTLED', 'CANCELLED')),
    "created_at" TEXT NOT NULL,
    "updated_at" TEXT NOT NULL,
    FOREIGN KEY ("kost_id") REFERENCES "kosts" ("id") ON DELETE CASCADE,
    FOREIGN KEY ("expense_id") REFERENCES "expenses" ("id") ON DELETE RESTRICT,
    FOREIGN KEY ("beneficiary_member_id") REFERENCES "kost_members" ("id") ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS "reimbursement_payouts" (
    "id" TEXT NOT NULL PRIMARY KEY,
    "kost_id" TEXT NOT NULL,
    "reimbursement_id" TEXT NOT NULL,
    "amount" INTEGER NOT NULL CHECK ("amount" > 0),
    "paid_at" TEXT NOT NULL,
    "paid_date" TEXT NOT NULL,
    "recorded_by_member_id" TEXT,
    "idempotency_key" TEXT NOT NULL UNIQUE,
    "note" TEXT,
    "created_at" TEXT NOT NULL,
    FOREIGN KEY ("kost_id") REFERENCES "kosts" ("id") ON DELETE CASCADE,
    FOREIGN KEY ("reimbursement_id") REFERENCES "reimbursements" ("id") ON DELETE RESTRICT,
    FOREIGN KEY ("recorded_by_member_id") REFERENCES "kost_members" ("id") ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS "cash_movements" (
    "id" TEXT NOT NULL PRIMARY KEY,
    "kost_id" TEXT NOT NULL,
    "direction" TEXT NOT NULL CHECK ("direction" IN ('IN', 'OUT')),
    "category" TEXT NOT NULL CHECK ("category" IN ('OPENING_BALANCE', 'CONTRIBUTION_PAYMENT', 'DIRECT_EXPENSE', 'REIMBURSEMENT_PAYOUT', 'ADJUSTMENT')),
    "amount" INTEGER NOT NULL CHECK ("amount" > 0),
    "status" TEXT NOT NULL DEFAULT 'CONFIRMED' CHECK ("status" IN ('PENDING', 'CONFIRMED', 'REJECTED')),
    "occurred_at" TEXT NOT NULL,
    "occurred_date" TEXT NOT NULL,
    "description" TEXT NOT NULL,
    "actor_member_id" TEXT,
    "payment_id" TEXT UNIQUE,
    "expense_id" TEXT UNIQUE,
    "reimbursement_payout_id" TEXT UNIQUE,
    "idempotency_key" TEXT NOT NULL UNIQUE,
    "created_at" TEXT NOT NULL,
    FOREIGN KEY ("kost_id") REFERENCES "kosts" ("id") ON DELETE CASCADE,
    FOREIGN KEY ("actor_member_id") REFERENCES "kost_members" ("id") ON DELETE SET NULL,
    FOREIGN KEY ("payment_id") REFERENCES "payments" ("id") ON DELETE RESTRICT,
    FOREIGN KEY ("expense_id") REFERENCES "expenses" ("id") ON DELETE RESTRICT,
    FOREIGN KEY ("reimbursement_payout_id") REFERENCES "reimbursement_payouts" ("id") ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS "monthly_budgets" (
    "id" TEXT NOT NULL PRIMARY KEY,
    "kost_id" TEXT NOT NULL,
    "period" TEXT NOT NULL,
    "total_amount" INTEGER NOT NULL DEFAULT 0 CHECK ("total_amount" >= 0),
    "note" TEXT,
    "updated_by_member_id" TEXT,
    "created_at" TEXT NOT NULL,
    "updated_at" TEXT NOT NULL,
    UNIQUE ("kost_id", "period"),
    FOREIGN KEY ("kost_id") REFERENCES "kosts" ("id") ON DELETE CASCADE,
    FOREIGN KEY ("updated_by_member_id") REFERENCES "kost_members" ("id") ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS "monthly_budget_allocations" (
    "id" TEXT NOT NULL PRIMARY KEY,
    "kost_id" TEXT NOT NULL,
    "monthly_budget_id" TEXT NOT NULL,
    "category_id" TEXT NOT NULL,
    "amount" INTEGER NOT NULL CHECK ("amount" >= 0),
    "note" TEXT,
    "created_at" TEXT NOT NULL,
    "updated_at" TEXT NOT NULL,
    UNIQUE ("monthly_budget_id", "category_id"),
    FOREIGN KEY ("kost_id") REFERENCES "kosts" ("id") ON DELETE CASCADE,
    FOREIGN KEY ("monthly_budget_id") REFERENCES "monthly_budgets" ("id") ON DELETE CASCADE,
    FOREIGN KEY ("category_id") REFERENCES "expense_categories" ("id") ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS "audit_logs" (
    "id" TEXT NOT NULL PRIMARY KEY,
    "kost_id" TEXT NOT NULL,
    "actor_member_id" TEXT,
    "actor_name" TEXT,
    "action" TEXT NOT NULL,
    "entity_type" TEXT NOT NULL,
    "entity_id" TEXT NOT NULL,
    "summary" TEXT NOT NULL,
    "metadata_json" TEXT,
    "created_at" TEXT NOT NULL,
    FOREIGN KEY ("kost_id") REFERENCES "kosts" ("id") ON DELETE CASCADE,
    FOREIGN KEY ("actor_member_id") REFERENCES "kost_members" ("id") ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS "idx_kost_members_user" ON "kost_members"("user_id", "left_at");
CREATE INDEX IF NOT EXISTS "idx_kost_members_kost" ON "kost_members"("kost_id", "left_at");
CREATE INDEX IF NOT EXISTS "idx_join_req_kost_status" ON "kost_join_requests"("kost_id", "status");
CREATE INDEX IF NOT EXISTS "idx_policies_kost_period" ON "contribution_policies"("kost_id", "effective_from_period");
CREATE INDEX IF NOT EXISTS "idx_charges_kost_period" ON "contribution_charges"("kost_id", "period", "status");
CREATE INDEX IF NOT EXISTS "idx_payments_kost_member" ON "payments"("kost_id", "member_id", "status");
CREATE INDEX IF NOT EXISTS "idx_expenses_kost_date" ON "expenses"("kost_id", "expense_date", "status");
CREATE INDEX IF NOT EXISTS "idx_reimb_kost_status" ON "reimbursements"("kost_id", "status");
CREATE INDEX IF NOT EXISTS "idx_cm_kost_date" ON "cash_movements"("kost_id", "status", "occurred_date", "occurred_at");
CREATE INDEX IF NOT EXISTS "idx_audit_kost_created" ON "audit_logs"("kost_id", "created_at");

CREATE TABLE IF NOT EXISTS "kost_pockets" (
    "id" TEXT NOT NULL PRIMARY KEY,
    "kost_id" TEXT NOT NULL,
    "name" TEXT NOT NULL,
    "role" TEXT NOT NULL DEFAULT 'DAILY' CHECK ("role" IN ('DAILY', 'RESERVE')),
    "is_default" INTEGER NOT NULL DEFAULT 0,
    "sort_order" INTEGER NOT NULL DEFAULT 0,
    "created_at" TEXT NOT NULL,
    "updated_at" TEXT NOT NULL,
    FOREIGN KEY ("kost_id") REFERENCES "kosts" ("id") ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS "pocket_transfers" (
    "id" TEXT NOT NULL PRIMARY KEY,
    "kost_id" TEXT NOT NULL,
    "from_pocket_id" TEXT NOT NULL,
    "to_pocket_id" TEXT NOT NULL,
    "amount" INTEGER NOT NULL CHECK ("amount" > 0),
    "occurred_date" TEXT NOT NULL,
    "note" TEXT,
    "actor_member_id" TEXT,
    "created_at" TEXT NOT NULL,
    FOREIGN KEY ("kost_id") REFERENCES "kosts" ("id") ON DELETE CASCADE,
    FOREIGN KEY ("from_pocket_id") REFERENCES "kost_pockets" ("id") ON DELETE RESTRICT,
    FOREIGN KEY ("to_pocket_id") REFERENCES "kost_pockets" ("id") ON DELETE RESTRICT,
    FOREIGN KEY ("actor_member_id") REFERENCES "kost_members" ("id") ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS "idx_pockets_kost" ON "kost_pockets"("kost_id", "sort_order");
CREATE INDEX IF NOT EXISTS "idx_transfers_kost_date" ON "pocket_transfers"("kost_id", "occurred_date");
SQL);

    // Safe additive column migrations for existing v1 SQLite databases
    shikost_ensure_column($pdo, 'kosts', 'cycle_start_day', 'INTEGER NOT NULL DEFAULT 1');
    shikost_ensure_column($pdo, 'kosts', 'access_mode', "TEXT NOT NULL DEFAULT 'EQUAL_ACCESS'");
    shikost_ensure_column($pdo, 'kosts', 'payment_info', "TEXT NOT NULL DEFAULT ''");
    shikost_ensure_column($pdo, 'kost_members', 'custom_dues_amount', 'INTEGER');
    shikost_ensure_column($pdo, 'kost_members', 'dues_tier_label', "TEXT NOT NULL DEFAULT ''");
    shikost_ensure_column($pdo, 'expense_categories', 'color', "TEXT NOT NULL DEFAULT '#745bc7'");
    shikost_ensure_column($pdo, 'cash_movements', 'pocket_id', 'TEXT');
}

function shikost_ensure_column(PDO $pdo, string $table, string $column, string $definition): void
{
    $cols = $pdo->query('PRAGMA table_info("' . $table . '")')->fetchAll();
    foreach ($cols as $c) {
        if (($c['name'] ?? '') === $column) {
            return;
        }
    }
    $pdo->exec('ALTER TABLE "' . $table . '" ADD COLUMN "' . $column . '" ' . $definition);
}
