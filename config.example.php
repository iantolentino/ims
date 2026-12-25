<?php
// Copy this file to config.php and fill in your database. config.php is never put in Git.
return [
    'host' => '127.0.0.1',
    'port' => 3306,
    'database' => 'ims',
    'username' => 'ims',
    'password' => '',
    // Optional, for a live server: a second user with all rights, used only for setup, updates and restores.
    // Then the user above needs only SELECT, INSERT, UPDATE, DELETE and TRIGGER. See docs/deploy.md.
    'update_username' => '',
    'update_password' => '',
    'privacy_contact' => '', // shown on the privacy notice: who to ask, for example an office email address
];
