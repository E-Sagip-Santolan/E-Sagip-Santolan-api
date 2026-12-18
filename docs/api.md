# E-Sagip API (Phase 2 – Phase 7)

Base URL (local): `http://127.0.0.1:8000/api`
Base URL (live): `https://e-sagip-santolan-api-1.onrender.com/api`

This file is the contract between the backend (Palagam) and the two frontends (Soleybar's mobile app, Libres' admin portal). Use these shapes in your mock data. If a shape needs to change, tell Palagam first and update this file in the same pull request.

---

## 1. Conventions

### Headers

| Header | Value | When |
|---|---|---|
| `Accept` | `application/json` | Every request |
| `Content-Type` | `application/json` | Requests with a body |
| `Authorization` | `Bearer <token>` | Every endpoint except health, skills, register, and the two login routes (Sanctum tokens expire after 7 days by default via `SANCTUM_EXPIRATION_MINUTES`) |

All `/api/*` responses include hardening headers (`X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`, `Permissions-Policy`) and `Cache-Control: no-store, private` (except public lookups like `GET /api/skills`).

### CSV exports

CSV exports use `Content-Type: text/csv; charset=UTF-8` and
`Content-Disposition: attachment; filename="<name>.csv"`. They include a UTF-8 BOM
(`\xEF\xBB\xBF`) for Excel compatibility with Filipino characters. To prevent
spreadsheet formula injection, any CSV cell beginning with `=`, `+`, `-`, or `@`
is prefixed with `'`.

### Response shapes

Success:

```json
{ "data": {}, "message": "OK" }
```

Paginated list success:

```json
{
  "data": [],
  "message": "OK",
  "meta": { "page": 1, "per_page": 15, "total": 42, "last_page": 3 }
}
```

Error:

```json
{ "message": "Human-readable message", "errors": { "field": ["Reason"] } }
```

`errors` appears only on `422`. Other errors have only `message`. Stack traces are never returned. Dates are ISO 8601 strings (example: `2026-12-01T08:30:00+08:00`). Field names are `snake_case`.

### Password rules

- Minimum **8 characters**, containing at least **one letter** and **one number**.
- Passwords cannot contain the account's email address (or email local-part of 4+ characters).
- Passwords are always stored hashed and are never returned in responses or written to logs.

### Input sanitization & field validation

- **HTML/XSS cleaning:** All `/api/*` string inputs (except password and OAuth token fields) have `<script>`/`<style>` blocks and HTML tags stripped and whitespace trimmed server-side before validation.
- **Email normalization:** Registration and admin creation lowercase and trim `email` before checking uniqueness so mixed-case duplicates return `422`.
- **Person names:** 2–120 characters; letters (including `Ñ`/`ñ`), spaces, hyphens, apostrophes, and periods only.
- **Phone numbers (`contact_number`):** Spaces, dashes, and parentheses are stripped before validation; must be 7–15 digits with an optional leading `+` (e.g. `09171234567`, `+639171234567`).
- **Birthdate:** Must correspond to ages **18 to 120** (`Asia/Manila`).
- **Operation slots (`volunteer_slots`):** Integer between **1 and 1,000**.

### Rate limiting

- `POST /api/login` and `POST /api/admin/login`: **5 attempts per minute** per email + IP address, plus a **cross-IP account lockout** after **5 consecutive failed password checks** (locks that email across all IPs for **15 minutes** via `LOGIN_LOCKOUT_MAX_ATTEMPTS` / `LOGIN_LOCKOUT_MINUTES` and returns `429` with a `Retry-After` header).
- `POST /api/auth/google`: **5 attempts per minute** per IP + token check (`throttle:login`).
- `POST /api/forgot-password` and `POST /api/me/email-verification/send`: **3 requests per minute** (`throttle:otp-send`) to prevent email spam.
- `POST /api/reset-password` and `POST /api/me/email-verification/verify`: **5 attempts per minute** (`throttle:otp-verify`), plus **5 attempts max per 6-digit code** (`attempts` column in `email_verification_codes` / `password_reset_codes`).
- `POST /api/register`: **5 attempts per minute** per IP address.
- Authenticated API endpoints: **60 requests per minute** per user (or IP).
- `POST /api/guide/ask`: **5 questions per minute** and **30 questions per day** per volunteer (plus a global daily Gemini quota of 300/day; exceeding the global cap falls back to keyword/fixed responses instead of calling Gemini).
- Exceeding a limit returns `429 Too Many Requests`.

### Activity logging

Every sign-in (`POST /api/login`, `POST /api/admin/login`, `POST /api/auth/google`), `POST /api/logout-all` (`logout_all`), `POST /api/me/change-password` (`password_changed`), `POST /api/reset-password` (`password_reset`), `POST /api/me/email-verification/verify` (`email_verified`), `POST /api/me/google/link` (`google_linked`), account lockout (`login_locked`), and every admin action (`approve`, `reject`, `archive`, `reactivate`, `restore`, `create admin`, `update admin`, create/update/cancel/complete/archive/unarchive operation, remove signup, or Phase 4 attendance action) writes a row to `activity_logs` with `user_id`, `action`, `module`, `details`, `ip_address`, and `created_at`. Volunteer actions add `volunteer_archived`, `volunteer_reactivated`, `account_deletion_requested`, and `volunteer_restored` in module `volunteers`. Phase 3 actions use `operation_created`, `operation_updated`, `operation_cancelled`, `operation_completed`, and `signup_removed` (v1.2 adds `operation_archived` and `operation_unarchived`). Phase 4 actions use `attendance_confirmed`, `attendance_rejected`, `attendance_manual`, and `checkin_code_regenerated` in module `Attendance`. Phase 5 report exports use `report_exported` in module `Reports`; Community actions use `community_created`, `community_published`, `community_archived`, `content_updated`, and `content_deleted` in module `Community`. Passwords and tokens are never logged.

### Roles, statuses, and permissions

All names match `docs/erd.dbml`.

| Item | Values |
|---|---|
| `role` | `volunteer`, `admin`, `superadmin` |
| `status` | `pending`, `approved`, `rejected` (volunteers start as `pending`; admins are `approved`) |
| `is_active` | `true`, `false` (disabled accounts cannot log in) |
| `availability` (volunteer) | `available`, `unavailable`, `on_operation` |
| `permissions` (admin) | `volunteer_approvals`, `operation_management`, `attendance_confirmation`, `community_publishing`, `reports_exports`, `activity_logs` |

A `superadmin` has every permission automatically and is the only role that can manage admin accounts (`/api/admins*`). A volunteer's `permissions` array is always `[]`.

#### RBAC presets (Admin Portal)

| Preset | `role` | `permissions` |
|---|---|---|
| Super Administrator | `superadmin` | All permissions + admin management |
| Operations Manager | `admin` | `volunteer_approvals`, `operation_management`, `attendance_confirmation` |
| Content Officer | `admin` | `community_publishing` |
| Auditor | `admin` | `reports_exports`, `activity_logs` |

### User object

Used by register, login, admin login, and `/me`.

```json
{
  "id": 12,
  "name": "Juan Dela Cruz",
  "email": "juan@example.com",
  "role": "volunteer",
  "status": "pending",
  "is_active": true,
  "rejection_reason": null,
  "permissions": []
}
```

### Standard errors

| Code | Meaning | Body |
|---|---|---|
| 401 | Missing, wrong, or expired token | `{ "message": "Unauthenticated." }` |
| 403 | Logged in, but not allowed | `{ "message": "You do not have access to this action." }` |
| 404 | Route or record not found | `{ "message": "Not found." }` |
| 409 | Business rule conflict (for example, checking in before an operation starts, a duplicate check-in, or changing a non-pending attendance record) | `{ "message": "Human-readable reason." }` |
| 422 | Validation failed | `{ "message": "The given data was invalid.", "errors": { "email": ["The email field is required."] } }` |
| 429 | Too many requests | `{ "message": "Too many attempts. Try again later." }` |
| 500 | Server error | `{ "message": "Server error." }` |

Every endpoint below can return `429`. Every protected endpoint can return `401`. They are not repeated in each section unless they have a special message.

---

## 2. Endpoint summary

| Method | Path | Who can call it | Purpose |
|---|---|---|---|
| GET | `/api/health` | Public | API health check |
| POST | `/api/internal/purge-expired-data` | Cron (`X-Cron-Secret`) | Run daily RA 10173 retention purge (`esagip:purge-expired-data`) |
| GET | `/api/skills` | Public | List available skills (used on registration and profile) |
| GET | `/api/zones` | Public | List predefined Barangay Santolan zones with static map coordinates |
| POST | `/api/register` | Public | Volunteer sign-up (starts as `pending`) |
| POST | `/api/register/check-email` | Public | Check if an email is available before finishing registration (rate-limited) |
| POST | `/api/login` | Public | Volunteer login (mobile) — logs sign-in with IP |
| POST | `/api/auth/google` | Public | Verify Google ID token to sign in an existing volunteer or return `needs_registration: true` |
| POST | `/api/forgot-password` | Public | Request a 6-digit password reset OTP via email (15-min TTL, anti-enumeration) |
| POST | `/api/reset-password` | Public | Verify 6-digit OTP and set a new password (revokes all tokens) |
| POST | `/api/admin/login` | Public | Admin and superadmin login (web) — logs sign-in with IP |
| POST | `/api/logout` | Any logged-in user | Revoke the current Sanctum token |
| POST | `/api/logout-all` | Any logged-in user | Revoke all active Sanctum tokens across all devices — logs `logout_all` with IP |
| GET | `/api/me` | Any logged-in user | Get own profile |
| PUT | `/api/me` | Any logged-in user | Update own profile |
| POST | `/api/me/change-password` | Any logged-in user | Change password, clear `must_change_password`, revoke other device tokens — logs `password_changed` with IP |
| POST | `/api/me/email-verification/send` | Any logged-in user | Send a 6-digit email verification OTP (15-min TTL) |
| POST | `/api/me/email-verification/verify` | Any logged-in user | Verify email with 6-digit OTP and set `email_verified_at` — logs `email_verified` with IP |
| POST | `/api/me/google/link` | Active volunteer | Link a Google account (`google_id`) to the signed-in volunteer — logs `google_linked` with IP |
| POST | `/api/me/resubmit` | Rejected active volunteer | Update registration details/ID and resubmit for approval (`status: pending`) |
| POST | `/api/me/deactivate` | Active volunteer | Self-deactivate / soft-delete own account (archive-only retention) — logs action with IP |
| GET | `/api/notifications` | Any logged-in user | List caller's in-app notifications with `unread_count` |
| POST | `/api/notifications/{id}/read` | Any logged-in user | Mark one notification as read |
| POST | `/api/notifications/read-all` | Any logged-in user | Mark all caller notifications as read |
| GET | `/api/volunteers` | Admin with `volunteer_approvals`, or `superadmin` | List and filter volunteers (includes contact details & `has_valid_id`) |
| GET | `/api/volunteers/summary` | Admin with `volunteer_approvals`, or `superadmin` | Volunteer counts by status |
| GET | `/api/volunteers/{id}/id-document` | Admin with `volunteer_approvals`, or `superadmin` | Stream volunteer's private valid ID image (30-day admin window; superadmin anytime) — logs `volunteer_id_viewed` with IP |
| GET | `/api/volunteers/{id}/selfie` | Admin with `volunteer_approvals`, or `superadmin` | Stream volunteer's private selfie photo for side-by-side ID comparison (30-day admin window; superadmin anytime) — logs `volunteer_selfie_viewed` with IP |
| POST | `/api/volunteers/{id}/approve` | Admin with `volunteer_approvals`, or `superadmin` | Approve a pending volunteer — logs action with IP |
| POST | `/api/volunteers/{id}/reject` | Admin with `volunteer_approvals`, or `superadmin` | Reject a pending volunteer (reason optional) — logs action with IP |
| POST | `/api/volunteers/{id}/archive` | Admin with `volunteer_approvals`, or `superadmin` | Archive a volunteer account and revoke active tokens — logs action with IP |
| POST | `/api/volunteers/{id}/reactivate` | Admin with `volunteer_approvals`, or `superadmin` | Reactivate an archived volunteer account — logs action with IP |
| POST | `/api/volunteers/{id}/restore` | Admin with `volunteer_approvals`, or `superadmin` | Restore a soft-deleted volunteer within the 60-day recovery window — logs action with IP |
| GET | `/api/admins` | `superadmin` only | List admin accounts |
| POST | `/api/admins` | `superadmin` only | Create an admin account — logs action with IP |
| PUT | `/api/admins/{id}` | `superadmin` only | Edit an admin (`name`, `role`, `permissions`, `is_active`) — logs action with IP |
| GET | `/api/operations` | Approved active volunteer, active admin with `operation_management`, or `superadmin` | List and filter operations |
| GET | `/api/operations/{id}` | Approved active volunteer, active admin with `operation_management`, or `superadmin` | Get operation details and safety reminder |
| POST | `/api/operations/scan-paper` | Active admin with `operation_management`, or `superadmin` | Scan a paper operation form photo with Gemini and return an editable draft |
| POST | `/api/operations` | Active admin with `operation_management`, or `superadmin` | Create an operation — logs action with IP |
| PUT | `/api/operations/{id}` | Active admin with `operation_management`, or `superadmin` | Update or revive an operation — logs action with IP |
| POST | `/api/operations/{id}/cancel` | Active admin with `operation_management`, or `superadmin` | Cancel an operation — logs action with IP |
| POST | `/api/operations/{id}/complete` | Active admin with `operation_management`, or `superadmin` | Mark an operation completed — logs action with IP |
| POST | `/api/operations/{id}/archive` | Active admin with `operation_management`, or `superadmin` | Archive a completed or cancelled operation — logs action with IP |
| POST | `/api/operations/{id}/unarchive` | Active admin with `operation_management`, or `superadmin` | Restore an archived operation — logs action with IP |
| GET | `/api/operations/{id}/signups` | Active admin with `operation_management`, or `superadmin` | List operation sign-ups with volunteer contact details |
| DELETE | `/api/operations/{id}/signups/{userId}` | Active admin with `operation_management`, or `superadmin` | Remove a volunteer sign-up and free the slot — logs action with IP |
| POST | `/api/operations/{id}/signup` | Approved active volunteer | Sign up and acknowledge the current safety reminder |
| GET | `/api/operations/{id}/updates` | Signed-up volunteer, active admin with `operation_management`, or `superadmin` | List pinned coordinator updates for an operation |
| POST | `/api/operations/{id}/updates` | Active admin with `operation_management`, or `superadmin` | Post a coordinator update and notify signed-up volunteers |
| GET | `/api/operations/{id}/messages` | Signed-up volunteer, active admin with `operation_management`, or `superadmin` | Poll scoped operation team chat messages (`?after_id=`, includes `meta.is_locked`) |
| POST | `/api/operations/{id}/messages` | Signed-up volunteer, active admin with `operation_management`, or `superadmin` | Send a message in operation chat (`409` once operation ends/cancels/archives) |
| POST | `/api/admin/notifications/broadcast` | Active admin with `operation_management`, or `superadmin` | Send targeted readiness pre-alert notifications to matching volunteers |
| GET | `/api/notifications` | Any logged-in user | List caller's in-app notifications with `unread_count` |
| POST | `/api/notifications/{id}/read` | Any logged-in user | Mark one notification as read |
| POST | `/api/notifications/read-all` | Any logged-in user | Mark all caller notifications as read |
| POST | `/api/operations/{id}/cancel-signup` | Approved active volunteer | Cancel own sign-up before the operation starts |
| GET | `/api/my-tasks` | Approved active volunteer | List own active signed-up operations |
| GET | `/api/community` | Approved active volunteer | List published announcements, advisories, and emergency alerts |
| POST | `/api/operations/{id}/checkin` | Approved active volunteer | Check in using the operation's code |
| POST | `/api/operations/{id}/checkout` | Approved active volunteer | Check out of an operation |
| GET | `/api/me/attendance` | Approved active volunteer | View own attendance and confirmed hours |
| GET | `/api/volunteer/readiness-summary` | Approved active volunteer | Get personal readiness stats and Barangay Santolan Open-Meteo weather outlook |
| GET | `/api/admin/attendance` | Active admin with `attendance_confirmation`, or `superadmin` | List and filter attendance records |
| POST | `/api/attendance/{id}/confirm` | Active admin with `attendance_confirmation`, or `superadmin` | Confirm a pending attendance record |
| POST | `/api/attendance/{id}/reject` | Active admin with `attendance_confirmation`, or `superadmin` | Reject a pending attendance record |
| POST | `/api/operations/{id}/attendance/manual` | Active admin with `attendance_confirmation`, or `superadmin` | Create or update manual attendance |
| POST | `/api/operations/{id}/checkin-code/regenerate` | Active admin with `operation_management`, or `superadmin` | Regenerate an operation's check-in code |
| GET | `/api/admin/dashboard` | Active `admin` or `superadmin` | Get dashboard summary |
| GET | `/api/admin/analytics/readiness` | Active admin with `reports_exports`, or `superadmin` | Get seasonal trends, readiness counts, skill gaps, zone activity, and Open-Meteo weather outlook |
| GET | `/api/admin/reports/operations` | Active admin with `reports_exports`, or `superadmin` | View operations report |
| GET | `/api/admin/reports/roster.csv` | Active admin with `reports_exports`, or `superadmin` | Download volunteer roster CSV — logs export with IP |
| GET | `/api/admin/reports/operations.csv` | Active admin with `reports_exports`, or `superadmin` | Download operations report CSV — logs export with IP |
| GET | `/api/admin/activity-logs` | Active admin with `activity_logs`, or `superadmin` | List and filter activity logs |
| GET | `/api/admin/activity-logs.csv` | Active admin with `activity_logs`, or `superadmin` | Download activity logs CSV — logs export with IP |
| GET | `/api/admin/community-items` | Active admin with `community_publishing`, or `superadmin` | List and filter community items |
| POST | `/api/admin/community-items` | Active admin with `community_publishing`, or `superadmin` | Create a draft community item — logs action |
| PUT | `/api/admin/community-items/{id}` | Active admin with `community_publishing`, or `superadmin` | Update a community item — logs action |
| POST | `/api/admin/community-items/{id}/publish` | Active admin with `community_publishing`, or `superadmin` | Publish a community item — logs action |
| POST | `/api/admin/community-items/{id}/archive` | Active admin with `community_publishing`, or `superadmin` | Archive a community item — logs action |
| GET | `/api/admin/evacuation-centers` | Active admin with `community_publishing`, or `superadmin` | List evacuation centers |
| POST | `/api/admin/evacuation-centers` | Active admin with `community_publishing`, or `superadmin` | Create an evacuation center |
| PUT | `/api/admin/evacuation-centers/{id}` | Active admin with `community_publishing`, or `superadmin` | Update an evacuation center |
| DELETE | `/api/admin/evacuation-centers/{id}` | Active admin with `community_publishing`, or `superadmin` | Delete an evacuation center |
| GET | `/api/admin/emergency-contacts` | Active admin with `community_publishing`, or `superadmin` | List emergency contacts |
| POST | `/api/admin/emergency-contacts` | Active admin with `community_publishing`, or `superadmin` | Create an emergency contact |
| PUT | `/api/admin/emergency-contacts/{id}` | Active admin with `community_publishing`, or `superadmin` | Update an emergency contact |
| DELETE | `/api/admin/emergency-contacts/{id}` | Active admin with `community_publishing`, or `superadmin` | Delete an emergency contact |
| GET | `/api/admin/preparedness-tips` | Active admin with `community_publishing`, or `superadmin` | List preparedness tips |
| POST | `/api/admin/preparedness-tips` | Active admin with `community_publishing`, or `superadmin` | Create a preparedness tip |
| PUT | `/api/admin/preparedness-tips/{id}` | Active admin with `community_publishing`, or `superadmin` | Update a preparedness tip |
| DELETE | `/api/admin/preparedness-tips/{id}` | Active admin with `community_publishing`, or `superadmin` | Delete a preparedness tip |
| GET | `/api/admin/app-help-entries` | Active admin with `community_publishing`, or `superadmin` | List E-Sagip Guide app-help entries |
| POST | `/api/admin/app-help-entries` | Active admin with `community_publishing`, or `superadmin` | Create an app-help entry |
| PUT | `/api/admin/app-help-entries/{id}` | Active admin with `community_publishing`, or `superadmin` | Update an app-help entry |
| DELETE | `/api/admin/app-help-entries/{id}` | Active admin with `community_publishing`, or `superadmin` | Delete an app-help entry |
| GET | `/api/community` | Approved active volunteer | List published community items |
| GET | `/api/community/map` | Approved active volunteer, active admin with `operation_management`, or `superadmin` | Get static-coordinate Santolan zone pins with active ops, urgent reports, and evacuation centers |
| GET | `/api/field-reports` | Approved active volunteer | List non-emergency lingering post-disaster rehab reports |
| POST | `/api/field-reports` | Approved active volunteer | Submit a non-emergency lingering post-disaster rehab report (`flood` or `fire`) |
| POST | `/api/field-reports/{id}/upvote` | Approved active volunteer | Toggle `+1` upvote on a field report |
| GET | `/api/field-reports/{id}/photo` | Approved active volunteer, active admin with `operation_management`, or `superadmin` | Stream decrypted photo attached to a field report |
| GET | `/api/admin/field-reports` | Active admin with `operation_management`, or `superadmin` | List all field reports for triage |
| POST | `/api/admin/field-reports/{id}/convert` | Active admin with `operation_management`, or `superadmin` | 1-click convert a pending field report into a scheduled operation |
| POST | `/api/admin/field-reports/{id}/triage` | Active admin with `operation_management`, or `superadmin` | Mark a pending field report as `referred_lgu` or `out_of_scope` |
| GET | `/api/evacuation-centers` | Approved active volunteer | List evacuation centers |
| GET | `/api/emergency-contacts` | Approved active volunteer | List emergency contacts |
| GET | `/api/preparedness-tips` | Approved active volunteer | List preparedness tips |
| POST | `/api/guide/ask` | Approved active volunteer | Ask the E-Sagip Guide (Gemini with keyword/fallback safety net) |

