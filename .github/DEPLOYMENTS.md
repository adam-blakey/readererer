# Deployments

The app environments and the static docs site are hosted on Krystal
and deployed by GitHub Actions. `.github/workflows/deploy.yml` is a reusable
workflow that builds, tests and deploys to `dev`. `pull-request.yml` (**Build, Test &
Deploy (PR)**) calls it for pull requests, and `main.yml` (**Build, Test & Deploy**) calls it for
pushes to `main` and then runs the `qa`, production and docs jobs, so pull
requests show no skipped release jobs.

| Environment      | Trigger                                           | Database                         |
| ---------------- | ------------------------------------------------- | -------------------------------- |
| `dev`            | Pull request opened / updated, and push to `main` | `migrate:fresh --seed` each time |
| `qa`             | Push to `main`, after `dev`                       | `migrate`                        |
| `prod`           | Push to `main`, after `qa`                        | `migrate`                        |
| `nsw-beta`       | Push to `main`, after the GitHub release          | `migrate`                        |
| `blackwood-beta` | Push to `main`, after the GitHub release          | `migrate`                        |
| `nsw`            | Push to `main`, after `nsw-beta`                  | `migrate`                        |
| `blackwood`      | Push to `main`, after `blackwood-beta`            | `migrate`                        |
| `docs`           | Push to `main`, after `prod`                      | None (static files from `site/`) |

