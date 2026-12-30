#!/bin/sh
set -eu
umask 022
cd /work

record_peak() {
    if test -r /sys/fs/cgroup/memory.peak; then
        cat /sys/fs/cgroup/memory.peak > /work/build-peak-bytes || true
    elif test -r /sys/fs/cgroup/memory/memory.max_usage_in_bytes; then
        cat /sys/fs/cgroup/memory/memory.max_usage_in_bytes > /work/build-peak-bytes || true
    fi
}
trap record_peak EXIT

test -s /work/map.osm.pbf
valhalla_build_config \
    --mjolnir-tile-dir /work/tiles \
    --mjolnir-tile-extract /work/valhalla_tiles.tar \
    --mjolnir-concurrency 1 \
    --mjolnir-admin /work/admins.sqlite \
    --mjolnir-timezone /work/timezones.sqlite > /work/build.json
valhalla_build_admins --config /work/build.json /work/map.osm.pbf
valhalla_build_tiles -c /work/build.json -e build /work/map.osm.pbf
valhalla_build_tiles -c /work/build.json -s enhance /work/map.osm.pbf
valhalla_build_extract -c /work/build.json -v
test -s /work/valhalla_tiles.tar
test -s /work/admins.sqlite

mkdir /work/ready
valhalla_build_config \
    --mjolnir-tile-dir /data/tiles \
    --mjolnir-tile-extract /data/valhalla_tiles.tar \
    --mjolnir-admin /data/admins.sqlite \
    --mjolnir-timezone /data/timezones.sqlite \
    --mjolnir-traffic-extract '' \
    --mjolnir-max-cache-size 134217728 \
    --loki-actions route,status \
    --logging-type '' > /work/ready/valhalla.json
mv /work/valhalla_tiles.tar /work/admins.sqlite /work/ready/
chmod 644 /work/ready/valhalla.json /work/ready/valhalla_tiles.tar /work/ready/admins.sqlite
