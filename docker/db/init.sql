-- Runs once, when the MariaDB volume is first created. Gives the app user its test database.
CREATE DATABASE IF NOT EXISTS payments_test;
GRANT ALL PRIVILEGES ON payments_test.* TO 'payments'@'%';
FLUSH PRIVILEGES;
