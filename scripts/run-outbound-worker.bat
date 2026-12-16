@echo off
setlocal
set "APP_ROOT=%~dp0.."
set "PHP_EXE=C:\xampp\php\php.exe"

if not exist "%PHP_EXE%" (
    echo XAMPP PHP was not found at "%PHP_EXE%".
    exit /b 2
)

pushd "%APP_ROOT%"
"%PHP_EXE%" "%APP_ROOT%\cli\worker.php" --once --max=50
set "WORKER_EXIT=%ERRORLEVEL%"
popd
exit /b %WORKER_EXIT%
