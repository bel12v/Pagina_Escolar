# ==========================================================================
#  Practica: Espejeo (replicacion semisincrona GTID) + Auditoria (triggers)
#  Base de datos: cobach_bc  |  Primario: 3306 (XAMPP)  |  Espejo: 3307
# ==========================================================================
$ErrorActionPreference = 'Continue'
$BASE   = 'C:\xampp\practica_espejeo_auditoria'
$BIN    = 'C:\xampp\mysql\bin'
$MYSQL  = "$BIN\mysql.exe"
$ADMIN  = "$BIN\mariadb-admin.exe"
$DUMP   = "$BIN\mariadb-dump.exe"
$INSTDB = "$BIN\mariadb-install-db.exe"
$MYSQLD = "$BIN\mysqld.exe"
$CAP    = "$BASE\capturas"
$LOG    = "$BASE\logs"
$ESPEJO_INI  = "$BASE\espejo\my_espejo.ini"
$ESPEJO_DATA = "$BASE\espejo\data"

$Host.UI.RawUI.WindowTitle = 'Practica Espejeo y Auditoria - cobach_bc'
[Console]::OutputEncoding = [Text.Encoding]::UTF8
$OutputEncoding = New-Object Text.UTF8Encoding $false

Add-Type -AssemblyName System.Drawing
Add-Type -AssemblyName System.Windows.Forms
Add-Type @"
using System; using System.Runtime.InteropServices;
public class W {
  [StructLayout(LayoutKind.Sequential)] public struct RECT { public int L; public int T; public int R; public int B; }
  [DllImport("user32.dll")] public static extern IntPtr GetForegroundWindow();
  [DllImport("user32.dll")] public static extern bool SetForegroundWindow(IntPtr h);
  [DllImport("user32.dll")] public static extern bool ShowWindow(IntPtr h, int c);
  [DllImport("user32.dll")] public static extern bool SetProcessDPIAware();
  [DllImport("user32.dll")] public static extern bool GetWindowRect(IntPtr h, out RECT r);
  [DllImport("kernel32.dll")] public static extern IntPtr GetConsoleWindow();
  [DllImport("dwmapi.dll")] public static extern int DwmGetWindowAttribute(IntPtr h, int a, out RECT r, int s);
}
"@
[W]::SetProcessDPIAware() | Out-Null
Add-Type @"
using System; using System.Runtime.InteropServices;
public class F {
  [StructLayout(LayoutKind.Sequential, CharSet=CharSet.Unicode)]
  public struct CFI { public int cbSize; public int nFont; public short X; public short Y; public int FontFamily; public int FontWeight; [MarshalAs(UnmanagedType.ByValTStr, SizeConst=32)] public string FaceName; }
  [DllImport("kernel32.dll", SetLastError=true)] public static extern IntPtr GetStdHandle(int n);
  [DllImport("kernel32.dll", SetLastError=true)] public static extern bool SetCurrentConsoleFontEx(IntPtr h, bool max, ref CFI f);
}
"@
try { $f = New-Object 'F+CFI'; $f.cbSize = [Runtime.InteropServices.Marshal]::SizeOf($f); $f.X = 0; $f.Y = 12; $f.FontFamily = 54; $f.FontWeight = 400; $f.FaceName = 'Consolas'; [F]::SetCurrentConsoleFontEx([F]::GetStdHandle(-11), $false, [ref]$f) | Out-Null } catch {}
try {
  $raw = $Host.UI.RawUI; $max = $raw.MaxPhysicalWindowSize
  $raw.BufferSize = New-Object System.Management.Automation.Host.Size($max.Width, 3000)
  [W]::ShowWindow([W]::GetConsoleWindow(), 3) | Out-Null
  Start-Sleep -Milliseconds 400
  $max = $raw.MaxPhysicalWindowSize
  $raw.WindowSize = New-Object System.Management.Automation.Host.Size($max.Width, $max.Height)
} catch {}

Start-Transcript -Path ("$LOG\implementacion_{0}.txt" -f (Get-Date -Format 'yyyyMMdd_HHmmss')) | Out-Null

function Captura([string]$nombre, [switch]$Consola) {
  if ($Consola) { [W]::SetForegroundWindow([W]::GetConsoleWindow()) | Out-Null }
  Start-Sleep -Milliseconds 1200
  $h = [W]::GetForegroundWindow(); $r = New-Object 'W+RECT'
  if ([W]::DwmGetWindowAttribute($h, 9, [ref]$r, 16) -ne 0) { [W]::GetWindowRect($h, [ref]$r) | Out-Null }
  $x = $r.L; $y = $r.T; $w = $r.R - $r.L; $hh = $r.B - $r.T
  if ($w -lt 300 -or $hh -lt 200) {
    $b = [System.Windows.Forms.Screen]::PrimaryScreen.Bounds; $x = $b.X; $y = $b.Y; $w = $b.Width; $hh = $b.Height
  }
  $bmp = New-Object System.Drawing.Bitmap($w, $hh)
  $g = [System.Drawing.Graphics]::FromImage($bmp)
  $g.CopyFromScreen($x, $y, 0, 0, $bmp.Size)
  $bmp.Save("$CAP\$nombre.png", [System.Drawing.Imaging.ImageFormat]::Png)
  $g.Dispose(); $bmp.Dispose()
}

