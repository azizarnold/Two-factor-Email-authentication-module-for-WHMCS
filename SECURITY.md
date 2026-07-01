# Security Policy

## Supported versions

Only the latest release receives security fixes.

## Reporting a vulnerability

Please **do not** open a public GitHub issue for security vulnerabilities.

Instead, report them privately via GitHub's built-in security advisory feature:
**Security → Report a vulnerability** on this repository.

Include as much detail as possible:
- Description of the vulnerability
- Steps to reproduce
- WHMCS version and PHP version
- Potential impact

You can expect an acknowledgement within 48 hours and a fix or mitigation within 14 days.

## Scope

In scope: anything in `otp/otp.php` that could lead to authentication bypass,
account takeover, data exposure, or privilege escalation within WHMCS.

Out of scope: WHMCS core vulnerabilities, server misconfigurations, social engineering.
