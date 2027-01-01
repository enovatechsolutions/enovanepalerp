# Enova Tech Solution ERP

A full-stack double-entry accounting, Nepal VAT/TDS compliance, multi-currency invoicing, and Nepal payroll system built for Nepali businesses using **Laravel 13**, **React 19 + TypeScript**, and **MySQL**.

> **Compliance Notice:** This application generates Nepal VAT registers (Schedules 7, 8, 9, and 10), IRD portal filing summaries, Annex 13 reconciliations, and payroll TDS/SSF calculations for internal accounting review and manual/authorized filing on the Inland Revenue Department (IRD) Taxpayer Portal. It is **not** an IRD-certified CBMS / e-billing system and does not submit returns automatically.

---

## Tech Stack

| Layer | Technology |
| --- | --- |
| **Backend** | PHP `^8.3` (tested on PHP 8.5), Laravel `^13.17`, Laravel Sanctum `^4.0` |
| **Database** | MySQL (`enova_accounting` / `enova_accounting_test` for PHPUnit) |
| **Frontend** | React `^19.3`, TypeScript `^7.0`, React Router `^7.18`, Tailwind CSS `^4.0`, Vite `^8.0`, Lucide Icons, GSAP |
| **Quality & Testing** | PHPUnit `^12.5`, Laravel Pint `^1.27` |

---

## Core Modules & Features

### 1. Double-Entry General Ledger & Fiscal Periods
- **Chart of Accounts & Bank Accounts** (`/accounts`): System control accounts (`1200`, `1250`, `2200`, `2310`, `2320`, `2330`, etc.) alongside custom asset, liability, equity, revenue, and expense accounts.
- **Balanced Journal Engine** (`/journals`): Draft, post, and reverse manual or module-generated journal entries (`JournalPostingService`) enforcing strict NPR debit/credit equality.
- **Fiscal Years & BS Calendar** (`/fiscal-years`): Bikram Sambat fiscal years (`2082/83`, `2083/84`) and 12 BS monthly fiscal periods (`Shrawan`–`Ashadh`) with period locking (`lock`/`unlock`) to prevent backdated postings.

### 2. Multi-Currency Invoicing & Purchases
- **Clients, Vendors & Catalog** (`/clients`, `/vendors`, `/items`): PAN/VAT numbers, domestic vs. foreign B2B clients, local/import/zero-rated vendors, and service/product catalog.
- **Sales Quotations, Invoices & Credit Notes** (`/sales`): Draft, post, reverse, and print tax invoices for domestic taxable (`13%` VAT), exempt, and foreign export (`0%` VAT) supplies in `NPR`, `USD`, `EUR`, `GBP`, `AUD`, or `INR` using effective exchange rates.
- **Purchase Bills, Expenses & Debit Notes** (`/purchases`): Local VAT bills, non-VAT bills, imports, foreign SaaS reverse-charge tracking, and debit notes.
- **Payments, Receipts & Bank Transfers** (`/payments`): Customer receipts, vendor disbursements, inter-bank transfers, TDS withholding/receivable tracking (`tds_entries`), and **IRD Sec 21 warning** detection for single cash payments exceeding NPR 25,000.

### 3. Nepal Tax & IRD Compliance
- **Tax Rates & TDS Categories** (`/tax-config`): Effective-date versioned VAT and TDS categories (e.g., `TDS-FOREIGN-SAAS-15`).
- **VAT Schedules (7, 8, 9, 10)** (`/vat-reports`):
  - **Schedule 7 (Purchase Register)**, **Schedule 8 (Sales Register)**, **Schedule 9 (VAT Return Summary)**, and **Schedule 10** finalization & settlement journal posting.
- **IRD Portal Filing Sheet** (`/ird-filing`):
  - Auditor-ready single-screen summary matching IRD portal sections: VAT Return box values, Monthly e-TDS return breakdown (party PAN, gross, TDS, section code, deposit status), Annual Income Tax Sec 94 advance tax installments (`40%` Poush / `70%` Chaitra / `100%` Ashadh), and Annex 13 high-value party threshold check (NPR 100,000+ counterparties).
