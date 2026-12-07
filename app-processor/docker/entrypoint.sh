#!/bin/sh
# Supervise php-fpm + nginx as one unit: if either dies, exit non-zero so
# Docker / Cloud Run restarts the container instead of serving 502s.
set -eu

# /tmp may be an empty tmpfs (read-only root filesystem in compose).
mkdir -p /tmp/nginx

php-fpm --nodaemonize --force-stderr &
FPM_PID=$!
nginx -g 'daemon off;' &
NGINX_PID=$!

term() {
  kill -TERM "$NGINX_PID" "$FPM_PID" 2>/dev/null || true
  wait
  exit 0
}
trap term TERM INT

while kill -0 "$FPM_PID" 2>/dev/null && kill -0 "$NGINX_PID" 2>/dev/null; do
  sleep 2
done
echo '{"severity":"ERROR","message":"php-fpm or nginx exited; stopping container"}' >&2
kill -TERM "$NGINX_PID" "$FPM_PID" 2>/dev/null || true
exit 1
