#!/usr/bin/env bash
# Run by .cpanel.yml for a site moved to the release layout that deploy.php uses: deploys $BUILD
# as releases/<n> of the site in $APP, with .env and storage linked from shared/, then points
# current at it. Deployer itself cannot run here, as the host disables proc_open.
set -euo pipefail

test -d "$APP/shared/storage"
if [ -d "$APP/current" ] && [ ! -L "$APP/current" ]; then
    echo "$APP/current is a folder, not a link to a release (cPanel creates it when the document root is set before the first deploy). Delete it and deploy again." >&2
    exit 1
fi
rm -f "$APP/current.new"
mkdir -p "$APP/.dep" "$APP/releases"
n=$(( $(cat "$APP/.dep/latest_release" 2>/dev/null || echo 0) + 1 ))
release=$APP/releases/$n
test ! -e "$release"
echo "$n" > "$APP/.dep/latest_release"

# Files unchanged since the current release are hard links to it, so they use no more inodes.
rsync -rlpD --checksum --link-dest="$APP/current/" --exclude=/node_modules --exclude=/storage "$BUILD/" "$release/"
ln -s "$APP/shared/.env" "$release/.env"
ln -s "$APP/shared/storage" "$release/storage"

cd "$release"
php artisan package:discover
ln -sfn ../storage/app/public public/storage
php -d display_errors=stderr artisan down --retry=5 --refresh=5
trap 'php "$release/artisan" up' EXIT
php artisan migrate --force
php artisan optimize
php artisan event:cache
ln -sfn "releases/$n" "$APP/current.new"
mv -T "$APP/current.new" "$APP/current"
php artisan queue:restart

cd "$APP/releases"
ls -1 | sort -n | head -n -3 | xargs -r rm -rf