---

## 3. Endpoints

### GET /api/health

Who: public. Smoke-test endpoint to verify the API is up.

Success (200):

```json
{
  "status": "ok",
  "service": "esagip-api",
  "time": "2026-12-01T08:30:00+08:00"
}
```

---

### POST /api/internal/purge-expired-data

Who: external daily cron job authenticated via `X-Cron-Secret` header matching `CRON_SECRET` (`5/min` per IP). Fails closed (`401`) if `CRON_SECRET` is unset or mismatched. Executes `php artisan esagip:purge-expired-data`.

Success (200):

```json
{
  "data": {
    "command": "esagip:purge-expired-data",
    "exit_code": 0
  },
  "message": "Retention purge completed."
}
```

Errors: `401`, `429`.

---

### GET /api/skills

Who: public (so the mobile registration form can load skills before sign-in). Not paginated.

Success (200):

```json
{
  "data": [
    { "id": 1, "name": "First Aid", "category": "Medical" },
    { "id": 2, "name": "Cooking", "category": "Relief Operations" }
  ],
  "message": "OK"
}
```

Errors: `429`.

---

### GET /api/zones

Who: public (returns predefined Barangay Santolan zones/sitios with static map coordinates for dropdowns and community mapping; no GPS tracking). Not paginated.

Success (200):

```json
{
  "data": [
    {
      "code": "ilaya",
      "name": "Ilaya / Barangay Proper",
      "latitude": 14.6143,
      "longitude": 121.0897
    }
  ],
  "message": "OK"
}
```

Errors: `429`.

---

### POST /api/register/check-email

Who: public (rate-limited to 10 requests per minute per IP). Checks whether an email address is still available so the mobile app can warn the volunteer on Step 1 before they upload an ID or fill out the rest of the form.

Request:

```json
{
  "email": "juan@example.com"
}
```

Success (200 — available):

```json
{
  "data": {
    "available": true
  },
  "message": "Email is available."
}
```

Success (200 — already used):

```json
{
  "data": {
    "available": false
  },
  "message": "This email is already used."
}
```

Errors:

| Code | Meaning |
|---|---|
| 422 | Missing or invalid email format. |
| 429 | Too many requests (10 per minute per IP). |

---

### POST /api/register

Who: public (rate-limited). Accepts `multipart/form-data`. Creates a volunteer user (`role: "volunteer"`, `status: "pending"`, `is_active: true`), their `volunteer_profiles` record (including the private `valid_id` image), `volunteer_skills` pivot rows, and a `consent_records` entry. Returns a Sanctum token so the app can display the pending screen.

Request (`multipart/form-data` fields):

| Field | Type | Example | Notes |
|---|---|---|---|
| `name` | text | `Juan Dela Cruz` | Required |
| `email` | text | `juan@example.com` | Required, unique |
| `password` | text | `Password123` | Required, min 8 chars, letters + numbers |
| `password_confirmation` | text | `Password123` | Required, must match `password` |
| `contact_number` | text | `09171234567` | Required |
| `address_area` | text | `Zone 1, Sgt. de Leon St., Santolan` | Required |
| `birthdate` | text (`YYYY-MM-DD`) | `2000-05-14` | Required, must be 18 or older |
| `is_resident` | text/bool | `true` | Required, must be `true` |
| `availability` | text | `available` | Optional (`available`, `unavailable`, `on_operation`; default `available`) |
| `training` | text | `Red Cross Basic First Aid (2025)` | Optional |
| `skills[]` | array of integers | `skills[0]=1`, `skills[1]=4` | Optional, valid skill IDs |
| `consent` | text/bool | `true` | Required, must be `true` |
| `policy_version` | text | `1.0` | Optional (defaults to `"1.0"`) |
| `valid_id` | file | *(JPG or PNG, max 5 MB)* | Required — stored privately in PostgreSQL (AES-256 encrypted) for admin review only |
| `google_id_token` | text | `<google-id-token>` | Optional — if provided after `POST /api/auth/google` returns `needs_registration: true`, verifies token email match, sets `google_id`, `auth_provider = "google"`, and marks `email_verified_at` immediately |

Success (201):

```json
{
  "data": {
    "token": "1|placeholder-sanctum-token",
    "user": {
      "id": 12,
      "name": "Juan Dela Cruz",
      "email": "juan@example.com",
      "role": "volunteer",
      "status": "pending",
      "is_active": true,
      "must_change_password": false,
      "email_verified_at": null,
      "auth_provider": "local",
      "google_linked": false,
      "rejection_reason": null,
      "permissions": []
    }
  },
  "message": "Registration received. Waiting for admin approval."
}
```

Errors:

| Code | Example |
|---|---|
| 422 | `{ "message": "The given data was invalid.", "errors": { "email": ["The email has already been taken."], "birthdate": ["You must be 18 or older."], "is_resident": ["You must be a resident of Barangay Santolan."], "consent": ["You must accept the privacy notice."] } }` |
| 429 | `{ "message": "Too many attempts. Try again later." }` |

---

### POST /api/login

Who: public (rate-limited). Volunteers only. A `pending` or `rejected` volunteer can still log in so the mobile app can show the pending or rejected screen using `user.status` and `user.rejection_reason`. Writes an `activity_logs` entry (`action: "login"`, `module: "auth"`) including the request IP address.

Request:

```json
{
  "email": "juan@example.com",
  "password": "Password123"
}
```

Success (200):

```json
{
  "data": {
    "token": "2|placeholder-sanctum-token",
    "user": {
      "id": 12,
      "name": "Juan Dela Cruz",
      "email": "juan@example.com",
      "role": "volunteer",
      "status": "approved",
      "is_active": true,
      "must_change_password": false,
      "email_verified_at": "2026-12-07T09:00:00+08:00",
      "auth_provider": "local",
      "google_linked": false,
      "rejection_reason": null,
      "permissions": []
    }
  },
  "message": "Logged in."
}
```

Errors:

| Code | Example |
|---|---|
| 401 | `{ "message": "Invalid email or password." }` |
| 403 | `{ "message": "Please use the admin portal to log in." }` (admin/superadmin on mobile login) or `{ "message": "This account is disabled." }` (`is_active: false`) |
| 422 | `{ "message": "The given data was invalid.", "errors": { "email": ["The email field is required."] } }` |
| 429 | `{ "message": "Too many attempts. Try again later." }` or `{ "message": "Too many failed sign-in attempts. Please try again in 15 minute(s)." }` (with `Retry-After` header) |

---

### POST /api/auth/google

Who: public (rate-limited). Mobile volunteers only. Verifies a Google Sign-In ID token (`id_token`) on the server against Google's token verification keys (`aud` must match `GOOGLE_CLIENT_ID`, and Google `email_verified` must be `true`):

- **If an existing volunteer matches** `google_id` or normalized `email`: signs them in, auto-links `google_id` and sets `email_verified_at` if still `null`, updates `last_login_at`, logs `login` (`module: "auth"`) with IP, and returns `needs_registration: false` plus `{ token, user }`. Disabled, archived, soft-deleted, anonymized, or admin/superadmin accounts return `403`.
- **If no account exists yet**: returns `200` with `needs_registration: true` and `google_profile` so the mobile app can pre-fill registration while still collecting 18+ birthdate, Santolan residency, Valid ID, and RA 10173 privacy consent.

Request:

```json
{
  "id_token": "<google-id-token>"
}
```

Success (200 — existing volunteer):

```json
{
  "data": {
    "needs_registration": false,
    "token": "2|placeholder-sanctum-token",
    "user": {
      "id": 12,
      "name": "Juan Dela Cruz",
      "email": "juan@gmail.com",
      "role": "volunteer",
      "status": "approved",
      "is_active": true,
      "must_change_password": false,
      "email_verified_at": "2026-12-07T09:00:00+08:00",
      "auth_provider": "google",
      "google_linked": true,
      "rejection_reason": null,
      "permissions": []
    }
  },
  "message": "Logged in with Google."
}
```

Success (200 — new resident, proceed to registration):

```json
{
  "data": {
    "needs_registration": true,
    "google_profile": {
      "name": "Juan Dela Cruz",
      "email": "juan@gmail.com"
    }
  },
  "message": "Complete volunteer registration to continue."
}
```

Errors:

| Code | Meaning |
|---|---|
| 401 | Invalid, expired, or unverified Google ID token (`aud` mismatch or `email_verified` false). |
| 403 | Account belongs to an admin/superadmin, or volunteer account is disabled, archived, soft-deleted, or anonymized. |
| 409 | Account email is already linked to a different Google account. |
| 422 | Missing `id_token` field. |
| 429 | Too many requests. |

---

### POST /api/forgot-password

Who: public (rate-limited, 3/min). Requests a 6-digit password reset code via email. To prevent account enumeration, **always returns `200` with the same message** whether or not the email exists. When an active, non-deleted, non-archived account matches, invalidates any prior unused reset codes, stores a hashed 6-digit OTP in `password_reset_codes` (15-minute expiry, max 5 verification attempts), and emails the code.

Request:

```json
{
  "email": "juan@example.com"
}
```

Success (200):

```json
{
  "data": {
    "expires_in_minutes": 15
  },
  "message": "If an active account exists for that email, a 6-digit reset code has been sent."
}
```

Errors: `422` (missing/invalid email format), `429`.

---

### POST /api/reset-password

Who: public (rate-limited, 5/min). Validates the 6-digit OTP from `password_reset_codes`, updates the user's password (min 8 chars, letters + numbers, confirmed), clears `must_change_password`, marks `used_at`, revokes **all** existing Sanctum tokens, clears any login lockout, and writes a `password_reset` entry in `activity_logs` (`module: "auth"`) with IP. Exceeding 5 failed attempts on a code invalidates it (`422`).

Request:

```json
{
  "email": "juan@example.com",
  "code": "482910",
  "password": "NewPassword456",
  "password_confirmation": "NewPassword456"
}
```

