<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="docs/images/readererer-logo-dark.svg">
    <img src="docs/images/readererer-logo.svg" alt="Readererer" width="440">
  </picture>
</p>

<p align="center">
  <strong>Attendance, rosters and a digital music library for community ensembles and orchestras.</strong>
</p>

<p align="center">
  <a href="https://laravel.com"><img alt="Laravel 13" src="https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel&logoColor=white"></a>
  <a href="https://www.php.net"><img alt="PHP 8.5+" src="https://img.shields.io/badge/PHP-8.5%2B-777BB4?logo=php&logoColor=white"></a>
  <a href="https://tabler.io"><img alt="Tabler UI" src="https://img.shields.io/badge/UI-Tabler-0054A6"></a>
  <a href="https://www.sqlite.org"><img alt="SQLite" src="https://img.shields.io/badge/DB-SQLite-003B57?logo=sqlite&logoColor=white"></a>
  <a href="https://pestphp.com"><img alt="Tests: Pest" src="https://img.shields.io/badge/Tests-Pest-6C5CE7"></a>
</p>

<p align="center">
  <a href="https://github.com/adam-blakey/readererer/actions/workflows/main.yml"><img alt="Build, Test &amp; Deploy" src="https://github.com/adam-blakey/readererer/actions/workflows/main.yml/badge.svg?branch=main"></a>
  <a href="https://github.com/adam-blakey/readererer/actions/workflows/codeql.yml"><img alt="CodeQL" src="https://github.com/adam-blakey/readererer/actions/workflows/codeql.yml/badge.svg?branch=main"></a>
  <a href="https://github.com/adam-blakey/readererer/actions/workflows/php-security.yml"><img alt="PHP Security" src="https://github.com/adam-blakey/readererer/actions/workflows/php-security.yml/badge.svg?branch=main"></a>
  <a href="https://github.com/adam-blakey/readererer/actions/workflows/dast.yml"><img alt="DAST" src="https://github.com/adam-blakey/readererer/actions/workflows/dast.yml/badge.svg?branch=main"></a>
  <a href="https://github.com/adam-blakey/readererer/releases/latest"><img alt="Latest release" src="https://img.shields.io/github/v/release/adam-blakey/readererer"></a>
  <a href="https://www.conventionalcommits.org"><img alt="Conventional Commits" src="https://img.shields.io/badge/Conventional%20Commits-1.0.0-FE5196?logo=conventionalcommits&logoColor=white"></a>
  <a href="https://readererer.blakey.family"><img alt="Docs" src="https://img.shields.io/badge/docs-readererer.blakey.family-0054A6"></a>
</p>

---

Readererer is a web application for administering a music ensemble. It records
members, ensembles, rehearsal and concert dates, and attendance. Members reply to a
term's attendance poll, and conductors and committee members view the replies for each
date as attending, not attending or not yet replied. The application also manages
seating plans, setup-group and van-driver rosters, reminder emails, and a library of
setlists, pieces and parts.

## Guides

Illustrated guides for the people who use a Readererer site, as PDFs:

- [User guide](docs/user-guide/user-guide.pdf): claiming an account, logging in and replying to polls.
- [Moderator guide](docs/moderator-guide/moderator-guide.pdf): members, polls, registers, terms and dates.
- [Admin guide](docs/admin-guide/admin-guide.pdf): settings, ensembles, seating plans, emails, imports and monitoring.

## The attendance poll

Each term lists every member against every rehearsal and concert date. Each date has a
control: **attending** (green), **not attending** (red) or **not yet replied**
(grey `?`), and, on sites that allow deps, **sending a dep** (lime). Members can change
their own answers until the date starts. Replies are stored as a history, and totals use
the latest reply for each member.

![Attendance poll for an ensemble across a term](docs/images/attendance-poll.png)

## Features

**Running the calendar (attendance diary)**

- **Members and users** have an instrument family and seat position for each ensemble
  they belong to.
- **Ensembles** can share members. Each ensemble has its own roster and seating.
- **Terms and term dates**: a rehearsal is for every ensemble unless some are left out,
  and a concert is for the ensembles playing in it. A date can have a name, location,
  arrival time, on-the-day rehearsal, dress code, concert order and description.
- **Attendance polls and register**: polls record each member's reply and give
  attending, not-attending and unknown totals per date. The register records actual
  attendance on the day (present, absent or late) for each member, date and ensemble.
  Poll behaviour is set by the config keys `readererer_assume_attending`,
  `readererer_allow_change_to_unknown`, `readererer_repeating_headings` and
  `readererer_depping`, which adds a fourth reply for a member sending a dep, with
  the dep's name.
- **Reminders and emails**: the attendance list, setup reminder and van-driver reminder
  are emailed at a set time before each date, or sent by hand. The site also emails
  people when a setup group or van driver changes.
- **Calendar feeds**: members can subscribe to their dates, marked with their replies, in
  Google Calendar, Apple Calendar or Outlook. Each ensemble has a feed too.
- **Settings**: admins can change the site name, logo, colour, poll options, reminders,
  login options, backups and the words used for rehearsals, concerts, ensembles, terms,
  members, setup groups and van drivers. Saved settings override the `.env` values, which stay as the
  defaults (`READERERER_LOGO` takes an image URL, or a path under `public/`).
- **Seating plans** set seat rows and columns for each ensemble and can be downloaded
  as a PDF.
- **Setup groups and van drivers** are rosters of who sets up and who drives on each
  date.

**The music library (digital sheet music)**

- **Composers, pieces and parts**: each part belongs to an instrument family.
- **Setlists** group pieces.
- The library can be browsed, but its records cannot yet be added or edited on the site.

**Throughout**

