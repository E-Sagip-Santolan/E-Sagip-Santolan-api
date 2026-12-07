# Volunteer Data Request & Retention Procedure (RA 10173)

This guide defines how BDRRMC and system maintainers handle volunteer data access, recovery, anonymization, and automated retention in compliance with **Republic Act No. 10173 (Data Privacy Act of 2012)**.

---

## 1. Automated Retention Schedule (`esagip:purge-expired-data`)

The Laravel scheduler runs `php artisan esagip:purge-expired-data` daily at **02:00 (`Asia/Manila`)** (`routes/console.php`) to enforce five retention limits:

| Record / Data | Retention Window | Automated Action |
|---|---|---|
| **Volunteer valid ID image** (`volunteer_profiles.id_document_*`) | **30 days** after approval or rejection decision | Stored AES-256 encrypted at rest via `Crypt`; purge clears encrypted bytes and metadata after 30 days and never deletes IDs of `pending` volunteers. |
| **Soft-deleted volunteer account** (`users.deleted_at`) | **60 days** recovery grace period | Calls `User::anonymizePersonalData()` (deletes `volunteer_profiles`, detaches `skills`, scrubs name/email/password/Google link/`email_verified_at`, cascades `email_verification_codes` / `password_reset_codes` on delete, and preserves anonymized `signups` and `attendance` for BDRRMC reports). |
| **Sleeping volunteer account** (`last_login_at` or `created_at`) | **12 months** with no login | Auto-archives (`archive_reason = 'inactivity_12m'`, `is_active = false`) and revokes Sanctum tokens. Can be reactivated later via `POST /api/volunteers/{id}/reactivate`. |
| **Completed / cancelled operations** | **90 days** after `ends_at` (or `updated_at` for cancelled) | Auto-archives (`archived_at` set, `archived_by = null`). Operations are never hard-deleted so participation totals stay accurate. |
| **Audit logs** (`activity_logs`) | **2 years** from `created_at` | Deletes entries older than 2 years, then appends a numeric-only summary row (`action: data_retention_purge`, `module: System`, zero PII). |

### Running manually (safe preview first)

```powershell
# Preview how many records match without modifying the database
php artisan esagip:purge-expired-data --dry-run

# Apply the retention purge immediately
php artisan esagip:purge-expired-data

# Backfill AES-256 encryption on any legacy plaintext valid ID rows
php artisan esagip:encrypt-id-documents --dry-run
php artisan esagip:encrypt-id-documents
```

---

## 2. Account Deactivation & 60-Day Recovery (API Workflow)

1. **Volunteer self-deactivation:** A signed-in volunteer calls `POST /api/me/deactivate` with their current password. The API cancels future `scheduled` sign-ups, revokes Sanctum tokens, disables login, and sets `deleted_at` plus a 60-day `recovery_deadline`.
2. **Admin recovery within 60 days:** If the resident requests reactivation before the 60-day window expires (and before anonymization), an admin with `volunteer_approvals` or a `superadmin` views `?deleted=true` via `GET /api/volunteers?deleted=true` and calls `POST /api/volunteers/{id}/restore`.
3. **Emergency immediate deletion / pgAdmin inspection:** Only with formal BDRRMC authorization, maintainers can inspect or manage accounts directly:

```sql
-- View a volunteer's personal data (use dummy email placeholders in documentation)
SELECT u.name, u.email, p.contact_number, p.address_area, p.birthdate,
       u.archived_at, u.deleted_at, u.anonymized_at
FROM users u
LEFT JOIN volunteer_profiles p ON p.user_id = u.id
WHERE u.email = 'person@example.com';
```

Run direct database actions only with BDRRMC approval, and never hard-delete records that would falsify verified operation reports unless legally required — prefer soft-delete + anonymization (`User::anonymizePersonalData()`).
