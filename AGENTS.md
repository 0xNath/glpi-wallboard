# glpi-wallboard: notes for coding agents

Real-time dark-mode TV wallboard plugin for Service Desk & DSI in GLPI 11 and 12
(`plugin/`, PHP >= 8.2), fed live by `glpi-realtime`, `glpi-hive`, `glpi-documentaliste`,
and `glpi-warroom`.

**`CLAUDE.md` is the project's rulebook.** Read it in full before changing anything.

## The essentials (details in CLAUDE.md)

- Answer the maintainer in **French**; code, comments, docs and commit messages in **English**.
- Never push directly to `master` once the repository is live: work on a branch, open a pull
  request, and let CI pass before merging.
- Never without the maintainer: tags and releases, secrets, repository settings, deleting
  unmerged branches, rewriting published history, force pushes, deploying to their server
  (`sudo`), spending money, speaking publicly for the project.
- Core security & reliability invariants:
  - **Zero PII/ticket body on TV screens**: Snapshots expose only aggregated KPIs and
    strictly sanitized metadata (IDs, counts, categories, truncated/scrubbed titles). Never
    ticket descriptions, followups, requester emails, phone numbers, or secrets.
  - **Scoped access**: Requires either GLPI profile right `plugin_wallboard_view` or a valid
    read-only scoped kiosk token (HMAC-signed, time-limited, entity-scoped, IP-allowlisted,
    and rotatable).
  - **Strict CSP & XSS prevention**: `front/wallboard.php` emits strict CSP (`script-src 'self'`,
    `style-src 'self'`). Zero inline scripts/styles; `public/wallboard.js` uses `textContent`
    exclusively (never `innerHTML`).
  - **Fail-open ecosystem feeds**: `glpi-realtime`, `glpi-hive`, `glpi-documentaliste`, and
    `glpi-warroom` integrations MUST fail open when absent or unreachable.
- Verify by running `php -l` on all PHP files and executing all `plugin/tests/*_test.php`,
  reporting actual output.
- Pin all GitHub Actions `uses:` references to full commit SHAs.