`prod`, `nsw-beta`, `blackwood-beta`, `nsw` and `blackwood` are production sites
(`readererer-prod.blakey.family`, `attendance-beta.nsw.org.uk` and the domains in the other
environments' `APP_DOMAIN`); `nsw` and `blackwood` are the ensembles' live sites. The docs site is
`readererer.blakey.family`.

## How it works

1. **`build_and_test`** checks code style with Pint and runs the Pest suite
   (Unit and Feature in parallel, then the browser tests), then
   reinstalls Composer dependencies without dev packages and uploads `vendor`
   and `public/build` as the `build` artifact. On `main` it also smoke-tests
   `php artisan optimize --env=production`. The **`larastan`** job runs beside
   it, and both must pass before anything is deployed.
2. **`deploy`** runs once per environment, one at a time (on `main`: `dev`, then
   `qa`, then `prod`, so a failure skips the environments after it). Dev and qa
   are deployed over SSH by `.github/actions/deploy-ssh`, which first checks
   whether `~/domains/<domain>/shared/.env` exists on the server. If it does,
   the site has been moved to the release layout and is deployed with
   [Deployer](https://deployer.org); otherwise it is deployed in place as
   before (both are described below). A site switches to Deployer as soon as
   it is moved ("Moving dev or qa to Deployer"), with no change in GitHub.

   **With Deployer** (`deploy.php`), each site's folder holds releases rather
   than one checkout:

   ```
   ~/domains/<domain>/
     current -> releases/42   # the document root is current/public
     releases/40 41 42        # the last three releases
     shared/.env
     shared/storage/
     shared/database/database.sqlite
   ```

   For each domain the action writes `VERSION` (`git describe`, plus `+pr<n>`
   on dev), downloads the Deployer phar (checked against its SHA-256) and runs
   `dep deploy`, which:
   - rsyncs the checkout with the build artifact (`vendor`, `public/build`)
     into a new folder under `releases/`, and links `.env` and `storage`
     from `shared/` into it;
   - stops if its `APP_KEY` is not a valid key (empty, or not `base64:` plus
     32 bytes), which would make every page fail with "Unsupported cipher or
     incorrect key length";
   - puts the app in maintenance mode (`storage` is shared, so this takes
     down the live release), migrates (`migrate:fresh --seed` on dev), runs
     `optimize` and `event:cache` in the new release, points `current` at it,
     brings the app back up, runs `queue:restart` and deletes all but the
     last three releases (files unchanged since the previous release are
     hard links to it, so each release adds few inodes);
   - on failure, brings the app back up and leaves `current` on the previous
     release;
   - checks the site answers (below).

   The server needs only PHP and rsync, and does not fetch from GitHub.
   To go back to an earlier release, run `ln -nfs releases/<n> current` in
   the site's folder. This does not undo migrations.

   **In place** (a site not yet moved), the action:
   - rsyncs `vendor` and `public/build` to `~/domains/<domain>/`;
   - fetches the exact commit on the server (with the `DEPLOY_GIT_KEY` key)
     and `git reset --hard`s to it;
   - stops, before touching the site, if `.env` is missing or its `APP_KEY`
     is not a valid key, as above;
   - writes `VERSION` (`git describe`, plus `+pr<n>` on dev);
   - puts the app in maintenance mode, migrates (`migrate:fresh --seed` on
     dev), runs `optimize`, `event:cache` and `queue:restart`, and brings it
     back up;
   - checks the site answers (below).

   The production sites (`prod`, `nsw-beta`, `blackwood-beta`, `nsw`, `blackwood`) have no SSH, so they are
   deployed by cPanel's **Git™ Version Control**,
   driven from the runner through the cPanel API (`:2083/execute`) by
   `.github/actions/deploy-cpanel`:
   - `VersionControl/update` pulls the `release` branch into the cPanel clone, which is
     the site's folder (`~/domains/<domain>`, from the action's `domain`
     input), and `VersionControlDeployment/create`
     runs the tasks in `.cpanel.yml`. The job then polls
     `VersionControlDeployment/retrieve` until the deployment succeeds or
     fails (for up to 30 minutes).
   - `.cpanel.yml` works out the site from the clone it runs in, so the same
     file serves every site. It extracts the commit (`git archive`) into
     `~/readererer-build/<domain>` (emptied at the start of each deploy and
     deleted at the end, to save inodes), writes `VERSION`, runs
     `composer install --no-dev --no-scripts` (the host disables
     `proc_open`, which Composer scripts need), checks the site's `.env` has a
     valid `APP_KEY` (as above), then `npm ci --ignore-scripts` (so no package's install script runs on the
     server; with its cache inside the build folder) and `npm run build`,
     and deletes `node_modules` and that cache.
     What happens next depends on whether the site's folder has
     `shared/.env` (see "Moving a production site to releases"). Without
     it the site is deployed in place, as follows.
     Only then does it put the app in maintenance mode (skipped on a site's
     first deploy, whose folder has no `vendor` for `artisan` to load yet),
     after first rsyncing `vendor` and `bootstrap` into the site's folder:
     the pull has already put the new code there, and `artisan down` boots
     it, so it needs the new packages and no stale `bootstrap/cache`. It rsyncs the app's
     folders (`app`, `bootstrap`, `config`, `database`, `lang`, `resources`,
     `routes`, `vendor`, `public/build`, `public/js`) into the site's folder
     with deletion, which also clears
     `bootstrap/cache`, and copies the root files and `public/index.php` and
     friends. `.env`, `storage`, SQLite databases and anything else outside
     those folders are left alone. Finally it runs `package:discover`,
     `migrate`, `optimize`, `event:cache` and `queue:restart`, and brings the
     app back up.
   - With `shared/.env`, `.cpanel-release.sh` deploys the build as a new
     release, in the same layout Deployer uses for dev and qa (Deployer
     itself cannot run there, as it needs `proc_open`): it copies the build
     into `releases/<n>` (hard-linking files unchanged since the current
     release, as Deployer does), links `.env` and `storage` from `shared/`, runs
     `package:discover`, puts the app in maintenance mode, migrates, runs
     `optimize` and `event:cache`, points `current` (the document root is
     `current/public`) at the new release, runs `queue:restart`, brings the
     app back up and deletes all but the last three releases. If a step
     fails, the app is brought back up and `current` stays on the previous
     release. The clone's own files are not served.
   - Everything the deploy adds to the site's folder (`vendor`,
     `public/build`, `bootstrap/cache`, `VERSION`, and `releases`, `shared`,
     `current` and `.dep` for a site on releases) is git-ignored, so the
     clone stays free of local changes, which cPanel requires before it
     deploys.

   Deployed in place, the pull updates the site's tracked files straight away, so until `down`
   the live site runs the new code with the previous `vendor`, assets, caches
   and database schema. A failing task stops the rest; after `down`, the site
   stays in maintenance mode. The job prints the path of the
   deployment log (`~/.cpanel/logs/vc_<id>_git_deploy.log`), which you read in
   **File Manager**. Fix the cause and re-run the deploy.

   **Post-deploy check.** After the deploy, both deploy actions run
   `.github/actions/check-site`, which requests `https://<domain>/health` and
   `https://<domain>/login` and fails the job unless both answer HTTP 200.
   The dashboard needs a signed-in user (a guest gets 403), so these stand in
   for it: `/health` boots the app, queries the database and answers 503 while
   the site is in maintenance mode; `/login` renders the full layout, so it
   catches broken views and a missing Vite build. Redirects are not followed,
   so a redirect fails the check. A site behind Cloudflare Access redirects
   every request to its login page, so the check sends the
   `CF_ACCESS_CLIENT_ID` and `CF_ACCESS_CLIENT_SECRET` service token headers
   when those secrets are set. Each request times out after 30 seconds and
   is retried up to 5 times, 10 seconds apart, on a timeout, a refused
   connection or a 408, 429, 500, 502, 503 or 504. A failed check marks the
   deployment failed but does not roll it back: on `main` it stops the
   environments after it, and for `qa` or `prod` it holds back the GitHub
   release.
