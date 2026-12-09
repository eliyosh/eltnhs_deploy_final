DROP PROCEDURE IF EXISTS eltnhs_keep_one_account_per_role;

DELIMITER $$

CREATE PROCEDURE eltnhs_keep_one_account_per_role()
BEGIN
    DECLARE done INT DEFAULT 0;
    DECLARE v_child VARCHAR(64);
    DECLARE v_col VARCHAR(64);
    DECLARE v_parent VARCHAR(64);
    DECLARE v_pcol VARCHAR(64);
    DECLARE v_nullable TINYINT;
    DECLARE v_audit TINYINT;
    DECLARE v_changed INT DEFAULT 1;
    DECLARE v_round INT DEFAULT 0;
    DECLARE link_cursor CURSOR FOR
        SELECT child_table, child_column, parent_table, parent_column, is_nullable, is_audit FROM cleanup_links;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET done = 1;

    DROP TEMPORARY TABLE IF EXISTS cleanup_keep_users;
    CREATE TEMPORARY TABLE cleanup_keep_users (user_id INT PRIMARY KEY, role VARCHAR(60));
    INSERT INTO cleanup_keep_users (user_id, role)
        SELECT COALESCE(MIN(CASE WHEN account_status = 'Active' THEN user_id END), MIN(user_id)), role
        FROM users
        WHERE role <> ''
        GROUP BY role;

    SET @cleanup_admin = (SELECT user_id FROM cleanup_keep_users WHERE role = 'System Administrator' LIMIT 1);

    IF @cleanup_admin IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No System Administrator account found. Nothing was deleted.';
    END IF;

    DROP TEMPORARY TABLE IF EXISTS cleanup_links;
    CREATE TEMPORARY TABLE cleanup_links (
        child_table VARCHAR(64), child_column VARCHAR(64), parent_table VARCHAR(64), parent_column VARCHAR(64),
        is_nullable TINYINT, is_audit TINYINT
    );

    INSERT INTO cleanup_links
        SELECT k.TABLE_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME,
               c.IS_NULLABLE = 'YES', k.COLUMN_NAME LIKE '%\_by'
        FROM information_schema.KEY_COLUMN_USAGE k
        JOIN information_schema.COLUMNS c
          ON c.TABLE_SCHEMA = k.TABLE_SCHEMA AND c.TABLE_NAME = k.TABLE_NAME AND c.COLUMN_NAME = k.COLUMN_NAME
        WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME IS NOT NULL;

    INSERT INTO cleanup_links
        SELECT c.TABLE_NAME, c.COLUMN_NAME, s.parent_table, s.parent_column, c.IS_NULLABLE = 'YES', c.COLUMN_NAME LIKE '%\_by'
        FROM information_schema.COLUMNS c
        JOIN (
            SELECT 'clinic_visits' AS child_table, 'student_lrn' AS child_column, 'students' AS parent_table, 'student_lrn' AS parent_column
            UNION ALL SELECT 'reenrollment_requests', 'student_lrn', 'students', 'student_lrn'
            UNION ALL SELECT 'scholarship_applications', 'student_lrn', 'students', 'student_lrn'
            UNION ALL SELECT 'student_files', 'student_lrn', 'students', 'student_lrn'
            UNION ALL SELECT 'student_registration_applications', 'student_lrn', 'students', 'student_lrn'
            UNION ALL SELECT 'learner_assessments', 'enrollment_id', 'enrollments', 'enrollment_id'
        ) s ON s.child_table = c.TABLE_NAME AND s.child_column = c.COLUMN_NAME
        WHERE c.TABLE_SCHEMA = DATABASE();

    INSERT INTO cleanup_links
        SELECT c.TABLE_NAME, c.COLUMN_NAME, 'users', 'user_id', c.IS_NULLABLE = 'YES', 1
        FROM information_schema.COLUMNS c
        WHERE c.TABLE_SCHEMA = DATABASE()
          AND c.COLUMN_NAME LIKE '%\_by'
          AND c.TABLE_NAME IN (SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE')
          AND NOT EXISTS (
              SELECT 1 FROM information_schema.KEY_COLUMN_USAGE k
              WHERE k.TABLE_SCHEMA = c.TABLE_SCHEMA AND k.TABLE_NAME = c.TABLE_NAME
                AND k.COLUMN_NAME = c.COLUMN_NAME AND k.REFERENCED_TABLE_NAME IS NOT NULL
          );

    SET FOREIGN_KEY_CHECKS = 0;

    DELETE FROM users WHERE user_id NOT IN (SELECT user_id FROM cleanup_keep_users);
    DELETE FROM students WHERE user_id IS NULL OR user_id NOT IN (SELECT user_id FROM cleanup_keep_users);
    DELETE FROM teachers WHERE user_id NOT IN (SELECT user_id FROM cleanup_keep_users);
    DELETE FROM staff_profiles WHERE user_id NOT IN (SELECT user_id FROM cleanup_keep_users);
    DELETE FROM class_sections WHERE adviser_teacher_id IS NULL OR adviser_teacher_id NOT IN (SELECT teacher_id FROM teachers);
    DELETE FROM login_attempts;

    WHILE v_changed > 0 AND v_round < 25 DO
        SET v_changed = 0;
        SET v_round = v_round + 1;
        SET done = 0;
        OPEN link_cursor;
        link_loop: LOOP
            FETCH link_cursor INTO v_child, v_col, v_parent, v_pcol, v_nullable, v_audit;
            IF done THEN
                LEAVE link_loop;
            END IF;

            SET @orphan = CONCAT('`', v_child, '` c LEFT JOIN `', v_parent, '` p ON p.`', v_pcol, '` = c.`', v_col, '`');
            SET @where = CONCAT(' WHERE c.`', v_col, '` IS NOT NULL AND p.`', v_pcol, '` IS NULL');

            IF v_audit = 1 AND v_parent = 'users' AND v_nullable = 0 THEN
                SET @sql = CONCAT('UPDATE ', @orphan, ' SET c.`', v_col, '` = ', @cleanup_admin, @where);
            ELSEIF v_nullable = 1 THEN
                SET @sql = CONCAT('UPDATE ', @orphan, ' SET c.`', v_col, '` = NULL', @where);
            ELSE
                SET @sql = CONCAT('DELETE c FROM ', @orphan, @where);
            END IF;

            PREPARE stmt FROM @sql;
            EXECUTE stmt;
            SET v_changed = v_changed + ROW_COUNT();
            DEALLOCATE PREPARE stmt;
        END LOOP;
        CLOSE link_cursor;
    END WHILE;

    SET FOREIGN_KEY_CHECKS = 1;

    SELECT u.username AS kept_username, u.role AS kept_role FROM users u ORDER BY u.role;

    DROP TEMPORARY TABLE IF EXISTS cleanup_links;
    DROP TEMPORARY TABLE IF EXISTS cleanup_keep_users;
END$$

DELIMITER ;

CALL eltnhs_keep_one_account_per_role();

DROP PROCEDURE IF EXISTS eltnhs_keep_one_account_per_role;
