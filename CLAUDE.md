# Repository Instructions

Read `BUILD_PLAN.md` before making architectural or product changes.

This is an existing Laravel 13 + Filament 5 + PostgreSQL project. Build incrementally from the current scaffold. Keep networking cryptography and packet forwarding outside PHP; use Laravel as the control plane and a small Go agent for device-side WireGuard management.

After changes, run the relevant tests, Pint, and asset build. Never commit `.env`, credentials, enrollment-token plaintext, or private keys.
