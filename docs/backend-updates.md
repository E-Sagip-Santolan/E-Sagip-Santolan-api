# E-Sagip Backend — Phase Update Log

Living changelog tracking every backend update across Phases 1–8 for `esagip-api`.

> **Entry format for each update:**
> - *Timestamp (italic)*
> - **Brief description** of what changed
> - **Files & schema/API impact**
> - **Security / verification notes** (tests, Postman, next step)

## Phase 7 — E-Sagip Guide (Gemini Gateway)

### Task 1 & Task 2: Guide Contract, Grounded Retrieval & Gemini Gateway
*December 3, 2026 — 9:50 PM PHT*

**Brief description:**
Documented and built the E-Sagip Guide assistant (`POST /api/guide/ask`), connecting approved Barangay Santolan content with Google Gemini (`gemini-3.1-flash-lite`) plus keyword/fallback safety nets, urgent-word emergency contacts, and privacy-preserving rate limits.

**Task 1 — API Contract & Docs:**
- Added `POST /api/guide/ask` contract, rate-limit notes, privacy disclosure, and `preparedness_tips.keywords` field to `docs/api.md` and `docs/postman/esagip-api.postman_collection.json`.
- Updated `docs/context.md` and `AGENTS.md` to Phase 7.

**Task 2 — Gemini Gateway & Retrieval:**
- Added Gemini and Guide configuration (`config/services.php`, `config/guide.php`, `.env.example`, named `guide` rate limiter in `AppServiceProvider`).
- Built `GuideRetriever` (scores `preparedness_tips` and `app_help_entries` `+3` title/keywords and `+1` body, attaches `evacuation_centers` and `emergency_contacts` when urgent/directory-related, and appends the 2 newest published advisories/alerts within ~3,000 chars; skips Gemini on unmatched off-topic questions).
- Built `GeminiClient` (`v1beta/models/{model}:generateContent`, `x-goog-api-key`, 8s timeout, `maxOutputTokens: 400`, `temperature: 0.2`, logs status code only on failure).
- Built `AskGuideRequest` (`max:200`) and `GuideController::ask` behind `auth:sanctum`, `approved_volunteer`, `throttle:guide`, and midnight `Asia/Manila` Cache counters for `GUIDE_USER_PER_DAY` and `GUIDE_GLOBAL_PER_DAY` with zero question/answer logging.
- Added `tests/Feature/GuideAskTest.php` and updated `tests/Feature/Phase6SecurityAuditTest.php`.

---

## Phase 6 — Hardening and Pilot Readiness

### Task 1: Backend Security Pass & Postman Security Runners
*December 1, 2026 — 9:45 PM PHT*

**Brief description:**
Completed the Phase 6 backend security audit across all 44 merged API routes, added automated security regression tests, added Postman `No token` and `Volunteer token` test folders, and verified clean dependencies.

**What changed:**
- Audited `php artisan route:list --path=api` (all 44 routes): confirmed only the 6 expected public routes lack `auth:sanctum`, all protected routes enforce `auth:sanctum`, `throttle:api`, and role/permission middleware, and all list endpoints cap `per_page` at `50`.
- Added `tests/Feature/Phase6SecurityAuditTest.php` verifying public-route allowlisting, `401` on all 38 protected routes without a token, `403` on all 25 admin/superadmin routes with an approved volunteer token, `per_page=51` returning `422`, and throttle middleware attachment.
- Added top-level `No token` (38 requests asserting `401`) and `Volunteer token` (25 requests asserting `403`) folders to `docs/postman/esagip-api.postman_collection.json`, plus `volunteer_token` in `docs/postman/local.postman_environment.json`.
- Updated `docs/system-design.md`, `docs/context.md`, and `AGENTS.md` for Phase 6.

**Security & verification notes:**
- `composer audit`: **No security vulnerability advisories found.**
- `phpunit.xml`: verified isolated to SQLite `:memory:` (`DB_URL=""`).
- Full PHPUnit suite: **193 / 193 tests passing (1,355 assertions)**.

