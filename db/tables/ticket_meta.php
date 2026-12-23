<?php

return [
    'create' => <<<SQL
        tracking VARCHAR(100) PRIMARY KEY,
        subject VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
        media LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
        reactions VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '[]',
        updated_at INT UNSIGNED NOT NULL DEFAULT 0
        SQL,
];
