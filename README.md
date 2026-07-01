# WHMCS OTP Email Authenticator

A two-factor authentication security module for WHMCS that sends a one-time code to the user's registered email address after password login.

![WHMCS](https://img.shields.io/badge/WHMCS-8.x-blue?style=flat-square)
![PHP](https://img.shields.io/badge/PHP-7.4%2B-777BB4?style=flat-square&logo=php&logoColor=white)
![License](https://img.shields.io/badge/license-MIT-green?style=flat-square)
![Security](https://img.shields.io/badge/OTP-bcrypt%20%2B%20CSPRNG-success?style=flat-square)

---

## How it works

1. User enters their email and password on the WHMCS login page.
2. A **6-digit one-time code** is generated using PHP's cryptographically secure `random_int()` and emailed via your configured WHMCS mail system (SMTP, SendGrid, Mailgun, etc.).
3. The user enters the code to complete sign-in.
4. The code is **immediately invalidated** after use — it cannot be reused.

---

## Security features

| Feature | Detail |
|---|---|
| OTP generation | `random_int()` — PHP CSPRNG, not `rand()` |
| OTP storage | `password_hash()` bcrypt — never stored as plaintext |
| OTP lifetime | Configurable (default: 10 minutes) |
| Single-use | Code nulled immediately on successful verify |
| Brute-force protection | Account locked after N failed attempts (configurable) |
| Session fixation | `session_regenerate_id(true)` called on success |
| Resend rate limiting | Server-side cooldown (not just JavaScript) |
| Email delivery | WHMCS `localAPI('SendEmail')` — honours SMTP config and logs |
| Audit trail | `logActivity()` on every meaningful event |

---

## Requirements

- WHMCS 8.x
- PHP 7.4 or higher
- Outbound email configured in WHMCS (Setup → General Settings → Mail)

---

## Installation

### 1. Download

Clone this repository or download the latest release ZIP.

```bash
git clone https://github.com/YOUR_USERNAME/whmcs-otp-email-authenticator.git
```

### 2. Copy files

Copy the `otp/` folder into your WHMCS `modules/security/` directory:

```
/path/to/whmcs/modules/security/otp/
    ├── otp.php
    ├── whmcs.json
    ├── index.php
    └── logo.png
```

### 3. Activate in WHMCS

1. Log into your WHMCS admin panel.
2. Go to **Setup → Two-Factor Authentication**.
3. Find **OTP Email Authenticator** and click **Activate**.

The module will automatically create:
- The required database table (`tblotpsecuritymodule`)
- The **"OTP Verification Code"** email template

### 4. (Optional) Customise the email template

Edit the email wording at:
**Setup → Email Templates → General Messages → OTP Verification Code**

Available merge fields:

| Field | Description |
|---|---|
| `{$otp_code}` | The 6-digit code |
| `{$expiry_minutes}` | Code validity period in minutes |
| `{$client_name}` | The user's display name |

---

## Configuration

All settings are configurable in the WHMCS admin panel under **Setup → Two-Factor Authentication → OTP Email Authenticator**:

| Setting | Default | Description |
|---|---|---|
| Code Expiry (minutes) | 10 | How long a code remains valid after sending |
| Resend Cooldown (seconds) | 120 | Minimum time between code resends |
| Max Failed Attempts | 5 | Failed attempts before account lockout |
| Lockout Duration (minutes) | 15 | How long a locked account must wait |

---

## Database

The module creates one table on activation:

```sql
CREATE TABLE `tblotpsecuritymodule` (
    `id`              INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    `user_id`         INT UNSIGNED     NOT NULL,
    `receive_type`    ENUM('email')    NOT NULL DEFAULT 'email',
    `otp_hash`        VARCHAR(255)     NULL DEFAULT NULL,
    `otp_expires_at`  DATETIME         NULL DEFAULT NULL,
    `attempt_count`   TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `locked_until`    DATETIME         NULL DEFAULT NULL,
    `last_sent_at`    DATETIME         NULL DEFAULT NULL,
    `last_ip`         VARCHAR(45)      NULL DEFAULT NULL,
    `last_user_agent` VARCHAR(512)     NULL DEFAULT NULL,
    `updated_at`      TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

### Manual removal

Uninstalling the module does **not** drop the table or email template (to prevent accidental data loss). To fully clean up:

```sql
DROP TABLE IF EXISTS `tblotpsecuritymodule`;
DELETE FROM tblemailtemplates WHERE name = 'OTP Verification Code';
```

---

## Troubleshooting

### "An error occurred while communicating with the server"

This usually means the database table was not created. Run this in phpMyAdmin and then reload the page:

```sql
SHOW TABLES LIKE 'tblotpsecuritymodule';
```

If the table is missing, deactivate and reactivate the module — the activation hook will recreate it automatically.

### Emails not arriving

- Confirm your WHMCS mail settings work: **Setup → General Settings → Mail → Test Message**.
- Check the WHMCS email log: **Utilities → Logs → Email Log**.
- Check your server's spam filter and the client's junk folder.

### User locked out

Find and clear the lockout directly in the database:

```sql
UPDATE tblotpsecuritymodule
SET locked_until = NULL, attempt_count = 0
WHERE user_id = (
    SELECT auth_user_id FROM tblusers_clients WHERE client_id = CLIENT_ID_HERE LIMIT 1
);
```

---

## Contributing

Pull requests are welcome. For major changes please open an issue first.

1. Fork the repo
2. Create a feature branch (`git checkout -b feature/my-improvement`)
3. Commit your changes (`git commit -m 'Add: my improvement'`)
4. Push to the branch (`git push origin feature/my-improvement`)
5. Open a Pull Request

---

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

---

## License

MIT — see [LICENSE](LICENSE).

---

## Disclaimer

This module is a community project and is not affiliated with or endorsed by WHMCS Ltd.
Always test on a staging environment before deploying to production.
