@echo off
setlocal
echo Starting GCH HIMS on PHP 8.4 (project-only)...
call "%~dp0hmis-php.cmd" "%~dp0artisan" serve %*
exit /b %ERRORLEVEL%
