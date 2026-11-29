<?php

namespace Kanboard\Plugin\StreetDeal\Schema;

const VERSION = 1;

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
        is_admin INT NOT NULL
    ) ENGINE=InnoDB CHARSET=utf8mb4');

    $pdo->exec('CREATE TABLE IF NOT EXISTS streetdeal_requests (
        run_id CHAR(32) NOT NULL,
        request_id CHAR(32) NOT NULL,
        response TEXT NOT NULL,
        created_at BIGINT NOT NULL,
        PRIMARY KEY(run_id, request_id)
    ) ENGINE=InnoDB CHARSET=utf8mb4');
}