- **Financial Statements & Compliance** (`/financial-reports`): Trial Balance, Profit & Loss, Balance Sheet, Cash Flow, Annex 13, and Sec 94 Advance Tax tracking (`1250` Advance Income Tax Receivable).

### 4. Nepal Payroll, Attendance & Statutory Deposits
- **Employees, Tax Declarations & Contracts** (`/employees`): Citizenship/PAN/SSF details, marital status (`single`/`married`), private insurance/CIT/medical rebates, contract salary structures, generated contract document view, and **Company Bears Tax (gross-up)** option alongside standard employee-borne tax withholding.
- **Attendance & Timesheets** (`/attendance`): Monthly attendance tracking and approval per employee and BS payroll period.
- **Payroll Runs & Disbursements** (`/payroll`):
  - Configurable progressive Nepal Income Tax slabs & SST (`1%`) and SSF (`11%` employee + `20%` employer) rates (`PayrollTaxCalculatorService`).
  - Run approval posts salary expense & statutory liability journals (`2310` Salary TDS/SST, `2320` SSF Payable, `2330` Festival/Gratuity).
  - Individual employee salary disbursements, payment reversals, statutory tax/SSF deposit recording with voucher/e-TDS reference, employee final settlements, and payroll summary reports.

### 5. Security, RBAC, Attachments & Audit Trail
- **Authentication & Password Management**: Laravel Sanctum API tokens with configurable expiration (`SANCTUM_EXPIRATION_MINUTES`, default `480` minutes), login rate limiting per address (`throttle:10,1`) and per account (10 attempts in 15 minutes), sign-out of other devices when a password changes or an account is deactivated, self-service **Change My Password** modal (`POST /api/v1/auth/change-password`), and admin **Reset Password** UI on `/users`.
- **Role-Based Access Control (RBAC)** (`/users`): Granular `.view`, `.create`, `.post`, `.reverse`, `.manage`, `.approve`, and `.pay` permissions across every module.
- **Private Document Attachments**: Supports uploading and downloading vouchers/receipts tied to invoices, bills, payments, journals, employees, payroll deposits, VAT returns, and advance tax installments, with strict cross-module permission validation in `AttachmentController`.
- **Immutable Audit Logs** (`/audit-logs`): Tracks logins, failed and blocked logins (`auth.login_failed`, `auth.login_blocked`), password changes (`auth.password_changed`), postings, reversals, settings changes, and filings with user, IP, and timestamp.

---

## Project Structure

```text
app/
├── Http/Controllers/Api/V1/   # 25 REST API v1 controllers
├── Models/                    # Eloquent models (GL, VAT, TDS, Payroll, IRD compliance, RBAC)
└── Services/                  # Domain services (JournalPostingService, NepalVatReportService,
                               #   PayrollService, PayrollTaxCalculatorService, SalesService, etc.)
database/
├── migrations/                # Schema migrations (Core ERP, Payroll, IRD compliance tables)
└── seeders/                   # SystemSeeder, ChartOfAccountsSeeder, PayrollSeeder
resources/js/
├── components/                # Layout, Command Palette, Change Password modal, PageHeader
├── context/                   # AuthContext (token & permission state)
├── lib/                       # API client, Bikram Sambat helper, motion utilities
└── pages/                     # 21 SPA pages mapped in App.tsx
routes/
├── api.php                    # All /api/v1/* endpoints
└── web.php                    # SPA catch-all entry
tests/Feature/                 # Phase 1–9 + Dashboard PHPUnit feature test suites
```

---

## Quick Start (Local Development)

### Prerequisites
- **PHP** `>= 8.3` with `pdo_mysql`, `mbstring`, `openssl`, `tokenizer`, `xml`
- **Composer** `>= 2.x`
- **Node.js** `>= 20.x` & **npm**
- **MySQL** `>= 8.0` (tested with MySQL 8.4)

### 1. Clone & Install Dependencies

```bash
composer install
npm install
```

### 2. Configure Environment & MySQL

Copy `.env.example` to `.env` and set your MySQL credentials:

```bash
cp .env.example .env
php artisan key:generate
```