---

## Phase 5 — Dashboard, Reports & Activity Logs

### Task 1 & Task 2: API Contract and Admin Workflows
*December 1, 2026 — 8:40 AM PHT*

**Brief description:**
Documented the Phase 5 API contract and implemented the admin dashboard, operations reports and CSV exports, and activity-log listing and CSV export.

**Task 1 — API Contract & Docs:**
- Added the Phase 5 dashboard, reports, activity-log, and Community endpoint contracts to `docs/api.md`.
- Added the Phase 5 mobile and admin requests to the Postman collection and updated the Phase 5 project scope.

**Task 2 — Dashboard, Reports & Activity Logs:**
- Added the admin dashboard endpoint with summary counts, bounded operation and approval lists, and the latest published emergency alert.
- Added the operations JSON report, volunteer-roster and operations CSV exports, and reusable UTF-8/formula-safe CSV streaming.
- Added paginated and filtered activity-log listing and CSV export, protected by server-side permission middleware and export activity logging.
- Community database schema and the idempotent seeder are present; Suba's Community endpoints and frontend integration remain pending merge.

**Verification & Migration Notes:**
- Full PHPUnit suite: **178 / 178 tests passing (1,147 assertions)**.
- No new migration was needed on Palagam's side for the dashboard, reports, or activity-log endpoints.
- Laravel Pint and `git diff --check` passed.

---

## Phase 4 — Attendance & Participation

### Task 1 & Task 2: Attendance Foundations and Admin Workflows
*November 30, 2026 — 1:20 AM PHT*

**Brief description:**
Completed the Phase 4 attendance foundations and admin attendance workflows, including automatic absence marking when operations are completed.

**Task 1 — Foundations and admin list:**
- Finalized the Phase 4 API contract and Postman requests.
- Added the `Attendance` model and relationships, verified-hours calculation, and operation check-in-code generation with admin-only API visibility.
- Implemented the permission-protected admin attendance list with filters, counts, pagination, and privacy-safe responses.
- PHPUnit full suite after Task 1: **130 tests passing (757 assertions)**.

**Task 2 — Admin actions and completion behavior:**
- Added admin attendance confirmation, rejection, manual entry, and operation check-in-code regeneration with activity logging and permission checks.
- Added automatic `absent` records for active sign-ups without an existing attendance record when an operation is completed.
- Added operation status guards and numeric route parameter constraints.
- PHPUnit full suite after Task 2: **153 tests passing (893 assertions)**.

**Migration & Integration Notes:**
- No new migration was required; the existing `attendance` table migration is already applied on Neon.
- Volunteer check-in/check-out endpoints and integration remain pending Suba's merge.

---

## Phase 3 — Operations and Sign-Up
https://github.com/E-Sagip-Santolan/E-Sagip-Santolan-api/pull/23/conflict?name=docs%252Fbackend-updates.md&ancestor_oid=d1fb05ac93406326dca96312070f1db8abec23a4&base_oid=42b6a2f13f86faaaf55d29849c763b5954e85b53&head_oid=3398ecb328623499c9ba58c6c3e77662139d1d2b
### Update 3.9: Valid ID Upload on Registration & Admin-Only ID Review
*November 29, 2026 — 2:35 PM PHT*

**Brief description:**
Added required Valid ID image upload (`valid_id`, JPG/PNG, max 5 MB via `multipart/form-data`) to `POST /api/register`, stored privately in PostgreSQL (`volunteer_profiles`), plus an admin-only `GET /api/volunteers/{id}/id-document` streaming endpoint with `activity_logs` IP auditing.

