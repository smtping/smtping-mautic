# Changelog

## 1.2.1

- A list is never created twice: after a timeout, a cut connection or a 500, 502 or 504 error, the request used to be sent again although the API could already have received it.

## 1.2.0 (2026-12-17)

- New verdict `risky`, in the judgement band like `catchall`: We tried to check this mailbox, but its mail server could not be reached, refused our check, or accepted the address without any proof. It may exist or not. Charged like every verdict. Only unknown is free. Accepted on forms by default, blocked only if you choose "Avoid and judgement".
- `unknown` now only means that we could not check the address this time. It stays free.
- The verify command prints how many catch-all addresses were resolved, valid and invalid, after a bulk run.
- `valid_catchall` is retired: the API no longer returns it. Such an address is now `catchall` (judgement band) when it could not be confirmed, or `valid` or `invalid` with `catchAllResolved` true when it was. If a segment filters **SMTPing status** on `valid_catchall`, decide what to do with `catchall`, or use **SMTPing band**. Older results that still carry it are read as before, in the safe band.
- The form setting says "harmful addresses" where it said "risky addresses", so it is not confused with the new verdict.
- No setting was removed and no contact field was added or changed.
