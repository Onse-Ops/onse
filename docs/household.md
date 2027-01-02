# Onse Home: Onse for a family

Onse Home is the same Onse, installed for a household: shared books in family words, accounts and cards, budgets, regular payments, what you own and owe. It runs on your own server and is free.

You need a computer that stays on (a home server, a NAS with Docker, a small VPS) with Docker and Docker Compose, and about 1 GB of free memory.

## 1. Backups first

A family has no administrator, so decide this before you enter anything:

- **Where copies go.** A backup is made every night into the `backups` folder next to the compose file, and kept for 30 days. That folder is on the same machine: copy it somewhere else too (another disk, a cloud drive, another computer).
- **Who keeps the key.** `APP_KEY` from your `.env` encrypts ID scans, documents and some personal details. A backup without it can't be read in full, and nobody can recover it for you. Put it in your password manager now, **not** next to the backups: a backup holds your finances in readable form, and with the key also your documents.

## 2. Install

```bash
mkdir onse && cd onse && mkdir backups
curl -fsSLO https://raw.githubusercontent.com/Onse-Ops/onse/main/docker-compose.household.yml
mv docker-compose.household.yml docker-compose.yml

cat > .env <<EOF
APP_URL=http://192.168.1.10:8180
APP_KEY=base64:$(openssl rand -base64 32)
DB_PASSWORD=$(openssl rand -hex 24)
APP_LOCALE=en
ADMIN_NAME=Ana
ADMIN_EMAIL=ana@example.com
ADMIN_PASSWORD=$(openssl rand -hex 12)
EOF
chmod 600 .env
```

Open `.env` and set the address you will use (`APP_URL`), your language (`en`, `uk`, `ru` or `pt`), your name and your email. Then:

```bash
docker compose up -d
```

Open the address and sign in with `ADMIN_EMAIL` and `ADMIN_PASSWORD`. Four short questions follow: the name and main currency, your accounts, crypto or not, and who else uses it. Change the password afterwards in your settings; the one in `.env` is only used while there is no owner yet.

It is installed as a household for good: a business needs its own, separate installation.

### Settings

| In `.env`                                                                                           | What for                                                                                                                                    |
| --------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------- |
| `ONSE_VERSION`                                                                                      | Version to run, such as `1.5`. Default: the latest                                                                                          |
| `ONSE_PORT`                                                                                         | Port, default `8180`. `127.0.0.1:8180` allows only a proxy on the same machine                                                              |
| `APP_LOCALE`                                                                                        | Language the owner starts in: `en`, `uk`, `ru` or `pt`. Set it before the first start; everyone can change their own later                  |
| `BACKUP_HOUR`, `BACKUP_TIMEZONE`, `BACKUP_KEEP_DAYS`, `BACKUP_DIR`                                  | The hour is a whole number from 0 to 23. Default: 3, UTC, 30 days, `./backups`. The newest seven are always kept                            |
| `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` | Email: invitations, forgotten passwords, payment reminders. Without it the owner gets password links to pass on, and there are no reminders |
| `TRUSTED_PROXIES`                                                                                   | Address of your reverse proxy, so that Onse knows the page is open over https                                                               |

### Away from home

Don't open the port to the internet as it is: over plain http your password travels unprotected. Either use a private network such as Tailscale or WireGuard, or put a reverse proxy with https (Caddy, Traefik, Nginx Proxy Manager) in front, set `APP_URL` to the https address and turn on two-factor sign-in. Passkeys work only over https.

### On your phone

Settings → Install the app shows how to put Onse on the home screen of an iPhone, an Android phone or a computer. It opens like an app and needs a connection to your server: no figures or documents are kept on the phone, apart from files you download yourself.

Android and computers install it only from an https address. The easiest way at home is Tailscale, which also works away from home. With Tailscale on the server and on the phones:

```bash
tailscale serve --bg 8180
```

It prints an address like `https://server.your-net.ts.net` (the first time it asks you to allow https certificates; the computer's name then appears in a public list of certificates, so don't name it after the family). Put this into `.env` and run `docker compose up -d`:

```bash
APP_URL=https://server.your-net.ts.net
ONSE_PORT=127.0.0.1:8180   # only Tailscale can reach Onse
TRUSTED_PROXIES=*          # safe only together with the line above
```

Over plain http an iPhone can still add Onse to its home screen. But the browser can't encrypt there, so after signing out the "back" button shows the last pages until the tab or the app is closed.

## 3. Is the backup working?

```bash
docker compose ps backup                             # "unhealthy" = none for 26 hours
docker compose logs backup
ls backups
docker compose run --rm --no-deps backup now         # one more, right now
```

Each backup is a folder with `database.dump` and `files.tar.gz`. Try a restore once, on another computer, before you rely on it.

## 4. Restore

On a new machine first do step 2, **with the old `APP_KEY`**, and put the backup folder into `backups`. Then:

```bash
docker compose stop app
docker compose run --rm --no-deps backup restore 2027-01-31_030000
docker compose up -d
```

The backup is read completely before anything is replaced, so a damaged one changes nothing. The clean-up of old backups leaves those from another machine alone. What was there before is kept until the next restore, as the database `onse_before_restore` and the folder `app_before_restore` in the storage volume. Use the version of Onse the backup was made with, or a newer one.

## 5. Update

```bash
docker compose run --rm --no-deps backup now
docker compose pull && docker compose up -d
```

Going back to an older version means restoring the backup made before the update.

## Who sees what

- **Owner**: everything, other people's private books included.
- **Adult**: sees and records money, budgets and papers in the books shared with them.
- **Viewer**: sees the same, changes nothing.

Whoever runs the server can read everything in it, whatever the roles say. Private books keep money apart from the other adults, not from the owner.

## Try it with sample data

From a copy of the repository, without touching another local installation:

```bash
ONSE_EDITION=household APP_NAME='Onse Home' docker compose -p onse-home-try up --build
```

It opens on http://localhost:8180 with a sample family. Sign in as `admin@example.com`, `adult@example.com` or `viewer@example.com`, password `password`. Never use sample data for real books.