**What changed:**
- Added additive migration `2026_11_29_150000_add_id_document_fields_to_volunteer_profiles_table.php` (`id_document_data`, `id_document_mime`, `id_document_size`, `id_document_uploaded_at`).
- Updated `VolunteerProfile` (hiding `id_document_data`), `RegisterRequest` (multipart boolean normalization + `valid_id` rules), `AuthController::register()`, `VolunteerResource` (`has_valid_id`, `id_document_uploaded_at`), `VolunteerController::idDocument()`, and `routes/api.php`.
- Updated `RegisterTest`, added `VolunteerIdDocumentTest`, and synced `docs/erd.dbml`, `docs/api.md`, `docs/context.md`, and `docs/postman/esagip-api.postman_collection.json`.

**Verification & Documentation Notes:**
- PHPUnit: `php artisan test` — **112 / 112 tests passing (647 assertions)**.
- **Deployment note:** Run `php artisan migrate --force` on Neon so `volunteer_profiles` gets the new ID columns.

---

### Update 3.8: Admin Sign-Up Roster and Removal
*November 29, 2026*

**Brief description:**
Added protected admin endpoints for listing operation sign-ups and removing a volunteer before an operation starts.

**What changed:**
- Added `OperationSignupListResource` and `ListOperationSignupsRequest` for the admin roster response and pagination validation.
- Added `GET /api/operations/{id}/signups` and `DELETE /api/operations/{id}/signups/{userId}` behind Sanctum, API rate limiting, and `operation_management` permission middleware.
- Listed active sign-ups with volunteer contact details, safety acknowledgment data, ordering, and pagination metadata.
- Added transactional sign-up removal with volunteer/operation row locks, same-day allowance and availability synchronization, and `signup_removed` activity logging with request IP.
- Added `OperationAdminSignupsTest` coverage for permissions, pagination, contact data, removal, availability, same-day allowance, and activity logging.

**Verification & Documentation Notes:**
- PHPUnit: `php artisan test` — **107 / 107 tests passing (622 assertions)**, including all 7 admin sign-up tests.
- Laravel Pint: all changed PHP files pass formatting checks.
- **Next step:** Complete the Phase 3 integration and QA sign-off.

### Update 3.7: Cancel and Complete Operations
*November 29, 2026*

**Brief description:**
Added the admin endpoints for cancelling and completing operations.

**What changed:**
- Added `POST /api/operations/{id}/cancel` and `POST /api/operations/{id}/complete` behind Sanctum, API rate limiting, and `operation_management` permission middleware.
- Added locked, transactional status transitions that allow either action regardless of the operation's current state or start/end time.
- Preserved active sign-ups while synchronizing the affected volunteers' operation availability.
- Recorded `operation_cancelled` and `operation_completed` activity entries with request IP addresses.
- Added `OperationStatusTest` coverage for permissions, status changes, availability, sign-up preservation, and activity logs.

**Verification & Documentation Notes:**
- PHPUnit: `php artisan test` — **100 / 100 tests passing (587 assertions)**, including all 5 new operation status tests.
- Laravel Pint: all changed PHP files pass formatting checks.
- **Next step:** Implement the remaining Phase 3 operation management endpoints.

### Update 3.6: Create and Update Operations
*November 29, 2026*

**Brief description:**
Implemented authorized operation creation and partial updates with validation, transactional guards, skill synchronization, and activity logging.

**What changed:**
- Added `StoreOperationRequest` and `UpdateOperationRequest` for operation input validation.
- Added `POST /api/operations` and `PUT /api/operations/{id}` behind Sanctum, API rate limiting, and `operation_management` permission middleware.
- Normalized operation times to UTC, synchronized supplied skills, and returned the operation detail resource.
- Added locked updates with effective start/end validation, active-sign-up slot protection, cancelled-only revival, and safety-reminder version increments when trimmed text changes.
- Recorded `operation_created` and `operation_updated` activity entries with request IP addresses.
- Added `OperationWriteTest` coverage for permissions, successful writes, validation, status transitions, skills, reminders, and activity logs.

