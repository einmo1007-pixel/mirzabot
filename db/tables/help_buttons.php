<?php

return [
    'create' => <<<SQL
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        help_id INT UNSIGNED NOT NULL,
        btn_text VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
        btn_url VARCHAR(2048) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
        sort_order INT UNSIGNED NOT NULL DEFAULT 0,
        INDEX idx_help_id (help_id)
        SQL,
];
