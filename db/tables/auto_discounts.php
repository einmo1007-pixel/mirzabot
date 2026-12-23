<?php

return [
    'create' => <<<SQL
        id VARCHAR(32) PRIMARY KEY,
        name VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
        percent TINYINT UNSIGNED NOT NULL DEFAULT 0,
        agent VARCHAR(64) NOT NULL DEFAULT 'allusers',
        panel VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'all',
        product VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'all',
        min_price BIGINT UNSIGNED NOT NULL DEFAULT 0,
        days VARCHAR(64) NOT NULL DEFAULT '[]',
        expires_at INT UNSIGNED NOT NULL DEFAULT 0,
        active TINYINT(1) NOT NULL DEFAULT 1,
        created_at INT UNSIGNED NOT NULL DEFAULT 0
        SQL,
];
