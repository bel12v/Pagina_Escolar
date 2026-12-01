@echo off
rem El espejo corre oculto (sin ventana) para que no se apague si alguien cierra una consola.
powershell.exe -NoProfile -Command "Start-Process -FilePath 'C:\xampp\mysql\bin\mysqld.exe' -ArgumentList '--defaults-file=C:\xampp\practica_espejeo_auditoria\espejo\my_espejo.ini' -WindowStyle Hidden"
timeout /t 4 >nul
C:\xampp\mysql\bin\mariadb-admin.exe -uroot -h127.0.0.1 -P3307 ping
echo Espejo iniciado en el puerto 3307 (corre oculto). Para apagarlo usa detener_espejo.bat
timeout /t 4 >nul