**Verification & Documentation Notes:**
- PHPUnit: **95 / 95 tests passing (557 assertions)**, including all 7 operation write feature tests.
- Laravel Pint: all changed PHP files pass formatting checks.
- **Next step:** Implement operation cancellation and completion.

### Update 3.5: Sign-Up Cancellation and My Tasks
*November 29, 2026*

**Brief description:**
Added volunteer-owned sign-up cancellation and the active My Tasks list.

**What changed:**
- Added `POST /api/operations/{id}/cancel-signup` and `GET /api/my-tasks` behind Sanctum, API rate limiting, and approved-volunteer middleware.
- Cancellation locks the volunteer and operation, changes only the caller's active sign-up to cancelled, frees the operation slot and same-day allowance, and synchronizes availability.
- My Tasks returns only the caller's active sign-ups for scheduled operations that have not ended, ordered by start time and ID.
- Added `OperationCancelAndMyTasksTest` coverage for permissions, cancellation limits, freed capacity/allowance, and task-list filtering.

**Verification & Documentation Notes:**
- PHPUnit: **88 / 88 tests passing (506 assertions)**, including all 5 cancellation and My Tasks feature tests.
- Laravel Pint: all changed PHP files pass formatting checks.
- **Next step:** Implement the remaining Phase 3 operation management endpoints.

### Update 3.4: Volunteer Operation Sign-Up
*November 29, 2026*

**Brief description:**
Implemented volunteer operation sign-up with capacity checks, safety acknowledgment, and the same-day operation limit.

**What changed:**
- Added `SignUpForOperationRequest` and `SignupResource` for request validation and the documented signup response.
- Added `POST /api/operations/{id}/signup` behind Sanctum, API rate limiting, and the approved-volunteer middleware.
- Saved the sign-up and safety acknowledgment transactionally, locking the volunteer and operation to prevent concurrent requests from bypassing the same-day limit or capacity check.
- Enforced one active sign-up per Asia/Manila calendar date; cancelled sign-ups and sign-ups on cancelled operations do not block another operation that day.
- Added `OperationSignupTest` coverage for permissions, validation, capacity, safety acknowledgment, and same-day blocking/release behavior.

**Verification & Documentation Notes:**
- PHPUnit: **81 / 81 tests passing (462 assertions)**, including all 8 operation sign-up feature tests.
- Laravel Pint: all changed PHP files pass formatting checks.
- **Next step:** Implement and test the remaining Phase 3 operation and sign-up endpoints.

### Update 3.3: Operation Browse and Detail Endpoints
*November 29, 2026*

**Brief description:**
Implemented authorized operation listing, filtering, and detail retrieval for the volunteer app and admin portal.

**What changed:**
- Added `ListOperationsRequest`, `OperationResource`, and `OperationDetailResource` to validate list filters and serialize the API contract.
- Added `OperationController` and registered `GET /api/operations` and `GET /api/operations/{id}` behind Sanctum, API rate limiting, and `operations.view`.
- Added derived-status SQL filtering, volunteer visibility restrictions, required-skill search, pagination metadata, sign-up counts, and detail safety-reminder fields.
- Added `OperationViewTest` coverage for permissions, filters, pagination, derived values, detail responses, and errors.

**Verification & Documentation Notes:**
- PHPUnit: **73 / 73 tests passing (418 assertions)**.
- Laravel Pint: changed endpoint PHP files pass formatting checks.
- **Next step:** Implement operation creation, editing, cancellation, and completion.

---

### Update 3.2: Phase 3 Database and Model Foundations
*November 29, 2026*

**Brief description:**
Added the Phase 3 operation model, access middleware, and migration updates while preserving the already-merged table-creation migrations.

