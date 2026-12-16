#!/bin/sh
# Syntax-only check of the manager JavaScript; PHPUnit must not read .js.
set -eu

usage() {
    cat <<'EOF'
Check the syntax of the ActivityPub manager JavaScript with node --check.

Usage: check-js.sh [--help] [PATH]

  PATH    directory to scan recursively for *.js
          (default: assets/components/activitypub/js)

Each file is parsed independently; the script keeps going after a failure
and exits 1 if any file failed. When node is not on PATH it prints a SKIP
line and exits 0, so a missing tool never looks like a broken build.

Only syntax is checked. Behaviour, xtypes and manager wiring are not.
EOF
}

script_path=$0
case $script_path in
    */*) script_dir=$(CDPATH= cd -- "${script_path%/*}" && pwd) ;;
    *)   script_dir=$(pwd) ;;
esac

default_root=$script_dir/../../../../../assets/components/activitypub/js
if [ -d "$default_root" ]; then
    default_root=$(CDPATH= cd -- "$default_root" && pwd)
fi

scan_root=$default_root
case ${1-} in
    -h|--help)
        usage
        exit 0
        ;;
    '')
        ;;
    -*)
        printf 'Unknown option: %s\n' "$1" >&2
        usage >&2
        exit 2
        ;;
    *)
        scan_root=$1
        ;;
esac
if [ $# -gt 1 ]; then
    printf 'Too many arguments\n' >&2
    usage >&2
    exit 2
fi

if ! command -v node >/dev/null 2>&1; then
    printf 'SKIP: node not installed; JavaScript syntax was not checked\n' >&2
    exit 0
fi

if [ ! -d "$scan_root" ]; then
    printf 'ERROR: not a directory: %s\n' "$scan_root" >&2
    exit 2
fi

files=$(find "$scan_root" -type f -name '*.js' | LC_ALL=C sort)
total=0
failed=0

while IFS= read -r file; do
    [ -n "$file" ] || continue
    total=$((total + 1))
    if node_output=$(node --check "$file" 2>&1); then
        :
    else
        printf 'FAIL: %s\n%s\n' "$file" "$node_output" >&2
        failed=$((failed + 1))
    fi
done <<EOF
$files
EOF

if [ "$failed" -gt 0 ]; then
    printf 'JS syntax FAILED: %s of %s files\n' "$failed" "$total" >&2
    exit 1
fi

printf 'JS syntax OK: %s files\n' "$total"
