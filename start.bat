@echo off
rem Sets up the database, then starts the background jobs and the web server.
rem Start MySQL in the XAMPP Control Panel first.
setlocal
cd /d "%~dp0"

if not exist vendor call composer install || goto :failed
if not exist .env (
    copy .env.example .env >nul
    php artisan key:generate || goto :failed
)
rem Creates the database if it is missing.
php artisan migrate --seed --force || goto :failed

start "Background jobs" cmd /k php artisan schedule:work
echo Open http://localhost:8000
php artisan serve --no-reload --port=8000
goto :eof

:failed
echo.
echo Setup did not finish. Is MySQL running in XAMPP, and does DB_PORT in .env match its port?
pause
exit /b 1
