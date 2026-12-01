# ==========================================================================
#  INSTALADOR DEL ESPEJO (un solo doble clic en INSTALAR_ESPEJO.bat)
#  Primario: MariaDB de XAMPP en 3306  |  Espejo: segunda instancia en 3307
#  Se puede ejecutar varias veces: lo que ya esta hecho se omite.
# ==========================================================================
$ErrorActionPreference = 'Continue'
$XAMPP   = 'C:\xampp'
$BIN     = "$XAMPP\mysql\bin"
$MYSQL   = "$BIN\mysql.exe"
$ADMIN   = "$BIN\mariadb-admin.exe"
$DUMP    = "$BIN\mariadb-dump.exe"
$INSTDB  = "$BIN\mariadb-install-db.exe"
$MYSQLD  = "$BIN\mysqld.exe"
$MYINI   = "$BIN\my.ini"
$PMACFG  = "$XAMPP\phpMyAdmin\config.inc.php"
$ORIGEN  = $PSScriptRoot
$BASE    = "$XAMPP\practica_espejeo_auditoria"
$ESPEJO_INI  = "$BASE\espejo\my_espejo.ini"
$ESPEJO_DATA = "$BASE\espejo\data"
$LOG     = "$BASE\logs"

$Host.UI.RawUI.WindowTitle = 'Instalar espejo MariaDB (3307)'

function Paso([string]$n, [string]$t) { Write-Host ''; Write-Host ("[{0}] {1}" -f $n, $t) -ForegroundColor Cyan }
function Ok([string]$t)   { Write-Host "    OK  $t" -ForegroundColor Green }
function Info([string]$t) { Write-Host "    ..  $t" -ForegroundColor Gray }
function Fallo([string]$msg) {
  Write-Host ''; Write-Host "ERROR: $msg" -ForegroundColor Red
  Write-Host ''; Read-Host 'Presiona Enter para cerrar'; exit 1
}
function Ping([int]$port) { & $ADMIN -uroot '--host=127.0.0.1' "--port=$port" ping 2>$null | Out-Null; return ($LASTEXITCODE -eq 0) }
function Val([int]$port, [string]$sql) { ((& $MYSQL -uroot '--host=127.0.0.1' "--port=$port" -N -B -e $sql 2>$null) | Out-String).Trim() }
function SqlArchivo([int]$port, [string]$sql) {
  $sql | & $MYSQL -uroot '--host=127.0.0.1' "--port=$port" --default-character-set=utf8mb4 2>&1 | ForEach-Object { "    $_" } | Out-Host
}
function Esperar([scriptblock]$cond, [int]$seg) {
  for ($i = 0; $i -lt ($seg * 2); $i++) { if (& $cond) { return $true }; Start-Sleep -Milliseconds 500 }
  return $false
}
function PuertoOcupado([int]$port) { [bool](Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue) }

Write-Host ('=' * 78) -ForegroundColor Cyan
Write-Host ' INSTALADOR DEL ESPEJO - cobach_bc  (primario 3306 -> espejo 3307)' -ForegroundColor Cyan
Write-Host ' No cierres esta ventana hasta que diga LISTO.' -ForegroundColor Cyan
Write-Host ('=' * 78) -ForegroundColor Cyan

# --------------------------------------------------------------------- 1
Paso '1/7' 'Revisando XAMPP'
foreach ($f in $MYSQL, $ADMIN, $DUMP, $INSTDB, $MYSQLD, $MYINI) { if (-not (Test-Path $f)) { Fallo "No se encontro $f. XAMPP debe estar instalado en C:\xampp." } }
$svc = Get-Service -Name 'MySQL*' -ErrorAction SilentlyContinue | Where-Object { $_.Status -eq 'Running' }
if ($svc) { Fallo ("Hay otro servicio MySQL corriendo ({0}). Detenlo en services.msc y vuelve a ejecutar." -f ($svc.Name -join ', ')) }
Ok 'XAMPP encontrado en C:\xampp'

# --------------------------------------------------------------------- 2
Paso '2/7' 'Copiando archivos a C:\xampp\practica_espejeo_auditoria'
New-Item -ItemType Directory -Force "$BASE\espejo", "$BASE\sql", $LOG | Out-Null
Get-ChildItem $ORIGEN -File | Copy-Item -Destination $BASE -Force
Copy-Item "$ORIGEN\sql\*" "$BASE\sql" -Force
Copy-Item "$ORIGEN\espejo\my_espejo.ini" "$BASE\espejo" -Force
Ok 'Archivos copiados'