Default `.env.example` database configuration:

```env
APP_NAME="Enova Tech Solution ERP"
APP_TIMEZONE=Asia/Kathmandu
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=enova_accounting
DB_USERNAME=enova
DB_PASSWORD=secret
```

Create the MySQL user and databases (development + test database configured in `phpunit.xml`):

```sql
CREATE USER 'enova'@'localhost' IDENTIFIED BY 'secret';
CREATE DATABASE enova_accounting CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE enova_accounting_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL PRIVILEGES ON enova_accounting.* TO 'enova'@'localhost';
GRANT ALL PRIVILEGES ON enova_accounting_test.* TO 'enova'@'localhost';
```

### 3. Migrate & Seed Initial Data

```bash
php artisan migrate
php artisan db:seed
```

This seeds:
- **Chart of Accounts** (`ChartOfAccountsSeeder`) & system bank/petty-cash accounts
- **RBAC Permissions & 4 Roles**: `admin` (Administrator), `accountant` (Accountant), `sales_ops` (Sales & Operations), `viewer` (Auditor / Viewer)
- **Company Settings** (`Enova Tech Solution Pvt. Ltd.`), **Currencies** (`NPR`, `USD`, `EUR`, `GBP`, `AUD`, `INR`), and **Fiscal Years** (`2082/83` and active `2083/84`)
- **Nepal Payroll Tax Slabs & Statutory Configs** (`PayrollSeeder`)

### 4. Build Assets & Run Servers

```bash
npm run build
```

For active development (run in separate terminals, or use `composer run dev`):

```bash
php artisan serve
npm run dev
```

Visit `http://localhost:8000` in your browser.

---

## Initial Accounts & Seeding Credentials

Set strong initial passwords in `.env` before running `php artisan db:seed`:

```env
SEED_ADMIN_PASSWORD=your-strong-admin-password
SEED_ACCOUNTS_PASSWORD=your-strong-accounts-password
```

If omitted, `SystemSeeder` generates random 16-character passwords on first creation and prints them once in the seeder console output. Re-running `db:seed` uses `firstOrCreate` and will **not** overwrite existing user passwords.

| Role | Email |
| --- | --- |
| **Administrator** (`admin`) | `admin@example.test` |
| **Accountant** (`accountant`) | `accounts@example.test` |

> **Security Tip:** Users can rotate passwords anytime using the key icon (**Change My Password**) in the sidebar footer, and administrators can reset accounts from **Users** (`/users` → **Reset Password**).

---

## Testing & Verification

Run the PHPUnit feature test suite (runs against `enova_accounting_test` via `phpunit.xml` with `RefreshDatabase`):

```bash
php artisan test --compact
```

Run code formatting, TypeScript type-checking, and production bundle verification:

```bash
vendor/bin/pint --format agent
npx tsc --noEmit
npm run build
```

Run dependency security audits:

```bash
composer audit --no-interaction
npm audit --omit=dev
```

---

## Production Deployment Checklist

Before deploying to a live server:

1. **Environment Variables (`.env`)**:
   - Set `APP_ENV=production`
   - Set `APP_DEBUG=false`
   - Set `APP_URL=https://your-domain.com`
   - Set `SANCTUM_EXPIRATION_MINUTES=480` (or stricter session timeout)
   - Use strong, unique `APP_KEY` and MySQL `DB_PASSWORD`
2. **Credentials**: Ensure unique, strong passwords are set for `admin@example.test` and `accounts@example.test` (via `SEED_ADMIN_PASSWORD` / `SEED_ACCOUNTS_PASSWORD` before initial seed or via **Change My Password** / **Users → Reset Password**).
3. **Caches & Assets**:
   ```bash
   npm run build
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   ```
4. **HTTPS & Backups**:
   - Terminate TLS (HTTPS) in front of Laravel (Nginx/Caddy).
   - Schedule automated daily `mysqldump --single-transaction` backups of MySQL and encrypted backups of `storage/app/private` (uploaded voucher/tax attachments).

---

## License

This project is open-sourced under the [MIT License](https://opensource.org/licenses/MIT).