**What changed:**
- Added an additive migration for required operation end-time and safety-reminder fields, legacy-row backfill, and operation/sign-up filter indexes. Existing Phase 3 table migrations were not edited or duplicated.
- Added `Operation`, `Signup`, and `SafetyAcknowledgment` models and their relationships, operation display-state helpers, reminder-version incrementing, and volunteer operation-availability synchronization.
- Registered the `approved_volunteer` and `operations.view` middleware aliases with server-side access checks.
- Updated the existing operation seeder to create two idempotent dummy operations linked to seeded skills. It remains an explicit seeder and is not added to `DatabaseSeeder`.
- Updated Phase 3 project scope and migration checklist documentation.

**Verification & Documentation Notes:**
- PHPUnit: **64 / 64 tests passing (350 assertions)**. Feature tests cover Phase 3 schema, foreign-key and uniqueness constraints, operation state/version/availability helpers, access middleware, and seeder behavior.
- Laravel Pint: all changed PHP files pass formatting checks.
- **Next step:** Implement and test the Phase 3 operation and sign-up endpoints.

---

### Update 3.1: Phase 3 ERD, API Contract & Postman Collection
*November 29, 2026*

**Brief description:**
Documented the Phase 3 operations and volunteer sign-up contract for the mobile app and web admin portal.

**What changed:**
- Updated `docs/erd.dbml` with operation end time, web-configured safety reminder text, and reminder version fields; existing operation-skill, signup, and safety-acknowledgment tables remain unchanged.
- Expanded `docs/api.md` with the 11 Phase 3 operation, signup, and task endpoints, their role/permission rules, request and response shapes, derived operation states, and activity-log actions.
- Added the corresponding dummy-data requests under the Mobile App and Web Admin Portal folders in `docs/postman/esagip-api.postman_collection.json`.
- Updated Phase 3 and Phase 4 requirements and marked the API/Postman documentation checklist item complete in `docs/system-design.md`.

**Verification & Documentation Notes:**
- Documentation-only update; no application code, migrations, or runtime behavior changed.
- **Next step:** Implement and test the Phase 3 endpoints and database migrations.

---

## Phase 2 — Accounts, Roles and Approval

### Update 2.11: QA Hotfix — Restore Dropped Volunteer/Admin Routes & Admin Hardening
*November 29, 2026 — 8:15 AM PHT*

**Brief description:**
Restored the 7 volunteer and admin routes in `routes/api.php` that were dropped during PR #15's merge conflict, and implemented QA's two security hardening suggestions in `AdminController::update()`.

**What changed:**
- Restored `GET /api/volunteers`, `GET /api/volunteers/summary`, `POST /api/volunteers/{id}/approve`, `POST /api/volunteers/{id}/reject` (under `permission:volunteer_approvals`), and `GET /api/admins`, `POST /api/admins`, `PUT /api/admins/{id}` (under `role:superadmin`) in `routes/api.php`.
- Updated `AdminController::update()` to revoke all Sanctum tokens when `is_active` is set to `false`, and to return `422` if a `superadmin` tries to disable or demote their own account.
- Added PHPUnit coverage in `tests/Feature/AdminManagementTest.php` and documented QA results in `docs/system-design.md`.

**Verification & Documentation Notes:**
- PHPUnit: `php artisan test` — **51 / 51 tests passing**.
- **Next step:** Merge `fix/phase2-dropoffapiendpoints` into `main` so Render redeploys all 15 Phase 2 routes for QA re-testing.

---

### Update 2.7: Own Profile (`GET /api/me`, `PUT /api/me`)
*November 28, 2026 — 9:58 PM PHT*

**Brief description:**
Implemented `GET /api/me` and `PUT /api/me` for volunteers and admins to view and partially update their own profiles while keeping `email`, `role`, `status`, and `is_active` locked.

**What changed:**
- Added `UpdateProfileRequest`, `MeResource`, `ProfileController` (`show`, `update`), routes `GET /api/me` and `PUT /api/me` in `routes/api.php` (removed unused starter `/api/user` route), and `tests/Feature/ProfileTest.php`.

