@echo off
C:\xampp\mysql\bin\mariadb-admin.exe -uroot -h127.0.0.1 -P3307 shutdown
echo Espejo detenido.
timeout /t 3 >nul