3. **Production releases** run as seven jobs on `main`:
   - **`release_tag`** runs once `qa` has deployed, in the `release`
     environment, whose wait timer batches merges. Runs queue for it, and
     each cancels itself unless its commit is still the latest on `main`
     (that commit's own run releases the newer changes). It then works out
     the next version from the Conventional Commits since the last tag,
     pushes that tag and moves the `release` branch to the tagged commit
     (fast-forward only). The production sites pull `release`, never `main`,
     so they only ever get a tagged commit and the servers' `git describe`
     names the release exactly.
   - **`deploy_prod`** deploys `prod` once the tag is pushed.
   - **`release`** publishes a GitHub release for the tag with generated
     notes once `prod` has deployed. If `qa` or `prod` fails, the tag exists
     without a release until its job is re-run.
   - **`deploy_nsw_beta`** then **`deploy_nsw`**, and **`deploy_blackwood_beta`**
     then **`deploy_blackwood`**, deploy each ensemble's beta site once the
     release is published and its live site once that beta site has. The two
     chains are independent: a failure in one does not hold back the other.
4. **`docs`** runs once `prod` has deployed, alongside `release`. It rsyncs `site/`
   (following the logo symlink into `resources/images/`) to
   `~/domains/<domain>/public/`, deleting anything else in that folder. It
   refuses to run if `~/domains/<domain>/artisan` exists, so it cannot
   overwrite a folder that still holds the app.

Dev and qa need PHP and rsync on the server, and git while they are deployed in place. Prod also builds there, with
Composer and CloudLinux's Node 24 (`/opt/alt/alt-nodejs24`, which
`.cpanel.yml` puts on `PATH`).

Dev and qa deployments queue: each waits for the one ahead of it to finish and
then deploys, so no run is cancelled for a newer one. The production release
(`release_tag`) queues too, but releases only the latest commit on `main`: an
older run cancels itself there. If the latest commit's run fails, nothing is
released until a fix is merged (or that run is re-run).

Fork pull requests and Dependabot pull requests build and test but do not
deploy (they have no access to the secrets). A pull request from this
repository deploys to dev only when the repository owner opened it and the
owner also triggered the run (`github.actor`), so a pull request opened by
another collaborator, or a push by one to the owner's pull request, builds
and tests without deploying.

`dev` is shared: whichever pull request or `main` push deployed last is what
is on dev.

## Repository configuration

These settings live in GitHub, not in the repo, so they have to be applied by
hand. They are what the pipeline relies on, matching the website repo's setup.

### Environments (Settings → Environments)

Create `dev`, `qa`, `release`, `prod`, `nsw-beta`, `blackwood-beta`, `nsw`, `blackwood` and
`docs` (names must match exactly), with:

- **`dev`** — no protection.
- **`qa`** — Deployment branches: `main` only.
- **`release`** — Deployment branches: `main` only, and a **Wait timer**
  (the batching window: a run whose commit is no longer the latest on `main`
  when the timer ends cancels itself). Optionally add Required reviewers. It gates every
  production site, so the wait timer formerly on `prod` moves here.
