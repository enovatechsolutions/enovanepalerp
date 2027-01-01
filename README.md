# Enova ERP

**Enova ERP is an open-source accounting, tax, and payroll system for Nepali companies.** It covers double-entry accounting, Nepal VAT and TDS, multi-currency invoicing, and Nepal payroll, for one or many companies. It is built with **Laravel 13**, **React 19 + TypeScript**, and **MySQL**.

- **Host it yourself:** Free to use, change, and share under the [AGPL-3.0 license](#license). Start with the [Quick Start](#quick-start-local-development).
- **Cloud version: available soon.** It is for companies that do not want to run their own server.

> [!IMPORTANT]
> **Enova ERP is not approved or certified by the Inland Revenue Department (IRD).** It is not a CBMS or e-billing system, and it does not send any return to the IRD. It keeps your records, calculates the figures, and shows you step by step how to enter them on the IRD Taxpayer Portal yourself. If the law requires your business to use IRD-approved billing software, do not issue your invoices with this application. Have an accountant check your figures before you file.

## Why This Project Exists

I made Enova ERP as a hobby project, for my own use. I am sharing it as open source because it might help other people too.

It is for startups and small offices that want to keep their records in one place: sales, purchases, salaries, expenses, and taxes. When it is time to file VAT and TDS, the built-in guide takes you through the IRD portal step by step.

![Dashboard with cash, revenue, receivables, profit, payables and the VAT of the month](.github/screenshots/dashboard.png)

![VAT return of one Nepali month with Schedules 7 and 10](.github/screenshots/vat-return.png)

The screenshots show the demo company with invented figures.

---

## Tech Stack

| Layer | Technology |
| --- | --- |
| **Backend** | PHP `>= 8.4.1` (tested on PHP 8.5), Laravel `^13.17`, Laravel Sanctum `^4.0` |
| **Database** | MySQL (`enova_accounting` / `enova_accounting_test` for PHPUnit) |
| **Frontend** | React `^19.3`, TypeScript `^7.0`, React Router `^7.18`, Tailwind CSS `^4.0`, Vite `^8.0`, Lucide Icons |
| **Quality & Testing** | PHPUnit `^12.5`, Laravel Pint `^1.27` |

---

## Core Modules & Features

### 1. Double-Entry General Ledger & Fiscal Periods
- **Chart of Accounts & Bank Accounts** (`/accounts`): System control accounts (`1200`, `1250`, `2200`, `2310`, `2320`, `2330`, etc.) alongside custom asset, liability, equity, revenue, and expense accounts.
- **Balanced Journal Engine** (`/journals`): Draft, post, and reverse journal entries (`JournalPostingService`) enforcing strict NPR debit/credit equality. Entries of invoices, bills, payments, claims, assets and payroll are corrected on their own pages (`JournalReversalService`).
- **Fiscal Years & BS Calendar** (`/fiscal-years`): Bikram Sambat fiscal years (`2082/83`, `2083/84`) and 12 BS monthly fiscal periods (`Shrawan`–`Ashadh`) with period locking (`lock`/`unlock`) to prevent backdated postings.

### 2. Multi-Currency Invoicing & Purchases
- **Clients, Vendors & Catalog** (`/clients`, `/vendors`, `/items`): PAN/VAT numbers, domestic vs. foreign B2B clients, local/import/zero-rated vendors, and service/product catalog.
- **Sales Quotations, Invoices & Credit Notes** (`/sales`): Draft, post, reverse, and print tax invoices for domestic taxable (`13%` VAT), exempt, and foreign export (`0%` VAT) supplies in `NPR`, `USD`, `EUR`, `GBP`, `AUD`, or `INR` using effective exchange rates.
- **Purchase Bills, Expenses & Debit Notes** (`/purchases`): Local VAT bills, non-VAT bills, imports, foreign SaaS reverse-charge tracking, and debit notes.
- **Payments, Receipts & Bank Transfers** (`/payments`): Customer receipts, vendor disbursements, inter-bank transfers, TDS withholding/receivable tracking (`tds_entries`), and **IRD Sec 21 warning** detection for single cash payments exceeding NPR 25,000.

### 3. Nepal Tax & IRD Compliance
- **Tax Rates & TDS Categories** (`/tax-config`): Effective-date versioned VAT and TDS categories (e.g., `TDS-FOREIGN-SAAS-15`).
- **VAT Schedules (7, 8, 9, 10)** (`/vat-reports`):
  - **Schedule 7 (VAT Account Ledger)**, **Schedule 8 (Purchase Register)**, **Schedule 9 (Sales Register)**, and **Schedule 10 (VAT Return)** with finalization & settlement journal posting.
- **IRD Portal Filing Sheet** (`/ird-filing`):
  - Auditor-ready single-screen summary matching IRD portal sections: VAT Return box values, Monthly e-TDS return breakdown (party PAN, gross, TDS, section code, deposit status), Annual Income Tax Sec 94 advance tax installments (`40%` Poush / `70%` Chaitra / `100%` Ashadh), and Annex 13 high-value party threshold check (NPR 100,000+ counterparties).
- **Filing Guide** (`/ird-filing`, **How to File & Tax Rates**): Step-by-step instructions for the monthly VAT return, e-TDS, tax on foreign vendors, advance tax, and the annual D-03 with Annex 13.
- **Financial Statements & Compliance** (`/financial-reports`): Trial Balance, Profit & Loss, Balance Sheet, Cash Flow, Annex 13, and Sec 94 Advance Tax tracking (`1250` Advance Income Tax Receivable).

### 4. Nepal Payroll, Attendance & Statutory Deposits
- **Employees, Tax Declarations & Contracts** (`/employees`): Citizenship/PAN/SSF details, marital status (`single`/`married`), private insurance/CIT/medical rebates, contract salary structures, generated contract document view, and **Company Bears Tax (gross-up)** option alongside standard employee-borne tax withholding.
- **Attendance & Timesheets** (`/attendance`): Monthly attendance tracking and approval per employee and BS payroll period.
- **Payroll Runs & Disbursements** (`/payroll`):
  - Configurable progressive Nepal Income Tax slabs & SST (`1%`) and SSF (`11%` employee + `20%` employer) rates (`PayrollTaxCalculatorService`).
  - Run approval posts salary expense & statutory liability journals (`2310` Salary TDS/SST, `2320` SSF Payable, `2330` Festival/Gratuity).
  - Individual employee salary disbursements, payment reversals, statutory tax/SSF deposit recording with voucher/e-TDS reference, employee final settlements, and payroll summary reports.

### 5. Several Companies in One Installation
- **Separate books**: Every company has its own accounts, records, numbering, tax rates, roles, files, and audit log. The database connection limits every query to the selected company, refuses SQL that leaves this filter out, and foreign keys refuse links between companies.
- **One login, several companies**: A person can belong to more than one company, with different roles in each, and changes company in the sidebar.
- **People** (`/users`): A company administrator creates logins for new people. Somebody who already has a login receives an invitation link and must accept it.
- **Signing up** (`/signup`): Anybody can confirm their email address and create a login with a new company, unless the server operator turns this off.

### 6. Security, RBAC, Attachments & Audit Trail
- **Authentication & Password Management**: Laravel Sanctum API tokens with configurable expiration (`SANCTUM_EXPIRATION_MINUTES`, default `480` minutes), login rate limiting per address (`throttle:10,1`) and per account (10 attempts in 15 minutes), sign-out of other devices when a password changes or an account is deactivated, self-service **Change My Password** modal (`POST /api/v1/auth/change-password`), and admin **Reset Password** UI on `/users`.
- **Role-Based Access Control (RBAC)** (`/users`): Granular `.view`, `.create`, `.post`, `.reverse`, `.manage`, `.approve`, and `.pay` permissions across every module.
- **Private Document Attachments**: Supports uploading and downloading vouchers/receipts tied to invoices, bills, payments, journals, employees, payroll deposits, VAT returns, and advance tax installments, with strict cross-module permission validation in `AttachmentController`.
- **Immutable Audit Logs** (`/audit-logs`): Tracks logins, failed and blocked logins (`auth.login_failed`, `auth.login_blocked`), password changes (`auth.password_changed`), postings, reversals, settings changes, and filings with user, IP, and timestamp.

---

## Project Structure

```text
app/
├── Http/Controllers/Api/V1/   # REST API v1 controllers
├── Models/                    # Eloquent models (GL, VAT, TDS, Payroll, IRD compliance, RBAC)
├── Support/Database/          # The MySQL connection that keeps companies apart
└── Services/                  # Domain services (JournalPostingService, NepalVatReportService,
                               #   PayrollService, PayrollTaxCalculatorService, SalesService, etc.)
database/
├── migrations/                # Schema migrations (Core ERP, Payroll, IRD compliance tables)
└── seeders/                   # Defaults of a new company, roles and permissions, demo company
resources/js/
├── components/                # Layout, Command Palette, Change Password modal, PageHeader
├── context/                   # AuthContext (token, company & permission state)
├── lib/                       # API client, Bikram Sambat helper, motion utilities
└── pages/                     # SPA pages mapped in App.tsx
routes/
├── api.php                    # All /api/v1/* endpoints
└── web.php                    # SPA catch-all entry
tests/Feature/                 # PHPUnit feature tests
```

---

## Quick Start (Local Development)

### Prerequisites
- **PHP** `>= 8.4.1` with `pdo_mysql`, `bcmath`, `mbstring`, `openssl`, `tokenizer`, `xml`
- **Composer** `>= 2.x`
- **Node.js** `>= 20.x` & **npm**
- **MySQL** `>= 8.0` (tested with MySQL 8.4). MariaDB `>= 10.6` should work with `DB_CONNECTION=mariadb`, but is not tested. Other databases are refused.

### 1. Clone & Install Dependencies

```bash
git clone https://github.com/enovatechsolutions/enovanepalerp.git
cd enovanepalerp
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
APP_NAME="Enova ERP"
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

### 3. Create the Tables and the First Company

```bash
php artisan migrate
php artisan company:create
```

`company:create` asks for the name, PAN, address, and first administrator. The company starts with a chart of accounts, tax rates, the current fiscal year, and four roles: `admin` (Administrator), `accountant` (Accountant), `sales_ops` (Sales & Operations), and `viewer` (Auditor / Viewer).

To look around first, create the demo company instead. This works only in an installation without companies:

```bash
php artisan db:seed
```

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

## Companies and Logins

| Command | Purpose |
| --- | --- |
| `php artisan company:create` | Create a company with its first administrator |
| `php artisan company:list` | Show all companies with their ids |
| `php artisan company:invite-admin <company> <email>` | Give a company a further administrator |
| `php artisan company:deactivate <company>` | Close a company for everybody. Its records stay |
| `php artisan company:activate <company>` | Open it again |
| `php artisan user:reset-password <email>` | Set a new password and end all sessions of that login |
| `php artisan user:change-email <email> <new-email>` | Change the email of a login |

Signed-in people can create companies in the app only when `COMPANY_CREATION_ENABLED=true`. `COMPANY_CREATION_LIMIT` sets how many companies one person can create.

People without a login can sign up unless `COMPANY_SIGNUP_ENABLED=false`. They enter their email at `/signup`, open the link they receive, and then choose a password and describe their company. The link works for 24 hours. Nothing is stored before it is opened. Signing up needs a real `MAIL_MAILER` and the right `APP_URL`, because the link starts with it. In development, the `log` mailer writes the link to `storage/logs/laravel.log`.

An administrator can change the name, email, and password only of somebody who belongs to no other company. Use the two `user:` commands for anybody else.

Two things can be noticed across companies. An administrator who adds a person learns whether that email already has a login on this server, but not in which company. The numbers of records in web addresses and API answers are counted for the whole server, so gaps show how many records the other companies add. Invoice, journal, and other document numbers have no such gaps.

The demo company has two logins. Set their passwords in `.env` before `php artisan db:seed`, or the seeder generates them and prints them once:

```env
SEED_ADMIN_PASSWORD=your-strong-admin-password
SEED_ACCOUNTS_PASSWORD=your-strong-accounts-password
```

| Role | Email |
| --- | --- |
| **Administrator** (`admin`) | `admin@example.test` |
| **Accountant** (`accountant`) | `accounts@example.test` |

---

## Running a Paid Cloud Server

Skip this section when you host Enova ERP for your own companies. Nothing in it applies while `CLOUD_ENABLED=false`, which is the default.

With `CLOUD_ENABLED=true`, other companies can use your server and pay you for it:

1. A new company waits until you approve or refuse it. You get an email for each one.
2. An approved company can use everything for 30 days for free. Its administrators get an email 7 days and 1 day before the end.
3. To continue, an administrator transfers the price to your bank account and uploads the deposit slip under **Billing**. You check that the money arrived, then approve the slip. That moves the end date by one month or one year.
4. After the end date, people can still sign in, read, and export everything, but not add or change records. Nothing is deleted.

To set it up:

1. Set `CLOUD_ENABLED=true`, a real `MAIL_MAILER`, and the right `APP_URL`. Then run `php artisan config:cache`.
2. Make your own login the operator with `php artisan cloud:operator <email>`. Add `--remove` to take the right away. This command is the only way to give it.
3. Sign in again and open **Cloud Operator** > **Payment Details**. Enter your company name, contact email, prices, bank account, and QR code.
4. Have a lawyer check the texts at `/terms` and `/privacy`. They are drafts, in `resources/views/legal`. Everybody who creates a company must accept them.
5. Check that the cron entry for `schedule:run` works. It sends the reminders at 09:00 Nepal time.
6. Check that your host makes a daily backup of the database and of `storage/app/private`, and restore one as a test.

The operator page shows the name, PAN, city, administrators, end date, and deposit slips of each company. It never shows their books.

Companies from before you turned this on never get an end date. The same is true for companies made with `php artisan company:create`. Turning `CLOUD_ENABLED` off again opens every company to its people, also those that wait or have ended.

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
   - Set `TRUSTED_PROXIES` when a proxy or load balancer is in front of the server. Without it, all visitors share one address and one rate limit.
   - Set up a real `MAIL_MAILER`. The default `log` sends nothing and writes the emails, with the passwords of shared bills and the invitation links, to `storage/logs`.
2. **Company**: Create it with `php artisan company:create`. Do not run `php artisan db:seed`: it creates the demo company.
3. **Caches & Assets**:
   ```bash
   npm run build
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   ```
4. **Scheduler**: Run `php artisan schedule:run` every minute with cron. It sends the IRD filing reminders, and the payment reminders of a [paid cloud server](#running-a-paid-cloud-server). No queue worker is needed.
5. **HTTPS & Backups**:
   - Terminate TLS (HTTPS) in front of Laravel (Nginx/Caddy).
   - Schedule automated daily `mysqldump --single-transaction` backups of MySQL and encrypted backups of `storage/app/private` (uploaded voucher/tax attachments).
6. **Updates**: Make a backup, then run:
   ```bash
   php artisan migrate --force
   php artisan db:seed --class=RolesAndPermissionsSeeder --force
   ```
   The seeder adds new permissions to all companies and changes nothing else.

### Hosting on cPanel

The account needs PHP 8.4.1 or later and MySQL 8.0 or later, or MariaDB 10.6 or later. Check both before you buy it. The steps below are not yet tested on a real cPanel account.

1. On your computer, run `composer install --no-dev --optimize-autoloader` and `npm run build`.
2. Upload the project, with `vendor/`, `public/build/`, and `database/`, to a folder outside `public_html`, such as `/home/<account>/enova`. Leave out `node_modules/`, `tests/`, `.git/`, and your own `.env`.
3. Point the document root of the domain to `/home/<account>/enova/public`. Any other root makes `.env` and the uploaded files public.
4. In **MySQL Databases**, create a database and a user with all privileges on it.
5. Create `.env` from `.env.example` with the production values above and the database name, user, and password. cPanel puts the account name in front of both names.
6. In **Terminal** or over SSH:
   ```bash
   cd ~/enova
   php artisan key:generate
   php artisan migrate --force
   php artisan company:create
   php artisan config:cache
   ```
7. In **Cron Jobs**, add this entry for every minute:
   ```bash
   cd /home/<account>/enova && php artisan schedule:run >/dev/null 2>&1
   ```

`php` must be version 8.4.1 or later in Terminal and in cron too. Check it with `php -v`. Many hosts offer the full path, such as `/opt/cpanel/ea-php84/root/usr/bin/php`.

---

## Contributing

Report bugs and suggest features in [GitHub Issues](https://github.com/enovatechsolutions/enovanepalerp/issues), but report security problems as described in [SECURITY.md](SECURITY.md). Pull requests are welcome. For a larger change, open an issue first. Before you send a pull request, run the checks in [Testing & Verification](#testing--verification) and add a test for changed behavior.

---

## License

Copyright (C) 2026-2027 Enova Tech Solution Pvt. Ltd.

Enova ERP is free software under the [GNU Affero General Public License, version 3](LICENSE) (AGPL-3.0). You may use, change, and share it. Whoever shares a changed version, or lets other people use one over a network, must offer them its source code under the same license. It comes without any warranty.