function Titulo([string]$n, [string]$t, [string]$d) {
  Clear-Host
  Write-Host ('=' * 110) -ForegroundColor Cyan
  Write-Host (" PASO {0}  |  {1}" -f $n, $t) -ForegroundColor Cyan
  if ($d) { Write-Host (" {0}" -f $d) -ForegroundColor DarkCyan }
  Write-Host ('=' * 110) -ForegroundColor Cyan
}

function Sql([int]$port, [string]$sql, [switch]$Quiet) {
  $nodo = if ($port -eq 3306) { 'PRIMARIO :3306' } else { 'ESPEJO :3307' }
  Write-Host ""
  Write-Host ("MariaDB [{0}] >" -f $nodo) -ForegroundColor Yellow
  $a = @('-uroot', '--host=127.0.0.1', "-P$port", '--default-character-set=utf8mb4', '-t')
  if (-not $Quiet) { $a += '-vvv' }
  $sql | & $MYSQL @a 2>&1 | ForEach-Object { "$_" } | Where-Object { $_ -ne 'Bye' } | Out-Host
}

function Val([int]$port, [string]$sql) {
  ((& $MYSQL -uroot '--host=127.0.0.1' "-P$port" -N -B -e $sql 2>$null) | Out-String).Trim()
}

function Ping([int]$port) { & $ADMIN -uroot '--host=127.0.0.1' "-P$port" ping 2>$null | Out-Null; return ($LASTEXITCODE -eq 0) }

function Fallo([string]$msg) {
  Write-Host ""; Write-Host "ERROR: $msg" -ForegroundColor Red
  Stop-Transcript | Out-Null; Read-Host "Presiona Enter para cerrar"; exit 1
}

# ---------------------------------------------------------------- PASO 0
if (-not (Ping 3306)) { Fallo 'MySQL de XAMPP (puerto 3306) no responde. Dale Start en el XAMPP Control Panel.' }
if ((Val 3306 'SELECT @@log_bin') -ne '1') { Fallo 'El primario no tiene log_bin activo. Reinicia MySQL en XAMPP (Stop y Start) para cargar la nueva configuracion.' }

# ---------------------------------------------------------------- PASO 1
Titulo '1' 'Nodo PRIMARIO configurado (my.ini)' 'server_id=1, binlog en formato ROW, GTID estricto y replicacion semisincrona AFTER_SYNC'
Sql 3306 @"
SELECT @@hostname AS servidor, @@port AS puerto, @@server_id AS server_id, @@log_bin AS log_bin, @@binlog_format AS binlog_format, @@gtid_strict_mode AS gtid_strict, @@log_slave_updates AS log_slave_updates, @@version AS version;
SHOW GLOBAL VARIABLES LIKE 'rpl_semi_sync_master%';
"@
Captura '01_config_primario' -Consola

# ---------------------------------------------------------------- PASO 2
Titulo '2' 'Usuario dedicado para la replicacion (PRIMARIO)' 'sql\01_usuario_replicacion_PRIMARIO.sql'
Sql 3306 (Get-Content "$BASE\sql\01_usuario_replicacion_PRIMARIO.sql" -Raw)
Captura '02_usuario_repl' -Consola

# ---------------------------------------------------------------- PASO 3
Titulo '3' 'Arranque del nodo ESPEJO (segunda instancia MariaDB, puerto 3307)' 'espejo\my_espejo.ini  ->  server_id=2, read_only=ON, relay log y semisincrono (slave)'
if (-not (Test-Path "$ESPEJO_DATA\mysql")) {
  Write-Host "> mariadb-install-db.exe --datadir=$ESPEJO_DATA --port=3307" -ForegroundColor Gray
  & $INSTDB "--datadir=$ESPEJO_DATA" '--port=3307' 2>&1 | ForEach-Object { "$_" } | Select-Object -Last 3 | Out-Host
}
if (-not (Ping 3307)) {
  Write-Host "> mysqld.exe --defaults-file=$ESPEJO_INI" -ForegroundColor Gray
  Start-Process -FilePath $MYSQLD -ArgumentList "--defaults-file=$ESPEJO_INI" -WindowStyle Minimized
  $ok = $false
  for ($i = 0; $i -lt 40; $i++) { Start-Sleep -Milliseconds 750; if (Ping 3307) { $ok = $true; break } }
  if (-not $ok) { Fallo "El espejo no arranco. Revisa $ESPEJO_DATA\espejo_error.log" }
}
Sql 3307 @"
SELECT @@port AS puerto, @@server_id AS server_id, @@read_only AS read_only, @@log_bin AS log_bin, @@gtid_strict_mode AS gtid_strict, @@relay_log AS relay_log, @@version AS version;
SHOW GLOBAL VARIABLES LIKE 'rpl_semi_sync_slave_enabled';
"@
Captura '03_espejo_iniciado' -Consola

