<?php

namespace Kanboard\Plugin\StreetDeal\Schema;

const VERSION = 2;

function version_1($pdo)
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS streetdeal_runs (
        id CHAR(32) NOT NULL PRIMARY KEY,
        user_id INT NOT NULL,
        difficulty VARCHAR(32) NOT NULL,
        ruleset VARCHAR(32) NOT NULL,
        status VARCHAR(32) NOT NULL,
        version INT NOT NULL,
        state TEXT NOT NULL,
        rng_secret CHAR(64) NOT NULL,
        rng_counter BIGINT NOT NULL,
        is_bot INT NOT NULL,
        created_at BIGINT NOT NULL,
        updated_at BIGINT NOT NULL,
        finished_at BIGINT NULL,
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )');

    $pdo->exec('CREATE TABLE IF NOT EXISTS streetdeal_scores (
        run_id CHAR(32) NOT NULL UNIQUE,
        user_id INT NOT NULL,
        name VARCHAR(255) NOT NULL,
        difficulty VARCHAR(32) NOT NULL,
        ruleset VARCHAR(32) NOT NULL,
        score BIGINT NOT NULL,
        day INT NOT NULL,
        finished_at BIGINT NOT NULL,
        is_bot INT NOT NULL,
        is_admin INT NOT NULL
    )');

    $pdo->exec('CREATE TABLE IF NOT EXISTS streetdeal_requests (
        run_id CHAR(32) NOT NULL,
        request_id CHAR(32) NOT NULL,
        response TEXT NOT NULL,
        created_at BIGINT NOT NULL,
        PRIMARY KEY(run_id, request_id),
        FOREIGN KEY(run_id) REFERENCES streetdeal_runs(id) ON DELETE CASCADE
    )');

    $pdo->exec('CREATE INDEX IF NOT EXISTS streetdeal_runs_status_updated ON streetdeal_runs (status, updated_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS streetdeal_runs_user_status_difficulty
        ON streetdeal_runs (user_id, status, difficulty)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS streetdeal_requests_created ON streetdeal_requests (created_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS streetdeal_scores_leaderboard
        ON streetdeal_scores (difficulty, ruleset, is_bot, score)');
}

function version_2($pdo)
{
    $resetBackfill = !has_column($pdo, 'streetdeal_scores', 'lanparty_state');
    if ($resetBackfill) {
        $pdo->exec('ALTER TABLE streetdeal_scores ADD COLUMN lanparty_state VARCHAR(8) NULL');
    }
    if (!has_column($pdo, 'streetdeal_scores', 'lanparty_claimed_at')) {
        $pdo->exec('ALTER TABLE streetdeal_scores ADD COLUMN lanparty_claimed_at BIGINT NULL');
    }
    $pdo->exec('CREATE INDEX IF NOT EXISTS streetdeal_scores_lanparty_state ON streetdeal_scores (lanparty_state)');
    if ($resetBackfill) {
        $pdo->exec("DELETE FROM settings WHERE \"option\" = 'streetdeal_lanparty_backfill'");
    }
}

function has_column($pdo, string $table, string $column): bool
{
    foreach ($pdo->query('PRAGMA table_info('.$table.')')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
        if ($row['name'] === $column) {
            return true;
        }
    }

    return false;
}
