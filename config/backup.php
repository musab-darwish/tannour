<?php

/*
 * Backups of the bakery's data: the database and the uploaded logo, in
 * one zip file a day. Nothing leaves the server unless `copy_to` is set,
 * so it works the same on a local server in the bakery and online.
 */
return [

    /*
     * The mysqldump program (it comes with MySQL and MariaDB). A full path
     * when it is not on the PATH, e.g. C:\xampp\mysql\bin\mysqldump.exe.
     */
    'mysqldump' => env('BACKUP_MYSQLDUMP', 'mysqldump'),

    /*
     * Folder on the private disk (storage/app/private) for the backups.
     */
    'directory' => 'backups',

    /*
     * A second folder to copy every backup to: a USB drive, another disk,
     * a network folder. Strongly advised: a backup on the same disk as the
     * database is lost with it. Empty means no copy.
     */
    'copy_to' => env('BACKUP_COPY_TO'),

    /*
     * Backups older than this many days are deleted, here and in copy_to.
     */
    'keep_days' => (int) env('BACKUP_KEEP_DAYS', 30),

    /*
     * When the daily backup runs (the scheduler must be running).
     */
    'daily_at' => env('BACKUP_DAILY_AT', '23:30'),

    /*
     * The home page warns the owner when the latest backup is older.
     */
    'stale_after_hours' => 36,

];
