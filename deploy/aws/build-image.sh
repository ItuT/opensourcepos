#!/bin/sh
# Builds the POS image from the current commit and, with --push, sends it to
# a private registry in your AWS account.
#
#   deploy/aws/build-image.sh                  build only; prints the image name
#   deploy/aws/build-image.sh --push REGION    build, create the registry if needed, push
#
# Builds from a clean copy of the commit, not the working folder, so nothing
# uncommitted or local (your .env, test files) can end up in the image.
set -eu

cd "$(git rev-parse --show-toplevel)"

if [ -n "$(git status --porcelain)" ]; then
    echo "build-image: commit your changes first; the image is built from the commit" >&2
    exit 1
fi

SHA=$(git rev-parse --short=8 HEAD)
NAME="${POS_IMAGE_NAME:-fhc-pos}"
PLATFORM="${POS_PLATFORM:-linux/arm64}"
BUILD=$(mktemp -d)
trap 'rm -rf "$BUILD"' EXIT

git archive HEAD | tar -x -C "$BUILD"

# Same steps as the project's own release build.
docker run --rm -v "$BUILD:/app" -w /app composer:2 \
    composer install --no-dev --optimize-autoloader --no-interaction --ignore-platform-reqs
docker run --rm -v "$BUILD:/app" -w /app node:22 sh -c "npm ci --no-audit --no-fund && npm run build"
sed -i.bak "s/commit_sha1 = 'dev'/commit_sha1 = '$SHA'/" "$BUILD/app/Config/OSPOS.php" && rm -f "$BUILD/app/Config/OSPOS.php.bak"
rm -rf "$BUILD/node_modules"

docker build --platform "$PLATFORM" --target ospos -t "$NAME:$SHA" "$BUILD"

if [ "${1:-}" != "--push" ]; then
    echo "$NAME:$SHA"
    exit 0
fi

REGION="${2:?usage: build-image.sh --push REGION}"
ACCOUNT=$(aws sts get-caller-identity --query Account --output text)
REGISTRY="$ACCOUNT.dkr.ecr.$REGION.amazonaws.com"

if ! aws ecr describe-repositories --region "$REGION" --repository-names "$NAME" >/dev/null 2>&1; then
    aws ecr create-repository --region "$REGION" --repository-name "$NAME" \
        --image-scanning-configuration scanOnPush=true >/dev/null
    # Old images are only useful for rolling back; keep a handful.
    aws ecr put-lifecycle-policy --region "$REGION" --repository-name "$NAME" --lifecycle-policy-text \
        '{"rules":[{"rulePriority":1,"description":"keep the last 5 images","selection":{"tagStatus":"any","countType":"imageCountMoreThan","countNumber":5},"action":{"type":"expire"}}]}' >/dev/null
fi

aws ecr get-login-password --region "$REGION" | docker login --username AWS --password-stdin "$REGISTRY" >/dev/null
docker tag "$NAME:$SHA" "$REGISTRY/$NAME:$SHA"
docker push -q "$REGISTRY/$NAME:$SHA" >/dev/null
echo "$REGISTRY/$NAME:$SHA"