# ---------------------------------------------------------------- PASO 4
Titulo '4' 'Copia inicial de cobach_bc y vinculacion del ESPEJO al PRIMARIO por GTID' 'sql\02_vincular_ESPEJO.sql'
$already = Val 3307 "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='cobach_bc'"
$io = (& $MYSQL -uroot '--host=127.0.0.1' -P3307 -e 'SHOW SLAVE STATUS\G' 2>$null | Out-String)
if ($already -eq '1' -and $io -match 'Slave_SQL_Running: Yes') {
  Write-Host 'El espejo ya estaba vinculado; se omite la copia inicial.' -ForegroundColor DarkYellow
} else {
  $pos = Val 3306 'SELECT @@gtid_binlog_pos'
  Write-Host ("Posicion GTID del primario al copiar: '{0}'" -f $pos) -ForegroundColor Green
  $dumpFile = "$LOG\copia_inicial_cobach_bc.sql"
  Write-Host "> mariadb-dump --single-transaction --routines --triggers --databases cobach_bc  (primario)" -ForegroundColor Gray
  & $DUMP -uroot '--host=127.0.0.1' -P3306 --single-transaction --routines --triggers --databases cobach_bc "--result-file=$dumpFile"
  if ($LASTEXITCODE -ne 0) { Fallo 'No se pudo generar la copia inicial.' }
  Write-Host "> mysql (espejo) < copia_inicial_cobach_bc.sql   [sql_log_bin=0]" -ForegroundColor Gray
  cmd /c "$MYSQL -uroot -h127.0.0.1 -P3307 --default-character-set=utf8mb4 `"--init-command=SET SESSION sql_log_bin=0`" < $dumpFile"
  if ($LASTEXITCODE -ne 0) { Fallo 'No se pudo cargar la copia inicial en el espejo.' }
  $vinc = (Get-Content "$BASE\sql\02_vincular_ESPEJO.sql" -Raw) -replace '__GTID_POS__', $pos
  Sql 3307 $vinc
}
Captura '04_vinculo_espejo' -Consola

# ---------------------------------------------------------------- PASO 5
Titulo '5' 'Estado de la replicacion' 'SHOW SLAVE STATUS en el espejo y SHOW SLAVE HOSTS en el primario'
$campos = 'Slave_IO_State|Master_Host|Master_Port|Master_User|Slave_IO_Running|Slave_SQL_Running|Last_IO_Error|Last_SQL_Error|Seconds_Behind_Master|Master_Server_Id|Using_Gtid|Gtid_IO_Pos|Gtid_Slave_Pos|Slave_SQL_Running_State'
for ($i = 0; $i -lt 20; $i++) {
  $st = (& $MYSQL -uroot '--host=127.0.0.1' -P3307 -e 'SHOW SLAVE STATUS\G' 2>&1 | Out-String)
  if ($st -match 'Slave_IO_Running: Yes' -and $st -match 'Slave_SQL_Running: Yes') { break }
  Start-Sleep -Seconds 1
}
Write-Host ""
Write-Host "MariaDB [ESPEJO :3307] > SHOW SLAVE STATUS\G      (campos principales)" -ForegroundColor Yellow
($st -split "`r?`n") | Where-Object { $_ -match "^\s*($campos):" } | Out-Host
Sql 3306 'SHOW SLAVE HOSTS;'
Captura '05_estado_replicacion' -Consola

# ---------------------------------------------------------------- PASO 6
Titulo '6' 'Prueba del espejeo' 'Se inserta un grupo en el PRIMARIO y se consulta en el ESPEJO'
Sql 3306 @"
INSERT INTO cobach_bc.grupos (nombre, grado, salon) VALUES ('6to C', '6to Semest', 'C-303');
SELECT * FROM cobach_bc.grupos;
"@
Start-Sleep -Seconds 2
Sql 3307 'SELECT * FROM cobach_bc.grupos;'
Captura '06_prueba_espejeo' -Consola

# ---------------------------------------------------------------- PASO 7
Titulo '7' 'Verificacion de la replicacion SEMISINCRONA' 'Rpl_semi_sync_master_status = ON y Rpl_semi_sync_master_clients >= 1'
for ($i = 0; $i -lt 10; $i++) { if ((Val 3306 "SELECT VARIABLE_VALUE FROM information_schema.GLOBAL_STATUS WHERE VARIABLE_NAME='RPL_SEMI_SYNC_MASTER_STATUS'") -eq 'ON') { break }; Start-Sleep -Seconds 1 }
Sql 3306 @"
SHOW GLOBAL STATUS LIKE 'Rpl_semi_sync_master_status';
SHOW GLOBAL STATUS LIKE 'Rpl_semi_sync_master_clients';
SHOW GLOBAL STATUS LIKE 'Rpl_semi_sync_master_yes_tx';
"@
Sql 3307 "SHOW GLOBAL STATUS LIKE 'Rpl_semi_sync_slave_status';"
Captura '07_semisincrono' -Consola

# ---------------------------------------------------------------- PASO 8
Titulo '8' 'Herramienta de AUDITORIA: tabla bitacora_cambios y disparadores' 'sql\03_auditoria_PRIMARIO.sql (se crea en el primario y se replica al espejo)'
Sql 3306 (Get-Content "$BASE\sql\03_auditoria_PRIMARIO.sql" -Raw) -Quiet
Start-Sleep -Seconds 2
Sql 3306 @"
DESCRIBE cobach_bc.bitacora_cambios;
SELECT TRIGGER_NAME, ACTION_TIMING, EVENT_MANIPULATION, EVENT_OBJECT_TABLE FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = 'cobach_bc' ORDER BY EVENT_OBJECT_TABLE, TRIGGER_NAME;
"@
Sql 3307 "SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = 'cobach_bc' ORDER BY EVENT_OBJECT_TABLE, TRIGGER_NAME;"
Captura '08_auditoria_triggers' -Consola

# ---------------------------------------------------------------- PASO 9
Titulo '9' 'Pruebas de auditoria en el PRIMARIO' 'sql\04_pruebas_auditoria_PRIMARIO.sql (INSERT / UPDATE / DELETE)'
Sql 3306 (Get-Content "$BASE\sql\04_pruebas_auditoria_PRIMARIO.sql" -Raw)
Captura '09_pruebas_auditoria' -Consola

$q = "SELECT id, tabla_afectada, operacion, valor_anterior, valor_nuevo, usuario, DATE_FORMAT(instante, '%H:%i:%s') AS hora FROM cobach_bc.bitacora_cambios ORDER BY id;"
Titulo '10' 'Bitacora de cambios en el PRIMARIO' 'Cada operacion quedo registrada con valor anterior, valor nuevo, usuario y fecha/hora'
Sql 3306 $q
Captura '10_bitacora_primario' -Consola

Start-Sleep -Seconds 2
Titulo '11' 'Bitacora de cambios en el ESPEJO' 'Los registros de auditoria tambien se replicaron al nodo espejo'
Sql 3307 $q
Sql 3307 "SELECT COUNT(*) AS registros_en_espejo FROM cobach_bc.bitacora_cambios;"
Sql 3306 "SELECT COUNT(*) AS registros_en_primario FROM cobach_bc.bitacora_cambios;"
Captura '11_bitacora_espejo' -Consola

# limpieza del grupo de prueba (tambien se replica)
Sql 3306 "DELETE FROM cobach_bc.grupos WHERE nombre = '6to C' AND salon = 'C-303';" -Quiet

# ---------------------------------------------------------------- PASO 12 (phpMyAdmin)
Titulo '12' 'Evidencia en phpMyAdmin' 'Se abriran 3 pestanas en tu navegador. No muevas el mouse mientras se toman las capturas.'
Start-Sleep -Seconds 2
Start-Process 'http://localhost/phpmyadmin/index.php?route=/server/replication&server=1'
Start-Sleep -Seconds 9
Captura '12_phpmyadmin_replicacion_primario'
Start-Process 'http://localhost/phpmyadmin/index.php?route=/server/replication&server=2'
Start-Sleep -Seconds 9
Captura '13_phpmyadmin_replicacion_espejo'
Start-Process 'http://localhost/phpmyadmin/index.php?route=/sql&server=2&db=cobach_bc&table=bitacora_cambios&pos=0'
Start-Sleep -Seconds 9
Captura '14_phpmyadmin_bitacora_espejo'

[W]::SetForegroundWindow([W]::GetConsoleWindow()) | Out-Null
Clear-Host
Write-Host ('=' * 110) -ForegroundColor Green
Write-Host ' LISTO. Espejeo y auditoria implementados.' -ForegroundColor Green
Write-Host " Capturas en: $CAP" -ForegroundColor Green
Write-Host ' El espejo queda corriendo en una ventana minimizada (puerto 3307).' -ForegroundColor Green
Write-Host ('=' * 110) -ForegroundColor Green
Stop-Transcript | Out-Null
Read-Host 'Presiona Enter para cerrar'
