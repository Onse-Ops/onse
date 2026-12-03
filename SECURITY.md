# Security policy

Onse holds financial records, payroll and personal documents, so we take reports seriously.

## Reporting a vulnerability

**Please don't open a public issue.** Report it privately through GitHub instead: in this repository, go to **Security → Report a vulnerability**.

Please include:

- what an attacker can do, and which role or access they need;
- steps to reproduce, or a proof of concept;
- the version or commit you tested.

We aim to acknowledge reports within 3 working days and to give a first assessment within 10. We'll keep you updated while we fix it and credit you in the advisory unless you'd rather stay anonymous. Please give us a reasonable time to release a fix before you disclose the issue publicly.

## Scope

In scope: this repository's code and its default Docker setup. For example:

- access to another entity's data or to permissions a role doesn't grant;
- changing posted ledger entries or the activity log;
- reading encrypted personal data or documents;
- authentication, SSO or token bypasses;
- injection, XSS and CSRF.

Out of scope:

- vulnerabilities in third-party services or dependencies with no impact on Onse (report those upstream);
- problems that need an already compromised server or admin access to the host;
- missing hardening headers without a demonstrated impact;
- denial of service through traffic volume;
- issues found by testing against a deployment you don't own. Test only on your own installation.

## Supported versions

Security fixes go into the `main` branch. Self-hosted installations should keep up with `main`.

## For self-hosters

- Keep `APP_KEY` secret and backed up. It encrypts ID documents and sensitive personal fields.
- Never enable `SEED_DEMO_DATA` in production. Its accounts use known passwords.
- Run behind HTTPS and set `TRUSTED_PROXIES` to your proxy.
- Give API and MCP tokens only the access they need, and revoke unused ones in **Settings**.
