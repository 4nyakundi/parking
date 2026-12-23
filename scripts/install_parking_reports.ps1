param(
    [string]$Php = 'C:\xampp\php\php.exe',
    [switch]$CheckOnly
)
$ErrorActionPreference = 'Stop'
$report = Join-Path $PSScriptRoot 'parking_email.php'
if ((Get-TimeZone).Id -ne 'E. Africa Standard Time') {
    throw 'Set Windows to East Africa time before installing the 7 AM schedule.'
}
foreach ($period in 'daily','weekly') {
    & $Php $report $period
    if ($LASTEXITCODE -ne 0) { throw "Check the database and PHP settings for the $period report." }
}
& $Php (Join-Path $PSScriptRoot 'check_security_mail.php')
if ($LASTEXITCODE -ne 0) { throw 'Check config/mail.local.php and the SMTP connection.' }
if ($CheckOnly) { return }

$settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -WakeToRun
foreach ($period in 'daily','weekly') {
    $name = "Mombasa Mall Parking $period email"
    $trigger = if ($period -eq 'daily') {
        New-ScheduledTaskTrigger -Daily -At 7am
    } else {
        New-ScheduledTaskTrigger -Weekly -DaysOfWeek Monday -At 7am
    }
    $action = New-ScheduledTaskAction -Execute $Php -Argument ('"{0}" {1} --send' -f $report,$period) -WorkingDirectory $PSScriptRoot
    Register-ScheduledTask -TaskName $name -Action $action -Trigger $trigger -Settings $settings -Force | Out-Null
    Get-ScheduledTaskInfo -TaskName $name | Select-Object TaskName, NextRunTime
}
