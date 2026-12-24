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
SOURCE=$(mktemp -d)
BUILT=$(mktemp -d)
trap 'rm -rf "$SOURCE" "$BUILT"' EXIT

git archive HEAD | tar -x -C "$SOURCE"
sed -i.bak "s/commit_sha1 = 'dev'/commit_sha1 = '$SHA'/" "$SOURCE/app/Config/OSPOS.php" && rm -f "$SOURCE/app/Config/OSPOS.php.bak"

# Step 1: install PHP packages and build the front-end assets (the same
# steps as the project's own release build), and copy the result out. The
# project's .dockerignore is written for step 2 and hides files this step
# needs (package-lock.json among them), so it is set aside until then.
mv "$SOURCE/.dockerignore" "$BUILT/.dockerignore"
docker build --quiet -f deploy/aws/builder.Dockerfile --target export --output "type=local,dest=$BUILT" "$SOURCE" >/dev/null

# The asset build fails quietly when a tool is missing; make sure it ran.
if [ ! -d "$BUILT/public/resources" ] || [ ! -f "$BUILT/vendor/autoload.php" ]; then
    echo "build-image: the built source has no assets or no PHP packages" >&2
    exit 1
fi

# Step 2: the project's own Dockerfile, on the prepared source.
docker build --quiet --platform "$PLATFORM" --target ospos -t "$NAME:$SHA" "$BUILT" >/dev/null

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