Success (200):

```json
{
  "data": null,
  "message": "Password reset successfully. Please sign in with your new password."
}
```

Errors: `422` (invalid/expired/exhausted code, invalid email, or weak/unconfirmed password), `429`.

---

### POST /api/admin/login

Who: public (rate-limited). `admin` and `superadmin` only. Writes an `activity_logs` entry (`action: "admin_login"`, `module: "auth"`) including the request IP address.

Request:

```json
{
  "email": "admin@example.com",
  "password": "Password123"
}
```

Success (200):

```json
{
  "data": {
    "token": "3|placeholder-sanctum-token",
    "user": {
      "id": 2,
      "name": "Maria Santos",
      "email": "admin@example.com",
      "role": "admin",
      "status": "approved",
      "is_active": true,
      "must_change_password": false,
      "email_verified_at": "2026-12-07T09:00:00+08:00",
      "auth_provider": "local",
      "google_linked": false,
      "rejection_reason": null,
      "permissions": ["volunteer_approvals", "operation_management", "attendance_confirmation"]
    }
  },
  "message": "Logged in."
}
```

Errors:

| Code | Example |
|---|---|
| 401 | `{ "message": "Invalid email or password." }` |
| 403 | `{ "message": "This account has no access to the admin portal." }` (a volunteer, or an admin with `is_active: false`) |
| 422 | `{ "message": "The given data was invalid.", "errors": { "password": ["The password field is required."] } }` |
| 429 | `{ "message": "Too many attempts. Try again later." }` or `{ "message": "Too many failed sign-in attempts. Please try again in 15 minute(s)." }` (with `Retry-After` header) |

---

### POST /api/logout

Who: any logged-in user. No body. Revokes only the Sanctum token used in the request.

Success (200):

```json
{
  "data": null,
  "message": "Logged out."
}
```

Errors: `401`, `429`.

---

### POST /api/logout-all

Who: any logged-in user (`volunteer`, `admin`, or `superadmin`). No body. Revokes **all** active Sanctum tokens belonging to the authenticated user across every device and writes a `logout_all` entry in `activity_logs` (`module: "auth"`) with the IP address.

Success (200):

```json
{
  "data": {
    "revoked_tokens": 2
  },
  "message": "Logged out from all devices."
}
```

Errors: `401`, `429`.

---

### GET /api/me

Who: any logged-in user.

Success (200):

```json
{
  "data": {
    "id": 12,
    "name": "Juan Dela Cruz",
    "email": "juan@example.com",
    "role": "volunteer",
    "status": "approved",
    "is_active": true,
    "must_change_password": false,
    "email_verified_at": "2026-12-07T09:00:00+08:00",
    "auth_provider": "local",
    "google_linked": false,
    "rejection_reason": null,
    "permissions": [],
    "profile": {
      "contact_number": "09171234567",
      "address_area": "Zone 1, Sgt. de Leon St., Santolan",
      "birthdate": "2000-05-14",
      "is_resident": true,
      "availability": "available",
      "training": "Red Cross Basic First Aid (2025)",
      "skills": [
        { "id": 1, "name": "First Aid", "category": "Medical" }
      ]
    }
  },
  "message": "OK"
}
```

For `admin` and `superadmin` accounts, `profile` is `null`.

Errors: `401`, `429`.

---

### POST /api/me/change-password

Who: any logged-in user (`volunteer`, `admin`, or `superadmin`). Verifies `current_password`, enforces password strength (`min:8`, letters + numbers, `different:current_password`, confirmed), sets `must_change_password` to `false`, revokes tokens on all **other** devices while preserving the caller's current token, and writes a `password_changed` entry in `activity_logs` (`module: "auth"`) with IP.

> While `must_change_password` is `true`, the server blocks all other protected endpoints with `403` (`"You must change your temporary password before continuing."`), allowing only `GET /api/me`, `POST /api/me/change-password`, `POST /api/logout`, and `POST /api/logout-all`.

Request:

```json
{
  "current_password": "TempPassword123",
  "password": "NewPassword456",
  "password_confirmation": "NewPassword456"
}
```

Success (200):

```json
{
  "data": {
    "must_change_password": false
  },
  "message": "Password updated successfully."
}
```

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 422 | Incorrect `current_password`, weak/unconfirmed `password`, or reusing the same password. |
| 429 | Too many requests. |

---

### POST /api/me/email-verification/send

Who: any logged-in user (rate-limited, 3/min). No body. Invalidates any previous unused codes for the user, generates a 6-digit OTP hashed in `email_verification_codes` (15-minute expiry, max 5 verification attempts), and sends it to the user's `email`.

Success (200):

```json
{
  "data": {
    "email": "juan@example.com",
    "expires_in_minutes": 15
  },
  "message": "Verification code sent to your email."
}
```

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 409 | Email is already verified (`email_verified_at` is not null). |
| 429 | Too many requests (3/min). |

---

### POST /api/me/email-verification/verify

Who: any logged-in user (rate-limited, 5/min). Checks the 6-digit OTP against the active code in `email_verification_codes` (max 5 attempts before the code is invalidated). On match, sets `users.email_verified_at = now()`, sets `used_at = now()`, and writes `email_verified` in `activity_logs` (`module: "auth"`) with IP.

Request:

```json
{
  "code": "482910"
}
```

Success (200):

```json
{
  "data": {
    "email_verified_at": "2026-12-07T09:15:00+08:00"
  },
  "message": "Email verified successfully."
}
```

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 409 | Email is already verified. |
| 422 | Missing/invalid 6-digit format, wrong code, expired code, or max attempts reached. |
| 429 | Too many requests. |

---

### POST /api/me/google/link

Who: active volunteer (`auth:sanctum`). Links a verified Google account (`google_id`) to the authenticated volunteer. Verifies Google's `id_token` (`aud` = `GOOGLE_CLIENT_ID`, `email_verified = true`), checks that the Google email matches the signed-in user's email and that `google_id` is not already linked to another user, sets `google_id` (and `email_verified_at` if null), and logs `google_linked` (`module: "auth"`) with IP.

Request:

```json
{
  "id_token": "<google-id-token>"
}
```

Success (200):

```json
{
  "data": {
    "auth_provider": "local",
    "google_linked": true,
    "email_verified_at": "2026-12-07T09:15:00+08:00"
  },
  "message": "Google account linked."
}
```

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing/invalid Sanctum token or invalid/expired Google `id_token`. |
| 403 | Caller is an admin/superadmin or inactive/disabled volunteer. |
| 409 | Account already has a Google link, `google_id` is linked to another account, or Google email does not match caller's email. |
| 422 | Missing `id_token`. |
| 429 | Too many requests. |

---

### PUT /api/me

Who: any logged-in user. Updates only the fields sent. `email`, `role`, `status`, and `is_active` cannot be changed here.

Request:

```json
{
  "name": "Juan D. Cruz",
  "contact_number": "09179876543",
  "address_area": "Zone 2, Tawiran St., Santolan",
  "availability": "unavailable",
  "training": "Red Cross Basic First Aid (2025), BDRRMC Orientation",
  "skills": [1, 2]
}
```

Success (200): same shape as `GET /api/me`, with `"message": "Profile updated."`

```json
{
  "data": {
    "id": 12,
    "name": "Juan D. Cruz",
    "email": "juan@example.com",
    "role": "volunteer",
    "status": "approved",
    "is_active": true,
    "must_change_password": false,
    "email_verified_at": "2026-12-07T09:00:00+08:00",
    "auth_provider": "local",
    "google_linked": false,
    "rejection_reason": null,
    "permissions": [],
    "profile": {
      "contact_number": "09179876543",
      "address_area": "Zone 2, Tawiran St., Santolan",
      "birthdate": "2000-05-14",
      "is_resident": true,
      "availability": "unavailable",
      "training": "Red Cross Basic First Aid (2025), BDRRMC Orientation",
      "skills": [
        { "id": 1, "name": "First Aid", "category": "Medical" },
        { "id": 2, "name": "Cooking", "category": "Relief Operations" }
      ]
    }
  },
  "message": "Profile updated."
}
```

Errors:

| Code | Example |
|---|---|
| 422 | `{ "message": "The given data was invalid.", "errors": { "skills.0": ["The selected skill is invalid."], "availability": ["The selected availability is invalid."] } }` |
| 401, 429 | See standard errors |

---

### POST /api/me/resubmit

Who: active **rejected** volunteers only (`status === "rejected"`). Accepts `multipart/form-data`. Updates any submitted registration fields (`name`, `contact_number`, `address_area`, `birthdate`, `is_resident`, `availability`, `training`, `skills[]`, and `valid_id`), clears `rejection_reason`, sets `status` back to `"pending"`, and logs `registration_resubmitted` in module `Volunteers` with the request IP. `email`, `role`, and `is_active` cannot be changed here.

`valid_id` (JPG or PNG, max 5 MB) is optional if the volunteer already has an uploaded ID on file, and required if none exists.

Success (200): same shape as `GET /api/me`, with `"status": "pending"`, `"rejection_reason": null`, and `"message": "Registration resubmitted. Waiting for admin approval."`.

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Caller is an admin/superadmin or disabled account. |
| 409 | Account is not `rejected` (for example, already `pending` or `approved`). |
| 422 | Invalid fields, under-18 `birthdate` (Asia/Manila), invalid skill IDs, or invalid/oversized `valid_id`. |
| 429 | Too many requests. |

---

### POST /api/me/deactivate

Who: active, non-archived, non-deleted **volunteers** only. Requires current `password` confirmation. Soft-deletes the account (`is_active = false`, `deleted_at = now()`, `deletion_requested_at = now()`), cancels any future scheduled operation sign-ups to free slots, revokes all Sanctum tokens, and logs `account_deletion_requested` in module `volunteers` with the request IP. Accounts can be restored by an admin within 60 days before permanent RA 10173 PII anonymization.

Request:

```json
{
  "password": "Password123"
}
```

Success (200):

```json
{
  "data": {
    "id": 12,
    "deleted_at": "2026-12-06T16:10:00+00:00",
    "recovery_deadline": "2027-02-04T16:10:00+00:00",
    "cancelled_future_signups": 1
  },
  "message": "Account deactivated. You have 60 days to request recovery from BDRRMC before personal data is permanently anonymized."
}
```

Errors: `401`, `403` (caller is admin/superadmin or inactive/archived), `409` (already deactivated), `422` (missing or wrong password), `429`.

---

### GET /api/volunteers

Who: `admin` with `volunteer_approvals`, or `superadmin`. Contact details (`email`, `contact_number`, `address_area`) are visible only to authorized admins; volunteers receive `403`.

Query parameters (all optional):

| Param | Example | Meaning |
|---|---|---|
| `status` | `pending` | `pending`, `approved`, or `rejected` |
| `skill` | `3` | Skill ID |
| `availability` | `available` | `available`, `unavailable`, or `on_operation` |
| `address_area` | `Zone 1` | Matches `address_area` (case-insensitive) |
| `search` | `juan` | Matches `name`, `email`, or `contact_number` |
| `archived` | `true` | Boolean (`true`/`false`, default `false`). When `true`, lists archived volunteers newest `archived_at` first. |
| `deleted` | `true` | Boolean (`true`/`false`, default `false`). When `true`, lists soft-deleted (non-anonymized) volunteers newest `deleted_at` first. Cannot be combined with `archived=true`. |
| `page` | `1` | Page number (default `1`) |
| `per_page` | `15` | Page size (default `15`, max `50`) |

Example: `GET /api/volunteers?status=pending&skill=1&availability=available&page=1`

Default sort order: `pending` first (oldest application first), then `approved` (newest first), then `rejected` (newest first).

Default list excludes archived and soft-deleted volunteers. Success (200):

```json
{
  "data": [
    {
      "id": 12,
      "name": "Juan Dela Cruz",
      "email": "juan@example.com",
      "contact_number": "09171234567",
      "address_area": "Zone 1, Sgt. de Leon St., Santolan",
      "birthdate": "2000-05-14",
      "is_resident": true,
      "status": "pending",
      "is_active": true,
      "email_verified_at": "2026-12-07T09:00:00+08:00",
      "rejection_reason": null,
      "approved_by": null,
      "approved_at": null,
      "availability": "available",
      "training": "Red Cross Basic First Aid (2025)",
      "has_valid_id": true,
      "id_document_uploaded_at": "2026-11-20T09:15:00+08:00",
      "last_login_at": "2026-12-06T09:00:00+08:00",
      "archived_at": null,
      "archive_reason": null,
      "deleted_at": null,
      "deletion_requested_at": null,
      "anonymized_at": null,
      "skills": [
        { "id": 1, "name": "First Aid", "category": "Medical" }
      ],
      "created_at": "2026-11-20T09:15:00+08:00"
    }
  ],
  "message": "OK",
  "meta": { "page": 1, "per_page": 15, "total": 42, "last_page": 3 }
}
```

Errors:

| Code | Example |
|---|---|
| 403 | `{ "message": "You do not have access to this action." }` |
| 422 | `{ "message": "The given data was invalid.", "errors": { "status": ["The selected status is invalid."] } }` |
| 401, 429 | See standard errors |

---

### POST /api/me/resubmit

Who: active **rejected** volunteers only (`status === "rejected"`). Accepts `multipart/form-data`. Updates any submitted registration fields (`name`, `contact_number`, `address_area`, `birthdate`, `is_resident`, `availability`, `training`, `skills[]`, and `valid_id`), clears `rejection_reason`, sets `status` back to `"pending"`, and logs `registration_resubmitted` in module `Volunteers` with the request IP. `email`, `role`, and `is_active` cannot be changed here.

`valid_id` (JPG or PNG, max 5 MB) is optional if the volunteer already has an uploaded ID on file, and required if none exists.

Success (200): same shape as `GET /api/me`, with `"status": "pending"`, `"rejection_reason": null`, and `"message": "Registration resubmitted. Waiting for admin approval."`.

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Caller is an admin/superadmin or disabled account. |
| 409 | Account is not `rejected` (for example, already `pending` or `approved`). |
| 422 | Invalid fields, under-18 `birthdate` (Asia/Manila), invalid skill IDs, or invalid/oversized `valid_id`. |
| 429 | Too many requests. |

---

### GET /api/volunteers/summary

Who: `admin` with `volunteer_approvals`, or `superadmin`.

Success (200):

```json
{
  "data": {
    "total": 42,
    "pending": 5,
    "approved": 34,
    "rejected": 3
  },
  "message": "OK"
}
```

Errors: `401`, `403`, `429`.

---

### GET /api/volunteers/{id}/id-document

Who: `admin` with `volunteer_approvals` (within **30 days** of approval/rejection), or `superadmin` (anytime). Regular admins receive `403` once 30 days have passed since decision. Streams the decrypted private ID image (`Cache-Control: private, no-store`) and logs `volunteer_id_viewed`.

Who: `admin` with `volunteer_approvals`, or `superadmin`. Decrypts and streams the volunteer's AES-256 encrypted valid ID image (`image/jpeg` or `image/png`) with `Cache-Control: no-store, private` and writes an `activity_logs` entry (`action: "volunteer_id_viewed"`, `module: "volunteers"`) including the request IP address. Volunteers and unauthorized admins receive `403`.

Success (200): Raw binary image (`Content-Type: image/jpeg` or `image/png`).

Errors: `401`, `403`, `404` (volunteer not found or has no uploaded ID), `429`.

---

### POST /api/volunteers/{id}/approve

Who: `admin` with `volunteer_approvals`, or `superadmin`. No body. Works only on a `pending` volunteer. Sets `status = "approved"`, `approved_by`, and `approved_at`, and writes an `activity_logs` entry (`action: "volunteer_approved"`, `module: "volunteers"`) including the IP address.

Success (200):

