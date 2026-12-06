#!/usr/bin/env bash
set -euo pipefail
umask 022

die() { echo "build.sh: $*" >&2; exit 1; }
usage() {
    cat <<'EOF'
Usage: classifier-fork/build.sh [--repo PATH] [--revision COMMIT] [--output DIR]
  --repo PATH        Read Git objects from a local FreshRSS/Extensions repository.
                     Default: fetch from https://github.com/FreshRSS/Extensions.git.
  --revision COMMIT  Upstream commit (a ref also works with --repo).
                     Default: classifier-fork/upstream-revision.
  --output DIR       Publish a new directory or verify an identical build.
                     Default: .build/xExtension-LlmClassification in this project.
EOF
}

fork=$(cd -- "$(dirname -- "$0")" && pwd -P)
extension=xExtension-LlmClassification
output="$(dirname -- "$fork")/.build/$extension"
revision=$(<"$fork/upstream-revision")
[[ $revision =~ ^[0-9a-f]{40}$ ]] || die "upstream-revision must contain a full commit ID"
repo=
while (($#)); do
    case "$1" in
        --help|-h) usage; exit 0 ;;
        --repo|--revision|--output)
            [[ -n ${2:-} && $2 != --* ]] || die "$1 requires a value"
            case "$1" in
                --repo) repo=$2 ;;
                --revision) revision=$2 ;;
                --output) output=$2 ;;
            esac
            shift 2 ;;
        *) usage >&2; die "unknown argument: $1" ;;
    esac
done

[[ -s "$fork/integration.patch" ]] || die "missing or empty $fork/integration.patch"
[[ -d "$fork/additions" ]] || die "missing $fork/additions"
marker=.rss-curation-upstream-revision
output=$(realpath -ms -- "$output")
[[ ! -L "$output" ]] || die "refusing symbolic link: $output"
if [[ -e "$output" && ! -f "$output/$marker" ]]; then
    die "unrelated output exists at $output; choose a new --output directory"
fi

parent=$(dirname -- "$output")
mkdir -p -- "$parent"
parent=$(cd -- "$parent" && pwd -P)
work=$(mktemp -d -- "$parent/.classifier-build.XXXXXXXX")
trap 'rm -rf -- "$work"' EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
tree=$work/extension
mkdir -- "$tree"

if [[ -n "$repo" ]]; then
    # A partial clone must already have the necessary objects for offline use.
    export GIT_NO_LAZY_FETCH=1 GIT_ALLOW_PROTOCOL=file
    commit=$(git -C "$repo" rev-parse --verify --end-of-options "$revision^{commit}") ||
        die "cannot resolve $revision in $repo"
else
    [[ $revision =~ ^[0-9a-f]{40}$ ]] || die "use a full commit ID, or resolve a ref with --repo"
    repo=$work/upstream.git
    git init -q --bare "$repo"
    git -C "$repo" fetch -q --no-tags --depth=1 https://github.com/FreshRSS/Extensions.git "$revision"
    commit=$(git -C "$repo" rev-parse --verify 'FETCH_HEAD^{commit}')
    [[ $commit == "$revision" ]] || die "fetched $commit instead of $revision"
fi

git -C "$repo" -c core.autocrlf=false -c tar.umask=0022 archive "$commit:$extension" | tar -xf - -C "$tree"
# Keep Git from interpreting patch paths relative to an enclosing project checkout.
GIT_CEILING_DIRECTORIES="$work" git -C "$tree" -c core.autocrlf=false apply -p1 --whitespace=nowarn "$fork/integration.patch"
git -C "$repo" cat-file blob "$commit:LICENSE" > "$work/LICENSE"
if [[ -e "$tree/LICENSE" || -L "$tree/LICENSE" ]]; then
    [[ -f "$tree/LICENSE" && ! -L "$tree/LICENSE" ]] && cmp -s "$work/LICENSE" "$tree/LICENSE" ||
        die "extension LICENSE differs from upstream's repository LICENSE"
else
    cp -- "$work/LICENSE" "$tree/LICENSE"
fi
# New files belong in additions. Changes to upstream files belong in the patch.
tar -cf - -C "$fork/additions" . | tar --keep-old-files --no-same-owner --no-same-permissions -xf - -C "$tree"
[[ ! -e "$tree/$marker" && ! -L "$tree/$marker" ]] || die "reserved file name: $marker"
printf '%s\n' "$commit" > "$tree/$marker"

# Hash names, types, modes, symlink targets and contents, independent of build time.
tree_digest() {
    LC_ALL=C tar --format=gnu --sort=name --mtime=@0 --owner=0 --group=0 --numeric-owner \
        -cf - -C "$1" . | sha256sum
}

# Stage on the same filesystem. Concurrent builds can publish only one directory.
if [[ ! -e "$output" && ! -L "$output" ]]; then
    mv -nT -- "$tree" "$output" || [[ -e "$output" ]] || die "cannot publish to $output"
fi
if [[ -d "$tree" ]]; then
    [[ -d "$output" && ! -L "$output" && -f "$output/$marker" ]] ||
        die "unrelated output exists at $output"
    candidate=$(tree_digest "$tree")
    existing=$(tree_digest "$output")
    [[ $candidate == "$existing" ]] ||
        die "output differs at $output; preserve it and build with a new --output"
    echo "Identical build at $output ($commit)"
else
    echo "Built $output ($commit)"
fi
