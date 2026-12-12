-- Email verification for member signups.
-- Optional: src/EmailVerify.php adds these columns itself on the next signup
-- or visit to /verify.php. Run this by hand only if ALTER is not permitted
-- for the application's database user.
ALTER TABLE users
    ADD COLUMN email_verified_at DATETIME DEFAULT NULL,
    ADD COLUMN verify_hash CHAR(64) DEFAULT NULL,
    ADD COLUMN verify_sent_at DATETIME DEFAULT NULL;

-- Accounts that already exist keep their access. Without this, switching
-- verification on locks out every member who signed up before it existed.
UPDATE users SET email_verified_at = COALESCE(created_at, NOW())
 WHERE email_verified_at IS NULL;
