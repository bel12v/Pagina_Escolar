@echo off
start "Espejo MariaDB 3307" /MIN C:\xampp\mysql\bin\mysqld.exe --defaults-file=C:\xampp\practica_espejeo_auditoria\espejo\my_espejo.ini
echo Espejo iniciado en el puerto 3307 (ventana minimizada).
timeout /t 3 >nul
