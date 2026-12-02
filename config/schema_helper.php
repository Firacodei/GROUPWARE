<?php
/**
 * GROUPWARE - Idempotent Schema Helper
 * Safely ensures extended SaaS tables and columns exist without modifying existing data.
 */

function ensureGroupwareSchema(PDO $conn): void {
    static $initialized = false;
    if ($initialized) {
        return;
    }
    $initialized = true;

    try {
        $conn->exec("
            CREATE TABLE IF NOT EXISTS projects (
                id INT AUTO_INCREMENT PRIMARY KEY,
                team_id INT NOT NULL,
                name VARCHAR(150) NOT NULL,
                description TEXT NOT NULL,
                status VARCHAR(30) NOT NULL DEFAULT 'active',
                deadline DATE NULL,
                created_by INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_projects_team (team_id),
                INDEX idx_projects_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $conn->exec("
            CREATE TABLE IF NOT EXISTS proposal_comments (
                id INT AUTO_INCREMENT PRIMARY KEY,
                proposal_id INT NOT NULL,
                user_id INT NOT NULL,
                comment TEXT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_pc_proposal (proposal_id),
                INDEX idx_pc_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        // Safely add priority column to tasks if missing
        $hasPriority = $conn->query("SHOW COLUMNS FROM tasks LIKE 'priority'")->fetch();
        if (!$hasPriority) {
            $conn->exec("
                ALTER TABLE tasks
                ADD COLUMN priority VARCHAR(20) NOT NULL DEFAULT 'medium' AFTER status
            ");
        }

        // Safely add project_id column to tasks if missing
        $hasProjectId = $conn->query("SHOW COLUMNS FROM tasks LIKE 'project_id'")->fetch();
        if (!$hasProjectId) {
            $conn->exec("
                ALTER TABLE tasks
                ADD COLUMN project_id INT NULL AFTER team_id,
                ADD INDEX idx_tasks_project (project_id)
            ");
        }

        // Safely add reference_url column to tasks and proposals if missing
        $hasTaskRef = $conn->query("SHOW COLUMNS FROM tasks LIKE 'reference_url'")->fetch();
        if (!$hasTaskRef) {
            $conn->exec("
                ALTER TABLE tasks
                ADD COLUMN reference_url VARCHAR(500) NULL AFTER description
            ");
        }

        $hasPropRef = $conn->query("SHOW COLUMNS FROM proposals LIKE 'reference_url'")->fetch();
        if (!$hasPropRef) {
            $conn->exec("
                ALTER TABLE proposals
                ADD COLUMN reference_url VARCHAR(500) NULL AFTER description
            ");
        }

        // Assessment settings table for instructor-defined max marks and activity weights
        $conn->exec("
            CREATE TABLE IF NOT EXISTS team_assessments (
                id INT AUTO_INCREMENT PRIMARY KEY,
                team_id INT NOT NULL UNIQUE,
                title VARCHAR(150) NOT NULL DEFAULT 'Group Project Assessment',
                max_score DECIMAL(6,2) NOT NULL DEFAULT 50.00,
                weight_task INT NOT NULL DEFAULT 3,
                weight_proposal INT NOT NULL DEFAULT 2,
                weight_approved INT NOT NULL DEFAULT 3,
                weight_vote INT NOT NULL DEFAULT 1,
                weight_comment INT NOT NULL DEFAULT 1,
                updated_by INT NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (PDOException $e) {
        error_log("GROUPWARE schema ensure error: " . $e->getMessage());
    }
}
