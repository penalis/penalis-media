#!/usr/bin/env bash
set -euo pipefail

version="${1:?release version required}"
base="${2:?site base required}"
post_deploy="${3:?post-deploy command required}"
archive="${4:?uploaded archive name required}"
version_pattern='^[0-9]+\.[0-9]+\.[0-9]+$'
slug=penalis-media

fail() {
  echo "ERROR: $*" >&2
  exit 1
}

[[ "$version" =~ $version_pattern ]] || fail 'Invalid release version.'
for path in "$base" "$post_deploy"; do
  [[ "$path" =~ ^/[A-Za-z0-9._/-]+$ && "$path" != *..* ]] || fail 'Invalid production path.'
done
[[ "$archive" =~ ^\.incoming-[0-9]+\.[0-9]+\.[0-9]+-[0-9]+-[0-9]+\.zip$ && "$archive" == ".incoming-${version}-"* ]] || fail 'Invalid upload filename.'

release_base="$base/releases/$slug"
current="$release_base/current"
plugin="$base/public/wp-content/plugins/$slug"
incoming="$release_base/$archive"
release="$release_base/$version"
[[ -d "$release_base" && ! -L "$release_base" ]] || fail 'Bootstrap the Penalis Media release directory first.'
staging="$(mktemp -d "$release_base/.staging-${version}.XXXXXX")"

cleanup() {
  rm -f -- "$incoming"
  rm -rf -- "$staging"
}
trap cleanup EXIT

exec 9>"$release_base/.deploy.lock"
flock -w 30 9 || fail 'Another Penalis Media deploy holds the lock.'

[[ -L "$plugin" && -L "$current" ]] || fail 'Bootstrap the WordPress plugin and current symlinks first.'
plugin_target="$(readlink -- "$plugin")"
if [[ "$plugin_target" != /* ]]; then
  plugin_target="$(dirname -- "$plugin")/$plugin_target"
fi
[[ "$(realpath -ms -- "$plugin_target")" == "$current" ]] || fail 'The WordPress plugin symlink must point to the Penalis Media current link.'
previous="$(realpath -e -- "$current")" || fail 'The current release symlink is broken.'
[[ "$(dirname -- "$previous")" == "$release_base" && -f "$previous/$slug.php" ]] || fail 'The current release must be inside the Penalis Media release directory.'

previous_version="${previous##*/}"
if [[ "$previous_version" =~ $version_pattern && "$previous_version" != "$version" && "$(printf '%s\n' "$previous_version" "$version" | sort -V | tail -n1)" == "$previous_version" ]]; then
  fail "Refusing to replace $previous_version with an older version ($version)."
fi

unzip -q "$incoming" -d "$staging"
candidate="$staging/$slug"
[[ -f "$candidate/$slug.php" && -f "$candidate/uninstall.php" && -d "$candidate/includes" ]] || fail 'Incomplete Penalis Media release archive.'
grep -Eq "^ \* Version:[[:space:]]+${version//./\\.}$" "$candidate/$slug.php" || fail 'The plugin header does not match the release version.'

if [[ -e "$release" || -L "$release" ]]; then
  [[ -d "$release" && ! -L "$release" ]] && diff -qr -- "$candidate" "$release" || fail 'The existing version differs from the release ZIP.'
else
  find "$candidate" -type d -exec chmod 755 {} +
  find "$candidate" -type f -exec chmod 644 {} +
  mv -T -- "$candidate" "$release"
fi

point_current_at() {
  ln -s -- "$1" "$staging/current.next"
  mv -Tf -- "$staging/current.next" "$current"
}

if [[ "$previous" != "$release" ]]; then
  point_current_at "$release"
fi

health_check() {
  local http_code
  http_code="$(curl -sS -o /dev/null -w '%{http_code}' --max-time 15 \
    -H 'Cache-Control: no-cache' "https://penalis.com/?penalis_media_release=${version}")" || return 1
  echo "Health check: / => $http_code"
  [[ "$http_code" == 200 ]]
}

if ! sudo -n -- "$post_deploy" || ! health_check; then
  if [[ "$previous" != "$release" ]]; then
    point_current_at "$previous"
    sudo -n -- "$post_deploy" || echo 'ERROR: Post-deploy hook failed during rollback.' >&2
    echo "Restored the previous Penalis Media release ($previous_version)." >&2
  fi
  fail 'Production verification failed.'
fi

# Retain the five newest version directories. Seed snapshots and the active release are preserved.
mapfile -t old_releases < <(find "$release_base" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' | grep -E "$version_pattern" | sort -Vr | tail -n +6)
for old_version in "${old_releases[@]}"; do
  if [[ "$old_version" != "$version" ]]; then
    rm -rf -- "$release_base/$old_version"
  fi
done

echo "Deployed $slug v$version successfully."
