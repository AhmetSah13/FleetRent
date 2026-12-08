<?php

return [

    /*
    | Cron expression for the read-only overdue rentals check (default: hourly).
    */
    'overdue_check_cron' => env('OVERDUE_CHECK_CRON', '0 * * * *'),

    /*
    | Max rental ids included in the structured log summary (keeps log lines small).
    */
    'overdue_log_id_limit' => (int) env('OVERDUE_LOG_ID_LIMIT', 50),

];
