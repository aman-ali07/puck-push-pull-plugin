## What this changes

<!-- One paragraph. What behaviour is different after this merges? -->

## Why

<!-- The problem. Link the issue if there is one. "While I was here" changes should be split out. -->

## How it was verified

<!-- Paste the command and its result. "Tests pass" alone is not a verification claim. -->

```
composer lint
composer test
composer cs
composer analyse
```

## Area of risk

<!-- Tick anything this touches; these are the parts where a wrong change is expensive. -->

- [ ] Deployment / upgrader (`class-puck-silent-upgrader.php`)
- [ ] Backup or rollback (`class-puck-backup-manager.php`)
- [ ] Secret vault or key derivation (`class-puck-secret-vault.php`)
- [ ] Webhook verification (`verify_webhook_signature()`, raw body handling)
- [ ] REST permissions (`current_user_can( 'manage_options' )`)
- [ ] Database schema or migrations (`class-puck-activator.php`, `PUCK_DB_VERSION`)
- [ ] Provider driver
- [ ] None of the above

## Checklist

- [ ] Focused diff — no unrelated reformatting or cleanup
- [ ] A test fails before this change and passes after it
- [ ] E2E evidence attached if deployment, backup, or webhook code changed
- [ ] Docs updated where the change is visible: `SECURITY.md` for security-relevant changes, `docs/DECISIONS.md` for a non-obvious architectural choice
- [ ] No new runtime dependency (no Composer package, no npm, no build step, no CDN)
- [ ] PHP 7.4 compatible, no hardcoded credentials, nothing secret logged or returned
