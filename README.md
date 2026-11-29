# MySpeedPuzzling.com

Website of the Czech Speed Puzzling community.

## Installation

Everything runs in Docker. To run the application, simply run:
```
docker compose up
```

The database is Postgres 18.7. A checkout that still has its data in the old Postgres 16 volume copies it over once
with `tools/migrate-local-postgres-to-18.sh` (see the head of the script; the old volume is left as it was).

- Website: `localhost:8080`
- Adminer: `localhost:8000` (driver is postgres, user `postgres`, password `postgres`)
- Garage (S3 object storage): `localhost:19000`, bucket `puzzle` (access key `speedpuzzling`, secret `speedpuzzling-local-dev`) - no web console; `docker compose exec garage /garage bucket info puzzle`
- Images (thumbnails and originals through imgproxy, like production): `localhost:19100`

Object storage was MinIO until 2026-11. A checkout that still has its data in `.docker-data/minio-data` copies it into
Garage once with `tools/migrate-local-minio-to-garage.sh` (see the head of the script; the old data is left as it was).
