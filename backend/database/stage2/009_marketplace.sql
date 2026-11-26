ALTER TABLE cp_vacancies ADD COLUMN employment_type VARCHAR(16) NOT NULL DEFAULT 'PERMANENT';
ALTER TABLE cp_vacancies ADD COLUMN market_shift_id CHAR(36) NULL;
CREATE INDEX ix_vacancy_market_shift ON cp_vacancies(market_shift_id,status);
CREATE INDEX ix_market_employee_schedule ON cp_assignments(employee_id,status,shift_id);
CREATE INDEX ix_market_home_employee ON cp_users(employee_id,tenant_id);
CREATE TABLE IF NOT EXISTS cp_market_workers (
    guard_user_id CHAR(36) NOT NULL,
    tenant_id CHAR(36) NOT NULL,
    employee_id CHAR(36) NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (guard_user_id,tenant_id),
    UNIQUE KEY uq_market_worker_employee (employee_id),
    FOREIGN KEY (guard_user_id) REFERENCES cp_users(id) ON DELETE CASCADE,
    FOREIGN KEY (tenant_id) REFERENCES cp_tenants(id) ON DELETE CASCADE,
    FOREIGN KEY (employee_id) REFERENCES cp_employees(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS cp_market_candidates (
    application_id CHAR(36) PRIMARY KEY,
    vacancy_id CHAR(36) NOT NULL,
    guard_user_id CHAR(36) NOT NULL,
    assignment_id CHAR(36),
    UNIQUE KEY uq_market_candidate (vacancy_id,guard_user_id),
    UNIQUE KEY uq_market_assignment (assignment_id),
    KEY ix_market_guard_applications (guard_user_id,application_id),
    FOREIGN KEY (application_id) REFERENCES cp_applications(id) ON DELETE CASCADE,
    FOREIGN KEY (vacancy_id) REFERENCES cp_vacancies(id) ON DELETE CASCADE,
    FOREIGN KEY (guard_user_id) REFERENCES cp_users(id) ON DELETE CASCADE,
    FOREIGN KEY (assignment_id) REFERENCES cp_assignments(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS cp_market_messages (
    id CHAR(36) PRIMARY KEY,
    application_id CHAR(36) NOT NULL,
    author_id CHAR(36) NOT NULL,
    body TEXT NOT NULL,
    created_at DATETIME(6) NOT NULL,
    KEY ix_market_messages (application_id,created_at,id),
    FOREIGN KEY (application_id) REFERENCES cp_market_candidates(application_id) ON DELETE CASCADE,
    FOREIGN KEY (author_id) REFERENCES cp_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
