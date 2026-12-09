@echo off
title Mombasa Mall Cloud Sync Daemon (Every 2 Minutes)
set "PHP=C:\xampp\php\php.exe"
set "PROJECT=C:\xampp\htdocs\parking"

:loop
echo [%date% %time%] Starting 2-Minute Cloud Sync Daemon...
"%PHP%" -d extension=gd "%PROJECT%\workers\cloud_sync_daemon.php"
echo [%date% %time%] Cloud Sync Daemon exited. Restarting in 10 seconds...
timeout /t 10 /nobreak >nul
goto loop
