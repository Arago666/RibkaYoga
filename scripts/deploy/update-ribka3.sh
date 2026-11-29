#!/usr/bin/env bash
# Run from the existing RibkaYoga server after fetching origin/main.
set -euo pipefail
umask 027

[[ $EUID -eq 0 ]] || { echo 'Run this update as root.' >&2; exit 1; }
project=/var/www/reibkayoga
operator_backups=/root/ribkayoga-backups
php_service=reibkayoga-php.service
bot_service=reibkayoga-telegram.service
catalog_command=ribka:publish-common-catalog-20261129
phpcmd=(php -d extension=/opt/reibkayoga/php-extensions/usr/lib/php/20240924/pdo_pgsql.so)
cd "$project"

exec 9>/var/lock/ribkayoga-release.lock
flock -n 9
exec 8>/run/lock/ribkayoga-deploy.lock
flock -n 8

previous=$(git rev-parse HEAD)
target=$(git rev-parse --verify "${1:-origin/main}^{commit}")
[[ $(git branch --show-current) == main && -z $(git status --porcelain --untracked-files=all) ]] || {
  echo 'The live main checkout must be clean before updating.' >&2
  exit 1
}
[[ $target == "$(git rev-parse refs/remotes/origin/main)" ]]
git merge-base --is-ancestor "$previous" "$target"
git diff --quiet "$previous" "$target" -- composer.json composer.lock package.json package-lock.json database/migrations || {
  echo 'This update expects the deployed dependencies and common catalog schema.' >&2
  exit 1
}
[[ -s public/build/manifest.json ]]
permissions_base=$previous
if [[ $previous == "$target" ]]; then
  # When Git was updated separately, the new files may still have root-only permissions.
  permissions_base=a3996900fb9dd976e9b7ff3bf3047305d061e8da
  git merge-base --is-ancestor "$permissions_base" "$target"
fi

install -d -m 0700 "$operator_backups"
backup=$(mktemp -d "$operator_backups/ribka-3-$(date -u +%Y%m%dT%H%M%SZ)-XXXXXX")
source_stage="$backup/source-stage"
build_stage="$backup/staged-build"

artisan() {
  runuser -u reibkayoga -- "${phpcmd[@]}" artisan "$@"
}

cache_release() {
  artisan config:cache && artisan route:cache && artisan view:cache
}

install_manifest() {
  local temporary
  temporary=$(mktemp public/build/.manifest-XXXXXX) &&
    install -m 0644 "$1" "$temporary" &&
    mv -f "$temporary" public/build/manifest.json
}

set_release_permissions() {
  python3 - "$permissions_base" "$target" <<'PY'
import grp
import os
import pathlib
import subprocess
import sys

root = pathlib.Path.cwd()
group = grp.getgrnam('reibkayoga').gr_gid
files = subprocess.check_output(['git', 'diff', '--name-only', '-z', *sys.argv[1:]])
for name in filter(None, files.split(b'\0')):
    path = root / os.fsdecode(name)
    if path.is_symlink() or not path.is_file():
        continue
    os.chown(path, 0, group)
    os.chmod(path, 0o644 if path.is_relative_to(root / 'public') else 0o640)
    for directory in path.parents:
        if directory == root:
            break
        if directory.stat().st_uid == 0:
            os.chown(directory, 0, group)
            os.chmod(directory, 0o755 if directory.is_relative_to(root / 'public') else 0o750)
PY
}

maintenance=false
catalog_applied=false
build_activated=false
recover() {
  local status=$?
  trap - EXIT
  [[ $status -ne 0 ]] || return 0
  set +e
  printf 'Update failed. Private logs and backup are in %s\n' "$backup" >&2
  if "$maintenance"; then
    if ! "$catalog_applied"; then
      if [[ $(git rev-parse HEAD) != "$previous" ]]; then
        if ! git reset --keep "$previous" || ! set_release_permissions; then
          echo 'Could not restore the previous checkout. Maintenance remains active.' >&2
          exit "$status"
        fi
      fi
      if [[ -n $(git status --porcelain --untracked-files=all) ]] ||
        { "$build_activated" && ! install_manifest "$backup/previous-manifest.json"; } ||
        ! cache_release; then
        echo 'Could not restore the previous release. Maintenance remains active.' >&2
        exit "$status"
      fi
    fi
    artisan up && systemctl start "$php_service" "$bot_service"
  fi
  exit "$status"
}
trap recover EXIT

mkdir "$source_stage"
git archive "$target" | tar -x -C "$source_stage"
ln -s "$project/node_modules" "$source_stage/node_modules"
if ! (umask 022; cd "$source_stage" && npm run build -- --outDir "$build_stage" --base /build/) > "$backup/build.log" 2>&1; then
  tail -30 "$backup/build.log" >&2
  exit 1
fi
[[ -s "$build_stage/manifest.json" && -d "$build_stage/assets" ]]

git archive --format=tar.gz --output="$backup/source.tar.gz" "$previous"
tar -czf "$backup/build.tar.gz" -C public build
cp public/build/manifest.json "$backup/previous-manifest.json"
printf '%s\n' "$previous" > "$backup/previous-commit"
printf '%s\n' "$target" > "$backup/target-commit"

maintenance=true
systemctl stop "$bot_service"
artisan down --retry=30
systemctl stop "$php_service"
"${phpcmd[@]}" "$source_stage/scripts/deploy/server-ops.php" backup "$project" "$backup"
tar -czf "$backup/user-files.tar.gz" storage/app
pg_restore --list "$backup/database.dump" > "$backup/dump-contents.txt"
(
  cd "$backup"
  sha256sum database.dump environment.env user-files.tar.gz source.tar.gz build.tar.gz > SHA256SUMS
  sha256sum --status --check SHA256SUMS
)

git merge --ff-only "$target"
[[ $(git rev-parse HEAD) == "$target" ]]
set_release_permissions
artisan "$catalog_command" | tee "$backup/catalog-preflight.log"
cache_release
cp -Rpn "$build_stage/assets/." public/build/assets/
install_manifest "$build_stage/manifest.json"
build_activated=true

if artisan "$catalog_command" --apply > "$backup/catalog-apply.log" 2>&1; then
  catalog_applied=true
else
  # The command may have committed just before it lost its process or output stream.
  artisan "$catalog_command" --verify > "$backup/catalog-recovery.log" 2>&1
  catalog_applied=true
fi
artisan "$catalog_command" --verify | tee "$backup/catalog-verified.log"

artisan up
systemctl start "$php_service" "$bot_service"
for path in /up /login /mini-app; do
  status=$(curl --fail --silent --show-error --retry 5 --retry-all-errors --retry-delay 1 --max-time 10 \
    --output /dev/null --write-out '%{http_code}' "https://ribkayoga.ru$path")
  [[ $status == 200 ]]
  printf '%s HTTP %s\n' "$path" "$status"
done
systemctl is-active "$php_service" "$bot_service"
printf '%s\n' "$target" > "$backup/released-commit"
printf 'Published %s. Backup: %s\n' "$target" "$backup"