- **`prod`**, **`nsw-beta`**, **`blackwood-beta`**, **`nsw`**, **`blackwood`** — Deployment
  branches: `main` only, and no wait timer (`prod` deploys as soon as `release_tag` finishes,
  the beta sites once the release is published, each live site once its beta site has). Add Required reviewers
  to `nsw` and `blackwood` to approve each live release by hand.
- **`docs`** — Deployment branches: `main` only.

To add another production site, create its environment with the variables
below, set it up in cPanel as in "cPanel Git deployment, once per production
site", and add a job for it to `main.yml` like `deploy_nsw_beta` (a beta site, after `release`) or
`deploy_nsw` (a live site, after its beta site).

### Variables and secret

Each deploy job runs in its environment, so every value below can be set on
the environment (Settings → Environments → *name*) or once on the repository
(Settings → Secrets and variables → Actions). An environment value overrides a
repository one. If all the sites share one cPanel account, set `APP_DOMAIN`
per environment and the rest once on the repository.

| Name                                | Example                         | Description                                                                           |
| ----------------------------------- | ------------------------------- | ------------------------------------------------------------------------------------- |
| `APP_DOMAIN` (per env)              | `readererer-prod.blakey.family` | The site's domain; also its folder under `~/domains/` on the server.                  |
| `DEPLOY_SSH_HOST`                   | `ssh.example.krystal.uk`        | SSH host.                                                                             |
| `DEPLOY_SSH_PORT`                   | `722`                           | SSH port (Krystal uses 722).                                                          |
| `DEPLOY_SSH_USER`                   | `readererer`                    | cPanel username.                                                                      |
| `DEPLOY_GIT_KEY`                    | `github_readererer`             | File name, in the server's `~/.ssh/`, of the key the server fetches from GitHub with (in-place deploys only). |
| `SSH_PRIVATE_KEY` (secret)          |                                 | Private key GitHub logs in to the server with.                                        |
| `SSH_KNOWN_HOSTS`                   | `[ssh.example.krystal.uk]:722 ssh-ed25519 AAAA…` | The server's host key lines, so SSH checks it is talking to the real server. |
| `CPANEL_HOST` (production)          | `server.example.krystal.uk`     | cPanel host; the API is on port 2083.                                                 |
| `CPANEL_USER` (production)          | `readererer`                    | The site's cPanel username.                                                           |
| `CPANEL_TOKEN` (secret, production) |                                 | A cPanel API token for that account.                                                  |
| `CF_ACCESS_CLIENT_ID` (secret)      |                                 | Client ID of a Cloudflare Access service token, for sites behind Access.              |
| `CF_ACCESS_CLIENT_SECRET` (secret)  |                                 | That service token's client secret.                                                   |

The SSH values are not used by the production sites; `docs` still needs them.

`SSH_KNOWN_HOSTS` turns on host key checking (`StrictHostKeyChecking=yes`) for
dev, qa and docs. Get it by running `ssh-keyscan -p 722 ssh.example.krystal.uk`
(your host and port) and keep only the lines whose fingerprints
(`ssh-keygen -lf <file>`) match the ones the host publishes or that you
see when logging in from a trusted machine; a key scanned over the
network is only as trustworthy as that check. Paste the lines, one per
line, as a repository variable. While it is unset the jobs warn and skip
the check, as before. If the server's host key changes, update the
variable or the deploys stop.
`DEPLOY_GIT_KEY` is only read for sites deployed in place; once dev and qa are both on Deployer it
and the server's GitHub deploy key can be deleted. The old `DEPLOY_FTP_HOST`, `DEPLOY_FTP_USER`, `DEPLOY_FTP_PASSWORD` and `DEPLOY_TOKEN`
settings are no longer read and can be deleted, along with `DEPLOY_TOKEN` in
prod's `.env`.

The live environment is now called `prod`. Recreate the old `production`
environment's `APP_DOMAIN`, any secrets and its protection rules on `prod`,
then delete `production`. Its `UNIX_USERNAME`, `SERVER_DOMAIN` and
`SERVER_PORT` variables are no longer read.

