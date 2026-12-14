CREATE DATABASE IF NOT EXISTS lab3
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;
USE lab3;

CREATE TABLE IF NOT EXISTS roles (
    role_id TINYINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    role_name VARCHAR(30) NOT NULL UNIQUE
);

CREATE TABLE IF NOT EXISTS users (
    user_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    full_name VARCHAR(120) NOT NULL,
    email VARCHAR(190) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role_id TINYINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_users_role FOREIGN KEY (role_id) REFERENCES roles(role_id)
);

CREATE TABLE IF NOT EXISTS analysts (
    analyst_code VARCHAR(20) PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL UNIQUE,
    CONSTRAINT fk_analysts_user FOREIGN KEY (user_id) REFERENCES users(user_id)
        ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS clients (
    client_id VARCHAR(20) PRIMARY KEY,
    client_name VARCHAR(120) NOT NULL UNIQUE
);

CREATE TABLE IF NOT EXISTS samples (
    sample_code VARCHAR(30) PRIMARY KEY,
    client_id VARCHAR(20) NOT NULL,
    collection_date DATE NOT NULL,
    source_location VARCHAR(160) NOT NULL,
    received_date DATE NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_samples_client FOREIGN KEY (client_id) REFERENCES clients(client_id),
    CONSTRAINT chk_sample_dates CHECK (received_date >= collection_date),
    INDEX idx_samples_received (received_date)
);

CREATE TABLE IF NOT EXISTS test_parameters (
    parameter_id SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    parameter_name VARCHAR(80) NOT NULL UNIQUE,
    standard_unit VARCHAR(30) NOT NULL
);

CREATE TABLE IF NOT EXISTS sample_tests (
    assignment_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    sample_code VARCHAR(30) NOT NULL,
    parameter_id SMALLINT UNSIGNED NOT NULL,
    analyst_code VARCHAR(20) NOT NULL,
    result_value DECIMAL(12, 4) NULL,
    test_date DATE NULL,
    verification_status ENUM('Pending', 'Verified') NOT NULL DEFAULT 'Pending',
    verified_by INT UNSIGNED NULL,
    verified_at DATETIME NULL,
    CONSTRAINT uq_sample_parameter UNIQUE (sample_code, parameter_id),
    CONSTRAINT fk_tests_sample FOREIGN KEY (sample_code) REFERENCES samples(sample_code)
        ON DELETE CASCADE,
    CONSTRAINT fk_tests_parameter FOREIGN KEY (parameter_id) REFERENCES test_parameters(parameter_id),
    CONSTRAINT fk_tests_analyst FOREIGN KEY (analyst_code) REFERENCES analysts(analyst_code),
    CONSTRAINT fk_tests_reviewer FOREIGN KEY (verified_by) REFERENCES users(user_id),
    CONSTRAINT chk_test_verification CHECK (
        (verification_status = 'Pending' AND verified_by IS NULL AND verified_at IS NULL)
        OR
        (verification_status = 'Verified' AND verified_by IS NOT NULL AND verified_at IS NOT NULL)
    ),
    INDEX idx_tests_status (verification_status),
    INDEX idx_tests_analyst (analyst_code)
);

CREATE TABLE IF NOT EXISTS sample_test_status_history (
    history_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    assignment_id INT UNSIGNED NOT NULL,
    changed_by INT UNSIGNED NOT NULL,
    previous_status ENUM('Pending', 'Verified') NOT NULL,
    new_status ENUM('Pending', 'Verified') NOT NULL,
    changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_status_history_test FOREIGN KEY (assignment_id)
        REFERENCES sample_tests(assignment_id) ON DELETE CASCADE,
    CONSTRAINT fk_status_history_user FOREIGN KEY (changed_by)
        REFERENCES users(user_id),
    INDEX idx_status_history_assignment (assignment_id, changed_at)
);

DROP PROCEDURE IF EXISTS sp_set_test_status;
DROP PROCEDURE IF EXISTS sp_set_sample_status;
DROP FUNCTION IF EXISTS fn_sample_report_ready;
DROP TRIGGER IF EXISTS trg_sample_tests_before_insert;
DROP TRIGGER IF EXISTS trg_sample_tests_before_update;

DELIMITER $$

CREATE FUNCTION fn_sample_report_ready(p_sample_code VARCHAR(30))
RETURNS TINYINT
READS SQL DATA
BEGIN
    DECLARE v_test_count INT DEFAULT 0;
    DECLARE v_unverified_count INT DEFAULT 0;

    SELECT COUNT(*),
           COALESCE(SUM(verification_status <> 'Verified'), 0)
      INTO v_test_count, v_unverified_count
      FROM sample_tests
     WHERE sample_code = p_sample_code;

    RETURN v_test_count > 0 AND v_unverified_count = 0;
END$$

CREATE PROCEDURE sp_set_test_status(
    IN p_assignment_id INT UNSIGNED,
    IN p_sample_code VARCHAR(30),
    IN p_status VARCHAR(8),
    IN p_changed_by INT UNSIGNED
)
BEGIN
    DECLARE v_previous_status VARCHAR(8);
    DECLARE v_found TINYINT DEFAULT 1;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_found = 0;

    IF p_status IS NULL OR p_status NOT IN ('Pending', 'Verified') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid sample test status';
    END IF;
    IF p_changed_by IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Status changer is required';
    END IF;

    SELECT verification_status
      INTO v_previous_status
      FROM sample_tests
     WHERE assignment_id = p_assignment_id
       AND sample_code = p_sample_code
     FOR UPDATE;

    IF v_found = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Sample test not found';
    END IF;

    IF v_previous_status <> p_status THEN
        UPDATE sample_tests
           SET verification_status = p_status,
               verified_by = IF(p_status = 'Verified', p_changed_by, NULL),
               verified_at = IF(p_status = 'Verified', CURRENT_TIMESTAMP, NULL)
         WHERE assignment_id = p_assignment_id;

        INSERT INTO sample_test_status_history
            (assignment_id, changed_by, previous_status, new_status)
        VALUES
            (p_assignment_id, p_changed_by, v_previous_status, p_status);
    END IF;
END$$

CREATE PROCEDURE sp_set_sample_status(
    IN p_sample_code VARCHAR(30),
    IN p_status VARCHAR(8),
    IN p_changed_by INT UNSIGNED
)
BEGIN
    DECLARE v_test_count INT DEFAULT 0;

    IF p_status IS NULL OR p_status NOT IN ('Pending', 'Verified') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid sample test status';
    END IF;
    IF p_changed_by IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Status changer is required';
    END IF;

    SELECT COUNT(*)
      INTO v_test_count
      FROM sample_tests
     WHERE sample_code = p_sample_code;

    IF v_test_count = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Sample has no assigned tests';
    END IF;

    INSERT INTO sample_test_status_history
        (assignment_id, changed_by, previous_status, new_status)
    SELECT assignment_id, p_changed_by, verification_status, p_status
      FROM sample_tests
     WHERE sample_code = p_sample_code
       AND verification_status <> p_status;

    UPDATE sample_tests
       SET verification_status = p_status,
           verified_by = IF(p_status = 'Verified', p_changed_by, NULL),
           verified_at = IF(p_status = 'Verified', CURRENT_TIMESTAMP, NULL)
     WHERE sample_code = p_sample_code;
END$$

CREATE TRIGGER trg_sample_tests_before_insert
BEFORE INSERT ON sample_tests
FOR EACH ROW
BEGIN
    IF NEW.verification_status = 'Pending' THEN
        SET NEW.verified_by = NULL;
        SET NEW.verified_at = NULL;
    ELSEIF NEW.verified_at IS NULL THEN
        SET NEW.verified_at = CURRENT_TIMESTAMP;
    END IF;
END$$

CREATE TRIGGER trg_sample_tests_before_update
BEFORE UPDATE ON sample_tests
FOR EACH ROW
BEGIN
    IF NEW.verification_status = 'Pending' THEN
        SET NEW.verified_by = NULL;
        SET NEW.verified_at = NULL;
    ELSEIF OLD.verification_status <> 'Verified' OR NEW.verified_at IS NULL THEN
        SET NEW.verified_at = CURRENT_TIMESTAMP;
    END IF;
END$$

DELIMITER ;