```json
{
  "data": {
    "id": 12,
    "name": "Juan Dela Cruz",
    "email": "juan@example.com",
    "contact_number": "09171234567",
    "address_area": "Zone 1, Sgt. de Leon St., Santolan",
    "birthdate": "2000-05-14",
    "is_resident": true,
    "status": "approved",
    "is_active": true,
    "rejection_reason": null,
    "approved_by": 2,
    "approved_at": "2026-11-21T14:00:00+08:00",
    "availability": "available",
    "training": "Red Cross Basic First Aid (2025)",
    "skills": [
      { "id": 1, "name": "First Aid", "category": "Medical" }
    ],
    "created_at": "2026-11-20T09:15:00+08:00"
  },
  "message": "Volunteer approved."
}
```

Errors:

| Code | Example |
|---|---|
| 403 | `{ "message": "You do not have access to this action." }` |
| 404 | `{ "message": "Not found." }` |
| 409 | `{ "message": "Soft-deleted volunteers cannot be approved." }` or `{ "message": "Archived volunteers cannot be approved." }` |
| 422 | `{ "message": "Only pending volunteers can be approved.", "errors": { "status": ["Volunteer is already approved."] } }` |
| 401, 429 | See standard errors |

---

### POST /api/volunteers/{id}/reject

Who: `admin` with `volunteer_approvals`, or `superadmin`. Works only on a `pending` volunteer. Sets `status = "rejected"` and optional `rejection_reason`, and writes an `activity_logs` entry (`action: "volunteer_rejected"`, `module: "volunteers"`) including the IP address.

Request (optional body):

```json
{
  "reason": "Address is outside Barangay Santolan."
}
```

Success (200):

```json
{
  "data": {
    "id": 12,
    "name": "Juan Dela Cruz",
    "email": "juan@example.com",
    "contact_number": "09171234567",
    "address_area": "Zone 1, Sgt. de Leon St., Santolan",
    "birthdate": "2000-05-14",
    "is_resident": true,
    "status": "rejected",
    "is_active": true,
    "rejection_reason": "Address is outside Barangay Santolan.",
    "approved_by": null,
    "approved_at": null,
    "availability": "available",
    "training": "Red Cross Basic First Aid (2025)",
    "skills": [
      { "id": 1, "name": "First Aid", "category": "Medical" }
    ],
    "created_at": "2026-11-20T09:15:00+08:00"
  },
  "message": "Volunteer rejected."
}
```

Errors: same as approve (`409` if soft-deleted or archived). A `reason` over 255 characters returns `422`.

---

### POST /api/volunteers/{id}/archive

Who: `admin` with `volunteer_approvals`, or `superadmin`. Archives a volunteer account, sets `is_active = false`, `archived_at`, and `archive_reason` (defaults to `"admin_archived"`), revokes all Sanctum tokens for the volunteer, and writes an `activity_logs` entry (`action: "volunteer_archived"`, `module: "volunteers"`) including the IP address. Archived volunteers cannot log in.

Request (optional body):

```json
{
  "reason": "inactivity_12m"
}
```

Success (200): returns the updated volunteer object (`VolunteerResource` shape) with `"message": "Volunteer archived."`.

Errors: `401`, `403`, `404`, `409` (already archived or soft-deleted), `422` (`reason` over 100 chars), `429`.

---

### POST /api/volunteers/{id}/reactivate

Who: `admin` with `volunteer_approvals`, or `superadmin`. No body. Reactivates an archived volunteer by clearing `archived_at` and `archive_reason`, setting `is_active = true`, refreshing `last_login_at`, and writing an `activity_logs` entry (`action: "volunteer_reactivated"`, `module: "volunteers"`) including the IP address.

Success (200): returns the updated volunteer object (`VolunteerResource` shape) with `"message": "Volunteer reactivated."`.

Errors: `401`, `403`, `404`, `409` (not archived or soft-deleted), `429`.

---

### POST /api/volunteers/{id}/restore

Who: `admin` with `volunteer_approvals`, or `superadmin`. No body. Restores a soft-deleted volunteer account within the 60-day recovery window (`deleted_at > now - 60 days` and `anonymized_at IS NULL`), clears `deleted_at` / `deletion_requested_at`, sets `is_active = true`, refreshes `last_login_at`, and logs `volunteer_restored` in module `volunteers` with the request IP.

Success (200): returns the restored volunteer object (`VolunteerResource` shape) with `"message": "Volunteer account restored."`.

Errors: `401`, `403`, `404`, `409` (not soft-deleted, already anonymized, or 60-day recovery window expired), `429`.

---

### GET /api/admins

Who: `superadmin` only. Query params: `page`, `per_page` (same rules as volunteers).

Success (200):

```json
{
  "data": [
    {
      "id": 2,
      "name": "Maria Santos",
      "email": "admin@example.com",
      "role": "admin",
      "is_active": true,
      "must_change_password": true,
      "permissions": ["volunteer_approvals", "operation_management", "attendance_confirmation"],
      "created_at": "2026-11-01T10:00:00+08:00"
    }
  ],
  "message": "OK",
  "meta": { "page": 1, "per_page": 15, "total": 3, "last_page": 1 }
}
```

Errors: `401`, `403`, `429`.

---

### POST /api/admins

Who: `superadmin` only. This is the only API endpoint that creates admin accounts (the first Superadmin is created via Artisan command). Supports structured name fields (`first_name`, `last_name`, optional `middle_name`, optional `name_extension`) or legacy `name`. Supports fixed `rbac_preset` (`volunteer_approvals_officer`, `operations_coordinator`, `attendance_officer`, `content_officer`, `reports_auditor`, `full_admin`, or `custom`); non-`custom` presets lock permissions server-side. If `password` is omitted, a random 12-character temporary password is generated and emailed to the admin via Brevo alongside 6-digit OTP verification instructions (`must_change_password = true`). When `role` is `"superadmin"`, `current_password` is required to confirm the superadmin's identity. Writes an `activity_logs` entry (`action: "admin_created"`, `module: "admins"`) including the IP address.

Request:

```json
{
  "name": "Pedro Reyes",
  "email": "pedro@example.com",
  "password": "TempPassword123",
  "role": "admin",
  "permissions": ["volunteer_approvals", "operation_management"]
}
```

Success (201):

```json
{
  "data": {
    "id": 5,
    "name": "Pedro Reyes",
    "email": "pedro@example.com",
    "role": "admin",
    "is_active": true,
    "must_change_password": true,
    "permissions": ["volunteer_approvals", "operation_management"],
    "created_at": "2026-11-28T10:00:00+08:00"
  },
  "message": "Admin created."
}
```

Errors:

| Code | Example |
|---|---|
| 403 | `{ "message": "You do not have access to this action." }` |
| 422 | `{ "message": "The given data was invalid.", "errors": { "email": ["The email has already been taken."], "permissions.0": ["The selected permission is invalid."] } }` |
| 401, 429 | See standard errors |

---

### PUT /api/admins/{id}

Who: `superadmin` only. Updates only the fields sent (`name`, `first_name`, `last_name`, `middle_name`, `name_extension`, `role`, `rbac_preset`, `permissions`, `is_active`). Non-`custom` presets lock permissions server-side. When changing the target user's `role` or effective `permissions`, `current_password` (the superadmin's own password) is required for confirmation (`422` if missing or wrong). Writes an `activity_logs` entry (`action: "admin_updated"`, `module: "admins"`) including the IP address.

Request:

```json
{
  "name": "Pedro R. Reyes",
  "permissions": ["volunteer_approvals", "operation_management", "attendance_confirmation"],
  "is_active": false,
  "current_password": "Password123"
}
```

Success (200):

```json
{
  "data": {
    "id": 5,
    "name": "Pedro R. Reyes",
    "email": "pedro@example.com",
    "role": "admin",
    "is_active": false,
    "must_change_password": true,
    "permissions": ["volunteer_approvals", "operation_management", "attendance_confirmation"],
    "created_at": "2026-11-28T10:00:00+08:00"
  },
  "message": "Admin updated."
}
```

Errors:

| Code | Example |
|---|---|
| 403 | `{ "message": "You do not have access to this action." }` |
| 404 | `{ "message": "Not found." }` |
| 422 | `{ "message": "The given data was invalid.", "errors": { "is_active": ["The is active field must be true or false."] } }` |
| 401, 429 | See standard errors |

---

### Phase 3: Operations and Sign-Ups

For these endpoints, an `admin` must be active and have `operation_management`; an active `superadmin` is also authorized. Volunteer access requires an active, approved volunteer account. Pending/rejected volunteers, disabled accounts, and roles without the required access receive `403`. Missing/invalid credentials receive `401`.

Operation `status` is the stored state (`scheduled`, `completed`, or `cancelled`). `display_status` is derived in this order: `cancelled` when stored status is cancelled; `completed` when stored status is completed or the current time is at/after `ends_at`; `ongoing` when current time is at/after `starts_at` and before `ends_at`; otherwise `scheduled`. Reaching `ends_at` therefore ends a scheduled operation automatically. Cancelling and completing may replace either existing state. `PUT /api/operations/{id}` may set `status` to `scheduled` to revive a cancelled operation.

`signed_up_count` counts sign-ups whose status is `signed_up`; `remaining_slots` is `max(volunteer_slots - signed_up_count, 0)`; `is_full` is true when no slots remain. `is_signed_up` is true for the requesting volunteer if they have an active sign-up, and false for admins. Volunteers see only scheduled and ongoing operations; admins can list all states. Text search matches title, description, location, and required-skill names.

Operation object:

```json
{
  "id": 7,
  "title": "Community Relief Distribution",
  "description": "Distribute relief packs to residents.",
  "location": "Santolan Multi-Purpose Hall",
  "starts_at": "2026-12-10T08:00:00+08:00",
  "ends_at": "2026-12-10T16:00:00+08:00",
  "volunteer_slots": 10,
  "status": "scheduled",
  "display_status": "scheduled",
  "signed_up_count": 4,
  "remaining_slots": 6,
  "is_full": false,
  "is_signed_up": true,
  "skills": [
    { "id": 1, "name": "First Aid", "category": "Medical" }
  ],
  "created_at": "2026-11-29T09:00:00+08:00"
}
```

For active admins with `operation_management` and `superadmins`, operation responses also include `"checkin_code": "482910"`, `"archived_at": null` (or ISO 8601 timestamp), and `"archived_by": null` (or user ID). The six-digit numeric string is generated when the operation is created and can be regenerated through the admin endpoint below. Volunteer responses never include `checkin_code`, `archived_at`, or `archived_by`.

#### GET /api/operations

Who: approved active volunteers, active admins with `operation_management`, or `superadmin`.

Query parameters (all optional):

| Param | Example | Meaning |
|---|---|---|
| `status` | `ongoing` | Filter by `display_status`: `scheduled`, `ongoing`, `completed`, or `cancelled`. |
| `skill` | `1` | Filter by required skill ID. |
| `hazard_type` | `flood` | Filter by hazard type (`flood` or `fire`). |
| `category` | `post_flood_drainage` | Filter by post-disaster category (`post_flood_debris`, `post_flood_drainage`, `relief_distribution`, `evacuation_support`, or `post_fire_cleanup`). |
| `zone_code` | `tawiran` | Filter by Barangay Santolan zone code from `GET /api/zones`. |
| `search` | `relief` | Case-insensitive match against title, description, location, and required-skill names. |
| `archived` | `true` | Admin-only boolean (`true`/`false`, default `false`). When `true`, lists archived operations newest `archived_at` first. Passing `archived=true` as a volunteer returns `403`. |
| `page` | `1` | Page number (default `1`). |
| `per_page` | `15` | Page size (default `15`, max `50`). |

Volunteers receive only non-archived `scheduled` and `ongoing` operations. Admins receive non-archived operations by default, or archived operations when `archived=true`. Each item uses the Operation object shape above.

Success (200):

```json
{
  "data": [],
  "message": "OK",
  "meta": { "page": 1, "per_page": 15, "total": 0, "last_page": 1 }
}
```

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Account is disabled, volunteer is not approved, or admin lacks `operation_management`. |
| 422 | Invalid filter or pagination value. |
| 429 | Too many requests. |

#### GET /api/operations/{id}

Who: approved active volunteers, active admins with `operation_management`, or `superadmin`.

Request: no body.

Volunteers can retrieve only scheduled and ongoing operations; completed or cancelled operations are not visible to them. Admins can retrieve operations in all states.

Success (200): Operation object as above, plus the safety reminder fields:

```json
{
  "data": {
    "id": 7,
    "title": "Community Relief Distribution",
    "description": "Distribute relief packs to residents.",
    "location": "Santolan Multi-Purpose Hall",
    "hazard_type": "flood",
    "category": "relief_distribution",
    "zone_code": "santolan_covered_court",
    "zone": {
      "code": "santolan_covered_court",
      "name": "Santolan Covered Court",
      "latitude": 14.6141,
      "longitude": 121.0901
    },
    "starts_at": "2026-12-10T08:00:00+08:00",
    "ends_at": "2026-12-10T16:00:00+08:00",
    "volunteer_slots": 10,
    "status": "scheduled",
    "display_status": "scheduled",
    "signed_up_count": 4,
    "remaining_slots": 6,
    "is_full": false,
    "is_signed_up": true,
    "safety_reminder": "Wear closed-toe shoes and follow the team lead's instructions.",
    "safety_reminder_version": "1.0",
    "skills": [
      { "id": 1, "name": "First Aid", "category": "Medical" }
    ],
    "created_at": "2026-11-29T09:00:00+08:00"
  },
  "message": "OK"
}
```

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Account is disabled, volunteer is not approved, or admin lacks `operation_management`. |
| 404 | Operation not found or is not visible to the requesting volunteer. |
| 429 | Too many requests. |

#### POST /api/operations/scan-paper

Who: active admins with `operation_management`, or `superadmin` (rate-limited to 10 requests/minute). Accepts `multipart/form-data` with an `image` file (`jpg`, `jpeg`, `png`, or `webp`, max 5 MB). Reads the photo in memory only (never stored or logged) and uses Gemini to extract an editable operation draft so the admin can review, edit, or cancel before calling `POST /api/operations`. Do not scan pages containing personal resident information.

Request (`multipart/form-data`):

| Field | Type | Rule |
|---|---|---|
| `image` | file | Required — `jpg`, `jpeg`, `png`, or `webp`, max 5 MB |

Success (200):

```json
{
  "data": {
    "title": "Flood Relief Distribution",
    "description": "Distribute relief packs to affected families in Zone 3.",
    "location": "Santolan Multi-Purpose Hall",
    "starts_at": "2026-12-15T08:00:00+08:00",
    "ends_at": "2026-12-15T12:00:00+08:00",
    "volunteer_slots": 15,
    "skills": [1, 3],
    "safety_reminder": "Wear boots and bring drinking water.",
    "warnings": []
  },
  "message": "Paper form scanned. Review the extracted fields before creating the operation."
}
```

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Caller is a volunteer, disabled admin, or lacks `operation_management`. |
| 422 | Missing, invalid, or oversized `image` file. |
| 429 | Too many scan requests. |
| 503 | Gemini is unavailable, unconfigured, or returned an unreadable response. |

#### POST /api/operations

Who: active admins with `operation_management`, or `superadmin`. Creates a scheduled operation and logs `operation_created` in module `operations`, including the request IP.

Request:

```json
{
  "title": "Community Relief Distribution",
  "description": "Distribute relief packs to residents.",
  "location": "Santolan Multi-Purpose Hall",
  "hazard_type": "flood",
  "category": "relief_distribution",
  "zone_code": "santolan_covered_court",
  "starts_at": "2026-12-10T08:00:00+08:00",
  "ends_at": "2026-12-10T16:00:00+08:00",
  "volunteer_slots": 10,
  "safety_reminder": "Wear closed-toe shoes and follow the team lead's instructions.",
  "skills": [1, 4]
}
```

`hazard_type` (`flood` or `fire`, default `flood`) and dependent `category` (`post_flood_debris`, `post_flood_drainage`, `relief_distribution`, `evacuation_support` for `flood`; `post_fire_cleanup`, `relief_distribution`, `evacuation_support` for `fire`) are validated together. `zone_code` is optional and must match a code from `GET /api/zones`. `starts_at` must be in the future; `ends_at` must be later than `starts_at`; `volunteer_slots` must be between `1` and `1000`; every skill ID must exist. New reminders start at version `1.0`.

