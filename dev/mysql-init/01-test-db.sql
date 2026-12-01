-- Separate database for the backend test suite
CREATE DATABASE IF NOT EXISTS lanmon_test;
GRANT ALL PRIVILEGES ON lanmon_test.* TO 'lanmon'@'%';
FLUSH PRIVILEGES;
