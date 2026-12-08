-- Apply once to existing databases before deploying typed logout handling.
ALTER TABLE sys_token
    ADD COLUMN principal_type ENUM('a', 'c') DEFAULT NULL AFTER user_id;

ALTER TABLE sys_user
    ADD COLUMN u_last_logout_time DATETIME DEFAULT NULL AFTER u_last_login_time;
