#!/usr/bin/env bash
# Start a disposable Garage (an S3-compatible server) for tests/ObjectStorage and hand its
# address and freshly made keys to the steps that follow. Nothing outlives the runner.
set -euo pipefail

: "${GARAGE_IMAGE:?}" "${RUNNER_TEMP:?}" "${GITHUB_ENV:?}"

key="GK$(openssl rand -hex 16)"
secret="$(openssl rand -hex 32)"
echo "::add-mask::$secret"

cat > "$RUNNER_TEMP/garage.toml" <<TOML
metadata_dir = "/tmp/meta"
data_dir = "/tmp/data"
db_engine = "sqlite"
replication_factor = 1
rpc_bind_addr = "127.0.0.1:3901"
rpc_public_addr = "127.0.0.1:3901"
rpc_secret = "$(openssl rand -hex 32)"

[s3_api]
s3_region = "garage"
api_bind_addr = "0.0.0.0:3900"
TOML

docker run --detach --name garage --publish 127.0.0.1:3900:3900 \
    --volume "$RUNNER_TEMP/garage.toml:/etc/garage.toml:ro" \
    --env GARAGE_DEFAULT_ACCESS_KEY="$key" \
    --env GARAGE_DEFAULT_SECRET_KEY="$secret" \
    --env GARAGE_DEFAULT_BUCKET=svc-request-files-test \
    "$GARAGE_IMAGE" /garage server --single-node --default-bucket

# It answers an unsigned request with 403 once it is serving.
for _ in $(seq 1 60); do
    if [ "$(curl --silent --output /dev/null --write-out '%{http_code}' http://127.0.0.1:3900/ || true)" = 403 ]; then
        {
            echo "SVC_TEST_S3_ENDPOINT=http://127.0.0.1:3900"
            echo "SVC_TEST_S3_REGION=garage"
            echo "SVC_TEST_S3_BUCKET=svc-request-files-test"
            echo "SVC_TEST_S3_KEY=$key"
            echo "SVC_TEST_S3_SECRET=$secret"
        } >> "$GITHUB_ENV"
        exit 0
    fi
    sleep 1
done

echo "::error::Garage did not start."
docker logs garage
exit 1
