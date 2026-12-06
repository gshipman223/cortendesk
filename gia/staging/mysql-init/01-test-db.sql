-- Modified by GIA Consulting: test database for the PHPUnit run (name must end in _test).
CREATE DATABASE IF NOT EXISTS cortendesk1x_test;
CREATE USER IF NOT EXISTS 'cortendesk_test'@'%' IDENTIFIED BY 'cortendesk_test';
GRANT ALL ON cortendesk1x_test.* TO 'cortendesk_test'@'%';
