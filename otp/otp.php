<?php
/**
 * OTP Email Authenticator — WHMCS Security Module  v3.0
 *
 * Improvements over v2 (based on peer review):
 *  1. Email now sent via WHMCS localAPI('SendEmail') — uses configured SMTP,
 *     logs to WHMCS, supports email templates editable by admins
 *  2. Email template auto-created on otp_install() if it doesn't exist
 *  3. session_regenerate_id(true) called on successful OTP verify
 *  4. Key settings (expiry, max attempts, lockout, cooldown) are configurable
 *     in the WHMCS admin Two-Factor Authentication settings panel
 *  5. logActivity() used for audit trail (in addition to logModuleCall)
 *  6. DB stores last_sent_at, last_ip, last_user_agent per user
 *  7. WHMCS Config class used instead of raw SQL for system settings
 */

use WHMCS\Database\Capsule;

// ─── Fallback constants (used only if config options not populated) ───────────
define('OTP_TABLE',           'tblotpsecuritymodule');
define('OTP_EMAIL_TEMPLATE',  'OTP Verification Code');
define('OTP_LENGTH',          6);

// ─── Config helpers ───────────────────────────────────────────────────────────

function _otp_cfg(array $params, string $key, int $default): int
{
    $val = $params['configoptions'][$key] ?? null;
    return ($val !== null && $val !== '') ? (int)$val : $default;
}

// ─── Required module functions ────────────────────────────────────────────────

function otp_config()
{
    return [
        'FriendlyName' => ['Type' => 'System', 'Value' => 'OTP Email Authenticator'],
        'ShortDescription' => ['Type' => 'System', 'Value' => 'Two-step login via one-time email code.'],
        'Description' => ['Type' => 'System', 'Value' =>
            'After entering email and password, a one-time code is emailed to the user. '
          . 'Configure expiry, lockout, and attempt limits below.'],

        // Admin-configurable settings
        'otp_expiry_minutes' => [
            'FriendlyName' => 'Code Expiry (minutes)',
            'Type'         => 'text',
            'Size'         => '5',
            'Default'      => '10',
            'Description'  => 'How long a code remains valid after being sent.',
        ],
        'otp_resend_cooldown' => [
            'FriendlyName' => 'Resend Cooldown (seconds)',
            'Type'         => 'text',
            'Size'         => '5',
            'Default'      => '120',
            'Description'  => 'Minimum seconds between code resends.',
        ],
        'otp_max_attempts' => [
            'FriendlyName' => 'Max Failed Attempts',
            'Type'         => 'text',
            'Size'         => '5',
            'Default'      => '5',
            'Description'  => 'Failed attempts before account is temporarily locked.',
        ],
        'otp_lockout_minutes' => [
            'FriendlyName' => 'Lockout Duration (minutes)',
            'Type'         => 'text',
            'Size'         => '5',
            'Default'      => '15',
            'Description'  => 'How long a locked account must wait before retrying.',
        ],
    ];
}

function otp_install()
{
    _otp_ensureSchema();
}

/**
 * Idempotent setup: creates the DB table and email template if either is missing.
 * Called from both otp_install() and otp_activate() because WHMCS does not
 * reliably invoke otp_install() for security modules on activation.
 */
