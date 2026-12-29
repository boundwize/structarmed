# Security Policy

## Trusted environments

Install StructArmed as a development dependency (`require-dev`) and run it
only in trusted development and CI environments.

Review configuration and dependency changes before running StructArmed
locally.

## Out of scope

We do not respond to reports based solely on any of the following:

- The expected execution of PHP configuration or Composer autoload files.
- Running an untrusted checkout in a privileged environment.
- An attacker needing the same privileges they would gain.
- A contrived race condition with no plausible security impact in a
  development or CI workflow.

## Reporting a vulnerability

Please report security vulnerabilities privately through
[GitHub Security Advisories](https://github.com/boundwize/structarmed/security/advisories/new).

Do not disclose vulnerability details in public issues.

Include the affected StructArmed and PHP versions, steps to reproduce
the issue, and the practical security impact.

