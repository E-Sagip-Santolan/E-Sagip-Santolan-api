# Volunteer Data Request Procedure (RA 10173)

Use these SQL snippets in pgAdmin when handling a volunteer's request to view or delete their personal data.

## 1. View a volunteer's data

```sql
SELECT u.name, u.email, p.contact_number, p.address_area, p.birthdate
FROM users u
JOIN volunteer_profiles p ON p.user_id = u.id
WHERE u.email = 'person@example.com';
```

## 2. Delete a volunteer's account and profile

```sql
DELETE FROM users
WHERE email = 'person@example.com' AND role = 'volunteer';
```

Run these only with the BDRRMC's approval.
