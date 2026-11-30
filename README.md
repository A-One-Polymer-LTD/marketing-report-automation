# Marketing Email Automation

The weekly marketing report email, as its own service. A1 Polymer,
Anwar Cement, Anwar Ispat and Anwar Cement Sheet each publish figures
into the marketing system's database; this service turns them into the
Sunday-morning report the marketing teams and management read, and
sends it.

It is deliberately NOT part of the marketing web app. The app lives in
the "marketing" project on Dokploy; this project is only the email: a
PHP CLI image with cron, no web server, no sessions, no public port.

## What it does

- Reads the same MySQL database the marketing app writes (`DB_*` below).
- Builds five editions: one management report covering all four
  companies, and one per company covering only that company.
- Sends them Sunday 10:30 Asia/Dhaka (management first, the four
  company editions 45s apart, retries at 10:40 and 10:50).
- Refuses to send the same week twice, and writes every run to
  `storage/report-log.json` so a failed Sunday is visible.

## Run it by hand

```sh
php app/cron/weekly-report.php             # this week, once
php app/cron/weekly-report.php --force     # send again even if sent
php app/cron/weekly-report.php --to=a@b.c  # everything to one address
php app/cron/weekly-report.php --history   # what the last runs did
```

## Deploying on Dokploy

Project: **Marketing Email Automation** > Application from this repo
(Dockerfile). Environment variables per `.env.example` -- the entrypoint
writes `.env` from them. Mount a volume at `/app/storage` so the
sent-weeks log survives redeploys. No domain is needed; the container
only runs cron.

The schedule lives in `docker/crontab`: `30,40,50 4 * * 0` UTC, which is
Sunday 10:30 / 10:40 / 10:50 in Dhaka. The Dokploy host runs UTC and
Bangladesh has no DST, so the times never drift.
