# BioMedOps: Equipment Service-Readiness and Maintenance-Accountability System

**Tech Stack:** PHP 8.2+, Laravel 12, MySQL 8.0+, Blade, Tailwind CSS (CDN), Alpine.js (CDN), PHPUnit

---

## 📌 Project Overview

**BioMedOps** is a single-facility diagnostic equipment service-readiness and maintenance-accountability prototype. It tracks each asset from arrival through receiving, installation, commissioning, service, repair, and retirement.

The system answers three core questions reliably:

1. **Technical Readiness:** Is the machine technically fit for use now, and if not, which record blocks it?
2. **Staffing Readiness:** Is a qualified operator authorized and rostered for it now?
3. **Maintenance Accountability:** Which repairs and preventive tasks are late, who owns them, how long was the machine down, and which commitments were missed?

> **Academic Prototype Notice:** This project is a CSE470 academic prototype. It is **not** a clinical-safety, regulatory, or accreditation system. All data (assets, tickets, users, downtime events) is synthetic. No patient data is processed.

---

## 🏗️ Architecture

BioMedOps strictly follows Laravel’s MVC architecture with a dedicated **Service Layer** so domain rules live outside controllers and views:

- **Models (`app/Models/`)**: Eloquent models and relationships (`Asset`, `Ticket`, `StatusEvent`, `PmPlan`, `CorrectiveAction`, `AuditEntry`, etc.).
- **Services (`app/Services/`)**: Core domain logic (`LifecycleService`, `ReadinessService`, `StaffingService`, `TicketService`, `SlaEngine`, `DowntimeLedger`, `AvailabilityReport`, `PmService`, `PmScheduler`, `GapDetector`, `AuditChainService`, `ExpectedEquipmentService`, `CustodyTransferService`, `ReceivingService`, `WarrantyService`).
- **Controllers (`app/Http/Controllers/`)**: Thin controllers that validate request shape, authorize, delegate to Services, and return Views or redirects.
- **Views (`resources/views/`)**: Blade templates styled with Tailwind CSS; zero business logic.

### Key Modules Implemented
- **Authentication:** Custom signup/login/logout (`AuthController`) with server-side role enforcement (`admin`/`administrator`, `supervisor`, `engineer`, `store_keeper`, `dept_user`, `auditor`). Self-registered accounts default to `dept_user`.
- **Assets & Lifecycle (F01–F04):** Guarded state transitions (`received_crated → installed → commissioned → retired`), commissioning checklist gate, receiving + warranty/AMC tracking.
- **Staffing & Readiness (F05, F08–F11):** Operator competency registry, shift rosters, derived technical readiness, staffing readiness, event-derived downtime ledger, availability reporting.
- **Preventive Maintenance (F12–F15):** Versioned interval plans, due-date engine, deferral approvals (blocked by failed/expired calibration), weighted-tardiness PM scheduler (naive vs greedy vs brute-force), concurrency-safe slot booking.
- **Tickets, SLA & Operations (F16–F22):** Guarded 8-state ticket workflow, required append-only repair closeout checklist with independent supervisor verification, severity blocking rules, 30+ hand-calculated SLA cases with audited pauses, transactional ticket claim (20-process concurrency test), escalation chain, spare-parts requisitions, vendor service logs/scorecard.
- **Integrity & Extras (F06–F07, F23–F26):** Expected-equipment gap report, two-person custody handover, recurring-failure corrective actions (G9), staged gap detector (G1–G10), hash-chained tamper-evident audit trail.

---

## 🚀 Local Setup (Linux Mint / Ubuntu / macOS / Windows)

### Prerequisites
- PHP **8.2+** with extensions: `mysql`, `sqlite3`, `intl`, `mbstring`, `xml`, `curl`, `zip`, `bcmath`
- Composer
- MySQL **8.0+** (required for `SELECT ... FOR UPDATE` concurrency tests)
- Git

### 1. Clone the Repository
```bash
git clone https://github.com/s-h-u-v-o/CSE470_Software-Engineering.git
cd CSE470_Software-Engineering
```

### 2. Install PHP Dependencies
```bash
composer install
```

### 3. Configure Environment
```bash
cp .env.example .env
php artisan key:generate
```
Edit `.env` and configure your MySQL database:
```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=biomedops
DB_USERNAME=biomedops_user
DB_PASSWORD=password123
```

### 4. Create the Database & User
```bash
sudo mysql
```
```sql
CREATE DATABASE biomedops;
CREATE USER 'biomedops_user'@'localhost' IDENTIFIED BY 'password123';
GRANT ALL PRIVILEGES ON biomedops.* TO 'biomedops_user'@'localhost';
FLUSH PRIVILEGES;
EXIT;
```

### 5. Run Migrations & Seed Demo Data
```bash
php artisan migrate:fresh --seed
```
*(This creates all tables and seeds realistic demo assets, tickets, downtime events, PM plans, authorizations, and demo accounts).*

### 6. Start the Application
```bash
php artisan serve
```
Open **http://127.0.0.1:8000** in your browser.
```