function _otp_ensureSchema(): void
{
    $pdo = Capsule::connection()->getPdo();

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `" . OTP_TABLE . "` (
            `id`              INT UNSIGNED     NOT NULL AUTO_INCREMENT,
            `user_id`         INT UNSIGNED     NOT NULL,
            `receive_type`    ENUM('email')    NOT NULL DEFAULT 'email',
            `otp_hash`        VARCHAR(255)     NULL DEFAULT NULL COMMENT 'bcrypt — never plaintext',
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
    ");

    $templateExists = Capsule::table('tblemailtemplates')
        ->where('name', OTP_EMAIL_TEMPLATE)
        ->exists();

    if (!$templateExists) {
        Capsule::table('tblemailtemplates')->insert([
            'type'      => 'general',
            'name'      => OTP_EMAIL_TEMPLATE,
            'subject'   => 'Your login verification code',
            'message'   => '
<p>Hello {$client_name},</p>
<p>Your one-time login code is:</p>
<h2 style="font-size:2em;letter-spacing:0.3em;font-family:monospace;">{$otp_code}</h2>
<p>This code expires in <strong>{$expiry_minutes} minutes</strong>.</p>
<p>If you did not attempt to log in, please <strong>change your password immediately</strong> and contact support.</p>
<p style="color:#888;font-size:0.85em;">Do not share this code with anyone, including support staff.</p>',
            'fromname'  => '',
            'fromemail' => '',
            'disabled'  => 0,
            'custom'    => 0,
            'plaintext' => 0,
        ]);
    }
}

function otp_uninstall()
{
    // Intentionally a no-op: dropping the table destroys all user 2FA enrolments.
    // To fully clean up, run manually:
    //   DROP TABLE IF EXISTS `tblotpsecuritymodule`;
    //   DELETE FROM tblemailtemplates WHERE name = 'OTP Verification Code';
}

function otp_activate($params)
{
    // Safety net: WHMCS does not reliably call otp_install() for security modules.
    // Always ensure the table and email template exist before showing the activation form.
    _otp_ensureSchema();

    $expiryMin  = _otp_cfg($params, 'otp_expiry_minutes',  10);
    $maxAttempt = _otp_cfg($params, 'otp_max_attempts',     5);
    $lockoutMin = _otp_cfg($params, 'otp_lockout_minutes', 15);

    return "
    <div class='alert alert-info'>
        <strong>Email OTP</strong><br>
        Each time you log in, a " . OTP_LENGTH . "-digit code will be sent to your registered email address.
        Codes expire after {$expiryMin} minutes. Accounts are locked for {$lockoutMin} minutes after {$maxAttempt} failed attempts.
    </div>
    <input type='hidden' name='receive_type' value='email'>
    <input type='submit' value='Enable OTP Authentication' class='btn btn-primary'>
    ";
}

function otp_activateverify($params)
{
    $userId = _otp_resolveAuthUserId((int)$_SESSION['uid']);

    if (!$userId) {
        return ['status' => 'error', 'rawresult' => 'Could not resolve user account. Please contact support.'];
    }

    _otp_upsertUser($userId, 'email');

    return ['status' => 'success', 'settings' => ['receive_type' => 'email']];
}

function otp_deactivate($params)
{
    $userId = isset($params['user_info']['id']) ? (int)$params['user_info']['id'] : null;
    if (!$userId) return;

    $pdo  = Capsule::connection()->getPdo();
    $stmt = $pdo->prepare("DELETE FROM `" . OTP_TABLE . "` WHERE user_id = :uid");
    $stmt->execute([':uid' => $userId]);

    logActivity("OTP 2FA deactivated for user ID {$userId}.");
}

function otp_challenge($params)
{
    $userId    = (int)$params['user_info']['id'];
    $firstName = $params['user_info']['firstname'] ?? '';
    $lastName  = $params['user_info']['lastname']  ?? '';

    // Read configurable values
    $expirySeconds = _otp_cfg($params, 'otp_expiry_minutes',  10) * 60;
    $cooldown      = _otp_cfg($params, 'otp_resend_cooldown', 120);
    $lockoutMin    = _otp_cfg($params, 'otp_lockout_minutes',  15);

    $user = _otp_findUser($userId);

    if (!$user) {
        return '<div class="alert alert-danger">OTP record not found. Please contact support to re-enrol.</div>';
    }

    // ── Lockout check ────────────────────────────────────────────────────────
    if (!empty($user['locked_until']) && strtotime($user['locked_until']) > time()) {
        $minutesLeft = (int)ceil((strtotime($user['locked_until']) - time()) / 60);
        return "<div class='alert alert-danger'>Account temporarily locked after too many failed attempts. "
             . "Please try again in {$minutesLeft} minute(s).</div>";
    }

    // ── Server-side resend cooldown ──────────────────────────────────────────
    $shouldSend = true;
    if (!empty($user['last_sent_at']) && !empty($user['otp_hash'])) {
        $elapsed = time() - strtotime($user['last_sent_at']);
        if ($elapsed < $cooldown) {
            $shouldSend = false;
        }
    }

    if ($shouldSend) {
        $code    = (string)random_int(10 ** (OTP_LENGTH - 1), (10 ** OTP_LENGTH) - 1);
        $hash    = password_hash($code, PASSWORD_BCRYPT);
        $expires = date('Y-m-d H:i:s', time() + $expirySeconds);
        $ip      = $_SERVER['REMOTE_ADDR']     ?? null;
        $ua      = $_SERVER['HTTP_USER_AGENT'] ?? null;

        $pdo  = Capsule::connection()->getPdo();
        $stmt = $pdo->prepare("
            UPDATE `" . OTP_TABLE . "`
               SET otp_hash        = :hash,
                   otp_expires_at  = :exp,
                   attempt_count   = 0,
                   locked_until    = NULL,
                   last_sent_at    = NOW(),
                   last_ip         = :ip,
                   last_user_agent = :ua
             WHERE user_id = :uid
        ");
        $stmt->execute([
            ':hash' => $hash,
            ':exp'  => $expires,
            ':ip'   => $ip   ? substr($ip, 0, 45)  : null,
            ':ua'   => $ua   ? substr($ua, 0, 512) : null,
            ':uid'  => $userId,
        ]);

        // Send via WHMCS mail system (honours SMTP config, logs, uses template)
        _otp_sendViaWhmcs($userId, trim("{$firstName} {$lastName}"), $code, $expirySeconds / 60);
        logModuleCall('otp', 'challenge', ['user_id' => $userId], 'Code issued and sent');
        logActivity("OTP code sent for user ID {$userId} from IP {$ip}.");
    }

    $expiryMin    = $expirySeconds / 60;
    $digitPattern = str_repeat('•', OTP_LENGTH);

    return "
    <form action='dologin.php' method='post'>
        <div class='text-center'>
            <p>A <strong>" . OTP_LENGTH . "-digit code</strong> has been sent to your registered email address.</p>
            <p><small class='text-muted'>Code expires in {$expiryMin} minutes. Do not share it with anyone.</small></p>
            <div class='form-group'>
                <input
                    type='text'
                    name='otp'
                    maxlength='" . OTP_LENGTH . "'
                    required
                    class='form-control text-center'
                    style='letter-spacing:0.4em;font-size:1.5em;max-width:220px;margin:0 auto;'
                    placeholder='{$digitPattern}'
                    autofocus
                    autocomplete='one-time-code'
                    inputmode='numeric'
                    pattern='[0-9]{" . OTP_LENGTH . "}'
                >
            </div>
        </div>
        <br>
        <div class='text-center'>
            <button class='btn btn-primary btn-lg'>Verify Code &rarr;</button>
        </div>
    </form>
    <hr>
    <div class='text-center'>
        <button id='btn-resend' type='button' onclick='location.reload()' disabled class='btn btn-link btn-sm'>
            Resend code in <span id='otp-timer'></span>
        </button>
    </div>
    <script>
    (function () {
        var remaining = {$cooldown};
        var btn  = document.getElementById('btn-resend');
        var span = document.getElementById('otp-timer');
        function tick() {
            if (remaining <= 0) {
                btn.disabled = false;
                btn.innerHTML = 'Resend code';
                return;
            }
            var m = Math.floor(remaining / 60);
            var s = remaining % 60;
            span.textContent = (m < 10 ? '0' + m : m) + ':' + (s < 10 ? '0' + s : s);
            remaining--;
            setTimeout(tick, 1000);
        }
        tick();
    })();
    </script>
    ";
}

function otp_verify($params)
{
    $submitted  = trim($params['post_vars']['otp'] ?? '');
    $userId     = (int)$params['user_info']['id'];
    $maxAttempts    = _otp_cfg($params, 'otp_max_attempts',    5);
    $lockoutSeconds = _otp_cfg($params, 'otp_lockout_minutes', 15) * 60;

    // Basic format check
    if ($submitted === '' || !ctype_digit($submitted) || strlen($submitted) !== OTP_LENGTH) {
        logModuleCall('otp', 'verify', ['user_id' => $userId], 'Rejected — invalid format');
        return false;
    }

    $pdo  = Capsule::connection()->getPdo();
    $user = _otp_findUser($userId);

    if (!$user) {
        logModuleCall('otp', 'verify', ['user_id' => $userId], 'No OTP record found');
        return false;
    }

    // ── Lockout check ────────────────────────────────────────────────────────
    if (!empty($user['locked_until']) && strtotime($user['locked_until']) > time()) {
        logModuleCall('otp', 'verify', ['user_id' => $userId], 'Blocked — account locked');
        logActivity("OTP verify blocked (account locked) for user ID {$userId}.");
        return false;
    }

    // ── Expiry check ─────────────────────────────────────────────────────────
    if (empty($user['otp_expires_at']) || strtotime($user['otp_expires_at']) < time()) {
        logModuleCall('otp', 'verify', ['user_id' => $userId], 'OTP expired');
        return false;
    }

    // ── Hash verification ────────────────────────────────────────────────────
    if (!password_verify($submitted, (string)($user['otp_hash'] ?? ''))) {
        $attempts = (int)$user['attempt_count'] + 1;

        if ($attempts >= $maxAttempts) {
            $lockedUntil = date('Y-m-d H:i:s', time() + $lockoutSeconds);
            $stmt = $pdo->prepare("
                UPDATE `" . OTP_TABLE . "`
                   SET attempt_count  = :attempts,
                       locked_until   = :lu,
                       otp_hash       = NULL,
                       otp_expires_at = NULL
                 WHERE user_id = :uid
            ");
            $stmt->execute([':attempts' => $attempts, ':lu' => $lockedUntil, ':uid' => $userId]);
            logActivity("OTP account locked for user ID {$userId} after {$attempts} failed attempts.");
        } else {
            $stmt = $pdo->prepare("
                UPDATE `" . OTP_TABLE . "` SET attempt_count = :attempts WHERE user_id = :uid
            ");
            $stmt->execute([':attempts' => $attempts, ':uid' => $userId]);
            logActivity("OTP failed attempt {$attempts}/{$maxAttempts} for user ID {$userId}.");
        }

        logModuleCall('otp', 'verify', ['user_id' => $userId], "Failed attempt {$attempts}/{$maxAttempts}");
        return false;
    }

    // ── Success ───────────────────────────────────────────────────────────────

    // Invalidate OTP immediately (single-use)
    $stmt = $pdo->prepare("
        UPDATE `" . OTP_TABLE . "`
           SET otp_hash       = NULL,
               otp_expires_at = NULL,
               attempt_count  = 0,
               locked_until   = NULL
         WHERE user_id = :uid
    ");
    $stmt->execute([':uid' => $userId]);

    // Regenerate session ID to prevent session fixation
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }

    logModuleCall('otp', 'verify', ['user_id' => $userId], 'Verified successfully');
    logActivity("OTP verified successfully for user ID {$userId}.");

    return true;
}

// ─── Private helpers ──────────────────────────────────────────────────────────

function _otp_findUser(int $userId): ?array
{
    $pdo  = Capsule::connection()->getPdo();
    $stmt = $pdo->prepare("SELECT * FROM `" . OTP_TABLE . "` WHERE user_id = :uid LIMIT 1");
    $stmt->execute([':uid' => $userId]);
    $row  = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function _otp_upsertUser(int $userId, string $type): void
{
    $pdo  = Capsule::connection()->getPdo();
    $stmt = $pdo->prepare("
        INSERT INTO `" . OTP_TABLE . "` (user_id, receive_type)
        VALUES (:uid, :rt)
        ON DUPLICATE KEY UPDATE receive_type = VALUES(receive_type)
    ");
    $stmt->execute([':uid' => $userId, ':rt' => $type]);
}

/**
 * Resolve the WHMCS auth_user_id from a client session uid.
 */
function _otp_resolveAuthUserId(int $clientId): ?int
{
    $pdo  = Capsule::connection()->getPdo();
    $stmt = $pdo->prepare("SELECT auth_user_id FROM tblusers_clients WHERE client_id = :cid LIMIT 1");
    $stmt->execute([':cid' => $clientId]);
    $row  = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? (int)$row['auth_user_id'] : null;
}

/**
 * Resolve the WHMCS client_id from an auth_user_id (needed for SendEmail API).
 */
function _otp_getClientId(int $authUserId): ?int
{
    $pdo  = Capsule::connection()->getPdo();
    $stmt = $pdo->prepare("SELECT client_id FROM tblusers_clients WHERE auth_user_id = :uid LIMIT 1");
    $stmt->execute([':uid' => $authUserId]);
    $row  = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? (int)$row['client_id'] : null;
}

/**
 * Send the OTP code via WHMCS's mail system (localAPI).
 *
 * This honours WHMCS SMTP configuration, logs to WHMCS email history,
 * and uses a WHMCS email template that admins can edit in the admin panel
 * under Setup > Email Templates > General Messages > "OTP Verification Code".
 *
 * Falls back to PHP mail() only if localAPI is unavailable (e.g. during
 * unit testing outside WHMCS context).
 */
function _otp_sendViaWhmcs(int $authUserId, string $displayName, string $code, int $expiryMinutes): void
{
    $clientId = _otp_getClientId($authUserId);

    if ($clientId && function_exists('localAPI')) {
        $mergeFields = base64_encode(serialize([
            'otp_code'        => $code,
            'expiry_minutes'  => (string)$expiryMinutes,
            'client_name'     => $displayName,
        ]));

        $result = localAPI('SendEmail', [
            'messagename' => OTP_EMAIL_TEMPLATE,
            'id'          => $clientId,
            'customvars'  => $mergeFields,
        ]);

        if ($result['result'] !== 'success') {
            logModuleCall('otp', 'sendEmail', [
                'client_id' => $clientId,
                'api_error' => $result['message'] ?? 'unknown',
            ], 'localAPI SendEmail failed');
        }

        return;
    }

    // Fallback (should not be reached in a live WHMCS install)
    logModuleCall('otp', 'sendEmail', ['user_id' => $authUserId], 'localAPI unavailable — falling back to mail()');

    try {
        $companyName = \WHMCS\Config\Setting::getValue('CompanyName') ?: gethostname();
        $systemEmail = \WHMCS\Config\Setting::getValue('Email')       ?: ('noreply@' . gethostname());
    } catch (\Exception $e) {
        $companyName = gethostname();
        $systemEmail = 'noreply@' . gethostname();
    }

    $pdo    = Capsule::connection()->getPdo();
    $stmt   = $pdo->prepare("SELECT email FROM tblusers WHERE id = :uid LIMIT 1");
    $stmt->execute([':uid' => $authUserId]);
    $toEmail = $stmt->fetchColumn();

    if (!$toEmail || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) return;

    $subject = "[{$companyName}] Your login verification code";
    $body    = "Hello {$displayName},\r\n\r\n"
             . "Your one-time login code is:\r\n\r\n"
             . "    {$code}\r\n\r\n"
             . "This code expires in {$expiryMinutes} minutes.\r\n"
             . "If you did not attempt to log in, change your password immediately.\r\n\r\n"
             . "— {$companyName}";

    $headers  = "From: {$companyName} <{$systemEmail}>\r\n";
    $headers .= "Reply-To: {$systemEmail}\r\n";
    $headers .= "Content-Type: text/plain; charset=UTF-8\r\n";
    $headers .= "X-Mailer: WHMCS-OTP-Module/3.0\r\n";

    @mail($toEmail, $subject, $body, $headers);
}