Success (201): same response shape as `GET /api/operations/{id}`, with the created operation and `"message": "Operation created."`

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Caller is a volunteer, disabled, or lacks `operation_management`. |
| 422 | Invalid fields, past `starts_at`, end time not after start time, slots outside `1`–`1000`, or invalid skill IDs. |
| 429 | Too many requests. |

#### PUT /api/operations/{id}

Who: active admins with `operation_management`, or `superadmin`. Updates only supplied fields among `title`, `description`, `location`, `starts_at`, `ends_at`, `volunteer_slots`, `safety_reminder`, and `skills`. If `starts_at` is changed, the new start time must be in the future (existing ongoing operations can still be edited when `starts_at` is unchanged). If `skills` is sent, it replaces the required-skill list. A changed `safety_reminder` increments `safety_reminder_version` (for example, `1.0` to `1.1`); unchanged reminder text does not change the version. `volunteer_slots` cannot be lowered below the current `signed_up_count`. Set `status` to `scheduled` only to revive a cancelled operation; use the cancel/complete actions to set those states. Logs `operation_updated` in module `operations`, including the request IP.

Request (partial):

```json
{
  "ends_at": "2026-12-10T17:00:00+08:00",
  "volunteer_slots": 12,
  "safety_reminder": "Wear closed-toe shoes, bring water, and follow the team lead's instructions.",
  "skills": [1, 2]
}
```

Success (200): same response shape as `GET /api/operations/{id}`, with the updated operation and `"message": "Operation updated."`

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Caller is a volunteer, disabled, or lacks `operation_management`. |
| 404 | Operation not found. |
| 409 | Archived operations cannot be edited until unarchived. |
| 422 | Invalid fields, invalid skill IDs, end time not after start time, or slots lower than current sign-ups. |
| 429 | Too many requests. |

#### POST /api/operations/scan-paper

Who: active admins with `operation_management`, or `superadmin` (rate-limited to 10 requests/minute). Accepts `multipart/form-data` with an `image` file (`jpg`, `jpeg`, `png`, or `webp`, max 5 MB). Reads the photo in memory only (never stored or logged) and uses Gemini to extract an editable operation draft so the admin can review, edit, or cancel before calling `POST /api/operations`. Do not scan pages containing personal resident information.

Request (`multipart/form-data`):

| Field | Type | Rule |
|---|---|---|
| `image` | file | Required — `jpg`, `jpeg`, `png`, or `webp`, max 5 MB |

Success (200):

```json
{
  "data": {
    "title": "Flood Relief Distribution",
    "description": "Distribute relief packs to affected families in Zone 3.",
    "location": "Santolan Multi-Purpose Hall",
    "starts_at": "2026-12-15T08:00:00+08:00",
    "ends_at": "2026-12-15T12:00:00+08:00",
    "volunteer_slots": 15,
    "skills": [1, 3],
    "safety_reminder": "Wear boots and bring drinking water.",
    "warnings": []
  },
  "message": "Paper form scanned. Review the extracted fields before creating the operation."
}
```

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Caller is a volunteer, disabled admin, or lacks `operation_management`. |
| 422 | Missing, invalid, or oversized `image` file. |
| 429 | Too many scan requests. |
| 503 | Gemini is unavailable, unconfigured, or returned an unreadable response. |

#### POST /api/operations/{id}/cancel

Who: active admins with `operation_management`, or `superadmin`. Sets stored status to `cancelled`, including when the operation has started, and logs `operation_cancelled` in module `operations` with the request IP. Existing sign-ups remain recorded. A completed operation cannot be cancelled. Volunteers cannot cancel their sign-up while the operation is cancelled; the action is available again if it is revived before `starts_at`.

Request: no body.

Success (200):

```json
{
  "data": {
    "id": 7,
    "status": "cancelled",
    "display_status": "cancelled"
  },
  "message": "Operation cancelled."
}
```

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Caller is a volunteer, disabled, or lacks `operation_management`. |
| 404 | Operation not found. |
| 409 | Completed or archived operations cannot be cancelled. |
| 429 | Too many requests. |

#### POST /api/operations/scan-paper

Who: active admins with `operation_management`, or `superadmin` (rate-limited to 10 requests/minute). Accepts `multipart/form-data` with an `image` file (`jpg`, `jpeg`, `png`, or `webp`, max 5 MB). Reads the photo in memory only (never stored or logged) and uses Gemini to extract an editable operation draft so the admin can review, edit, or cancel before calling `POST /api/operations`. Do not scan pages containing personal resident information.

Request (`multipart/form-data`):

| Field | Type | Rule |
|---|---|---|
| `image` | file | Required — `jpg`, `jpeg`, `png`, or `webp`, max 5 MB |

Success (200):

```json
{
  "data": {
    "title": "Flood Relief Distribution",
    "description": "Distribute relief packs to affected families in Zone 3.",
    "location": "Santolan Multi-Purpose Hall",
    "starts_at": "2026-12-15T08:00:00+08:00",
    "ends_at": "2026-12-15T12:00:00+08:00",
    "volunteer_slots": 15,
    "skills": [1, 3],
    "safety_reminder": "Wear boots and bring drinking water.",
    "warnings": []
  },
  "message": "Paper form scanned. Review the extracted fields before creating the operation."
}
```

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Caller is a volunteer, disabled admin, or lacks `operation_management`. |
| 422 | Missing, invalid, or oversized `image` file. |
| 429 | Too many scan requests. |
| 503 | Gemini is unavailable, unconfigured, or returned an unreadable response. |

#### POST /api/operations/{id}/complete

Who: active admins with `operation_management`, or `superadmin`. Sets stored status to `completed`, including before `ends_at`, and logs `operation_completed` in module `operations` with the request IP. A cancelled operation cannot be completed. In the same transaction, it creates an `attendance` record with `status: "absent"`, `source: "app"`, `checkin_at: null`, and `checkout_at: null` for each active signed-up volunteer who has no attendance record yet.

Request: no body.

Success (200):

```json
{
  "data": {
    "id": 7,
    "status": "completed",
    "display_status": "completed",
    "absent_marked_count": 4
  },
  "message": "Operation completed."
}
```

`absent_marked_count` is the number of attendance records created by this completion action. The existing `id`, `status`, and `display_status` fields remain unchanged.

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Caller is a volunteer, disabled, or lacks `operation_management`. |
| 404 | Operation not found. |
| 409 | Cancelled or archived operations cannot be completed. |
| 429 | Too many requests. |

#### POST /api/operations/scan-paper

Who: active admins with `operation_management`, or `superadmin` (rate-limited to 10 requests/minute). Accepts `multipart/form-data` with an `image` file (`jpg`, `jpeg`, `png`, or `webp`, max 5 MB). Reads the photo in memory only (never stored or logged) and uses Gemini to extract an editable operation draft so the admin can review, edit, or cancel before calling `POST /api/operations`. Do not scan pages containing personal resident information.

Request (`multipart/form-data`):

| Field | Type | Rule |
|---|---|---|
| `image` | file | Required — `jpg`, `jpeg`, `png`, or `webp`, max 5 MB |

Success (200):

```json
{
  "data": {
    "title": "Flood Relief Distribution",
    "description": "Distribute relief packs to affected families in Zone 3.",
    "location": "Santolan Multi-Purpose Hall",
    "starts_at": "2026-12-15T08:00:00+08:00",
    "ends_at": "2026-12-15T12:00:00+08:00",
    "volunteer_slots": 15,
    "skills": [1, 3],
    "safety_reminder": "Wear boots and bring drinking water.",
    "warnings": []
  },
  "message": "Paper form scanned. Review the extracted fields before creating the operation."
}
```

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Caller is a volunteer, disabled admin, or lacks `operation_management`. |
| 422 | Missing, invalid, or oversized `image` file. |
| 429 | Too many scan requests. |
| 503 | Gemini is unavailable, unconfigured, or returned an unreadable response. |

#### POST /api/operations/{id}/archive

Who: active admins with `operation_management`, or `superadmin`. Archives a `completed` or `cancelled` operation (including operations whose `ends_at` has passed), sets `archived_at` and `archived_by`, and logs `operation_archived` in module `operations` with the request IP. Scheduled, ongoing, or already-archived operations return `409`. Archived operations remain included in operations reports.

Request: no body.

Success (200):

```json
{
  "data": {
    "id": 7,
    "status": "completed",
    "display_status": "completed",
    "archived_at": "2026-12-06T15:45:00+00:00",
    "archived_by": 2
  },
  "message": "Operation archived."
}
```

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Caller is a volunteer, disabled, or lacks `operation_management`. |
| 404 | Operation not found. |
| 409 | Operation is already archived, or is still `scheduled` / `ongoing`. |
| 429 | Too many requests. |

#### POST /api/operations/scan-paper

Who: active admins with `operation_management`, or `superadmin` (rate-limited to 10 requests/minute). Accepts `multipart/form-data` with an `image` file (`jpg`, `jpeg`, `png`, or `webp`, max 5 MB). Reads the photo in memory only (never stored or logged) and uses Gemini to extract an editable operation draft so the admin can review, edit, or cancel before calling `POST /api/operations`. Do not scan pages containing personal resident information.

Request (`multipart/form-data`):

| Field | Type | Rule |
|---|---|---|
| `image` | file | Required — `jpg`, `jpeg`, `png`, or `webp`, max 5 MB |

Success (200):

```json
{
  "data": {
    "title": "Flood Relief Distribution",
    "description": "Distribute relief packs to affected families in Zone 3.",
    "location": "Santolan Multi-Purpose Hall",
    "starts_at": "2026-12-15T08:00:00+08:00",
    "ends_at": "2026-12-15T12:00:00+08:00",
    "volunteer_slots": 15,
    "skills": [1, 3],
    "safety_reminder": "Wear boots and bring drinking water.",
    "warnings": []
  },
  "message": "Paper form scanned. Review the extracted fields before creating the operation."
}
```

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Caller is a volunteer, disabled admin, or lacks `operation_management`. |
| 422 | Missing, invalid, or oversized `image` file. |
| 429 | Too many scan requests. |
| 503 | Gemini is unavailable, unconfigured, or returned an unreadable response. |

#### POST /api/operations/{id}/unarchive

Who: active admins with `operation_management`, or `superadmin`. Restores an archived operation by clearing `archived_at` and `archived_by`, and logs `operation_unarchived` in module `operations` with the request IP. Non-archived operations return `409`.

Request: no body.

Success (200):

```json
{
  "data": {
    "id": 7,
    "status": "completed",
    "display_status": "completed",
    "archived_at": null,
    "archived_by": null
  },
  "message": "Operation unarchived."
}
```

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Caller is a volunteer, disabled, or lacks `operation_management`. |
| 404 | Operation not found. |
| 409 | Operation is not archived. |
| 429 | Too many requests. |

#### GET /api/operations/{id}/signups

Who: active admins with `operation_management`, or `superadmin`. Volunteers cannot access this endpoint or other volunteers' contact details.

Request: no body. Query parameters: `page` (default `1`) and `per_page` (default `15`, max `50`).

Success (200):

```json
{
  "data": [
    {
      "user_id": 12,
      "name": "Juan Dela Cruz",
      "email": "juan@example.com",
      "contact_number": "09171234567",
      "address_area": "Zone 1, Sgt. de Leon St., Santolan",
      "availability": "on_operation",
      "skills": [
        { "id": 1, "name": "First Aid", "category": "Medical" }
      ],
      "status": "signed_up",
      "acknowledged_at": "2026-11-29T09:10:00+08:00",
      "reminder_version": "1.0"
    }
  ],
  "message": "OK",
  "meta": { "page": 1, "per_page": 15, "total": 1, "last_page": 1 }
}
```

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Caller is a volunteer, disabled, or lacks `operation_management`. |
| 404 | Operation not found. |
| 422 | Invalid pagination value. |
| 429 | Too many requests. |

#### DELETE /api/operations/{id}/signups/{userId}

Who: active admins with `operation_management`, or `superadmin`. Allowed only before `starts_at`; marks the sign-up cancelled, frees the slot, and logs `signup_removed` in module `operations` with the request IP.

Success (200):

```json
{
  "data": {
    "operation_id": 7,
    "user_id": 12,
    "status": "cancelled"
  },
  "message": "Volunteer removed from operation."
}
```

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Caller is a volunteer, disabled, or lacks `operation_management`. |
| 404 | Operation or active sign-up not found. |
| 422 | Operation has already started. |
| 429 | Too many requests. |

#### POST /api/operations/scan-paper

Who: active admins with `operation_management`, or `superadmin` (rate-limited to 10 requests/minute). Accepts `multipart/form-data` with an `image` file (`jpg`, `jpeg`, `png`, or `webp`, max 5 MB). Reads the photo in memory only (never stored or logged) and uses Gemini to extract an editable operation draft so the admin can review, edit, or cancel before calling `POST /api/operations`. Do not scan pages containing personal resident information.

Request (`multipart/form-data`):

| Field | Type | Rule |
|---|---|---|
| `image` | file | Required — `jpg`, `jpeg`, `png`, or `webp`, max 5 MB |

Success (200):

```json
{
  "data": {
    "title": "Flood Relief Distribution",
    "description": "Distribute relief packs to affected families in Zone 3.",
    "location": "Santolan Multi-Purpose Hall",
    "starts_at": "2026-12-15T08:00:00+08:00",
    "ends_at": "2026-12-15T12:00:00+08:00",
    "volunteer_slots": 15,
    "skills": [1, 3],
    "safety_reminder": "Wear boots and bring drinking water.",
    "warnings": []
  },
  "message": "Paper form scanned. Review the extracted fields before creating the operation."
}
```

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Caller is a volunteer, disabled admin, or lacks `operation_management`. |
| 422 | Missing, invalid, or oversized `image` file. |
| 429 | Too many scan requests. |
| 503 | Gemini is unavailable, unconfigured, or returned an unreadable response. |

#### POST /api/operations/{id}/signup

Who: approved active volunteers only. An operation must be scheduled and `starts_at` must be in the future. Sign-up and safety acknowledgment are saved together in a transaction that locks the operation row to prevent overbooking and the volunteer row to serialize their sign-up requests. Duplicate sign-ups, full operations, and stale reminder versions are rejected. Volunteers do not need to hold one of the operation's required skills to sign up.

A volunteer may have only one active sign-up per Asia/Manila calendar date, based on each operation's `starts_at`. Active sign-ups on scheduled/ongoing (`ends_at > now`) operations count unless the volunteer already has a `confirmed` attendance record with a non-null `checkout_at` for that sign-up. A cancelled sign-up, admin-removed sign-up, sign-up on a cancelled/completed operation, or confirmed checked-out sign-up does not count and frees the volunteer's allowance for that day.

Request:

```json
{
  "safety_acknowledged": true,
  "reminder_version": "1.0"
}
```

Success (201):

```json
{
  "data": {
    "operation_id": 7,
    "user_id": 12,
    "status": "signed_up",
    "acknowledged_at": "2026-11-29T09:10:00+08:00",
    "reminder_version": "1.0"
  },
  "message": "Signed up for operation."
}
```

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Caller is an admin/superadmin, disabled, or volunteer is not approved. |
| 404 | Operation not found. |
| 422 | Safety acknowledgment is not true, reminder version is stale, operation is not scheduled or has started, operation is full, volunteer already has a sign-up for this operation, or volunteer already has an active sign-up for another active (`scheduled` or `ongoing`) operation on the same Asia/Manila calendar date. |
| 429 | Too many requests. |

#### POST /api/operations/scan-paper

Who: active admins with `operation_management`, or `superadmin` (rate-limited to 10 requests/minute). Accepts `multipart/form-data` with an `image` file (`jpg`, `jpeg`, `png`, or `webp`, max 5 MB). Reads the photo in memory only (never stored or logged) and uses Gemini to extract an editable operation draft so the admin can review, edit, or cancel before calling `POST /api/operations`. Do not scan pages containing personal resident information.

