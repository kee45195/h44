-- ===========================
-- Reception / Availability patch (idempotent)
-- ===========================
DELIMITER $$

DROP PROCEDURE IF EXISTS ensure_column $$
CREATE PROCEDURE ensure_column(IN tbl VARCHAR(64), IN col_name VARCHAR(64), IN ddl TEXT)
BEGIN
    IF NOT EXISTS (
        SELECT 1
          FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = tbl
           AND COLUMN_NAME = col_name
    ) THEN
        SET @ddl = ddl;
        PREPARE stmt FROM @ddl;
        EXECUTE stmt;
        DEALLOCATE PREPARE stmt;
    END IF;
END $$

DROP PROCEDURE IF EXISTS ensure_index $$
CREATE PROCEDURE ensure_index(IN tbl VARCHAR(64), IN idx VARCHAR(64), IN ddl TEXT)
BEGIN
    IF NOT EXISTS (
        SELECT 1
          FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = tbl
           AND INDEX_NAME = idx
    ) THEN
        SET @ddl = ddl;
        PREPARE stmt FROM @ddl;
        EXECUTE stmt;
        DEALLOCATE PREPARE stmt;
    END IF;
END $$

DROP PROCEDURE IF EXISTS drop_index_if_exists $$
CREATE PROCEDURE drop_index_if_exists(IN tbl VARCHAR(64), IN idx VARCHAR(64))
BEGIN
    IF EXISTS (
        SELECT 1
          FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = tbl
           AND INDEX_NAME = idx
    ) THEN
        SET @ddl = CONCAT('DROP INDEX `', idx, '` ON `', tbl, '`');
        PREPARE stmt FROM @ddl;
        EXECUTE stmt;
        DEALLOCATE PREPARE stmt;
    END IF;
END $$
DROP PROCEDURE IF EXISTS drop_column_if_exists $$
CREATE PROCEDURE drop_column_if_exists(IN tbl VARCHAR(64), IN col_name VARCHAR(64))
BEGIN
    IF EXISTS (
        SELECT 1
          FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = tbl
           AND COLUMN_NAME = col_name
    ) THEN
        SET @ddl = CONCAT('ALTER TABLE `', tbl, '` DROP COLUMN `', col_name, '`');
        PREPARE stmt FROM @ddl;
        EXECUTE stmt;
        DEALLOCATE PREPARE stmt;
    END IF;
END $$
DELIMITER ;
-- 1) Receptionists
CREATE TABLE IF NOT EXISTS receptionists (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    email VARCHAR(100) UNIQUE NOT NULL,
    password VARCHAR(255) NOT NULL,
    phone VARCHAR(15) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

-- 2) Appointments: extend status enum & tracking columns
ALTER TABLE appointments
       MODIFY COLUMN status ENUM('Pending', 'Confirmed', 'Completed', 'Cancelled', 'Rejected') DEFAULT 'Pending';

CALL ensure_column('appointments', 'handled_by_receptionist_id', 'ALTER TABLE appointments ADD COLUMN handled_by_receptionist_id INT NULL AFTER status');
CALL ensure_column('appointments', 'handled_at', 'ALTER TABLE appointments ADD COLUMN handled_at TIMESTAMP NULL DEFAULT NULL AFTER handled_by_receptionist_id');
CALL ensure_column('appointments', 'handled_status_snapshot', "ALTER TABLE appointments ADD COLUMN handled_status_snapshot ENUM('Pending','Confirmed','Completed','Cancelled','Rejected') DEFAULT NULL AFTER handled_at");
CALL ensure_column('appointments', 'rescheduled_at', 'ALTER TABLE appointments ADD COLUMN rescheduled_at TIMESTAMP NULL DEFAULT NULL AFTER handled_at');
CALL ensure_column('appointments', 'rescheduled_by_role', "ALTER TABLE appointments ADD COLUMN rescheduled_by_role ENUM('patient','doctor','receptionist','system') DEFAULT NULL AFTER rescheduled_at");
CALL ensure_column('appointments', 'rescheduled_by_id', 'ALTER TABLE appointments ADD COLUMN rescheduled_by_id INT NULL AFTER rescheduled_by_role');
CALL ensure_column('appointments', 'cancelled_at', 'ALTER TABLE appointments ADD COLUMN cancelled_at TIMESTAMP NULL DEFAULT NULL AFTER rescheduled_by_id');
CALL ensure_column('appointments', 'cancelled_by_role', "ALTER TABLE appointments ADD COLUMN cancelled_by_role ENUM('patient','doctor','receptionist','system') DEFAULT NULL AFTER cancelled_at");
CALL ensure_column('appointments', 'cancelled_by_id', 'ALTER TABLE appointments ADD COLUMN cancelled_by_id INT NULL AFTER cancelled_by_role');

-- Link handled_by_receptionist_id to receptionists table (idempotent)
SET @fk_exists := (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'appointments'
      AND CONSTRAINT_NAME = 'fk_appointments_receptionist'
);
SET @fk_sql := IF(@fk_exists = 0,
    'ALTER TABLE appointments ADD CONSTRAINT fk_appointments_receptionist FOREIGN KEY (handled_by_receptionist_id) REFERENCES receptionists(id) ON DELETE SET NULL',
    'SELECT 1');
PREPARE fk_stmt FROM @fk_sql;
EXECUTE fk_stmt;
DEALLOCATE PREPARE fk_stmt;

