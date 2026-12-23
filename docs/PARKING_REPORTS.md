# Basement PC parking reports

Run PowerShell from the parking project folder on the basement PC. Update the existing installation with `git pull --ff-only origin main`. Keep the PC on Kenya time with MySQL running and the scheduling user signed in. A locked screen is fine.

Use the existing local parking database and OTP mail configuration. If missing, copy `config/mail.sample.php` to `config/mail.local.php` and fill in the SMTP credentials privately. Never commit that file. The database needs the parking_sessions and visit_destinations tables from the application schema.

## Check before enabling

Run this to preview local counts and test SMTP authentication without sending mail or registering tasks.

```powershell
.\scripts\install_parking_reports.ps1 -CheckOnly
```

Confirm the figures against the basement dashboard. If entries are missing, verify the local database settings. A missing period generates a warning email. Guest counts are named driver visits and destinations are self-reported.

## Enable on one PC

Run the following as the Windows user who stays signed in. This creates or updates the two named tasks for this installation. For another PHP path add `-Php 'D:\xampp\php\php.exe'`.

```powershell
.\scripts\install_parking_reports.ps1
```

Check both next run times. Daily runs at 7 AM for yesterday. Monday at 7 AM also covers the previous Monday through Sunday. Both go to info@mombasamall.co.ke and mombasamall01@gmail.com. The installer sends no report.

After verifying setup, disable **Mombasa Mall Parking daily email** and **Mombasa Mall Parking weekly email** in Task Scheduler on the previous PC before the next run to prevent duplicate emails. Keep the basement tasks enabled.