Request (`multipart/form-data`):

| Field | Type | Rule |
|---|---|---|
| `image` | file | Required — `jpg`, `jpeg`, `png`, or `webp`, max 5 MB |

Success (200):

```json
{
  "data": {
    "title": "Flood Relief Distribution",
    "description": "Distribute relief packs to affected families in Zone 3.",
    "location": "Santolan Multi-Purpose Hall",
    "starts_at": "2026-12-15T08:00:00+08:00",
    "ends_at": "2026-12-15T12:00:00+08:00",
    "volunteer_slots": 15,
    "skills": [1, 3],
    "safety_reminder": "Wear boots and bring drinking water.",
    "warnings": []
  },
  "message": "Paper form scanned. Review the extracted fields before creating the operation."
}
```

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Caller is a volunteer, disabled admin, or lacks `operation_management`. |
| 422 | Missing, invalid, or oversized `image` file. |
| 429 | Too many scan requests. |
| 503 | Gemini is unavailable, unconfigured, or returned an unreadable response. |

#### POST /api/operations/{id}/cancel-signup

Who: approved active volunteers only. Cancels only the caller's own sign-up and frees the slot. Allowed any time before `starts_at`, except while the operation is cancelled.

Request: no body.

Success (200):

```json
{
  "data": {
    "operation_id": 7,
    "user_id": 12,
    "status": "cancelled"
  },
  "message": "Sign-up cancelled."
}
```

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Caller is an admin/superadmin, disabled, or volunteer is not approved. |
| 404 | Operation or caller's active sign-up not found. |
| 422 | Operation has started or is cancelled. |
| 429 | Too many requests. |

#### GET /api/my-tasks

Who: approved active volunteers only. Returns the caller's own active (`scheduled` or `ongoing`) operations with an active sign-up, using the Operation object shape plus a `my_attendance` summary (`null` if not checked in yet, or `{ id, status, checkin_at, checkout_at, hours, recorded_offline, client_recorded_at, client_checkout_at, synced_at }`). Cancelled operations are omitted. A completed operation remains visible while the caller has an active sign-up and a pending attendance record with `checkin_at` set and `checkout_at` null, so the volunteer can check out.

Request: no body.

Success (200):

```json
{
  "data": [],
  "message": "OK"
}
```

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Caller is an admin/superadmin, disabled, or volunteer is not approved. |
| 429 | Too many requests. |

#### GET /api/operations/{id}/recommended-volunteers

Who: admins with `operation_management` (or superadmin). Ranks eligible approved active volunteers not yet signed up for the operation using vector-normalized MCDA / TOPSIS across four locked criteria (`100%` total):
- `skill_match` (`0.40`, benefit): ratio of operation's required skills held by the volunteer (`1.0` if operation has no required skills).
- `zone_proximity` (`0.25`, benefit): Haversine proximity between operation's `zone_code` and volunteer's `address_area` matched against `config/zones.php` static coordinates (`0.5` neutral if either is unset; no GPS tracking).
- `reliability` (`0.20`, benefit): confirmed attendance ratio (`0.5` neutral baseline for new volunteers with `0` evaluated sign-ups).
- `workload_fatigue` (`0.15`, cost): `1.0` if available with `0` active upcoming sign-ups and `0` recent confirmed hours, penalized by recent confirmed hours and active upcoming sign-ups, and `0.0` if unavailable or same-day conflicted.

Query parameters (optional): `limit` (`1..50`, default `20`).

Success (200):

```json
{
  "data": [
    {
      "rank": 1,
      "user_id": 42,
      "name": "Juan Dela Cruz",
      "email": "juan@example.com",
      "contact_number": "09171234567",
      "address_area": "Ilaya / Barangay Proper",
      "availability": "available",
      "skills": [{ "id": 1, "name": "First Aid", "category": "Medical" }],
      "match_percent": 91,
      "topsis_score": 0.9102,
      "criteria_scores": {
        "skill_match": 1.0,
        "zone_proximity": 1.0,
        "reliability": 0.5,
        "workload_fatigue": 1.0
      },
      "skill_gap_warning": null,
      "match_percentage": 91.0,
      "match_score": 0.9102,
      "has_schedule_conflict": false,
      "matched_skill_ids": [1],
      "missing_skill_ids": [],
      "distance_km": 0.0,
      "recent_hours_30d": 0.0,
      "active_upcoming_signups": 0,
      "distances": {
        "ideal_best": 0.0485,
        "ideal_worst": 0.4918
      }
    }
  ],
  "meta": {
    "operation_id": 15,
    "algorithm": "TOPSIS",
    "weights": {
      "skill_match": 0.4,
      "zone_proximity": 0.25,
      "reliability": 0.2,
      "workload_fatigue": 0.15
    },
    "total_candidates": 12,
    "returned": 12
  },
  "message": "OK"
}
```

Errors: `401`, `403`, `404`, `422`, `429`.

#### GET /api/operations/recommended

Who: approved active volunteers only. Ranks open upcoming scheduled non-archived operations (excluding already-started, full, declined, or already-joined operations) for the caller using the same four-criteria TOPSIS engine. Each item returns the standard `OperationResource` fields merged with `rank`, `invitation_status` (`"invited"` or `null`), `match_percent` (`0..100`), `topsis_score` (`0..1`), `criteria_scores`, `skill_gap_warning`, `has_schedule_conflict`, `matched_skill_ids`, `missing_skill_ids`, `distance_km`, and `distances`.

Query parameters (optional): `limit` (`1..50`, default `15`), `hazard_type` (`flood` or `fire`), `category`.

Errors: `401`, `403`, `422`, `429`.

#### POST /api/operations/{id}/invite

Who: admins with `operation_management` (or superadmin). Note: `POST /api/operations` also automatically pre-assigns (`status = "invited"`) and sends in-app notifications (`type = "operation_invitation"`) to top TOPSIS skill-matched available volunteers up to `volunteer_slots` whenever `skills` are specified (unless `"auto_invite": false` is passed), returning `meta.auto_invited_count` and `meta.auto_invited_user_ids`. Use `POST /api/operations/{id}/invite` to manually invite selected recommended volunteers (`{ "user_ids": [42, 45] }`) or trigger auto-matching (`{ "auto": true }`).

Success (200):

```json
{
  "data": {
    "operation_id": 15,
    "invited_count": 2,
    "invited_user_ids": [42, 45]
  },
  "message": "Volunteers invited and notified."
}
```

Errors: `401`, `403`, `404`, `409` (archived), `422` (operation already started/not scheduled or empty payload), `429`.

#### GET /api/my-invitations

Who: approved active volunteers only. Lists pending skill-matched operation assignments (`signups.status = "invited"`) for scheduled future non-archived operations, returning the `OperationResource` shape merged with `safety_reminder`, `safety_reminder_version`, `invitation_status: "invited"`, and `invited_at`.

Errors: `401`, `403`, `429`.

#### POST /api/operations/{id}/accept-invitation

Who: approved active volunteers only. Accepts a pending invitation after acknowledging the mandatory safety reminder (`{ "safety_acknowledged": true, "reminder_version": "1.0" }` — `reminder_version` is optional and verified if passed). Enforces open slots and no same-day Manila conflict, transitions `signups.status` from `"invited"` to `"signed_up"`, records `safety_acknowledgments`, and updates volunteer availability.

Errors: `401`, `403`, `404` (no pending invitation), `409` (already accepted), `422` (missing safety acknowledgment, full operation, or same-day conflict), `429`.

#### POST /api/operations/{id}/decline-invitation

Who: approved active volunteers only. Declines a pending invitation (`signups.status = "declined"`), removing it from `GET /api/my-invitations` and `GET /api/operations/recommended` while surfacing `invitation_status: "declined"` to admins on `GET /api/operations/{id}/recommended-volunteers`.

Errors: `401`, `403`, `404`, `429`.

## 4. Phase 4: Attendance & Participation

Attendance records use the ERD statuses `pending`, `confirmed`, `rejected`, and `absent`, and sources `app` or `manual`. `hours` is a derived response value, not a stored field. All check-in and check-out timestamps use the server clock and are returned in ISO 8601 format.

An attendance record references one sign-up. Completing an operation creates an `absent` record only for each active signed-up volunteer who does not already have an attendance record.

### POST /api/operations/{id}/checkin

Who: approved, active volunteers only. The volunteer must have an active sign-up for the operation. The operation must be scheduled and have started, and the volunteer must not already have an attendance record. The submitted code must match the operation's current six-digit check-in code.

For offline mode sync, pass `"recorded_offline": true` and `"client_recorded_at"` (ISO 8601 timestamp). `client_recorded_at` must not be earlier than the operation's `starts_at`, older than 30 days, or more than 5 minutes ahead of server time. Retrying the exact same offline check-in (`recorded_offline: true` + identical `client_recorded_at` + valid code) is idempotent and returns `200`.

Request (online):

```json
{
  "code": "482910"
}
```

Request (offline sync):

```json
{
  "code": "482910",
  "recorded_offline": true,
  "client_recorded_at": "2026-12-10T08:05:00+08:00"
}
```

Success (201, or 200 on idempotent offline retry):

```json
{
  "data": {
    "id": 15,
    "signup_id": 22,
    "operation_id": 7,
    "checkin_at": "2026-12-10T08:05:00+08:00",
    "checkout_at": null,
    "status": "pending",
    "source": "app",
    "recorded_offline": true,
    "client_recorded_at": "2026-12-10T08:05:00+08:00",
    "client_checkout_at": null,
    "synced_at": "2026-12-10T09:15:00+08:00"
  },
  "message": "Checked in successfully."
}
```

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Caller is an admin/superadmin, disabled, or volunteer is not approved. |
| 404 | Operation not found. |
| 409 | Volunteer is not signed up, operation has not started/is completed/is cancelled, or a different attendance record already exists. |
| 422 | Code is missing/invalid/wrong, or offline timestamp validation failed (`recorded_offline` mismatch, clock skew > 5 minutes, > 30 days old, or before `starts_at`). |
| 429 | Too many requests. |

### POST /api/operations/{id}/checkout

Who: approved, active volunteers only. The caller must have an attendance record with `checkin_at` set and `checkout_at` null. Checkout is blocked while the operation is cancelled; a completed operation is not blocked by this rule.

For offline mode sync, pass `"recorded_offline": true` and `"client_checkout_at"` (ISO 8601 timestamp). `client_checkout_at` must be after `checkin_at`, no older than 30 days, and at most 5 minutes ahead of server time. Retrying the exact same offline check-out returns `200` idempotently.

Request: empty body for live check-out, or optional offline sync payload:

```json
{
  "recorded_offline": true,
  "client_checkout_at": "2026-12-10T12:35:00+08:00"
}
```

Success (200):

```json
{
  "data": {
    "id": 15,
    "signup_id": 22,
    "operation_id": 7,
    "checkin_at": "2026-12-10T08:05:00+08:00",
    "checkout_at": "2026-12-10T12:35:00+08:00",
    "status": "pending",
    "source": "app",
    "hours": 0,
    "recorded_offline": true,
    "client_recorded_at": "2026-12-10T08:05:00+08:00",
    "client_checkout_at": "2026-12-10T12:35:00+08:00",
    "synced_at": "2026-12-10T13:05:00+08:00"
  },
  "message": "Checked out successfully."
}
```

`hours` is zero until an admin confirms the record. Confirmed records use the rounded duration between `checkin_at` and `checkout_at`.

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Caller is an admin/superadmin, disabled, or volunteer is not approved. |
| 404 | Operation or caller's attendance record not found. |
| 409 | Volunteer has not checked in, has already checked out (with a different timestamp), check-out time precedes recorded check-in time, or the operation is cancelled/archived. |
| 422 | Offline timestamp validation failed (`recorded_offline` mismatch, clock skew > 5 minutes, > 30 days old, or not after `checkin_at`). |
| 429 | Too many requests. |

### GET /api/me/attendance

Who: approved, active volunteers only. Returns only the authenticated volunteer's records.

Request: no body.

Success (200):

```json
{
  "data": {
    "records": [
      {
        "id": 15,
        "operation_id": 7,
        "operation_title": "Community Relief Distribution",
        "operation_starts_at": "2026-12-10T08:00:00+08:00",
        "checkin_at": "2026-12-10T08:05:00+08:00",
        "checkout_at": "2026-12-10T12:35:00+08:00",
        "status": "confirmed",
        "source": "app",
        "hours": 4.5,
        "recorded_offline": false,
        "client_recorded_at": null,
        "client_checkout_at": null,
        "synced_at": null
      }
    ],
    "total_hours": 4.5
  },
  "message": "OK"
}
```

Errors: `401`, `403`, `429`.

### GET /api/me/digital-id

Who: approved, active volunteers only. Returns the volunteer's digital ID card data and confirmed service summary. Birthdate, contact number, and ID documents are never returned.

Success (200):

```json
{
  "data": {
    "id_number": "ESG-000042",
    "name": "Juan Dela Cruz",
    "status": "approved",
    "address_area": "Ilaya",
    "member_since": "2026-12-01",
    "total_hours": 4.5,
    "operations_count": 1,
    "latest_certificate_code": "K7M2QXP9TD4A",
    "verify_path": "/api/verify/certificates/K7M2QXP9TD4A"
  },
  "message": "OK"
}
```

`total_hours` and `operations_count` count only admin-confirmed attendance with hours. `latest_certificate_code` and `verify_path` are `null` until a certificate is issued. Mobile builds the QR image client-side from the full public verification URL.

Errors: `401`, `403`, `429`.

### GET /api/me/certificates

Who: approved, active volunteers only. Lists the caller's issued certificates, newest first.

Success (200): `data` is an array of certificate objects (same shape as `POST /api/me/certificates` `data`).

Errors: `401`, `403`, `429`.

### POST /api/me/certificates

Who: approved, active volunteers only. Issues an HMAC-SHA256 signed service-hour certificate from the caller's currently confirmed hours. No request body.

Success (201):

```json
{
  "data": {
    "id": 3,
    "code": "K7M2QXP9TD4A",
    "volunteer_name": "Juan Dela Cruz",
    "id_number": "ESG-000042",
    "total_hours": "4.50",
    "operations_count": 1,
    "issued_at": "2026-12-11T10:30:00+08:00",
    "verify_path": "/api/verify/certificates/K7M2QXP9TD4A"
  },
  "message": "Certificate issued."
}
```

If a certificate already exists for the exact same confirmed totals, that certificate is returned with `200` and message `Your certificate is already up to date.` (no duplicate is created).

Errors: `401`, `403`, `422` (no confirmed hours yet), `429`.

### GET /api/verify/certificates/{code}

Who: public, no authentication (throttled). Verifies a certificate code and its HMAC signature. Only a masked name and service totals are exposed. Browser requests (`Accept: text/html`) render a human-readable HTML verification card; API requests (`Accept: application/json`) return JSON.

Success (200, valid):

```json
{
  "data": {
    "valid": true,
    "code": "K7M2QXP9TD4A",
    "volunteer_name": "Juan D.",
    "total_hours": "4.50",
    "operations_count": 1,
    "issued_at": "2026-12-11T10:30:00+08:00",
    "issuer": "Barangay Santolan BDRRMC"
  },
  "message": "Certificate is valid."
}
```

If the stored signature no longer matches the certificate contents, the response is `200` with `data.valid = false` and message `Certificate failed signature verification.` Unknown codes return `404` with `data.valid = false`.

Errors: `404`, `429`.

### GET /api/me/readiness

Who: approved, active volunteers only. Returns the caller's Standby toggle state, 10-item Barangay Santolan Go-Bag checklist progress, micro-training completion progress, current Readiness Tier (`basic` = `"Basic"`, `field_ready` = `"Field-Ready"`, `rapid_responder` = `"Rapid Responder"`), and remaining requirements for the next tier.

