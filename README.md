# SMTPing Email Verifier for Mautic

Verify Mautic contacts with [SMTPing](https://smtping.com), block harmful addresses on Mautic forms and route campaigns by verification result.

- **Forms**: every email field is checked on submit. Invalid, spamtrap, disposable and other harmful addresses get an error message. Fails open if the API is unreachable.
- **Contacts**: a console command verifies contacts in bulk (up to 100,000 per run) and stores `smtping_status`, `smtping_band` and `smtping_verified_at` on each contact. Use them in segment filters.
- **Campaigns**: a "Verify email with SMTPing" action and an "SMTPing band" condition.

Requires Mautic 5 or 6 and PHP 8.0 or later.

Report any install or runtime issue to support@smtping.com or in GitHub issues.

## Install

With Composer, from the Mautic root:

```bash
composer require smtping/mautic-email-verifier
php bin/console mautic:plugins:reload
php bin/console cache:clear
```

Or manually: download the latest release zip, extract it to `plugins/SmtpingBundle`, then run the two commands above.

## Configure

1. In Mautic, open **Settings > Plugins**, then **SMTPing Email Verifier**.
2. Paste your API key from the [SMTPing dashboard](https://app.smtping.com) and set **Published** to Yes.
3. Under **Features**, choose whether to block harmful addresses on forms and which bands to block.
4. Save.

## Verify existing contacts

```bash
# contacts never verified, up to 5,000 per run
php bin/console mautic:smtping:verify

# one segment, up to 20,000 contacts
php bin/console mautic:smtping:verify --segment=12 --limit=20000

# re-verify contacts last checked more than 90 days ago
php bin/console mautic:smtping:verify --older-than=90
```

The first run creates the three contact fields. If your Mautic creates custom fields in the background, run `php bin/console mautic:custom-field:create-column` once, then run the command again.

Add it to cron to verify new contacts every night:

```
15 2 * * * php /path/to/mautic/bin/console mautic:smtping:verify --limit=20000
```

## Check one address or one domain

Two opt-in checks print their answer in the console. They write nothing to contacts, and a normal run of the command does not use them.

```bash
# offline check: lists and earlier verdicts only, no SMTP probe
php bin/console mautic:smtping:verify --offline=jane@example.com

# catch-all check of a domain (an address works too: only its domain is checked)
php bin/console mautic:smtping:verify --catchall=example.com
```

- `--offline`: returns `reject` with its reasons, the verdict of an earlier full verification, or `unknown`. 1 credit for a reject or an earlier verdict, free when unknown.
- `--catchall`: returns `catchall`, `not_catchall` or `unknown`. 1 credit, free when cached or unknown.

Add `-v` to print the full API answer.

## Bands

| band | statuses | suggested action |
| --- | --- | --- |
| `safe` | valid, alias | send |
| `avoid` | invalid, spamtrap, disposable, blacklisted, complainer, spambot, inbox_full, no_reply | remove or mark Do Not Contact |
| `judgement` | catch_all, risky, risky_legacy, unknown, role and others | send to engaged contacts only |

- `catchall`: The domain accepts every address and this one could not be confirmed. Send carefully, in small batches.
- `risky`: We tried to check this mailbox, but its mail server could not be reached, refused our check, or accepted the address without any proof. It may exist or not. Send only to people who opened or clicked recently, in small batches. Charged like every verdict. Only unknown is free.
- `unknown`: We could not check this address this time, for example because its DNS did not answer. Unknown is free: check it again later.

Segment example: filter **SMTPing band** equals `safe` to build a send-ready segment.

## Catch-all resolved

A catch-all domain accepts every address, so most checkers stop there. SMTPing still gives many of these addresses a clear answer, valid or invalid: we call them catch-all resolved. The ones that stay Catch-all could not be confirmed. After a bulk run (more than 10 contacts), the command prints how many: they are already included in the other counts.

## Credits

1 credit per verified address, including form checks; unknown results are never charged. Offline check: 1 credit for a reject or an earlier verdict, free when unknown. Catch-all check: 1 credit, free when cached or unknown. Every SMTPing account gets 25 free credits per day. See [pricing](https://smtping.com/pricing).

## Links

- [SMTPing API documentation](https://smtping.com/docs)
- Support: support@smtping.com
- Blog: [SMTPedia](https://smtpedia.com)

License: GPL-3.0-or-later
