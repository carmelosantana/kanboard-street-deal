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
        KEY streetdeal_runs_status_updated (status, updated_at),
        KEY streetdeal_runs_user_status_difficulty (user_id, status, difficulty),
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');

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
        is_admin INT NOT NULL,
        KEY streetdeal_scores_leaderboard (difficulty, ruleset, is_bot, score)
    ) ENGINE=InnoDB CHARSET=utf8mb4');

    $pdo->exec('CREATE TABLE IF NOT EXISTS streetdeal_requests (
        run_id CHAR(32) NOT NULL,
        request_id CHAR(32) NOT NULL,
        response TEXT NOT NULL,
        created_at BIGINT NOT NULL,
        PRIMARY KEY(run_id, request_id),
        KEY streetdeal_requests_created (created_at),
        FOREIGN KEY(run_id) REFERENCES streetdeal_runs(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');
}

function version_2($pdo)
{
    $pdo->exec('ALTER TABLE streetdeal_scores ADD COLUMN lanparty_state VARCHAR(8) NULL');
    $pdo->exec('ALTER TABLE streetdeal_scores ADD COLUMN lanparty_claimed_at BIGINT NULL');
    $pdo->exec('CREATE INDEX streetdeal_scores_lanparty_state ON streetdeal_scores (lanparty_state)');
    $pdo->exec("DELETE FROM settings WHERE `option` = 'streetdeal_lanparty_backfill'");
}