Tier progression rules:
- `basic` (`Basic`): Default starting tier.
- `field_ready` (`Field-Ready`): Passed `>= 1` micro-training quiz **and** Go-Bag `>= 50%` (`>= 5/10` items checked).
- `rapid_responder` (`Rapid Responder`): `standby_enabled = true`, Go-Bag `>= 80%` (`>= 8/10` items checked), **and** passed `>= 3` micro-training quizzes (or all active modules if fewer than 3 exist).

Success (200):

```json
{
  "data": {
    "standby_enabled": true,
    "availability": "available",
    "readiness_tier": "field_ready",
    "readiness_tier_label": "Field-Ready",
    "go_bag": {
      "checked_keys": ["drinking_water", "ready_to_eat_food", "first_aid_medicines", "flashlight_whistle", "protective_gear"],
      "checked_count": 5,
      "total_count": 10,
      "completion_percent": 50,
      "updated_at": "2026-12-11T13:30:00+08:00",
      "catalog": [
        { "key": "drinking_water", "label": "Drinking water (at least 3 liters per person)", "checked": true }
      ]
    },
    "training_progress": {
      "passed_count": 1,
      "total_modules": 3,
      "completion_percent": 33
    },
    "next_tier": "rapid_responder",
    "next_tier_label": "Rapid Responder",
    "next_tier_requirements": [
      "Check at least 8 Go-Bag items (3 more needed).",
      "Pass 3 micro-training quizzes (2 more needed)."
    ]
  },
  "message": "OK"
}
```

### PATCH /api/me/readiness

Who: approved, active volunteers only. Partially updates any combination of `standby_enabled` (`boolean`), `availability` (`"available"` or `"unavailable"`), and `go_bag_items` (distinct array of valid Go-Bag keys from `catalog`), recomputes `readiness_tier`, logs `readiness_updated`, and returns the updated readiness object.

Errors: `401`, `403`, `409` (changing `availability` while currently `on_operation`), `422`, `429`.

### GET /api/training-modules

Who: approved, active volunteers only. Lists active 3–5 minute micro-training modules (optional `?hazard_type=flood|fire|general`) with `lesson_points`, sanitized `quiz_questions` (answer keys omitted), `passing_score`, and the caller's `progress` (`passed`, `best_score_percent`, `attempts`, `passed_at`).

### GET /api/training-modules/{id}

Who: approved, active volunteers only. Returns a single active micro-training module (`404` if not found).

### POST /api/training-modules/{id}/quiz

Who: approved, active volunteers only. Submits 0-based selected option indices (`{ "answers": [1, 2, 0, 1] }`) matching `questions_count`. Grades the attempt, persists best score and pass status in `training_completions` (never downgrading an already-passed module), recomputes `readiness_tier`, and returns per-question `results` (`selected_index`, `correct_index`, `is_correct`, `explanation`) plus updated `readiness_tier`, `readiness_tier_label`, and `training_progress`.

Errors: `401`, `403`, `404`, `422`, `429`.

### GET /api/admin/attendance

Who: active admins with `attendance_confirmation`, or `superadmin`. Volunteer contact details are not returned.

Query parameters (all optional):

| Param | Example | Meaning |
|---|---|---|
| `operation_id` | `7` | Filter by operation ID; the operation must exist. |
| `mine` | `1` | When `true`/`1`, filter to attendance records for the authenticated admin. |
| `status` | `pending` | `pending`, `confirmed`, `rejected`, or `absent`. |
| `page` | `1` | Page number (default `1`). |

The page size is fixed at 10. `counts` respects `operation_id` when supplied and ignores `status`, so status-filtered views can still show consistent tab counts.

Success (200):

```json
{
  "data": [
    {
      "id": 15,
      "signup_id": 22,
      "operation_id": 7,
      "operation_title": "Community Relief Distribution",
      "user_id": 12,
      "volunteer_name": "Juan Dela Cruz",
      "checkin_at": "2026-12-10T08:05:00+08:00",
      "checkout_at": "2026-12-10T12:35:00+08:00",
      "status": "pending",
      "source": "app",
      "hours": 0,
      "confirmed_by": null,
      "confirmed_at": null,
      "recorded_offline": false,
      "client_recorded_at": null,
      "client_checkout_at": null,
      "synced_at": null
    }
  ],
  "counts": { "confirmed": 4, "pending": 3, "total": 9 },
  "meta": { "page": 1, "per_page": 10, "total": 9, "last_page": 1 },
  "message": "OK"
}
```

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Caller is a volunteer, disabled, or lacks `attendance_confirmation`. |
| 422 | Invalid `operation_id`, `status`, or `page`. |
| 429 | Too many requests. |

### POST /api/attendance/{id}/confirm

Who: active admins with `attendance_confirmation`, or `superadmin`. Only a `pending` attendance record can be confirmed. Sets `status` to `confirmed`, `confirmed_by` to the admin ID, and `confirmed_at` to the current server time. Syncs the volunteer's `availability` back to `available` (from `on_operation`) if they have no other unconfirmed/ongoing scheduled operation. Logs `attendance_confirmed` in module `Attendance`.

Request: no body.

Success (200):

```json
{
  "data": {
    "id": 15,
    "signup_id": 22,
    "operation_id": 7,
    "operation_title": "Community Relief Distribution",
    "user_id": 12,
    "volunteer_name": "Juan Dela Cruz",
    "checkin_at": "2026-12-10T08:05:00+08:00",
    "checkout_at": "2026-12-10T12:35:00+08:00",
    "status": "confirmed",
    "source": "app",
    "hours": 4.5,
    "confirmed_by": 2,
    "confirmed_at": "2026-12-10T12:40:00+08:00"
  },
  "message": "Attendance confirmed."
}
```

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Caller is a volunteer, disabled, or lacks `attendance_confirmation`. |
| 404 | Attendance record not found. |
| 409 | Attendance record is not `pending`, or the volunteer has not checked out yet (`checkout_at` is null). |
| 429 | Too many requests. |

### POST /api/attendance/{id}/reject

Who: active admins with `attendance_confirmation`, or `superadmin`. Only a `pending` attendance record can be rejected. Sets `status` to `rejected` and logs `attendance_rejected` in module `Attendance`.

Request: no body.

Success (200):

```json
{
  "data": {
    "id": 15,
    "signup_id": 22,
    "operation_id": 7,
    "operation_title": "Community Relief Distribution",
    "user_id": 12,
    "volunteer_name": "Juan Dela Cruz",
    "checkin_at": "2026-12-10T08:05:00+08:00",
    "checkout_at": "2026-12-10T12:35:00+08:00",
    "status": "rejected",
    "source": "app",
    "hours": 0,
    "confirmed_by": null,
    "confirmed_at": null
  },
  "message": "Attendance rejected."
}
```

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Caller is a volunteer, disabled, or lacks `attendance_confirmation`. |
| 404 | Attendance record not found. |
| 409 | Attendance record is not `pending`, or the volunteer has not checked out yet (`checkout_at` is null). |
| 429 | Too many requests. |

### POST /api/operations/{id}/attendance/manual

Who: active admins with `attendance_confirmation`, or `superadmin`. The volunteer must have an active sign-up for the operation, and the operation must not be cancelled. Creates or updates that sign-up's attendance record with `source: "manual"`, `status: "confirmed"`, `confirmed_by` set to the admin ID, and `confirmed_at` set to the current server time. Syncs the volunteer's `availability` back to `available` (from `on_operation`) if they have no other unconfirmed/ongoing scheduled operation. Logs `attendance_manual` in module `Attendance`.

Request:

```json
{
  "user_id": 12,
  "checkin_at": "2026-12-10T08:00:00+08:00",
  "checkout_at": "2026-12-10T12:00:00+08:00"
}
```

`checkout_at` must be later than `checkin_at`.

Success (200 when updating, 201 when creating):

```json
{
  "data": {
    "id": 15,
    "signup_id": 22,
    "operation_id": 7,
    "operation_title": "Community Relief Distribution",
    "user_id": 12,
    "volunteer_name": "Juan Dela Cruz",
    "checkin_at": "2026-12-10T08:00:00+08:00",
    "checkout_at": "2026-12-10T12:00:00+08:00",
    "status": "confirmed",
    "source": "manual",
    "hours": 4,
    "confirmed_by": 2,
    "confirmed_at": "2026-12-10T12:05:00+08:00"
  },
  "message": "Manual attendance recorded."
}
```

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Caller is a volunteer, disabled, or lacks `attendance_confirmation`. |
| 404 | Operation not found. |
| 409 | Volunteer has no active sign-up for this operation, or manual attendance cannot be recorded for a cancelled operation. |
| 422 | Missing or invalid fields, or `checkout_at` is not after `checkin_at`. |
| 429 | Too many requests. |

### POST /api/operations/{id}/checkin-code/regenerate

Who: active admins with `operation_management`, or `superadmin`. Generates and saves a new random six-digit numeric string (`000000`–`999999`) and logs `checkin_code_regenerated` in module `Attendance`. Completed or cancelled operations cannot have their code regenerated.

Request: no body.

Success (200):

```json
{
  "data": {
    "operation_id": 7,
    "checkin_code": "739204"
  },
  "message": "Check-in code regenerated."
}
```

Errors:

| Code | Meaning |
|---|---|
| 401 | Missing, wrong, or expired token. |
| 403 | Caller is a volunteer, disabled, or lacks `operation_management`. |
| 404 | Operation not found. |
| 409 | Check-in code can only be regenerated for scheduled operations. |
| 429 | Too many requests. |

### GET /api/admin/me/attendance

Who: active `admin` or `superadmin`. Returns the authenticated admin's personal duty/shift attendance history, active shift (if currently clocked in), and summary hours.

Query parameters (all optional):

| Param | Example | Meaning |
|---|---|---|
| `page` | `1` | Page number (default `1`). |

Success (200):

```json
{
  "data": [
    {
      "id": 4,
      "user_id": 2,
      "admin_name": "Liza Ramos",
      "checked_in_at": "2026-12-17T08:00:00+08:00",
      "checked_out_at": "2026-12-17T12:30:00+08:00",
      "hours_rendered": 4.5,
      "status": "completed",
      "notes": "Morning desk duty"
    }
  ],
  "active_shift": null,
  "summary": {
    "total_shifts": 1,
    "total_hours_rendered": 4.5
  },
  "meta": { "page": 1, "per_page": 10, "total": 1, "last_page": 1 },
  "message": "OK"
}
```

### POST /api/admin/me/attendance/checkin

Who: active `admin` or `superadmin`. Starts a personal duty shift for the authenticated admin.

Request body (optional):

```json
{
  "notes": "Morning desk duty"
}
```

Success (201): `{ "data": { ... }, "message": "Checked in successfully." }`

Errors: `401`, `403` (volunteer or disabled), `422` (already checked in or invalid `notes`), `429`.

### POST /api/admin/me/attendance/checkout

Who: active `admin` or `superadmin`. Ends the authenticated admin's active duty shift and calculates `hours_rendered`.

Request body (optional):

```json
{
  "notes": "Handed over to afternoon shift"
}
```

Success (200): `{ "data": { ... }, "message": "Checked out successfully." }`

Errors: `401`, `403` (volunteer or disabled), `422` (no active shift or invalid `notes`), `429`.

### Phase 4 assumptions to confirm

1. Should checkout remain allowed after an admin completes an operation when the volunteer already checked in, or should completion also block checkout?
2. Should hours be rounded to two decimal places, and should pending records return `hours: 0` until confirmed? This contract currently uses both defaults.
3. Can an admin confirm a pending record before checkout, resulting in zero hours, or must `checkout_at` be present first? This contract currently allows confirmation of any pending record.
4. Should manual attendance overwrite an existing `absent` or `rejected` record for a signed-up volunteer? This contract currently allows updating the existing record.

## 5. Phase 5: Dashboard, Reports, Activity Logs & Community Information

### 5A. Dashboard, reports & activity logs

#### GET /api/admin/dashboard

Who: any active `admin` or `superadmin`. No additional permission is required.

Success (200):

```json
{
  "data": {
    "active_volunteers": 28,
    "active_operations": 3,
    "pending_approvals": 5,
    "confirmed_attendance": 42,
    "operation_readiness": [
      { "id": 7, "title": "Community Relief Distribution", "signed_up_count": 8, "volunteer_slots": 10 }
    ],
    "approval_queue": [
      {
        "id": 19,
        "name": "Maria Santos",
        "created_at": "2026-11-28T09:00:00+08:00",
        "skills": [{ "id": 1, "name": "First Aid", "category": "Medical" }]
      }
    ],
    "operations_status": [
      {
        "id": 7,
        "title": "Community Relief Distribution",
        "starts_at": "2026-12-10T08:00:00+08:00",
        "status": "scheduled",
        "display_status": "scheduled"
      }
    ],
    "latest_alert": {
      "id": 1,
      "title": "Orange Rainfall Warning",
      "body": "Heavy rainfall expected across Pasig City.",
      "published_at": "2026-11-30T08:00:00+08:00"
    }
  },
  "message": "OK"
}
```

`latest_alert` is `null` when no published `emergency_alert` exists.
`operation_readiness` contains up to five upcoming scheduled operations;
`approval_queue` contains up to five oldest pending volunteers; and
`operations_status` contains the next five operations. `active_volunteers` counts
approved, active volunteers; `active_operations` counts scheduled and ongoing
operations; `confirmed_attendance` counts confirmed attendance records.

Errors: `401`, `403` (volunteer or disabled account), `429`.

#### GET /api/admin/reports/operations

Who: active admin with `reports_exports`, or `superadmin`.

Success (200):

```json
{
  "data": [
    {
      "id": 7,
      "title": "Community Relief Distribution",
      "status": "scheduled",
      "display_status": "scheduled",
      "signed_up": 8,
      "capacity": 10,
      "fill_rate": 80
    }
  ],
  "message": "OK"
}
```

`fill_rate` is a numeric percentage from 0 to 100, rounded to one decimal
place. The report includes all operations.

Errors: `401`, `403`, `429`.

#### GET /api/admin/reports/roster.csv

Who: active admin with `reports_exports`, or `superadmin`. Logs
`report_exported` in module `Reports` with the request IP.