# --------------------------------------------------------------------- 3
Paso '3/7' 'Configurando el primario (my.ini)'
$ini = [IO.File]::ReadAllText($MYINI)
if ($ini -match 'ESPEJEO - NODO PRIMARIO') {
  Ok 'my.ini ya tenia la configuracion del espejeo'
} else {
  Copy-Item $MYINI "$MYINI.antes_del_espejo" -Force
  $bloque = (Get-Content "$ORIGEN\primario_my.ini.txt" | Where-Object { $_ -notmatch '^# (Agregar|justo)' }) -join "`r`n"
  $lineas = [Collections.Generic.List[string]]($ini -split "`r?`n")
  $iMysqld = -1; $iServer = -1
  for ($i = 0; $i -lt $lineas.Count; $i++) {
    if ($lineas[$i] -match '^\s*\[mysqld\]\s*$') { $iMysqld = $i; continue }
    if ($iMysqld -ge 0 -and $lineas[$i] -match '^\s*\[') { break }
    if ($iMysqld -ge 0 -and $lineas[$i] -match '^\s*server[-_]id\s*=') { $iServer = $i; break }
  }
  if ($iMysqld -lt 0) { Fallo 'my.ini no tiene la seccion [mysqld].' }
  if ($iServer -ge 0) {
    $lineas[$iServer] = 'server-id=1'
    $lineas.Insert($iServer + 1, $bloque)
  } else {
    $lineas.Insert($iMysqld + 1, "server-id=1`r`n$bloque")
  }
  [IO.File]::WriteAllText($MYINI, ($lineas -join "`r`n"))
  Ok 'Bloque agregado a my.ini (respaldo: my.ini.antes_del_espejo)'
}

# reiniciar / arrancar el primario para que tome la configuracion
if (Ping 3306) {
  if ((Val 3306 'SELECT 1') -ne '1') { Fallo 'MySQL responde pero no deja entrar como root sin contrasena.' }
  if ((Val 3306 'SELECT @@log_bin') -ne '1') {
    Info 'Reiniciando MySQL del primario para cargar la configuracion...'
    & $ADMIN -uroot '--host=127.0.0.1' --port=3306 shutdown 2>$null
    if (-not (Esperar { -not (PuertoOcupado 3306) } 60)) { Fallo 'MySQL no se detuvo. Dale Stop en XAMPP y vuelve a ejecutar.' }
    Start-Sleep -Seconds 2
  }
}
if (-not (Ping 3306)) {
  if (PuertoOcupado 3306) { Fallo 'Otro programa usa el puerto 3306.' }
  Info 'Arrancando MySQL del primario (puerto 3306)...'
  Start-Process -FilePath $MYSQLD -ArgumentList "--defaults-file=$MYINI", '--standalone' -WindowStyle Hidden
  if (-not (Esperar { Ping 3306 } 60)) { Fallo 'MySQL no arranco. Abre XAMPP y revisa el log de MySQL.' }
}
if ((Val 3306 'SELECT @@log_bin') -ne '1') { Fallo 'El primario sigue sin log_bin. Revisa C:\xampp\mysql\bin\my.ini' }
if ((Val 3306 "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='cobach_bc'") -ne '1') {
  Fallo 'No existe la base cobach_bc en el primario. Importala en phpMyAdmin y vuelve a ejecutar.'
}
Ok 'Primario en 3306 con binlog, GTID y semisincrono activos'

# --------------------------------------------------------------------- 4
Paso '4/7' 'Registrando el espejo en phpMyAdmin'
if (-not (Test-Path $PMACFG)) {
  Info 'No se encontro config.inc.php de phpMyAdmin; se omite.'
} else {
  $pma = [IO.File]::ReadAllText($PMACFG)
  if ($pma -match "'3307'") {
    Ok 'phpMyAdmin ya tenia el servidor espejo'
  } else {
    Copy-Item $PMACFG "$PMACFG.antes_del_espejo" -Force
    $srv = @"
/*
 * Practica de espejeo: nombres de los servidores
 */
`$cfg['Servers'][1]['verbose'] = 'Primario MariaDB (3306)';
`$i++;
`$cfg['Servers'][`$i]['verbose'] = 'Espejo MariaDB (3307)';
`$cfg['Servers'][`$i]['auth_type'] = 'config';
`$cfg['Servers'][`$i]['user'] = 'root';
`$cfg['Servers'][`$i]['password'] = '';
`$cfg['Servers'][`$i]['extension'] = 'mysqli';
`$cfg['Servers'][`$i]['AllowNoPassword'] = true;
`$cfg['Servers'][`$i]['host'] = '127.0.0.1';
`$cfg['Servers'][`$i]['port'] = '3307';
`$cfg['Servers'][`$i]['connect_type'] = 'tcp';

"@
    $marca = [regex]::Match($pma, '/\*\s*\r?\n\s*\*\s*End of servers configuration')
    if ($marca.Success) { $pma = $pma.Insert($marca.Index, $srv) }
    elseif ($pma -match '\?>\s*$') { $pma = $pma -replace '\?>\s*$', "$srv?>`r`n" }
    else { $pma = $pma + "`r`n" + $srv }
    [IO.File]::WriteAllText($PMACFG, $pma)
    Ok 'Servidor "Espejo MariaDB (3307)" agregado (respaldo: config.inc.php.antes_del_espejo)'
  }
}

