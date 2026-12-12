<?php
/**
 * Copy this file to config.php (same folder) and fill in your MySQL database.
 * config.php is in .gitignore: never commit real credentials.
 */
return [
    'dsn'      => 'mysql:host=127.0.0.1;port=3306;dbname=athm_sandbox;charset=utf8mb4',
    'user'     => 'athm_sandbox',
    'password' => '',
    // Shown by GET / so a visitor can find the documentation (the GitHub repository).
    'docs_url' => '',
];
