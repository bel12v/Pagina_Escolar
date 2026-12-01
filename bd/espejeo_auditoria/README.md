# Espejeo y auditoría — cobach_bc (MariaDB / XAMPP)

Práctica de Tópicos de Bases de Datos: **espejeo** con replicación semisíncrona basada en GTID
(primario en el puerto 3306 y espejo de solo lectura en el 3307) y **auditoría** con una tabla
`bitacora_cambios` y disparadores sobre `calificaciones`, `usuarios` y `reinscripciones`.

## Contenido

| Archivo | Para qué sirve |
|---|---|
| `primario_my.ini.txt` | Bloque que se agrega al `my.ini` de XAMPP (nodo primario) |
| `espejo/my_espejo.ini` | Configuración del nodo espejo (puerto 3307, `server_id=2`, `read_only`, filtro `cobach_bc.%`) |
| `sql/01_usuario_replicacion_PRIMARIO.sql` | Usuario `repl` para la replicación |
| `sql/02_vincular_ESPEJO.sql` | `CHANGE MASTER` del espejo al primario por GTID |
| `sql/03_auditoria_PRIMARIO.sql` | Tabla `bitacora_cambios` y los 5 disparadores |
| `sql/04_pruebas_auditoria_PRIMARIO.sql` | Pruebas de INSERT / UPDATE / DELETE (dejan los datos igual) |
| `INSTALAR_ESPEJO.bat` + `instalar_espejo.ps1` | **Solo espejo, todo automático** (copia, `my.ini`, phpMyAdmin, espejo). Ver `INSTRUCCIONES_DEMO.md` |
| `INSTRUCCIONES_DEMO.md` | Pasos para un compañero: git, instalación con doble clic y guion de la demo |
| `implementar.ps1` + `IMPLEMENTAR.bat` | Ejecuta todo en orden y guarda capturas de evidencia |
| `iniciar_espejo.bat` / `detener_espejo.bat` | Prender y apagar el espejo |
| `phpmyadmin_servidor_espejo.txt` | (Opcional) registrar el espejo en phpMyAdmin |

## Requisitos

- XAMPP con MariaDB 10.11 y la base `cobach_bc` importada en el puerto 3306.
- Ningún otro MySQL usando el puerto 3306 ni el 3307 (por ejemplo, detener el servicio `MySQL80`).

## Instalación

1. Copiar esta carpeta a **`C:\xampp\practica_espejeo_auditoria`** (los scripts usan esa ruta).
2. Agregar el bloque de `primario_my.ini.txt` a `C:\xampp\mysql\bin\my.ini` y reiniciar MySQL en XAMPP (Stop / Start).
3. (Opcional) Agregar el servidor espejo a phpMyAdmin con `phpmyadmin_servidor_espejo.txt`.
4. Doble clic en `IMPLEMENTAR.bat` y no mover nada hasta que diga **LISTO**.
   Crea el espejo, copia `cobach_bc`, vincula la réplica, crea la auditoría, hace las pruebas
   y guarda las capturas en `capturas\`.
5. Si Windows pregunta por el firewall para `mysqld`, se puede cancelar: todo corre en `127.0.0.1`.

## Uso diario

- El primario se prende desde XAMPP; el espejo con `iniciar_espejo.bat`.
- Con el espejo apagado, la primera escritura del primario espera 10 s y después continúa en modo asíncrono.
  Al prender el espejo se pone al día solo y vuelve el modo semisíncrono.
- Consultar la auditoría:
  ```sql
  SELECT * FROM cobach_bc.bitacora_cambios ORDER BY id DESC;
  ```
- Verificar la réplica (en el espejo):
  ```sql
  SHOW SLAVE STATUS\G   -- Slave_IO_Running y Slave_SQL_Running deben estar en Yes
  ```

## Notas

- El espejo replica solo `cobach_bc` (`replicate_wild_do_table = cobach_bc.%`). Sin ese filtro, los cambios
  que phpMyAdmin guarda en su base interna `phpmyadmin` detienen la réplica.
- El espejo no tiene activado el semisíncrono de maestro porque no tiene réplicas propias; si se promueve a
  primario, hay que activarlo (`rpl_semi_sync_master_enabled = ON`) y quitarle `read_only`.
- La contraseña del usuario `repl` es de práctica local; cámbiala si el espejo va a otra máquina.
