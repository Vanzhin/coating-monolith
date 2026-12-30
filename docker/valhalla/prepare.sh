#!/usr/bin/env bash
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/../.." && pwd)
DATA="$ROOT/.routing-data"
WORK="$DATA/work"
IMAGE='ghcr.io/valhalla/valhalla:3.9.3@sha256:cf618ccafdead96829282acc81a70aa00947c2f28ddcf118f0194acf2fbc7e9d'
URL='https://download.geofabrik.de/russia/ural-fed-district-latest.osm.pbf'

fail() { printf '%s\n' "$*" >&2; exit 1; }

[[ "$ROOT" != "${PROD_DIR_PREFIX:-/var/www}"/* ]] || fail 'Подготовка карты разрешена только локально.'
for tool in docker curl awk df python3; do
    command -v "$tool" >/dev/null || fail "Не найдена команда $tool."
done
if command -v md5sum >/dev/null; then
    checksum() { md5sum "$1" | awk '{print $1}'; }
elif command -v md5 >/dev/null; then
    checksum() { md5 -q "$1"; }
else
    fail 'Нужна команда md5sum или md5.'
fi

[[ -z "${DOCKER_HOST:-}" || -z "${DOCKER_CONTEXT:-}" ]] || fail 'Одновременно заданы DOCKER_HOST и DOCKER_CONTEXT.'
endpoint="${DOCKER_HOST:-$(docker context inspect --format '{{.Endpoints.docker.Host}}')}"
[[ "$endpoint" == unix://* ]] || fail 'Нужен локальный Docker через Unix socket.'
docker info >/dev/null || fail 'Docker недоступен.'
security=$(docker info --format '{{json .SecurityOptions}}')
[[ "$security" != *name=rootless* && "$security" != *name=userns* ]] || fail 'Rootless Docker и user namespace пока не поддерживаются для сборки карты.'
[[ ! -L "$DATA" ]] || fail '.routing-data не должен быть символической ссылкой.'
mkdir -p "$DATA"
available_kb=$(df -Pk "$DATA" | awk 'END {print $4}')
[[ "$available_kb" =~ ^[0-9]+$ ]] && (( available_kb >= 6 * 1024 * 1024 )) || fail 'На разделе .routing-data нужно не менее 6 ГиБ свободного места.'
echo 'Отдельно проверьте свободное место в хранилище Docker, если оно находится на другом разделе.'
mkdir "$DATA/.prepare.lock" 2>/dev/null || fail 'Подготовка уже запущена или осталась блокировка .routing-data/.prepare.lock.'
trap 'rmdir "$DATA/.prepare.lock"' EXIT
[[ ! -e "$DATA/graph" && ! -L "$DATA/graph" ]] || fail 'Граф уже существует; подготовьте новую карту отдельно.'
[[ ! -e "$WORK" ]] || fail 'Осталась предыдущая сборка в .routing-data/work; проверьте её перед повтором.'

docker image inspect "$IMAGE" >/dev/null 2>&1 || docker pull "$IMAGE"
read -r available_mb cgroup_limit cgroup_used < <(docker run --rm --network none --entrypoint /bin/sh "$IMAGE" -c '
    available=$(awk "/^MemAvailable:/ {print int(\$2/1024)}" /proc/meminfo)
    if test -r /sys/fs/cgroup/memory.max && test -r /sys/fs/cgroup/memory.current; then
        limit=$(cat /sys/fs/cgroup/memory.max)
        used=$(cat /sys/fs/cgroup/memory.current)
    elif test -r /sys/fs/cgroup/memory/memory.limit_in_bytes && test -r /sys/fs/cgroup/memory/memory.usage_in_bytes; then
        limit=$(cat /sys/fs/cgroup/memory/memory.limit_in_bytes)
        used=$(cat /sys/fs/cgroup/memory/memory.usage_in_bytes)
    else
        limit=unknown
        used=unknown
    fi
    printf "%s %s %s\n" "$available" "$limit" "$used"
')
[[ "$available_mb" =~ ^[0-9]+$ ]] && (( available_mb >= 3072 )) || fail 'Docker VM: менее 3 ГиБ доступной памяти для сборки.'
if [[ "$cgroup_limit" =~ ^[0-9]+$ && "$cgroup_used" =~ ^[0-9]+$ ]] && (( cgroup_limit < 1125899906842624 )); then
    (( cgroup_limit > cgroup_used && (cgroup_limit - cgroup_used) / 1048576 >= 3072 )) || fail 'В доступной cgroup осталось менее 3 ГиБ памяти.'
fi
echo 'Проверка cgroup не гарантирует видимость ограничений родительской группы; проверьте запас Docker VM.'

mkdir "$WORK"
echo 'Загрузка контрольной суммы и карты УрФО Geofabrik.'
curl_args=(--fail --silent --show-error --location --proto '=https' --proto-redir '=https' --retry 2 --connect-timeout 30)
expected=$(curl "${curl_args[@]}" "$URL.md5" | awk 'NR == 1 {print tolower($1)}')
[[ "$expected" =~ ^[0-9a-f]{32}$ ]] || fail 'Не получена корректная контрольная сумма Geofabrik.'
effective_url=$(curl "${curl_args[@]}" --dump-header "$WORK/source.headers" --write-out '%{url_effective}' "$URL" -o "$WORK/map.osm.pbf.part")
downloaded_utc=$(date -u +%FT%TZ)
actual=$(checksum "$WORK/map.osm.pbf.part")
[[ "$actual" == "$expected" ]] || fail 'Контрольная сумма карты не совпадает; загруженный файл оставлен в work.'
mv "$WORK/map.osm.pbf.part" "$WORK/map.osm.pbf"

echo 'Сборка графа: предел 2 ГиБ и 1 CPU; журнал — .routing-data/work/build.log.'
if ! docker run --rm --network none --memory 2g --memory-swap 2g --cpus 1 \
    --user "$(id -u):$(id -g)" \
    --workdir /work \
    --mount "type=bind,src=$WORK,dst=/work" \
    --mount "type=bind,src=$ROOT/docker/valhalla/build-map.sh,dst=/build-map.sh,readonly" \
    --entrypoint /bin/sh "$IMAGE" /build-map.sh > "$WORK/build.log" 2>&1; then
    tail -n 40 "$WORK/build.log" >&2
    fail 'Сборка не завершилась; результаты оставлены в .routing-data/work.'
fi

test -s "$WORK/ready/valhalla.json"
test -s "$WORK/ready/valhalla_tiles.tar"
test -s "$WORK/ready/admins.sqlite"
{
    printf 'Source: %s\n' "$URL"
    printf 'Effective source: %s\n' "$effective_url"
    printf 'HTTP Last-Modified: %s\n' "$(awk 'tolower($0) ~ /^last-modified:/ {sub(/^[^:]*:[[:space:]]*/, ""); gsub(/\r/, ""); last=$0} END {print last ? last : "not provided"}' "$WORK/source.headers")"
    printf 'MD5: %s\n' "$actual"
    printf 'Downloaded UTC: %s\n' "$downloaded_utc"
    printf 'Built UTC: %s\n' "$(date -u +%FT%TZ)"
    printf 'Image: %s\n' "$IMAGE"
} > "$WORK/ready/source.txt"
version_dir=$(mktemp -d "$DATA/graph.XXXXXXXX")
mv "$WORK/ready" "$version_dir/data"
if ! python3 - "$version_dir/data" "$DATA/graph" <<'PY'
import os
import sys

source, target = sys.argv[1:]
os.symlink(os.path.relpath(source, os.path.dirname(target)), target)
PY
then
    fail "Не удалось опубликовать graph без замены существующего пути; граф сохранён в $version_dir/data."
fi
echo 'Граф готов:'
du -sh "$version_dir/data"
