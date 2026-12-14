# Laboratory Sample Tracking and Test Result Management

A PHP–MySQL prototype based on the **Laboratory Sample Tracking** worksheet in `IT30_15_Pair_Scenarios_and_Datasets.xlsx`. It normalizes the source's semicolon-separated tests into individual sample-test assignments and keeps result verification separate from analyst data entry.

## Project presentation

The PowerPoint presentation covering the business scenario, business rules, UNF-to-3NF normalization, ERD, MySQL implementation, authentication, and role-specific dashboards is available here: [Laboratory Sample Tracking presentation](./Laboratory_Sample_Tracking_Presentation.pptx).

## Features

- Reviewer registration, login, and logout with hashed passwords and session protection. Every account created through the registration page receives the Reviewer role.
- Role-specific Analyst, Reviewer, and Admin access. Analyst and Admin accounts are provisioned separately and are not available through public registration.
- Sample intake, client/sample tracking, test-parameter assignments, and analyst result entry.
- Reviewer-only result verification and Admin status changes between Pending and Verified, enforced on the server.
- Final sample reports are blocked until every assigned test has been verified.
- MySQL procedures for Admin status updates and audit history, a report-readiness function, and triggers that keep verification timestamps consistent.
- CSRF tokens, prepared statements, output escaping, and database foreign-key constraints.

## Run locally with XAMPP

1. Start Apache and MySQL in the XAMPP Control Panel.
2. Import `database/schema.sql` in phpMyAdmin (or run it with the MySQL command-line client). This creates the `lab3` database, tables, stored procedures, report-readiness function, and verification triggers.
3. From this folder, run `C:\xampp\php\php.exe database\seed.php` once to load the six Excel sample records, their clients and test assignments, and demo accounts.
4. Open `http://localhost/lab/`.

The default database connection is `127.0.0.1:3306`, database `lab3`, user `root`, and an empty password. Override it with `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, and `DB_PASSWORD` environment variables when needed.

## Deploy to Railway

The root `Dockerfile` packages the app with PHP, Apache, `pdo_mysql`, and `mbstring`. It copies only the app entry point and assets into the web image, not the database scripts or demo seed file.

1. Push this project to a **private GitHub repository** and create a Railway project from that repository.
2. Add a MySQL service to the Railway project.
3. Configure the web service variables using references to the MySQL service (replace `MySQL` if you named it differently):
   - `DB_HOST=${{MySQL.MYSQLHOST}}`
   - `DB_PORT=${{MySQL.MYSQLPORT}}`
   - `DB_USER=${{MySQL.MYSQLUSER}}`
   - `DB_PASSWORD=${{MySQL.MYSQLPASSWORD}}`
   - `DB_NAME=lab3`
4. Import `database/schema.sql` into the MySQL service using its TCP proxy/public connection details and a MySQL client. The schema creates and selects the `lab3` database, so the MySQL user must have permission to create it.
5. Generate a Railway domain for the web service and open it over HTTPS.

Do not use the demo passwords on a public deployment. The demo seed contains known credentials; change them before running `database/seed.php`, and run that CLI-only script from a trusted environment if you need demo records. Do not commit database credentials or put real lab/client data in a coursework deployment.

Demo accounts:

- Admin: `admin@gmail.com` / `12345678`
- Reviewer: `reviewer@lab.local` / `Reviewer123!`

Admins can manually set an individual test to Pending or Verified on its sample page, or set all tests in a sample from the dashboard or sample register. Admin status changes do not require a result or test date. Reviewers can see the Admin status-change history on each sample page. Import the updated `database/schema.sql` to create the history table, and rerun `C:\xampp\php\php.exe database\seed.php` to promote `admin@gmail.com` to Admin.

The Admin status actions call `sp_set_test_status` or `sp_set_sample_status`; each procedure records changes in `sample_test_status_history`. The `fn_sample_report_ready` function returns true only when a sample has at least one test and every assigned test is verified. Triggers on `sample_tests` set a missing verification timestamp and clear verification metadata when a test returns to Pending. The application wraps Admin status changes in a transaction when calling these procedures.

The seed also creates `analyst2@lab.local` and `analyst3@lab.local`, both with password `Analyst123!`, to represent the other source analyst IDs. The requested analyst password is short and intended only for this local prototype; change it before using the system with non-demo data.

## Normalized data model

- **Roles** own the analyst/reviewer/admin access classification; **Users** store unique login identities.
- **Analysts** map source analyst codes to user accounts.
- **Clients** are separate from **Samples**; each sample references one client.
- **TestParameters** stores each parameter and its standard unit once.
- **SampleTests** represents one sample/parameter assignment, its analyst, result, date, and verification details. The unique `(sample_code, parameter_id)` key prevents duplicate assignments for the same test.

This removes repeating test groups from the Excel row (1NF), separates client and parameter facts from sample/test assignment facts (2NF), and keeps role, user, client, parameter, and analyst details in their own tables (3NF).

## Normalization walkthrough

- **UNF:** The source has client and sample details alongside semicolon-separated parameter, unit, analyst, result, date, and verification lists in the same row.
- **1NF:** Make each sample-test pair a separate record so every test field contains one value. A sample can now have multiple assignment rows instead of repeating groups.
- **2NF:** Separate client details from samples and parameter names/units from assignments. Client name depends on `client_id`; a parameter's name and unit depend on `parameter_id`, not on a sample-test row.
- **3NF:** Keep users, roles, analyst codes, clients, and test parameters in their own relations. Assignment rows reference these keys and store only assignment/result/verification facts, avoiding transitive copies of names, units, and role labels.

```mermaid
erDiagram
    ROLES ||--o{ USERS : grants
    USERS ||--o| ANALYSTS : identifies
    CLIENTS ||--o{ SAMPLES : submits
    SAMPLES ||--o{ SAMPLE_TESTS : requires
    TEST_PARAMETERS ||--o{ SAMPLE_TESTS : defines
    ANALYSTS ||--o{ SAMPLE_TESTS : performs
    USERS o|--o{ SAMPLE_TESTS : verifies

    ROLES {
        tinyint role_id PK
        varchar role_name UK
    }
    USERS {
        int user_id PK
        varchar full_name
        varchar email UK
        varchar password_hash
        tinyint role_id FK
    }
    ANALYSTS {
        varchar analyst_code PK
        int user_id FK_UK
    }
    CLIENTS {
        varchar client_id PK
        varchar client_name UK
    }
    SAMPLES {
        varchar sample_code PK
        varchar client_id FK
        date collection_date
        varchar source_location
        date received_date
    }
    TEST_PARAMETERS {
        smallint parameter_id PK
        varchar parameter_name UK
        varchar standard_unit
    }
    SAMPLE_TESTS {
        int assignment_id PK
        varchar sample_code FK
        smallint parameter_id FK
        varchar analyst_code FK
        decimal result_value
        date test_date
        enum verification_status
        int verified_by FK
        datetime verified_at
    }
```

## Prototype scope

This is a coursework demonstration, not a production laboratory information system. It does not interpret regulatory pass/fail thresholds, manage client accounts, or provide a public client portal.