# --------------------------------------------------------------------- 5
Paso '5/7' 'Creando y arrancando el espejo (puerto 3307)'
if (-not (Test-Path "$ESPEJO_DATA\mysql")) {
  Info 'Creando la instancia del espejo (primera vez)...'
  & $INSTDB "--datadir=$ESPEJO_DATA" '--port=3307' 2>&1 | Out-Null
  if (-not (Test-Path "$ESPEJO_DATA\mysql")) { Fallo 'No se pudo crear la instancia del espejo.' }
}
if (-not (Ping 3307)) {
  if (PuertoOcupado 3307) { Fallo 'Otro programa usa el puerto 3307.' }
  Start-Process -FilePath $MYSQLD -ArgumentList "--defaults-file=$ESPEJO_INI" -WindowStyle Hidden
  if (-not (Esperar { Ping 3307 } 60)) { Fallo "El espejo no arranco. Revisa $ESPEJO_DATA\espejo_error.log" }
}
Ok 'Espejo corriendo en 3307'

# --------------------------------------------------------------------- 6
Paso '6/7' 'Copiando cobach_bc al espejo y vinculandolo al primario (GTID)'
$yaEsta = Val 3307 "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='cobach_bc'"
$st = (& $MYSQL -uroot '--host=127.0.0.1' --port=3307 -e 'SHOW SLAVE STATUS\G' 2>$null | Out-String)
if ($yaEsta -eq '1' -and $st -match 'Slave_IO_Running: Yes' -and $st -match 'Slave_SQL_Running: Yes') {
  Ok 'El espejo ya estaba vinculado y replicando; no se vuelve a copiar'
} else {
  SqlArchivo 3306 (Get-Content "$BASE\sql\01_usuario_replicacion_PRIMARIO.sql" -Raw) | Out-Null
  & $MYSQL -uroot '--host=127.0.0.1' --port=3307 -e 'STOP SLAVE;' 2>$null
  $pos = Val 3306 'SELECT @@gtid_binlog_pos'
  Info "Posicion GTID del primario: '$pos'"
  $dumpFile = "$LOG\copia_inicial_cobach_bc.sql"
  & $DUMP -uroot '--host=127.0.0.1' --port=3306 --single-transaction --routines --triggers --add-drop-database --databases cobach_bc "--result-file=$dumpFile"
  if ($LASTEXITCODE -ne 0) { Fallo 'No se pudo copiar cobach_bc del primario.' }
  cmd /c "`"$MYSQL`" -uroot -h127.0.0.1 -P3307 --default-character-set=utf8mb4 `"--init-command=SET SESSION sql_log_bin=0`" < `"$dumpFile`""
  if ($LASTEXITCODE -ne 0) { Fallo 'No se pudo cargar la copia en el espejo.' }
  $vinc = (Get-Content "$BASE\sql\02_vincular_ESPEJO.sql" -Raw) -replace '__GTID_POS__', $pos
  SqlArchivo 3307 $vinc
  Ok 'Copia cargada y espejo vinculado'
}

# --------------------------------------------------------------------- 7
Paso '7/7' 'Verificando la replicacion'
$okRep = Esperar {
  $s = (& $MYSQL -uroot '--host=127.0.0.1' --port=3307 -e 'SHOW SLAVE STATUS\G' 2>$null | Out-String)
  ($s -match 'Slave_IO_Running: Yes') -and ($s -match 'Slave_SQL_Running: Yes')
} 30
$st = (& $MYSQL -uroot '--host=127.0.0.1' --port=3307 -e 'SHOW SLAVE STATUS\G' 2>$null | Out-String)
($st -split "`r?`n") | Where-Object { $_ -match '^\s*(Slave_IO_Running|Slave_SQL_Running|Seconds_Behind_Master|Last_IO_Error|Last_SQL_Error|Using_Gtid):' } | ForEach-Object { "    $_" } | Out-Host
if (-not $okRep) { Fallo 'La replicacion no quedo en Yes / Yes. Manda captura de esta ventana.' }
Esperar { (Val 3306 "SELECT VARIABLE_VALUE FROM information_schema.GLOBAL_STATUS WHERE VARIABLE_NAME='RPL_SEMI_SYNC_MASTER_STATUS'") -eq 'ON' } 15 | Out-Null
Info ("Semisincrono en el primario: " + (Val 3306 "SELECT VARIABLE_VALUE FROM information_schema.GLOBAL_STATUS WHERE VARIABLE_NAME='RPL_SEMI_SYNC_MASTER_STATUS'"))

Write-Host ''
Write-Host ('=' * 78) -ForegroundColor Green
Write-Host ' LISTO. El espejo esta funcionando.' -ForegroundColor Green
Write-Host '  - Primario: puerto 3306   - Espejo: puerto 3307 (corre oculto, sin ventana)' -ForegroundColor Green
Write-Host '  - Apagar espejo:  C:\xampp\practica_espejeo_auditoria\detener_espejo.bat' -ForegroundColor Green
Write-Host '  - Prender espejo: C:\xampp\practica_espejeo_auditoria\iniciar_espejo.bat' -ForegroundColor Green
Write-Host ('=' * 78) -ForegroundColor Green
if (-not $env:ESPEJO_SIN_NAVEGADOR) { Start-Process 'http://localhost/phpmyadmin/' }
Read-Host 'Presiona Enter para cerrar'