**Verification & Documentation Notes:**
- PHPUnit: `php artisan test` — all tests passing.
- **Next step:** Implement `GET /api/volunteers` (with filters + admin-only contact details) and `GET /api/volunteers/summary`.

---

### Update 2.6: Public Skills List (`GET /api/skills`)
*November 28, 2026 — 9:15 PM PHT*

**Brief description:**
Implemented `GET /api/skills` as a public endpoint so the Flutter mobile registration screen can load available skills before login.

**What changed:**
- Added `app/Http/Resources/SkillResource.php`, `app/Http/Controllers/SkillController.php`, route `GET /api/skills` (`throttle:api`) in `routes/api.php`, and `tests/Feature/SkillTest.php`.

**Verification & Documentation Notes:**
- PHPUnit: `php artisan test` — all tests passing.
- **Next step:** Implement `GET /api/me` and `PUT /api/me`.

---

### Update 2.5: Logout (`POST /api/logout`)
*November 28, 2026 — 8:59 PM PHT*

**Brief description:**
Implemented `POST /api/logout` to revoke only the current Sanctum Bearer token used in the request.

**What changed:**
- Added `AuthController::logout()` in `app/Http/Controllers/AuthController.php`, protected route `POST /api/logout` (`auth:sanctum`, `throttle:api`) in `routes/api.php`, and `tests/Feature/LogoutTest.php`.
- Verified `200` (revokes only the active token while keeping other device tokens intact) and `401` (missing or invalid token).

**Verification & Documentation Notes:**
- PHPUnit: `php artisan test` — all tests passing.
- **Next step:** Implement `GET /api/skills`, `GET /api/me`, and `PUT /api/me`.

---

### Update 2.4: Admin Portal Login (`POST /api/admin/login`)
*November 28, 2026 — 8:42 PM PHT*

**Brief description:**
Implemented admin and superadmin login (`POST /api/admin/login`) with Sanctum token issuance, role and active-account guards, rate limiting (`throttle:login`), and `activity_logs` recording with IP address.

**What changed:**
- Added `AuthController::adminLogin()` (with shared credential/token helpers) in `app/Http/Controllers/AuthController.php`, route `POST /api/admin/login` in `routes/api.php`, and `tests/Feature/AdminLoginTest.php`.
- Verified `200` (active `admin` with assigned permissions + `superadmin` with all 6 permissions + `activity_logs` IP entry), `401` (wrong credentials), `403` (volunteers & disabled admins blocked), `422` (validation), and `429` (rate limit).

**Verification & Documentation Notes:**
- PHPUnit: `php artisan test` — all tests passing.
- **Next step:** Implement `POST /api/logout`.

---

### Update 2.3: Volunteer Login (`POST /api/login`)
*November 28, 2026 — 8:30 PM PHT*

**Brief description:**
Implemented mobile volunteer login (`POST /api/login`) with Sanctum token issuance, role and active-account guards, rate limiting (`throttle:login`), and `activity_logs` recording with IP address.

**What changed:**
- Added `app/Http/Requests/LoginRequest.php`, `AuthController::login()`, route `POST /api/login` in `routes/api.php`, and `tests/Feature/LoginTest.php`.
- Verified `200` (approved/pending/rejected volunteers + `activity_logs` IP entry), `401` (wrong credentials), `403` (admins blocked & disabled accounts blocked), `422` (validation), and `429` (rate limit).

**Verification & Documentation Notes:**
- PHPUnit: `php artisan test` — **15 / 15 tests passed (93 assertions)**.
- **Next step:** Implement `POST /api/admin/login`.

---

### Update 2.2: Phase 2 Foundation, Superadmin CLI & Volunteer Registration (`POST /api/register`)
*November 28, 2026 — 8:22 PM PHT*

