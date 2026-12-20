<?php

return [
    // Opens the backups. Without it nobody can, so a copy must be kept away from this server.
    'password' => env('BACKUP_PASSWORD'),

    'folder' => env('BACKUP_FOLDER') ?: storage_path('app/backups'),

    // A second place, away from this disk: a USB disk, a network folder, or a folder a cloud service keeps in step.
    'copy_to' => env('BACKUP_COPY_TO'),

    // An empty database of its own, where the weekly restore test happens.
    'test_database' => env('BACKUP_TEST_DATABASE'),

    // Only needed when mysql and mysqldump are not on the PATH, for example C:/xampp/mysql/bin
    'mysql_folder' => env('BACKUP_MYSQL_FOLDER'),
];
