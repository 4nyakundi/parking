@echo off
REM Mombasa Mall Basement Parking - Register 2-Minute Automated Cloud Sync Task
REM Right-click and choose "Run as administrator" to install permanently in Windows Task Scheduler.
setlocal

set "TASK_NAME=MombasaParking_CloudSync"
set "PHP_EXE=C:\xampp\php\php.exe"
set "WORKER=C:\xampp\htdocs\parking\workers\sync_worker.php"

echo ==============================================================
echo  Mombasa Mall Parking - Registering 2-Minute Cloud Sync Task
echo ==============================================================

schtasks /create /tn "%TASK_NAME%" /tr "\"%PHP_EXE%\" -d extension=gd \"%WORKER%\"" /sc minute /mo 2 /ru SYSTEM /rl HIGHEST /f

if errorlevel 1 (
    echo Falling back to current user context...
    schtasks /create /tn "%TASK_NAME%" /tr "\"%PHP_EXE%\" -d extension=gd \"%WORKER%\"" /sc minute /mo 2 /f
)

echo.
echo Verifying task registration:
schtasks /query /tn "%TASK_NAME%" /fo LIST
endlocal