**Brief description:**
Built the Phase 2 Laravel foundation on top of the merged Phase 2 database migrations, added the Artisan command to create the first Superadmin, and implemented the first Phase 2 API endpoint (`POST /api/register`) with full validation, Sanctum token issuance, and PHPUnit tests.

**What changed:**
- **Database & Indexes:** Added `database/migrations/2026_11_28_190000_add_phase2_filter_indexes.php` (without modifying merged migrations) to index `users` (`role`, `status`, `is_active`), `volunteer_profiles` (`availability`, `address_area`), and `activity_logs` (`module`, `action`, `created_at`).
- **Models:** Updated `app/Models/User.php` (`HasApiTokens`, relationships, role/permission helpers) and created `VolunteerProfile`, `Skill`, `AdminPermission`, `ConsentRecord`, and `ActivityLog` (with `ActivityLog::record()` capturing `ip_address`).
- **Security & Middleware:** Created `EnsureRole` (`role`) and `EnsurePermission` (`permission`) middleware, registered them in `bootstrap/app.php` with standardized `429` JSON responses, and configured `Password::defaults()` (min 8 chars, letters + numbers) and `login` / `register` / `api` rate limiters in `AppServiceProvider`.
- **CLI Command:** Added `php artisan esagip:create-superadmin` (`CreateSuperadminCommand`) and verified Superadmin creation.
- **Endpoint (`POST /api/register`):** Added `RegisterRequest`, `UserResource`, `AuthController::register()`, and route `POST /api/register` (`throttle:register`), creating `users`, `volunteer_profiles`, `volunteer_skills`, and `consent_records` inside a DB transaction.

**Verification & Documentation Notes:**
- PHPUnit: `php artisan test` — **8 / 8 tests passed (52 assertions)** (`CreateSuperadminCommandTest` + `RegisterTest` + defaults).
- **Next step:** Implement `POST /api/login`, `POST /api/admin/login`, and `POST /api/logout` (with `activity_logs` IP recording).

---

### Update 2.1: Phase 2 API Contract & Postman Collection
*November 28, 2026 — 6:30 PM PHT*

**Brief description:**
Aligned `docs/api.md` 1:1 with `docs/erd.dbml` and added a ready-to-import Postman collection divided into **Mobile App** and **Web Admin Portal** folders (with overlapping endpoints labeled `(mobile and web)`).

**What changed:**
- Updated `docs/api.md` with the live Render URL, password rules, rate limits, activity logging rules, ERD permission names (`volunteer_approvals`, `operation_management`, `attendance_confirmation`, `community_publishing`, `reports_exports`, `activity_logs`), Superadmin-only `/api/admins*`, public `GET /api/skills`, and sample JSON for all 15 Phase 2 endpoints.
- Added `docs/postman/esagip-api.postman_collection.json` and `docs/postman/local.postman_environment.json` using `{{base_url}}` and empty `{{token}}` with dummy payloads only.

**Verification & Documentation Notes:**
- Validated both Postman JSON files and confirmed 100% column alignment with merged Phase 2 migrations (`#11`).
- No secrets, `.env` values, or real credentials included.

---

## Phase 1 — Project Setup and Foundation *(Completed)*

### Update 1.0: Repository, Laravel Setup, Health Endpoint, CORS & Render Deployment
*November 27, 2026*

**Brief description:**
Set up the `esagip-api` Laravel 13 repository, Sanctum, standardized JSON exception formatting (`bootstrap/app.php`), CORS configuration, Dockerfile, live deployment on Render connected to Neon PostgreSQL, and `GET /api/health`.

**What changed:**
- Initialized Laravel project, `routes/api.php` (`GET /api/health`), `bootstrap/app.php` JSON error handlers (`401`, `404`, `422`, `403`, `500`), `config/cors.php`, and `Dockerfile`.
- Added project rules and context (`AGENTS.md`, `docs/context.md`, `docs/erd.dbml`, `docs/api.md`).
- Merged Phase 2 base migrations and `SkillSeeder` (`#11`).
