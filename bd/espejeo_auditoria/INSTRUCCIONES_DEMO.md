# Instrucciones: instalar el espejo y hacer la demostración

## Antes de empezar
- XAMPP instalado en `C:\xampp` (MariaDB 10.x).
- La base **`cobach_bc`** importada en phpMyAdmin. Si no existe, el instalador avisa y se detiene.
- En el **XAMPP Control Panel**, **Apache** y **MySQL** en verde (Start).

## Parte 1 · Bajar los cambios de Git (una sola vez)
Abrir una terminal (Git Bash, CMD o PowerShell) en la carpeta del proyecto:

```
cd C:\xampp\htdocs\Pagina_Escolar
git fetch origin
git checkout espejeo-auditoria
git pull origin espejeo-auditoria
```

> Si `git checkout` dice que hay cambios sin guardar, primero hacer `git stash`, luego repetir el checkout.

## Parte 2 · Instalar el espejo (doble clic, una sola vez)
1. Abrir la carpeta `C:\xampp\htdocs\Pagina_Escolar\bd\espejeo_auditoria`.
2. **Doble clic en `INSTALAR_ESPEJO.bat`**.
3. Se abre una ventana azul con 7 pasos. No cerrarla hasta que diga **LISTO** (1–2 minutos).
   - Si Windows pregunta por el **firewall** para `mysqld`, se puede dar *Cancelar*: todo corre en `127.0.0.1`.
4. Al terminar, se abre phpMyAdmin en el navegador. Presionar Enter para cerrar la ventana.

El instalador hace todo solo:
- Copia los archivos a `C:\xampp\practica_espejeo_auditoria`.
- Agrega la configuración del primario a `my.ini` (con respaldo `my.ini.antes_del_espejo`) y reinicia MySQL.
- Registra el espejo en phpMyAdmin (con respaldo `config.inc.php.antes_del_espejo`).
- Crea el espejo en el puerto 3307, le copia `cobach_bc` y lo vincula al primario.

Si sale un **ERROR** en rojo, leer el mensaje: dice qué hacer. Se puede volver a ejecutar el `.bat` las veces que sea; lo que ya está hecho se salta.

## Parte 3 · El día de la presentación
1. En XAMPP: **Start** en Apache y MySQL.
2. Doble clic en **`C:\xampp\practica_espejeo_auditoria\iniciar_espejo.bat`**.
   El espejo corre **oculto** (sin ventana), así que no se apaga por cerrar algo sin querer.
3. Abrir **dos pestañas** en el navegador con `http://localhost/phpmyadmin/`:
   - **Pestaña 1 = Primario (3306)**: se queda como abre.
   - **Pestaña 2 = Espejo (3307)**: en la página de inicio, en *Servidor actual*, elegir **Espejo MariaDB (3307)**.
4. En cada paso, usar la pestaña **SQL** de la pestaña indicada.

> Si phpMyAdmin no abre, escribir la dirección completa `http://127.0.0.1/phpmyadmin/` o probar en ventana de incógnito.

## Parte 4 · Guion de la demostración

### Paso 1 · La réplica está funcionando
**Pestaña 2 (Espejo):**
```sql
SHOW SLAVE STATUS;
```
Decir: *"El espejo está conectado al primario"*. Señalar las columnas:
- `Slave_IO_Running = Yes`: recibe los cambios.
- `Slave_SQL_Running = Yes`: los aplica.
- `Seconds_Behind_Master = 0`: está al día.
- `Using_Gtid = Slave_Pos`: usa GTID.

### Paso 2 · Es semisíncrona
**Pestaña 1 (Primario):**
```sql
SHOW STATUS LIKE 'Rpl_semi_sync_master_%';
```
Decir: *"`status = ON` y `clients = 1`: el primario no confirma una escritura hasta que el espejo la recibe, así que no se pierden datos"*.

### Paso 3 · Antes del cambio
**Pestaña 2 (Espejo):**
```sql
SELECT * FROM cobach_bc.calificaciones
WHERE alumno_id = 7 AND materia_id = 1 AND unidad = 1;
```
Decir: *"Este registro todavía no existe"*. Regresa 0 filas.

### Paso 4 · Escribir en el primario
**Pestaña 1 (Primario):**
```sql
INSERT INTO cobach_bc.calificaciones (alumno_id, materia_id, unidad, calificacion)
VALUES (7, 1, 1, 8.50);
```

### Paso 5 · Aparece en el espejo ⭐
**Pestaña 2 (Espejo):** volver a ejecutar la consulta del Paso 3.
Decir: *"El registro ya está en el espejo y nadie lo escribió ahí: se replicó solo"*.

### Al terminar · Limpiar (fuera de la demostración)
**Pestaña 1 (Primario):**
```sql
DELETE FROM cobach_bc.calificaciones
WHERE alumno_id = 7 AND materia_id = 1 AND unidad = 1;
```
El borrado también se replica al espejo. Si no se limpia, la próxima vez el Paso 3 ya no regresa 0 filas.

## Reglas importantes
- ⚠️ **Nunca escribir (INSERT / UPDATE / DELETE) en la Pestaña 2 (Espejo).** Como se entra con `root`, el espejo lo permite, pero descompone la réplica.
- Si en la demo el espejo dice *"No se puede establecer una conexión"*: volver a ejecutar `iniciar_espejo.bat` y recargar con F5. El espejo se pone al día solo.
- Para apagar el espejo al final: `C:\xampp\practica_espejeo_auditoria\detener_espejo.bat`.
- Si te preguntan *"¿y si se cae el espejo?"*: el primario sigue funcionando; la primera escritura espera 10 s y luego continúa. Al prender el espejo, se pone al día solo.
