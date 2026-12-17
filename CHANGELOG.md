# Changelog

## 1.2.0 (2026-12-17)

- New verdict `risky`, in the judgement band like `catchall`: We tried to check this mailbox, but its mail server could not be reached, refused our check, or accepted the address without any proof. It may exist or not. Charged like every verdict. Only unknown is free. Accepted on forms by default, blocked only if you choose "Avoid and judgement".
- `unknown` now only means that we could not check the address this time. It stays free.
- The verify command prints how many catch-all addresses were resolved, valid and invalid, after a bulk run.
- `valid_catchall` is retired: the API no longer returns it and answers `valid`. If a segment filters **SMTPing status** on `valid_catchall`, use **SMTPing band** equals `safe`. Older results that still carry it are read as before, in the safe band.
- The form setting says "harmful addresses" where it said "risky addresses", so it is not confused with the new verdict.
- No setting was removed and no contact field was added or changed.
