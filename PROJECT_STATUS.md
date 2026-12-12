# HUNARR Project Status (Problem Statement #72)
- **Root:** `c:\xampp\htdocs\hunarr` | **DB:** MySQL/MariaDB `127.0.0.1:3310` (`hunarr`)
- **URLs:** `http://localhost/hunarr/public/` | `http://localhost/hunarr/public/admin/ledger.php`
- **Admin Seed (`database/schema_and_seed.sql`):** 16 InnoDB tables; ONLY `admin@hunarr.demo` (`Admin@1234`, `0.00`) seeded; Clients/Freelancers register at `₹0.00`.
- **Session Isolation:** Demo switcher disabled (`403`); logged-in users redirected from login/register (`403` on POST).
- **Landing Page (`data-page="landing"`):** Stitch Tactile Ledger hero + live `HNR-2026-0842` telemetry ticket, 4-stage perforated lifecycle grid, Client/Freelancer split cards, double-entry preview, and Acid Lime closing banner.
- **Client Portal (`data-portal="client"`):** Warm Alabaster `#FBF9F5`, `3px 3px 0px` cards, integer-paise Conservation of Money bar, 4-step stepper, and `LIVE VERIFICATION TRACKER` top-up.
- **Freelancer Portal (`data-portal="freelancer"`):** Neo-Brutalist `HUNARR` stamp navbar, 3-col stat + perforated gig ticket row, tilted stamp seal, `PROJECT ESCROW CUSTODY` bar, Deliverable Dropzone, and `ZERO-FEE SETTLEMENT` withdrawal.
- **Admin Console (`data-portal="admin"`):** Swiss Forensic Grid (`#FBF9F5`, `1.5px solid #141414`, `3px` radius, zero shadows), `HUNARR // OPS` pill navbar, Global Ledger Invariant Strip, 2-col Dispute Adjudication + live split slider/bar, and Paired Double-Entry Ledger Table (`rowspan`).
- **Ledger & Tests:** Balanced `GATEWAY_DEPOSIT`/`GATEWAY_WITHDRAWAL` + `C:\xampp\php\php.exe tests/run_tests.php`.
