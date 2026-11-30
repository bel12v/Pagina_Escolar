-- Ejecutar en el NODO PRIMARIO (puerto 3306)
CREATE USER IF NOT EXISTS 'repl'@'%' IDENTIFIED BY 'Repl#Cobach2026';
CREATE USER IF NOT EXISTS 'repl'@'localhost' IDENTIFIED BY 'Repl#Cobach2026';
GRANT REPLICATION SLAVE ON *.* TO 'repl'@'%';
GRANT REPLICATION SLAVE ON *.* TO 'repl'@'localhost';
SHOW GRANTS FOR 'repl'@'%';
