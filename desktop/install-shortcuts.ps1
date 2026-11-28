# Installs Desktop and Start Menu shortcuts for Mombasa Mall Basement Parking
$ErrorActionPreference = 'Stop'

$desktopDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$exePath = Join-Path $desktopDir 'MombasaMallParking.exe'
$icoPath = Join-Path $desktopDir 'MombasaMallParking.ico'

if (-not (Test-Path $exePath)) {
    throw "Executable not found: $exePath. Run build.ps1 first."
}

$shell = New-Object -ComObject WScript.Shell

$desktopFolder = [Environment]::GetFolderPath('Desktop')
$startMenuPrograms = [Environment]::GetFolderPath('Programs')
$appStartFolder = Join-Path $startMenuPrograms 'Mombasa Mall Parking'

if (-not (Test-Path $appStartFolder)) {
    New-Item -ItemType Directory -Path $appStartFolder -Force | Out-Null
}

function Create-AppShortcut {
    param(
        [string]$ShortcutPath,
        [string]$TargetPath,
        [string]$WorkingDirectory,
        [string]$IconLocation,
        [string]$Description
    )
    $sc = $shell.CreateShortcut($ShortcutPath)
    $sc.TargetPath = $TargetPath
    $sc.WorkingDirectory = $WorkingDirectory
    $sc.IconLocation = $IconLocation
    $sc.Description = $Description
    $sc.Save()
    Write-Host "Created shortcut: $ShortcutPath"
}

$desc = 'Mombasa Mall Basement Parking System - Powered by Dataport.inc (dpinc.top)'
$iconLoc = "$exePath,0"

Create-AppShortcut `
    -ShortcutPath (Join-Path $desktopFolder 'Mombasa Mall Parking.lnk') `
    -TargetPath $exePath `
    -WorkingDirectory $desktopDir `
    -IconLocation $iconLoc `
    -Description $desc

Create-AppShortcut `
    -ShortcutPath (Join-Path $appStartFolder 'Mombasa Mall Parking.lnk') `
    -TargetPath $exePath `
    -WorkingDirectory $desktopDir `
    -IconLocation $iconLoc `
    -Description $desc

$stopScript = Join-Path $desktopDir 'stop-services.vbs'
if (Test-Path $stopScript) {
    Create-AppShortcut `
        -ShortcutPath (Join-Path $appStartFolder 'Stop Parking Services.lnk') `
        -TargetPath 'wscript.exe' `
        -WorkingDirectory $desktopDir `
        -IconLocation 'shell32.dll,27' `
        -Description 'Silently stop Apache and MySQL background services'
    $scStop = $shell.CreateShortcut((Join-Path $appStartFolder 'Stop Parking Services.lnk'))
    $scStop.Arguments = "`"$stopScript`""
    $scStop.Save()
}

Write-Host 'Desktop and Start Menu shortcuts installed successfully.'
