-- CRUD, views, and transactions laboratory
-- This script rebuilds student_services_db for a repeatable lab run.

CREATE DATABASE IF NOT EXISTS student_services_db;
USE student_services_db;

DROP VIEW IF EXISTS student_balance_view;
DROP TABLE IF EXISTS students;

CREATE TABLE students (
    StudentID INT PRIMARY KEY,
    StudentName VARCHAR(100) NOT NULL,
    Course VARCHAR(20) NOT NULL,
    YearLevel INT NOT NULL,
    Balance DECIMAL(10, 2) NOT NULL
) ENGINE=InnoDB;

-- Initial dataset
INSERT INTO students (StudentID, StudentName, Course, YearLevel, Balance) VALUES
    (101, 'Ana Cruz', 'BSIT', 2, 5000.00),
    (102, 'Ben Garcia', 'BSCS', 1, 4000.00),
    (103, 'Carla Lim', 'BSIT', 3, 3500.00),
    (104, 'David Tan', 'BSCS', 2, 4500.00),
    (105, 'Ella Ramos', 'BSIT', 1, 3000.00);

SELECT * FROM students ORDER BY StudentID;

-- II-A: CREATE
INSERT INTO students (StudentID, StudentName, Course, YearLevel, Balance)
VALUES (106, 'Frank Reyes', 'BSIT', 1, 6000.00);

SELECT * FROM students WHERE StudentID = 106;

-- II-B: READ
SELECT * FROM students ORDER BY StudentID;

SELECT * FROM students
WHERE Course = 'BSIT'
ORDER BY StudentID;

SELECT StudentID, StudentName, YearLevel
FROM students
WHERE Course = 'BSIT'
ORDER BY StudentID;

-- II-C: UPDATE
UPDATE students
SET Course = 'BSIT'
WHERE StudentID = 102;

SELECT * FROM students WHERE StudentID = 102;

-- II-D: DELETE
DELETE FROM students
WHERE StudentID = 106;

SELECT * FROM students ORDER BY StudentID;

-- III: VIEW
CREATE VIEW student_balance_view AS
SELECT StudentID, StudentName, Course, Balance
FROM students
WHERE Balance > 3500.00;

SELECT * FROM student_balance_view ORDER BY StudentID;

SELECT StudentName, Balance
FROM student_balance_view
ORDER BY StudentID;

SHOW CREATE VIEW student_balance_view;

-- IV-1: Successful payment for Ana; commit the change.
START TRANSACTION;
UPDATE students
SET Balance = Balance - 1000.00
WHERE StudentID = 101;
COMMIT;

SELECT * FROM students WHERE StudentID = 101;

-- IV-2: Incorrect payment for David; discard the change.
START TRANSACTION;
UPDATE students
SET Balance = Balance - 500.00
WHERE StudentID = 104;
ROLLBACK;

SELECT * FROM students WHERE StudentID = 104;

-- IV-3: Carla's course, year level, and payment are one approved transaction.
START TRANSACTION;
UPDATE students
SET Course = 'BSCS'
WHERE StudentID = 103;

UPDATE students
SET YearLevel = 4
WHERE StudentID = 103;

UPDATE students
SET Balance = Balance - 500.00
WHERE StudentID = 103;
COMMIT;

SELECT * FROM students WHERE StudentID = 103;

-- IV-4: Ella's payment problem requires both changes to be discarded.
START TRANSACTION;
UPDATE students
SET Course = 'BSCS'
WHERE StudentID = 105;

UPDATE students
SET Balance = Balance - 1000.00
WHERE StudentID = 105;

-- Simulated payment problem: roll back the whole transaction.
ROLLBACK;

SELECT * FROM students WHERE StudentID = 105;

-- V: Final database check
SELECT * FROM students ORDER BY StudentID;

SELECT * FROM student_balance_view ORDER BY StudentID;
