@echo off
REM ====================================================================
REM Mombasa Mall Basement Parking - Automated Database Backup Script
REM Preserves permanent daily database snapshots on local storage and E:\ParkingBackups.
REM ====================================================================
setlocal

set "MYSQLDUMP=C:\xampp\mysql\bin\mysqldump.exe"
set "DB_USER=root"
set "DB_PASS="
set "DB_NAME=mombasam_parking"

set "BACKUP_DIR_LOCAL=C:\xampp\htdocs\parking\storage\backups"
set "BACKUP_DIR_PRIMARY=E:\ParkingBackups"

for /f "delims=" %%T in ('powershell -NoProfile -Command "Get-Date -Format yyyy-MM-dd_HHmmss"') do set "STAMP=%%T"
set "FILENAME=parking_%STAMP%.sql"

if not exist "%BACKUP_DIR_LOCAL%" mkdir "%BACKUP_DIR_LOCAL%"
if not exist "%BACKUP_DIR_PRIMARY%" mkdir "%BACKUP_DIR_PRIMARY%"

echo [%date% %time%] Starting mysqldump for %DB_NAME%...

if "%DB_PASS%"=="" (
    "%MYSQLDUMP%" -u %DB_USER% --routines --triggers --single-transaction %DB_NAME% > "%BACKUP_DIR_LOCAL%\%FILENAME%"
) else (
    "%MYSQLDUMP%" -u %DB_USER% -p%DB_PASS% --routines --triggers --single-transaction %DB_NAME% > "%BACKUP_DIR_LOCAL%\%FILENAME%"
)

if exist "%BACKUP_DIR_LOCAL%\%FILENAME%" (
    echo Backup successful: %BACKUP_DIR_LOCAL%\%FILENAME%
    if exist "%BACKUP_DIR_PRIMARY%" (
        copy /Y "%BACKUP_DIR_LOCAL%\%FILENAME%" "%BACKUP_DIR_PRIMARY%\%FILENAME%" >nul
        echo Mirrored permanent copy to %BACKUP_DIR_PRIMARY%\%FILENAME%
    )
) else (
    echo ERROR: Backup file failed to generate! Check disk space or MySQL credentials.
    exit /b 1
)

echo [%date% %time%] Backup completed successfully.
endlocal
exit /b 0
