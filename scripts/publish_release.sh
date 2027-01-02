#!/usr/bin/env bash
# The steps of the publishing workflow that change what a release is. Each can run again after a failure.
#   unpublished                          refuses a version that is public already
#   index "<amd64 pairs>" "<arm64 pairs>"  joins both platforms under a tag of this run, prints name=digest
#   tag <name=digest>...                 gives the attested images the version tag
#   release <archive> <attestation>      attaches both to a draft, then makes it public
#   latest <name=digest>...              moves `latest`, unless a newer full release is public
# GITHUB_REF names the version tag and IMAGE the registry name; gh reads GH_TOKEN and GH_REPO.
set -euo pipefail

names=(app web analyst proxy backup)

die() {
  echo "$1" >&2
  exit 1
}

[[ "${GITHUB_REF:-}" =~ ^refs/tags/v[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z][0-9A-Za-z.-]*)?$ ]] || die "${GITHUB_REF:-nothing} is not a version tag"
tag="${GITHUB_REF#refs/tags/}"

# Prints none, draft or public; anything gh does not say plainly is an error.
state() {
  local draft
  draft="$(gh release view "$tag" --json isDraft --jq .isDraft 2>&1)" || {
    [[ "$draft" == *"release not found"* ]] || die "$draft"
    draft="none"
  }
  case "$draft" in
    none) echo "none" ;;
    true) echo "draft" ;;
    false) echo "public" ;;
    *) die "$draft" ;;
  esac
}

unpublished() {
  local found
  found="$(state)"
  [ "$found" != "public" ] || die "$tag is published, and a published version never changes"
}

digest_of() {
  local found
  found="$(tr ' ' '\n' <<< "$1" | sed -n "s/^$2=//p")"
  [[ "$found" =~ ^sha256:[0-9a-f]{64}$ ]] || die "no digest for $2"
  echo "$found"
}

# Prints the digest of what was made here, not of what the tag names a moment later.
create() {
  local target="$1" found
  shift
  docker buildx imagetools create --metadata-file "$work/index.json" -t "$target" "$@" >&2
  found="$(sed -n 's/.*"digest": *"\(sha256:[0-9a-f]*\)".*/\1/p' "$work/index.json")"
  [[ "$found" =~ ^sha256:[0-9a-f]{64}$ ]] || die "no digest for $target"
  echo "$found"
}

name_images() {
  local to="$1" name digest made
  shift
  for name in "${names[@]}"; do
    digest="$(digest_of "$*" "$name")"
    made="$(create "$IMAGE/$name:$to" "$IMAGE/$name@$digest")"
    [ "$made" = "$digest" ] || die "$name:$to is not the attested image"
  done
}

step="${1:?the step is missing}"
shift
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

case "$step" in
  unpublished)
    unpublished
    ;;
  index)
    for name in "${names[@]}"; do
      amd64="$(digest_of "$1" "$name")"
      arm64="$(digest_of "$2" "$name")"
      # An index needs a tag to be pushed; this one promises nothing.
      made="$(create "$IMAGE/$name:build-${GITHUB_RUN_ID:?}" "$IMAGE/$name@$amd64" "$IMAGE/$name@$arm64")"
      echo "$name=$made"
    done
    ;;
  tag)
    unpublished
    name_images "${tag#v}" "$@"
    ;;
  release)
    archive="$1"
    found="$(state)"
    [ "$found" != "public" ] || die "$tag is published, and a published version never changes"
    cp "$2" "$archive.sigstore.json"
    [ "$found" = "draft" ] || gh release create "$tag" --draft --verify-tag --title "$tag" --notes "See CHANGELOG.md."
    gh release upload "$tag" "$archive" "$archive.sigstore.json" --clobber
    prerelease=false
    [[ "$tag" != *-* ]] || prerelease=true
    # Public only now, with both files in place.
    gh release edit "$tag" --draft=false --prerelease="$prerelease"
    ;;
  latest)
    releases="$(gh release list --limit 1000 --exclude-drafts --exclude-pre-releases --json tagName --jq '.[].tagName')"
    newest="$(printf '%s\n' "$releases" "$tag" | { grep -E '^v[0-9]+\.[0-9]+\.[0-9]+$' || true; } | sort -V | tail -n 1)"
    if [ "$newest" != "$tag" ]; then
      echo "latest stays where it is: the newest full release is ${newest:-none}"
      exit 0
    fi
    name_images latest "$@"
    ;;
  *) die "unknown step: $step" ;;
esac
