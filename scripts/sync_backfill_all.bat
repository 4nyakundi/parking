@echo off
REM Mombasa Mall Basement Parking - Full Records Backfill to Cloud Mirror
setlocal
set "PHP_EXE=C:\xampp\php\php.exe"
set "WORKER=C:\xampp\htdocs\parking\workers\sync_worker.php"

echo ==============================================================
echo  Mombasa Mall Parking - Full Cloud Sync Backfill
echo ==============================================================
"%PHP_EXE%" "%WORKER%" --drain --batch=300 --max-batches=200
echo.
echo Backfill run completed.
endlocal