- **Role-based access** uses five roles: `Guest`, `Ensemble`, `Member`, `Moderator`
  and `Admin`. The `Ensemble` role is a shared login that can only fill in polls.
- **Logging in** with a password, an emailed link or Google, with optional two-factor
  authentication. Members' contact details are encrypted in the database.
- **Search** covers members, ensembles, terms, dates, pages and settings, limited to what
  the user may see.
- **Imports** bring in an export from Pollererer, the app Readererer
  replaces, or members from Membermojo, once or daily.
- **Feature flags** let admins turn new features off, or limit them by role, ensemble, date or release.
- **Backups and monitoring**: encrypted daily backups, and a page showing uptime, errors,
  slow requests and the application log.
- **Generic CRUD**: most entities use shared index, show and form views that are built
  from the model. A new field needs a migration column, a `$fillable` entry and a rule in
  the entity's form requests.
- **Soft deletes** allow deleted records to be restored. Index tables are sortable, and
  the interface uses Tabler icons.

## Tech stack

| Layer      | Choice                                                            |
| ---------- | ----------------------------------------------------------------- |
| Framework  | Laravel 13 (PHP 8.5+)                                             |
| Frontend   | Blade + [Tabler](https://tabler.io) UI, bundled by Vite           |
| Database   | SQLite (`database/database.sqlite`)                               |
| PDFs       | `barryvdh/laravel-dompdf`                                         |
| Sorting    | `s-damian/larasort`                                               |
| Settings   | `spatie/laravel-settings`, and Laravel Pennant for feature flags  |
| Backups    | `spatie/laravel-backup`                                           |
| Monitoring | Laravel Pulse, and optionally Laravel Nightwatch                  |
| Tests      | [Pest](https://pestphp.com)                                       |
| Formatting | [Laravel Pint](https://laravel.com/docs/pint)                     |

## Getting started

**Requirements:** PHP 8.5+, Composer, and Node.js.

```bash
# Install dependencies
composer install
npm install

# Create your environment file and app key
cp .env.example .env
php artisan key:generate
```

`.env.example` is set up for MySQL. For SQLite, set `DB_CONNECTION=sqlite` in `.env` and
delete the other `DB_` lines. Set `APP_URL` to `http://localhost:8000` as well, so that
links in emails open the local site. Then:

```bash
# Create the SQLite database, run migrations and seed sample data
touch database/database.sqlite
php artisan migrate:fresh --seed

# Serve uploaded images
php artisan storage:link
```

Start the PHP development server and Vite in two terminals:

```bash
php artisan serve   # http://localhost:8000
npm run dev         # Vite dev server / HMR
```

The seeder creates one user for each role: `guest`, `ensemble`, `member`, `moderator`
and `admin`. All use the password `password`. The `admin` user has full access.

To add a user from the command line (for example the first admin on a fresh site), run
`user:create`. It prints the new username and a generated temporary password, which they must change when they first log in:

```bash
php artisan user:create Ada Lovelace ada@example.com --role=admin
```

To build assets for production instead of running the development server:

```bash
npm run build
```

### Updating the guides

Each guide in `docs/` is a `guide.html` page, printed to PDF by `docs/build-guides.mjs`,
with a `screenshots.mjs` script that takes its screenshots from a site filled with
made-up data. `CLAUDE.md` lists the commands.

### Tests & formatting

```bash
php artisan test                 # or ./vendor/bin/pest
php artisan test --filter 'name of test'
php artisan test --testsuite=Unit,Feature,Browser

./vendor/bin/pint                # format
./vendor/bin/pint --test         # check formatting only
```

Browser tests in `tests/Browser` run in a real browser through
[Pest's browser plugin](https://pestphp.com/docs/browser-testing). They require
Playwright's browsers and the built assets:

```bash
npx playwright install
npm run build
```

`npm run build` must be run before the test suite. `tests/Unit/IconComponentTest.php`
reads the icons that the build copies into `public/build/icons` and fails if they are
missing.

Tests and the Pint check run on every pull request, in the `Pest test suite` job of
`.github/workflows/deploy.yml`, which `pull-request.yml` and `main.yml` both call.

## Docker

The `Dockerfile` builds an image containing Apache, PHP 8.5, the built assets and the
Composer dependencies. Build it with `docker build -t readererer .`. The image contains no `.env` file, so configuration is passed as
environment variables:

```bash
docker run -d --name readererer-dev -p 8080:80 \
  -e APP_KEY="base64:..." \
  -e APP_URL="http://localhost:8080" \
  -v readererer-db:/var/www/html/database \
  readererer
```

`APP_KEY` is required. Generate one with `php artisan key:generate --show` and pass the
printed `base64:` value literally. A `$(...)` substitution is not expanded in a compose
file or env-file and is passed to the application as a string.

On start, the container creates the SQLite database and runs migrations. Mounting a
volume at `/var/www/html/database` keeps the database when the container is replaced.
MySQL can be used instead by setting `DB_CONNECTION`, `DB_HOST` and `DB_DATABASE`.
Setting `APP_SEED_DATABASE=1` also seeds the database after migrating. Setting `SKIP_MIGRATIONS=true` skips migrations at start. Application logs are written
to the container's stderr and can be read with `docker logs readererer-dev`.

## Deployment

Deployment runs through GitHub Actions (`.github/workflows/pull-request.yml` and
`main.yml`, both built on `deploy.yml`) to sites hosted on Krystal. The repository
owner's pull requests deploy to dev. Merges to `main` deploy to dev, then QA, then, after
a wait timer, tag a release whose version is derived from the Conventional Commit
messages and deploy it to prod, followed by each ensemble's beta site and then its live
site. See [`.github/DEPLOYMENTS.md`](.github/DEPLOYMENTS.md).

## Copyright

© 2024–present Adam Blakey. Released under the [MIT License](LICENSE).
