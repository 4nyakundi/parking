' Silently stops Apache and MySQL background services with no console popups
Dim sh
Set sh = CreateObject("WScript.Shell")
sh.Run "C:\xampp\apache\bin\pv.exe -f -k httpd.exe -q", 0, True
sh.Run "taskkill /F /IM httpd.exe", 0, True
sh.Run "C:\xampp\mysql\bin\mysqladmin.exe -u root shutdown", 0, True
sh.Run "taskkill /F /IM mysqld.exe", 0, True
