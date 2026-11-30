-- Ejecutar en el NODO ESPEJO (puerto 3307)
-- __GTID_POS__ se reemplaza por la posicion GTID del primario al momento de copiar los datos
STOP SLAVE;
RESET MASTER;
SET GLOBAL gtid_slave_pos = '__GTID_POS__';
CHANGE MASTER TO
  MASTER_HOST = '127.0.0.1',
  MASTER_PORT = 3306,
  MASTER_USER = 'repl',
  MASTER_PASSWORD = 'Repl#Cobach2026',
  MASTER_USE_GTID = slave_pos;
SET GLOBAL read_only = ON;
START SLAVE;