Success (200): CSV download named `volunteer-roster.csv`, with the CSV headers
and UTF-8 BOM described in [CSV exports](#csv-exports). Columns:
`name,email,contact_number,address_area,availability,skills,training`.
`skills` contains skill names joined with `;`. The roster includes approved,
active volunteers (provisional default; see the Phase 5 open questions).

Errors: `401`, `403`, `429`.

#### GET /api/admin/reports/operations.csv

Who: active admin with `reports_exports`, or `superadmin`. Logs
`report_exported` in module `Reports` with the request IP.

Success (200): CSV download named `operations-report.csv`, with the CSV headers
and UTF-8 BOM described in [CSV exports](#csv-exports). Columns:
`title,location,starts_at,status,slots,signed_up,confirmed_attendance,fill_rate`.
`fill_rate` is a percentage formatted as a string such as `80%` in CSV.

Errors: `401`, `403`, `429`.

#### GET /api/admin/analytics/readiness

Who: active admin with `reports_exports`, or `superadmin`. Returns seasonal operation & attendance trends, volunteer readiness counts, skill-gap index, Barangay Santolan zone activity, and cached Open-Meteo weather outlook (for volunteer readiness planning only).

Query parameters (all optional):
- `months`: integer `3`–`24` (default `12`)
- `hazard_type`: `flood` or `fire`

Success (200):

```json
{
  "data": {
    "volunteer_readiness": {
      "available": 24,
      "on_operation": 4,
      "unavailable": 2,
      "total_approved": 30,
      "readiness_rate_percent": 80.0
    },
    "monthly_trends": [
      {
        "month": "2026-12",
        "operations_count": 3,
        "flood_count": 2,
        "fire_count": 1,
        "confirmed_attendances": 18,
        "total_confirmed_hours": 72.5
      }
    ],
    "skill_gaps": [
      {
        "skill_id": 1,
        "skill_name": "Relief Goods Packing",
        "category": "Logistics & Relief Operations",
        "available_volunteers": 8,
        "upcoming_required_slots": 15,
        "gap": 7,
        "status": "shortage"
      }
    ],
    "zone_activity": [
      {
        "zone_code": "tawiran",
        "zone_name": "Sitio Tawiran",
        "operations_count": 2,
        "upcoming_operations_count": 1,
        "confirmed_attendances": 12
      }
    ],
    "seasonal_weather": {
      "source": "Open-Meteo",
      "location": "Barangay Santolan, Pasig City",
      "latitude": 14.6143,
      "longitude": 121.0897,
      "readiness_level": "moderate",
      "current": {
        "temperature_c": 29.4,
        "precipitation_mm": 1.2,
        "weather_code": 61,
        "condition": "Rain showers"
      },
      "daily": [],
      "fetched_at": "2026-12-11T00:25:00+08:00"
    },
    "planning_note": "Weather data is provided strictly for Barangay Santolan volunteer readiness planning, not official PAGASA storm forecasting."
  },
  "message": "OK"
}
```

Errors: `401`, `403`, `422`, `429`.

#### GET /api/volunteer/readiness-summary

Who: approved active volunteers only. Returns personal readiness stats and cached Open-Meteo weather outlook for Barangay Santolan.

Success (200):

```json
{
  "data": {
    "availability": "available",
    "skills_count": 3,
    "completed_operations_count": 2,
    "confirmed_hours": 8.5,
    "upcoming_signups_count": 1,
    "seasonal_weather": {
      "source": "Open-Meteo",
      "location": "Barangay Santolan, Pasig City",
      "latitude": 14.6143,
      "longitude": 121.0897,
      "readiness_level": "normal",
      "current": {
        "temperature_c": 30.1,
        "precipitation_mm": 0.0,
        "weather_code": 1,
        "condition": "Partly cloudy"
      },
      "daily": [],
      "fetched_at": "2026-12-11T00:25:00+08:00"
    },
    "planning_note": "Weather data is provided strictly for Barangay Santolan volunteer readiness planning, not official PAGASA storm forecasting."
  },
  "message": "OK"
}
```

Errors: `401`, `403`, `429`.

#### GET /api/admin/activity-logs

Who: active admin with `activity_logs`, or `superadmin`. This endpoint is
read-only.

Query parameters (all optional): `module`; `search` (matches `action` and
`details`); `date_from` and `date_to` (`YYYY-MM-DD`, with `date_to` on or after
`date_from`); `year` (four-digit integer); and `page` (default `1`). Date filters
use Asia/Manila calendar days. The page size is fixed at 20.

Success (200):

```json
{
  "data": [
    {
      "id": 31,
      "user_id": 2,
      "user_name": "Maria Santos",
      "action": "operation_created",
      "module": "operations",
      "details": "Created operation 7.",
      "ip_address": "192.0.2.10",
      "created_at": "2026-11-30T08:00:00+08:00"
    }
  ],
  "meta": { "page": 1, "per_page": 20, "total": 42, "last_page": 3 },
  "message": "OK"
}
```

Errors: `401`, `403`, `422` (invalid dates, `date_to` before `date_from`,
invalid `year` or `page`), `429`.

#### GET /api/admin/activity-logs.csv

Who: active admin with `activity_logs`, or `superadmin`. Accepts the same
filters as `GET /api/admin/activity-logs` except `page`. Logs
`report_exported` in module `Reports` with the request IP.

Success (200): CSV download named `activity-logs.csv`, with the CSV headers and
UTF-8 BOM described in [CSV exports](#csv-exports). Columns:
`created_at,user_name,action,module,details,ip_address`.

Errors: `401`, `403`, `422`, `429`.

### 5B. Community information

Admin Community endpoints require an active admin with
`community_publishing`, or a `superadmin`. Volunteer-facing Community endpoints
require an approved, active volunteer. Admin mutations write an activity log in
module `Community` with the request IP. CSV behavior does not apply to these
endpoints.

#### Community items

`GET /api/admin/community-items` lists items and accepts optional `type`
(`announcement`, `advisory`, `emergency_alert`), `status` (`draft`, `published`,
`archived`), and `page` (default `1`) filters. Results are paginated with 10
items per page.

`POST /api/admin/community-items` creates a draft item. Request:

```json
{
  "type": "announcement",
  "title": "Community clean-up",
  "body": "Join the community clean-up this Saturday."
}
```

`type` is required and must be `announcement`, `advisory`, or
`emergency_alert`; `title` is required and at most 150 characters; `body` is
required. Logs `community_created`.

`PUT /api/admin/community-items/{id}` updates the supplied `type`, `title`, or
`body` fields and logs `content_updated`. Draft and published items are
editable; archived items cannot be edited and return `409` (provisional default;
see the Phase 5 open questions).

`POST /api/admin/community-items/{id}/publish` sets `status` to `published`,
`published_by` to the acting admin, and `published_at` to the current server
time. Logs `community_published`.

`POST /api/admin/community-items/{id}/archive` sets `status` to `archived` and
logs `community_archived`.

Community item object:

```json
{
  "id": 4,
  "type": "announcement",
  "title": "Community clean-up",
  "body": "Join the community clean-up this Saturday.",
  "status": "published",
  "published_by": 2,
  "published_at": "2026-11-30T08:00:00+08:00",
  "created_at": "2026-11-29T10:00:00+08:00",
  "updated_at": "2026-11-30T08:00:00+08:00"
}
```

Admin list success uses the standard paginated list shape. Create returns `201`;
update, publish, and archive return `200`, each with the item in `data` and a
human-readable `message`. Errors: `401`, `403`, `404`, `409` (archived item
update), `422`, `429`.

`GET /api/community` returns published items only, newest `published_at` first,
and accepts an optional `type` filter. Its response is `{ "data": [], "message":
"OK" }`; each item uses the Community item object shape above.

#### Evacuation centers, emergency contacts, preparedness tips, and app-help entries

Admin CRUD endpoints are available at
`/api/admin/evacuation-centers`,
`/api/admin/emergency-contacts`,
`/api/admin/preparedness-tips`, and
`/api/admin/app-help-entries`. Each supports `GET` collection, `POST`
collection, `PUT /{id}`, and `DELETE /{id}`. Collection GET returns
`{ "data": [], "message": "OK" }`; create returns `201`, and update/delete
return `200`. Create and update return the saved record in `data`; delete
returns `{ "data": { "id": 1 }, "message": "Deleted." }`.

The request fields are:

| Resource | Fields |
|---|---|
| Evacuation center | `name`, `address`, optional `status` (`open`, `standby`, `full`, `closed`, default `open`), optional `capacity_summary`, optional `phone_number`, optional `notes` |
| Emergency contact | `name`, `phone_number`, optional `category`, optional `hours`, optional `is_primary` (boolean, default `false`) |
| Preparedness tip | `title`, `body`, optional `keywords` (comma-separated, max 500 chars), optional `badge`, optional `phase` (`before`, `during`, `after`), optional `hazard`, optional `checklist` (array of strings), optional `source` |
| App help entry | `title`, `body`, optional `keywords` (comma-separated, max 500 chars) |

Create requires the non-optional fields listed above; update accepts supplied
fields only. Creates log `community_created`, updates log `content_updated`, and
deletes log `content_deleted`.
Errors: `401`, `403`, `404`, `422`, `429`.

Approved active volunteers can read these collections without the `/admin`
prefix: `GET /api/evacuation-centers`, `GET /api/emergency-contacts`, and
`GET /api/preparedness-tips`. Each returns `{ "data": [], "message": "OK" }`.
Errors: `401`, `403`, `429`.

---

## 6. Phase 7: E-Sagip Guide (AI Assistant)

Questions are limited to 200 characters and are answered strictly from barangay-approved content (`preparedness_tips`, `app_help_entries`, `evacuation_centers`, `emergency_contacts`, and the newest published `advisory` / `emergency_alert` `community_items`). Neither the question nor the answer is stored in the database or written to logs; only daily/minute usage counters are tracked.

> **Consent & screen privacy note:** Questions to the Guide are processed by Google's Gemini service, and Google may use them to improve its products. Do not type personal details.

### POST /api/guide/ask

Who: signed-in, approved active volunteers only (`approved_volunteer`).

Request:

```json
{
  "question": "What do I do in a flood?"
}
```

`question` is required and must be at most 200 characters after trimming.

Success (200 — Gemini or keyword answer with sources):

```json
{
  "data": {
    "answer": "Move to higher ground right away and avoid walking or wading through floodwater. Keep emergency supplies ready and follow Barangay Santolan advisories.",
    "urgent": false,
    "source": "gemini",
    "sources": [
      { "type": "tip", "id": 2, "title": "Flood Safety" },
      { "type": "advisory", "id": 1, "title": "Orange Rainfall Warning" }
    ],
    "contacts": []
  },
  "message": "OK"
}
```

Success (200 — Urgent or Fallback with emergency contacts):

```json
{
  "data": {
    "answer": "I do not have that information. In an emergency call 911 or the BDRRMC.",
    "urgent": false,
    "source": "fallback",
    "sources": [],
    "contacts": [
      { "name": "National Emergency Hotline", "phone_number": "911" },
      { "name": "Santolan BDRRMC", "phone_number": "02-8643-0000" }
    ]
  },
  "message": "OK"
}
```

Field notes:
- `urgent`: `true` when the question contains an English or Filipino urgent keyword (`fire`, `flood`, `trapped`, `drowning`, `bleeding`, `unconscious`, `not breathing`, `earthquake`, `help`, `emergency`, `sunog`, `baha`, `lunod`, `dumudugo`, `walang malay`, `hindi humihinga`, `lindol`, `tulong`, `saklolo`), otherwise `false`.
- `source`: `"gemini"` (Gemini answered from matched approved content), `"keyword"` (Gemini failed, timed out, was unconfigured, or hit the global daily cap, so the top matched tip/help entry is returned), or `"fallback"` (no approved content matched; returns the fixed message above).
- `sources`: array of `{ "type": "tip" | "help" | "center" | "advisory", "id": <int>, "title": "<string>" }`.
- `contacts`: array of `{ "name": "<string>", "phone_number": "<string>" }` — populated whenever `urgent` is `true` **or** `source` is `"fallback"`; otherwise `[]`.

Errors:

| Code | Meaning |
|---|---|
| 401 | `{ "message": "Unauthenticated." }` |
| 403 | `{ "message": "You do not have access to this action." }` (admin, superadmin, pending/rejected volunteer, or disabled account) |
| 422 | `{ "message": "The given data was invalid.", "errors": { "question": ["The question field is required."] } }` (missing, empty, or exceeds 200 characters) |
| 429 | `{ "message": "Too many questions right now. Please wait a minute before asking again." }` (over `GUIDE_USER_PER_MINUTE`) or `{ "message": "You have reached today's question limit. Try again tomorrow." }` (over `GUIDE_USER_PER_DAY`) |

---

## 7. Open questions to confirm with the team

### Phase 2

1. Should rejected volunteers be allowed to re-register with the same email, or stay blocked unless an admin intervenes?
2. Should `GET /api/volunteers` also be readable by an admin with `reports_exports` (read-only), or strictly `volunteer_approvals` + `superadmin`?
3. Should admins be forced to change a temporary password on first login, or is the standard password rule (min 8 chars, letters + numbers) enough for Phase 2?
4. Should Sanctum tokens expire after a set time (e.g. 7 days), or stay non-expiring until logout for Phase 2?

### Phase 5

1. Should `GET /api/admin/reports/roster.csv` include only approved, active volunteers, or all volunteers (including pending/rejected)? Recommended default: approved, active volunteers.
2. Should `fill_rate` in `GET /api/admin/reports/operations` be a numeric percentage (`0`–`100`, rounded to one decimal, e.g. `80.0`) or a string (`"80%"`)? Recommended default: numeric in JSON and percentage string in CSV.
3. Should `GET /api/admin/activity-logs` treat `date_from` and `date_to` as Asia/Manila calendar days? Recommended default: yes.
4. Can a published or archived community item still be edited via `PUT /api/admin/community-items/{id}`, or only draft items? Recommended default: draft and published items are editable; archived items return `409`.

### Phase 7

1. Should the daily per-user (`30/day`) and global (`300/day`) limits reset at midnight `Asia/Manila`? Recommended default: yes.
2. Should `contacts` be populated for both `urgent: true` and `source: "fallback"`, and `[]` otherwise? Recommended default: yes (so normal answers stay clean and urgent/fallback replies surface 911 and BDRRMC numbers).
3. When the global daily cap is hit or the Gemini key is blank and content matches, return the top matched tip/help entry with `source: "keyword"` (and the fixed fallback message with `source: "fallback"` when nothing matches).

---

## 8. Internal Admin Coordinator Chat

### `GET /api/admin/chats/peers`

Returns active `admin` and `superadmin` accounts (excluding the caller) available for direct messages (PMs). Requires `admin` or `superadmin`.

### `GET /api/admin/chats`

Returns the latest 50 internal admin coordinator chat messages ordered chronologically. Supports optional query params:
- `channel`: `general` (default), `dm`, or `announcement`
- `recipient_id`: required when `channel=dm` (returns only the private 1-on-1 thread between the caller and `recipient_id`)

### `POST /api/admin/chats`

Posts a new message to `general` (default), `dm` (requires `recipient_id`), or `announcement` (restricted to `superadmin` or admins with `community_publishing` / `operation_management`).

Request:

```json
{
  "channel": "dm",
  "recipient_id": 2,
  "message": "Please verify the pending Zone 3 volunteers."
}
```

Success (`201 Created`):

```json
{
  "data": {
    "id": 2,
    "sender_name": "Elena Santos",
    "sender_role": "Admin",
    "message": "Evacuation center updates are now published.",
    "created_at": "2026-12-16T09:15:00+08:00"
  },
  "message": "Message sent to admin chat."
}
```

Errors (`GET` and `POST`):

| Code | Meaning |
|---|---|
| 401 | `{ "message": "Unauthenticated." }` |
| 403 | `{ "message": "You do not have access to this action." }` (volunteer or inactive admin) |
| 422 | `{ "message": "The given data was invalid.", "errors": { "message": ["The message field is required."] } }` (`POST` when missing, blank, or > 1000 chars) |

---

## 9. Superadmin CMS Settings

### `GET /api/app-config`

Public endpoint returning non-sensitive CMS configuration grouped by `branding`, `letters`, `legal`, and `rules` for mobile and web startup.

Success (`200 OK`):

```json
{
  "data": {
    "branding": {
      "org_name": "Barangay Santolan BDRRMC",
      "app_tagline": "Where Help Meets Hope",
      "org_address": "Barangay Santolan Hall, Pasig City",
      "org_hotline": "(02) 8551 5409",
      "primary_color": "#246BFD"
    },
    "letters": {
      "certificate_title": "Service-Hour E-Certificate"
    },
    "legal": {
      "privacy_notice_en": "..."
    },
    "rules": {
      "min_volunteer_age": 18,
      "id_retention_days": 30
    }
  },
  "message": "OK"
}
```

### `GET /api/admin/cms`

Lists all CMS setting rows (`key`, `group`, `label`, `value`, `value_type`, `updated_at`) for the Superadmin CMS editor. Strictly `role:superadmin`.

### `PUT /api/admin/cms`

Updates one or more CMS settings in a transaction and writes an `activity_logs` entry (`action: cms_updated`, `module: system`). Strictly `role:superadmin`.

Request:

```json
{
  "settings": [
    { "key": "org_name", "value": "Philippine Red Cross - Marikina Chapter" },
    { "key": "primary_color", "value": "#DC2626" }
  ]
}
```

Errors (`GET` / `PUT /api/admin/cms`):

| Code | Meaning |
|---|---|
| 401 | `{ "message": "Unauthenticated." }` |
| 403 | `{ "message": "You do not have access to this action." }` (volunteer or regular admin) |
| 422 | `{ "message": "The given data was invalid.", "errors": { ... } }` (unknown key, invalid hex color, or out-of-range integer) |
