#!/usr/bin/env bash
# Builds the product's images for one platform, pushes them by digest without a tag, and prints
# name=digest for each. The publish workflow and scripts/check_release.sh both call it.
#   SOURCE=... REVISION=... VERSION=... bash scripts/build_release.sh <registry name> <platform>
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

registry="${1:?the registry name is missing}"
platform="${2:?the platform is missing}"
images=(app web analyst proxy backup)

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
metadata="$work/metadata.json"
if command -v cygpath >/dev/null 2>&1; then
  metadata="$(cygpath -m "$metadata")"
fi

sets=(
  --set "*.platform=$platform"
  --set "*.output=type=image,push-by-digest=true,name-canonical=true,push=true"
  --set "*.attest=type=provenance,mode=max"
  --set "*.attest+=type=sbom"
)
for name in "${images[@]}"; do
  sets+=(--set "$name.tags=$registry/$name")
done
docker buildx bake -f compose.yaml -f deploy/release.hcl --allow=fs.read=. --progress plain --metadata-file "$metadata" "${sets[@]}" "${images[@]}" >&2

for name in "${images[@]}"; do
  digest="$(sed -n '/^  "'"$name"'": {/,/^  }/s/^    "containerimage.digest": "\(sha256:[0-9a-f]*\)".*/\1/p' "$work/metadata.json")"
  [[ "$digest" =~ ^sha256:[0-9a-f]{64}$ ]] || { echo "no digest for the image $name" >&2; exit 1; }
  echo "$name=$digest"
done