-- Helpful index for reporting by receptionist
CALL ensure_index('appointments', 'idx_appointment_receptionist', 'CREATE INDEX idx_appointment_receptionist ON appointments(handled_by_receptionist_id)');
CALL ensure_index('appointments', 'idx_appointment_rescheduled_by_role', 'CREATE INDEX idx_appointment_rescheduled_by_role ON appointments(rescheduled_by_role)');
CALL ensure_index('appointments', 'idx_appointment_cancelled_by_role', 'CREATE INDEX idx_appointment_cancelled_by_role ON appointments(cancelled_by_role)');

-- 3) Doctor availability
DROP TABLE IF EXISTS doctor_availability;
DROP TABLE IF EXISTS availableday;
CREATE TABLE availableday (
    id TINYINT AUTO_INCREMENT PRIMARY KEY,
    day_name VARCHAR(20) NOT NULL UNIQUE,
    sort_order TINYINT NOT NULL UNIQUE
);

INSERT INTO availableday (day_name, sort_order) VALUES
    ('Monday', 1),
    ('Tuesday', 2),
    ('Wednesday', 3),
    ('Thursday', 4),
    ('Friday', 5),
    ('Saturday', 6),
    ('Sunday', 7)
ON DUPLICATE KEY UPDATE
    day_name = VALUES(day_name),
    sort_order = VALUES(sort_order);

CREATE TABLE doctor_availability (
    id INT AUTO_INCREMENT PRIMARY KEY,
    doctor_id INT NOT NULL,
    available_day_id TINYINT NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,
    is_active BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_doctor_availability_doctor
        FOREIGN KEY (doctor_id) REFERENCES doctors(id) ON DELETE CASCADE,
    CONSTRAINT fk_doctor_availability_day
        FOREIGN KEY (available_day_id) REFERENCES availableday(id) ON DELETE RESTRICT,
    UNIQUE KEY unique_doctor_day_time (doctor_id, available_day_id, start_time)
);
CREATE TABLE IF NOT EXISTS doctor_slot_overrides (
    id INT AUTO_INCREMENT PRIMARY KEY,
    doctor_id INT NOT NULL,
    slot_date DATE NOT NULL,
    slot_time TIME NOT NULL,
    is_available BOOLEAN NOT NULL DEFAULT FALSE,
    note VARCHAR(255) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_reception_doctor_slot_overrides_doctor
        FOREIGN KEY (doctor_id) REFERENCES doctors(id) ON DELETE CASCADE,
    UNIQUE KEY uniq_doctor_slot (doctor_id, slot_date, slot_time)
);
-- 4) Indexes (drop if exist to avoid duplicate-key errors)
-- Note: IF EXISTS is supported in MySQL 8.0+. If you're on 5.7, remove IF EXISTS and ignore 'can't drop' warnings.

-- appointments.status
CALL drop_index_if_exists('appointments', 'idx_appointments_status');
CREATE INDEX idx_appointments_status ON appointments(status);

-- appointments.appointment_date
-- (You might already have idx_appointment_date from the base schema; this uses a distinct name.)
CALL drop_index_if_exists('appointments', 'idx_appointments_date');
CREATE INDEX idx_appointments_date ON appointments(appointment_date);

CALL drop_index_if_exists('doctor_availability', 'idx_doctor_availability_doctor');
CREATE INDEX idx_doctor_availability_doctor ON doctor_availability(doctor_id);

CALL drop_index_if_exists('doctor_availability', 'idx_doctor_availability_day');
CREATE INDEX idx_doctor_availability_day ON doctor_availability(available_day_id);
CALL ensure_index('doctor_slot_overrides', 'idx_doctor_slot_overrides_doc_date', 'CREATE INDEX idx_doctor_slot_overrides_doc_date ON doctor_slot_overrides(doctor_id, slot_date)');

CALL ensure_column('patients', 'registered_by_receptionist_id', 'ALTER TABLE patients ADD COLUMN registered_by_receptionist_id INT NULL AFTER allergy');

-- Remove deprecated patient/doctor columns introduced in older revisions
CALL drop_column_if_exists('patients', 'department_id');
CALL drop_column_if_exists('doctors', 'specialization');
CALL drop_column_if_exists('doctors', 'working_days');
CALL drop_column_if_exists('doctors', 'working_hours');

SET @patient_fk_exists := (
    SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'patients'
      AND CONSTRAINT_NAME = 'fk_patients_registered_by_receptionist'
);
SET @patient_fk_sql := IF(@patient_fk_exists = 0,
    'ALTER TABLE patients ADD CONSTRAINT fk_patients_registered_by_receptionist FOREIGN KEY (registered_by_receptionist_id) REFERENCES receptionists(id) ON DELETE SET NULL',
    'SELECT 1');
PREPARE patient_fk_stmt FROM @patient_fk_sql;
EXECUTE patient_fk_stmt;
DEALLOCATE PREPARE patient_fk_stmt;

CALL ensure_index('patients', 'idx_patients_registered_by', 'CREATE INDEX idx_patients_registered_by ON patients(registered_by_receptionist_id)');

DROP PROCEDURE IF EXISTS ensure_column;
DROP PROCEDURE IF EXISTS ensure_index;
DROP PROCEDURE IF EXISTS drop_index_if_exists;