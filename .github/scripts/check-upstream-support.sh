#!/usr/bin/env bash
# Fails when an upstream dependency has a stable release that this package's
# composer.json constraint does not allow (e.g. "^0.4" silently excludes 0.5.x).
# Usage: check-upstream-support.sh <vendor/package> [...]
set -euo pipefail

if [ "$#" -eq 0 ]; then
  echo "usage: $0 <vendor/package> [...]" >&2
  exit 2
fi

root="$(cd "$(dirname "$0")/../.." && pwd)"
# composer/semver is fetched into a temp dir so the check works with any Composer install.
semver_dir="$(mktemp -d)"
trap 'rm -rf "$semver_dir"' EXIT
composer require composer/semver:^3 --working-dir="$semver_dir" --no-interaction --quiet 2>/dev/null || composer require composer/semver:^3 --working-dir="$semver_dir" --no-interaction --quiet
status=0

for package in "$@"; do
  constraint="$(php -r '$c = json_decode(file_get_contents($argv[1]), true); echo $c["require"][$argv[2]] ?? "";' "$root/composer.json" "$package")"
  if [ -z "$constraint" ]; then
    echo "::error::$package is not in require of composer.json"
    status=1
    continue
  fi

  versions="$(composer show "$package" --all --format=json 2>/dev/null | php -r '
    $d = json_decode(stream_get_contents(STDIN), true);
    foreach (($d["versions"] ?? []) as $v) { echo $v, "\n"; }')"

  result="$(CONSTRAINT="$constraint" VERSIONS="$versions" SEMVER_DIR="$semver_dir" php -r '
    $base = getenv("SEMVER_DIR") . "/vendor/composer/semver/src/";
    foreach (["VersionParser.php", "Constraint/ConstraintInterface.php", "Constraint/MatchAllConstraint.php", "Constraint/MatchNoneConstraint.php", "Constraint/Bound.php", "Constraint/Constraint.php", "Constraint/MultiConstraint.php"] as $f) { require $base . $f; }
    $parser = new Composer\Semver\VersionParser();
    $allowed = $parser->parseConstraints(getenv("CONSTRAINT"));
    $stable = [];
    foreach (preg_split("/\s+/", trim(getenv("VERSIONS"))) as $v) {
      if (preg_match("/^v?\d+\.\d+(\.\d+)?(\.\d+)?$/", $v)) { $stable[] = ltrim($v, "v"); }
    }
    if (!$stable) { echo "NOVERSIONS"; exit; }
    usort($stable, "version_compare");
    $latest = end($stable);
    $newestAllowed = null;
    foreach ($stable as $v) {
      if ($allowed->matches(new Composer\Semver\Constraint\Constraint("==", $parser->normalize($v)))) { $newestAllowed = $v; }
    }
    $ok = $allowed->matches(new Composer\Semver\Constraint\Constraint("==", $parser->normalize($latest)));
    echo ($ok ? "OK" : "BLOCKED"), " ", $latest, " ", ($newestAllowed ?? "none");
  ')"

  case "$result" in
    OK*)
      echo "OK: $package $constraint allows the latest stable release ${result#OK }"
      ;;
    BLOCKED*)
      read -r _ latest newest <<<"$result"
      echo "::error::$package is constrained to '$constraint', which excludes the latest stable release $latest (newest allowed: $newest). Verify compatibility and widen the constraint, e.g. '^0.4 || ^0.5'."
      status=1
      ;;
    *)
      echo "::error::could not determine stable releases of $package ($result)"
      status=1
      ;;
  esac
done

exit "$status"
