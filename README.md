# Access Exception Control (AEC)

AEC is a **B2B Enterprise SaaS application** designed to manage temporary access privileges, controlled security policy exceptions, and break-glass emergency overrides in mid-to-large organizations. 

It solves the lack of traceability, inconsistent approval workflows, orphaned permissions, and poor audit readiness (ISO 27001, SOC 2) that organizations suffer when managing security exceptions via ticketing systems, spreadsheets, or emails.

---

## 🏗 Architecture & Tech Stack

AEC is built as a **Majestic Monolith** using the following stack:
- **Backend:** PHP 8.3 + Laravel 11 (or latest)
- **Frontend:** Vue 3 + Inertia.js (Composition API)
- **Database:** MySQL
- **Styling:** Custom Enterprise CSS System (Dark Mode supported)

### Key Architectural Concepts
1. **Strict Multi-Tenancy:** Data isolation is enforced via a centralized `HasTenancy` trait and global scopes applied strictly at the model level.
2. **Immutable Audit Logs:** Append-only architecture to guarantee compliance. The system overrides Eloquent's `save()`, `update()`, and `delete()` on audit models, securing entries via SHA-256 hash chains.
3. **Dynamic Approval Engine:** Rules are evaluated at runtime dynamically routing requests to Requesters, Managers, Asset Owners, and Security Reviewers based on matrix-calculated risk scores.
4. **State Machine Lifecycle:** Exceptions transition through strictly enforced states (Draft → Submitted → Under Review → Approved → Expiring Soon → Closed/Revoked).

---

## 🚀 Features (MVP)

- **Request Wizard:** 4-step wizard calculating real-time risk scores (0-100 matrix) based on privilege type, environment (Prod, Dev, etc.), data sensitivity, duration, and vendor involvement.
- **Break-Glass Activation:** Emergency access protocol granting immediate auto-approval with enforced, mandated 24-hour post-hoc security review.
- **Compensating Controls Tracker:** For High/Critical risk requests, forces the requester to propose security controls (e.g., monitoring, IP restriction) that must be verified before approval.
- **Role-Based Dashboards:** Distinct tailored UI experiences depending on the user's role (`tenant_admin`, `auditor`, `manager`, `requester`, `security_reviewer`, `asset_owner`).
- **Watchdog Scheduler:** Background process to monitor expiration SLAs, automatically escalate stalled reviews, and revoke expired exception privileges.
- **Extensions:** Active exceptions can request a new end date; a manager or security reviewer decides (security re-approval once the tenant's extension limit is exceeded).
- **Self-service sign-up:** Registering creates a new organization with the user as Tenant Admin and the default approval rules.
- **Administration (Tenant Admin):** manage users and roles, assets (owner, environment, data classification), vendors, business units and the approval rules (conditions, ordered steps, timeouts and quorum), within the plan limits.
- **Quorum steps:** a step can require N different approvers of a role (topped up with admins when needed); all must approve.
- **E-mail notifications:** approvers of the current step, delegated/escalated approvers, security on break-glass, and the requester on approval, rejection, revocation, extensions and expiry. Every attempt is logged in `notification_logs`.
- **Break-glass 24h SLA:** an unreviewed activation is flagged in the audit trail and alerted to security and admins after 24h.
- **Evidence attachments:** upload files (PDF, images, Office, CSV/TXT, ZIP up to 10 MB), optionally private or linked to a control; SHA-256 recorded in the audit log.
- **Drafts and risk override:** drafts can be saved, edited and deleted; security can adjust a risk score with a justification, which re-evaluates the approval flow without losing decision history.

---

## 🛠 Local Setup Instructions

1. **Clone the repository and install dependencies:**
   ```bash
   composer install
   npm install
   ```

2. **Environment Setup:**
   Copy the `.env.example` to `.env` and configure your database parameters.
   ```bash
   cp .env.example .env
   php artisan key:generate
   ```
   *Make sure your database connection (MySQL) is properly configured in `.env`.*

3. **Database Migration & Seeding:**
   The project includes a robust seeder for demonstrating the workflows right away.
   ```bash
   php artisan migrate:fresh --seed
   ```

4. **Build the Frontend Assets:**
   ```bash
   npm run build
   # Or for active development: npm run dev
   ```

5. **Run the Application & Watchdog:**
   Serve the application via your preferred local environment (e.g. WAMP, Laravel Valet, or Artisan).
   ```bash
   php artisan serve
   ```
   To test background timeout and expiration evaluations:
   ```bash
   php artisan aec:watchdog
   ```

### Production notes
- **Scheduler:** the watchdog runs hourly through Laravel's scheduler. Add this cron entry on the server:
  ```
  * * * * * cd /path/to/aec && php artisan schedule:run >> /dev/null 2>&1
  ```
- **E-mail:** set `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD` and `MAIL_FROM_ADDRESS` in `.env` (the default `log` mailer writes e-mails to `storage/logs/laravel.log`). `APP_URL` must be the public URL so links in e-mails work.
- **Attachments** are stored on the private `local` disk (`storage/app/private`); include it in backups.

6. **Run the test suite:**
   ```bash
   php artisan test
   ```
   Feature tests cover the full lifecycle (approval order, rejection, self-approval, compensating controls, break-glass, revoke, extensions, closure, watchdog, tenant isolation and audit-log integrity). They use in-memory SQLite and do not need a Vite build.

> Requires PHP 8.3 – 8.5 (the locked dependencies do not install on PHP 8.6 yet).

---

## 🔑 Demo Credentials

The database seeder provisions a demo tenant (**Acme Corp Demo**) with a populated set of users mirroring a real-world enterprise structure. 

| Role | Email | Password |
|------|-------|----------|
| **Tenant Admin** | `admin@acme.local` | `password` |
| **Manager** | `manager@acme.local` | `password` |
| **Security Reviewer** | `security@acme.local` | `password` |
| **Security Reviewer (2nd, quorum)** | `security2@acme.local` | `password` |
| **Auditor** | `auditor@acme.local` | `password` |
| **Requester** | `requester@acme.local` | `password` |
| **Asset Owner** | `assetowner@acme.local` | `password` |

*Tip: Log in as a `requester` to initiate a request, and then as `manager` or `security` to approve it in the Approvals Inbox.*

---

## 🛡 Security & Compliance Note
AEC is specifically built with **ISO 27001 / SOC 2** readiness in mind. Any direct database modifications (e.g. via Tinker or raw SQL bypasses) on the Audit Log will break the cryptographical hash chain, purposefully triggering integrity alerts within the platform.
