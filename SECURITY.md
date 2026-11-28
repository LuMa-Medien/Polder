# Security policy

Polder is early software (v0.1). Security reports are welcome and taken seriously.

## Reporting a vulnerability

Please do **not** open a public issue. Use a **private security advisory on GitHub** for this repository
(Security tab, "Report a vulnerability"). Describe what you found, how to reproduce it and which version or commit you
tested. We will answer as soon as we can, work on a fix and agree on a time for disclosure with you.

## Scope

The server (`server/`), web UI (`web/`), agent and desktop app (`client/`), Android app (`android/`) and the installer
and configuration files (`deploy/`). Secrets, keys and instance-specific data must never be part of the repository;
`scripts/check-public.sh` checks for them.

## Supported versions

Only the latest release and the default development branch receive security fixes.