### Trusted proxies, once per site behind Cloudflare

The app trusts no proxy unless the site's `.env` sets `TRUSTED_PROXIES`: a comma-separated list of IP
addresses or CIDR ranges, or the keyword `cloudflare` for Cloudflare's published ranges, which
`php artisan optimize` (run by every deploy) and the scheduler (daily) fetch from
`api.cloudflare.com` into `bootstrap/cache/cloudflare-ips.php`. If that fetch fails, the deploy carries on with the last list
fetched, or the one bundled in `config/trustedproxy.php`. `*` is ignored. Only `X-Forwarded-For`, `-Proto` and `-Port` are believed, from those addresses. Without it,
a site behind Cloudflare sees Cloudflare's address as every visitor's, so the per-IP login lockout and
`throttle:` limits are shared by everyone on that edge and logs and `attendances.edit_ip` record the
wrong address. Set `TRUSTED_PROXIES=cloudflare` in each such site's `shared/.env` (or `.env`), then
re-run `php artisan optimize`. It is unnecessary where Apache's `mod_remoteip` already rewrites the
address. Check with a request's logged `ip`.

### cPanel, once per account

1. **Login key for GitHub.** On your machine run
   `ssh-keygen -t ed25519 -N '' -C github-actions -f readererer-deploy`.
   In cPanel → **SSH Access** → **Manage SSH Keys** → **Import Key**, paste
   `readererer-deploy.pub` as the public key, then **Manage** → **Authorize**.
   Put the contents of `readererer-deploy` in the `SSH_PRIVATE_KEY` secret and
   delete both local files.
2. **Fetch key for the server** (only for sites deployed in place). In
   cPanel → **Terminal**, run
   `ssh-keygen -t ed25519 -N '' -f ~/.ssh/github_readererer` and
   `cat ~/.ssh/github_readererer.pub`. Add that as a read-only deploy key in
   GitHub → Settings → **Deploy keys**. `github_readererer` is the
   `DEPLOY_GIT_KEY` value.
3. **PHP.** In **Select PHP Version** (or **MultiPHP Manager**) choose 8.5 with
   `pdo_mysql`/`pdo_sqlite`, `mbstring`, `gd`, `zip`, `bcmath`, `exif` and
   `fileinfo` enabled. The deploy runs `php artisan` over SSH, so check
   `php -v` in **Terminal** reports 8.5 too.

### cPanel Git deployment, once per production site

