@echo off
setlocal

set "PHP_EXE=C:\xampp\php\php.exe"
if defined SMSAPP_PHP_EXE set "PHP_EXE=%SMSAPP_PHP_EXE%"
set "SMSAPP_HOME=%~dp0.."

if not exist "%PHP_EXE%" (
    echo The configured XAMPP PHP CLI executable was not found. 1>&2
    exit /b 2
)

"%PHP_EXE%" "%~dp0..\cli\maintenance.php" --apply
exit /b %ERRORLEVEL%
