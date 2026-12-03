# Windows Scheduled Tasks

Run these in separate tasks using `C:\xampp\php\php.exe`:

- Every minute: `C:\xampp\htdocs\sagipalert1\sagipalert\scripts\process_assignment_timeouts.php`
- Daily at 02:00: `C:\xampp\htdocs\sagipalert1\sagipalert\scripts\purge_location_history.php`
- Daily at 02:15: `C:\xampp\htdocs\sagipalert1\sagipalert\scripts\mask_reporter_phones.php`
- Every 5 minutes in production: health check endpoint or `C:\xampp\htdocs\sagipalert1\sagipalert\scripts\health_check.php`

Use a service account with read/write access to the project, and restrict write access to `storage/` and PostgreSQL credentials. Do not expose `.env`, SQL migrations, or `storage/` through Apache.