The production accounts have no SSH or Terminal, so each site is set up in
cPanel (shown for `prod`; for `nsw-beta` use `attendance-beta.nsw.org.uk`, for the other sites
their environment's `APP_DOMAIN`):

1. **PHP.** In **Select PHP Version** choose 8.5 with `pdo_sqlite`,
   `mbstring`, `openssl`, `fileinfo` and `zip` ticked. Deploy tasks run plain
   `php`, which follows this setting.
2. **Clone.** In **Git™ Version Control** → **Create**, turn on *Clone a
   Repository*, use `https://github.com/adam-blakey/readererer.git` (public, so
   no key is needed) with repository path
   `domains/readererer-prod.blakey.family`, the site's folder. It checks out
   `main`; the first deploy switches it to the `release` branch. Never edit files in the clone: cPanel will not deploy
   one with local changes.
3. **API token.** In **Security** → **Manage API Tokens** create a token (no
   expiry, or remember to renew it) and put it in the site's environment's
   `CPANEL_TOKEN` secret. Set `APP_DOMAIN`, `CPANEL_HOST` and `CPANEL_USER`
   there too.
4. Check that the site's folder has its `.env`. The first deploy
   stops before touching the site if that `.env` is missing.

`.cpanel.yml` tasks need `rsync` and `git` on the server. If a deploy fails at
`git archive` or the first `rsync`, one of them is missing (check the
deployment log). To see a clone's local changes without Terminal, add a
one-off cron job running
`cd ~/domains/readererer-prod.blakey.family && git status --porcelain > ~/git-status.txt`.

If a deploy fails with "keeps answering the cPanel API with a verification
page", the host's bot protection (the "Please wait while your request is being
verified" page) has challenged the runner's IP, which curl cannot pass. GitHub's
runners change IP, so re-running the failed jobs usually works; for a lasting
fix ask the host's support to exempt API-token requests to port 2083 from bot
protection for the account, since GitHub's address ranges are too many to
allowlist.

Dev and qa are deployed over SSH and do not use `.cpanel.yml`.

### Moving prod to `readererer-prod.blakey.family` and adding the docs site

The folder on the server is named after `APP_DOMAIN`, so changing prod's
domain moves the app to a new folder. If prod currently lives at
`readererer.blakey.family`:

1. In cPanel create the domain `readererer-prod.blakey.family` with document
   root `domains/readererer-prod.blakey.family/public` and run AutoSSL.
2. In **Terminal**, put prod in maintenance mode and move it:
   `cd ~/domains/readererer.blakey.family && php artisan down --retry=5 --refresh=5`, then
   `mv ~/domains/readererer.blakey.family ~/domains/readererer-prod.blakey.family`.
3. In the moved `.env` set `APP_URL=https://readererer-prod.blakey.family`, and
   if `DB_DATABASE` is an absolute SQLite path, update it to the new folder.
   Then `php artisan optimize && php artisan up`.
4. In GitHub, set the `prod` environment's `APP_DOMAIN` to
   `readererer-prod.blakey.family`.
5. Create the `docs` environment (Deployment branches: `main` only) with
   `APP_DOMAIN` = `readererer.blakey.family`. The SSH variables and secret are
   shared if they are set on the repository; if they are set per environment,
   copy them to `docs` too.
6. The `readererer.blakey.family` cPanel domain keeps its document root
   (`domains/readererer.blakey.family/public`), which after step 2 points at
   an empty folder until the next `main` deploy fills it. To fill it straight
   away, re-run the latest **Build, Test & Deploy** run.

If prod was somewhere else, skip steps 2–3 and set up the new prod domain as
in "once per site" below, and create `readererer.blakey.family` in cPanel with
document root `domains/readererer.blakey.family/public` before step 6.

### cPanel, once per site

These steps set up dev or qa for Deployer. To deploy a dev or qa site in place instead, follow the
production paths below (document root `domains/<domain>/public`, `.env` and the database in the
site's folder) and run a deploy after step 1: it turns the folder into a git checkout of the
commit, then stops because there is no `.env` yet.

1. **Domain.** In **Domains** → **Create A New Domain**, enter the domain,
   untick *Share document root*, and set the document root to
   `domains/<domain>/current/public` for dev and qa, or `domains/<domain>/public`
   for a production site. Then run **SSL/TLS Status** → **Run AutoSSL**.
2. **Folders (dev and qa).** Run
   `mkdir -p ~/domains/<domain>/shared/database` and delete anything cPanel
   put in `~/domains/<domain>` (such as `public/index.html`). Do not run a
   deploy until `shared/.env` exists (step 4): without it the site is
   deployed in place.
3. **Database.** Each site needs its own database; dev's is wiped and reseeded
   on every deploy. For MySQL use **MySQL Database Wizard** to create a
   database and user with all privileges. For SQLite run
   `touch ~/domains/<domain>/shared/database/database.sqlite` (dev and qa) or
   `touch ~/domains/<domain>/database/database.sqlite` (production).
4. **`.env`.** Copy `.env.example` from the repository to `shared/.env` (dev
   and qa) or `.env` (production) in the site folder and set at least
   `APP_ENV` (`dev`, `qa`, or `production` on prod, which Laravel treats
   specially), `APP_DEBUG=false` (except dev),
   `APP_URL=https://<domain>`, `APP_TIMEZONE` (`Europe/London` for a UK site:
   the example's `UTC` puts reminders and calendar feeds an hour out in
   summer), the `DB_*` values from step 3 (SQLite needs the
   absolute path of the file from step 3, such as
   `/home/<user>/domains/<domain>/shared/database/database.sqlite`) and
   the mail settings. Keep `CACHE_STORE=file`: with SQLite, a `database`
   cache shares the database's single write lock with sessions, Pulse and the
   scheduler's every-minute locks, so pages wait on each other. A site whose
   `.env` predates this still says `CACHE_STORE=database`; change it by hand.
   Remove `SESSION_ENCRYPT=false` from a site whose `.env` has it, so that
   sessions are encrypted (the default): from the next deploy, which re-caches
   the config, sessions stored before it cannot be read, so everyone is logged
   out once, except that "remember me" logs them in again.
   Keep `APP_MAINTENANCE_DRIVER=file`: on dev and qa
   maintenance mode reaches the live release through the shared `storage`. For `APP_KEY`, run
   `php -r "echo 'base64:'.base64_encode(random_bytes(32)).PHP_EOL;"` and paste
   the output. Keep prod's existing key. Then re-run the deploy.

5. **Cron.** Automatic reminder emails (the reminder time on the settings
   page) need Laravel's scheduler. In **Cron Jobs** add one that runs every
   minute:
   `cd ~/domains/<domain> && php artisan schedule:run > /dev/null 2>&1`
   (on dev and qa, `cd ~/domains/<domain>/current`).
   It also sends the queued emails, so **without it no email is sent**,
   password resets and login links included, unless an admin turns off
   *Queued emails* on the Feature flags page. `QUEUE_CONNECTION` in `.env`
   must be `database` (the default) for emails to be queued. Each run lasts
   up to a minute while it sends them. Backups (Settings → Backups) also run from it. The scheduler also runs `health:check` every five
   minutes, which requests the site's own `/health` and shows the result on
   **Settings → Monitoring**; that page warns when no check has run for 15
   minutes, which usually means this cron job has stopped. For a site behind
   Cloudflare Access, set `CF_ACCESS_CLIENT_ID` and `CF_ACCESS_CLIENT_SECRET`
   in `.env` so the check is let through.
6. **Logs.** `LOG_STACK=daily` writes JSON lines to
   `storage/logs/laravel-<date>.log`, kept for `LOG_DAILY_DAYS` (14) days.
   Add channels to `LOG_STACK`, separated by commas, to send logs elsewhere
   too:
   - `slack`: set `LOG_SLACK_WEBHOOK_URL` to a Slack incoming webhook. Entries
     at `LOG_SLACK_LEVEL` (`error`) and above are posted, including failed
     health checks.
   - `nightwatch`: sends entries at `NIGHTWATCH_LOG_LEVEL` (`info`) and
     above to [Laravel Nightwatch](https://nightwatch.laravel.com), which also
     records requests, exceptions, queries, mail and scheduled tasks. Set
     `NIGHTWATCH_TOKEN` to the application's token; Nightwatch stays off
     without it. To send to a self-hosted server such as Watch Tower instead,
     set `NIGHTWATCH_BASE_URL` to its address; `AppServiceProvider` passes it
     to the agent, which would otherwise lose it once `optimize` caches the
     config. The app sends to a Nightwatch agent at `NIGHTWATCH_INGEST_URI`
     (`127.0.0.1:2407`; give each site on the same account its own port, as
     the agent listens on the same address), which must keep running beside
     the site. There is no
     supervisor on cPanel, so add a cron job that runs every minute and starts
     the agent when it is not already running:
     `cd ~/domains/<domain> && flock -n ~/nightwatch-<domain>.lock php artisan nightwatch:agent --silent > /dev/null 2>&1`
     (on dev and qa, `cd ~/domains/<domain>/current`; the agent keeps running
     the release it started in until it is restarted).
     If the host stops long-running processes, the agent is down for up to a
     minute at a time and entries sent meanwhile are lost.
7. **Backups.** Turn them on under **Settings → Backups**. Each backup is a
   zip in `storage/app/readererer/` holding the database (under `db-dumps/`, as
   SQL for MySQL or as a SQLite file), the uploaded images (`public/`) and the sent emails'
   copies (`emails/`), encrypted with AES-256 using the backup password set
   there; keep a copy of it, as the zips cannot be opened without it. A backup on the
   same server does not survive losing the server: to copy them elsewhere,
   add a filesystem disk (for example S3, after `composer require
   league/flysystem-aws-s3-v3`) and list it in `BACKUP_DISKS`, separated by
   commas. To restore, put the site in maintenance mode, put the
   database back (for MySQL, drop every table in phpMyAdmin and import the zip's
   `.sql` file, which stops with "already exists" rather than replacing a table
   that is still there; for SQLite, replace `database/database.sqlite` with the zip's
   file), replace
   `storage/app/public` and `storage/app/emails` with its `public/` and
   `emails/` folders, then bring it back up.
   `.env` is not in the backup; keep the site's `APP_KEY`, or the Google
   client secret, Membermojo password and backup password must be entered again.
   Separately from these backups, and whether or not they are on, a deploy with
   migrations to run first copies the database to
   `storage/app/before-migrations/`, named by date and time (`.sql` for MySQL,
   `.sqlite` for SQLite). The newest five are
   kept, for 14 days at most. If the copy cannot be made, the deploy stops before
   migrating. To undo a migration, put the site in maintenance mode, put the copy
   back as above (for SQLite, also delete the old file's `-wal` and `-shm`
   files), go back to the release before, then bring the site back up; anything
   saved since is lost.

### Moving dev or qa to Deployer

Once per site, in cPanel → **Terminal** (shown for `<domain>`):

1. `php ~/domains/<domain>/artisan down --retry=5 --refresh=5`
2. `mv ~/domains/<domain> ~/domains/<domain>.old && mkdir -p ~/domains/<domain>/shared/database`
3. `mv ~/domains/<domain>.old/.env ~/domains/<domain>.old/storage ~/domains/<domain>/shared/`
4. For SQLite, `mv ~/domains/<domain>.old/database/database.sqlite* ~/domains/<domain>/shared/database/`
   and set `DB_DATABASE` in `shared/.env` to
   `/home/<user>/domains/<domain>/shared/database/database.sqlite`.
5. In **Domains** → **Manage**, set the document root to
   `domains/<domain>/current/public`.
6. Re-run the environment's latest deploy. It brings the site back up.
7. Change the `schedule:run` (and Nightwatch agent) cron jobs to `cd` into
   `~/domains/<domain>/current`, as in "cPanel, once per site".
8. Check the site, then `rm -rf ~/domains/<domain>.old`.

Until a site is moved, its deploys keep running in place.

### Moving a production site to releases

The production accounts have no Terminal, so this is done in cPanel's **File Manager** (turn on
*Show Hidden Files* in its settings), shown for `<domain>`. Do it at a quiet time: uploads and
logs written between steps 1 and 3 stay in the old `storage`.

1. In `domains/<domain>`, create a folder `shared`, and copy `.env` and `storage` into it.
   The database stays where it is: check `DB_DATABASE` in `shared/.env` is an absolute path.
2. Re-run the site's latest deploy. It builds `releases/1` and points `current` at it; the site is
   still served from the old folder.
3. In **Domains** → **Manage**, set the document root to `domains/<domain>/current/public`.
   Only do this after step 2: before `current` exists, cPanel creates it as a folder, and the
   deploy then stops until you delete that folder.
4. Change the `schedule:run` (and Nightwatch agent) cron jobs to `cd` into
   `~/domains/<domain>/current`.
5. Check the site. The old `.env`, `vendor` and `public/build` in `domains/<domain>` are no longer
   used and can be deleted; delete nothing else there, as removing tracked files stops cPanel
   deploying.

To go back to an earlier release without a Terminal, set the document root to
`domains/<domain>/releases/<n>/public`, and back to `current/public` before the next deploy,
which keeps only the last three releases. This does not undo migrations.

### Rules (Settings → Rules → Rulesets → `main`)

The existing `main` ruleset (restrict deletions, block force pushes, require
signed commits, CodeQL, code quality, coverage) stays. Add:

- **Require a pull request before merging.**
- **Require status checks to pass**, with:
  - `build / Pest test suite` (from Build, Test & Deploy (PR))
  - `build / Larastan` (from Build, Test & Deploy (PR))
  - `commit_messages` (from Conventional Commits)

### Merging

The release version is derived from the commit messages that land on `main`,
so keep merge commits or rebase merging enabled. With squash merging, the PR
title becomes the commit message and must also be a Conventional Commit.

### Cleanup

Nothing pushes to `ghcr.io/adam-blakey/readererer` any more; the package can
be deleted under the profile's **Packages** tab once nothing pulls it.
