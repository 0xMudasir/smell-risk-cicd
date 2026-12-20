# PHP API

The public REST API of the Smell Risk Dashboard (PHP 8.4, Slim 4). It validates input,
calls the Python ML service, stores the prediction history in SQLite and handles CORS.

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/health` | API, ML service and database status. 503 when the model is unreachable |
| GET | `/api/model-info` | Model card |
| GET | `/api/schema` | Feature list, cached for 10 minutes |
| POST | `/api/predict` | One prediction, stored in the history |
| POST | `/api/predict/batch` | CSV upload (5 MB, 5,000 rows at most), stored as one history row |
| GET | `/api/history?limit=20` | Latest predictions, limit 1 to 100 |
| GET | `/api/stats` | Entities scored, in total and per risk tier |

`api.http` has an example of each. Settings are the variables in the root `.env.example`.

## Run without installing PHP

Run these from the repository root, with the ML service already running
(`python backend/app.py`):

```powershell
docker run --rm -v "${PWD}/php-api:/app" -w /app composer:2 composer install
docker run --rm -p 8000:8000 -v "${PWD}/php-api:/app" -w /app `
  -e ML_SERVICE_URL=http://host.docker.internal:5000 -e HISTORY_DB_PATH=/tmp/history.sqlite `
  php:8.4-cli php -c docker/php.ini -S 0.0.0.0:8000 -t public
```

## Tests

```powershell
docker run --rm -v "${PWD}/php-api:/app" -w /app php:8.4-cli vendor/bin/phpunit
docker run --rm -v "${PWD}/php-api:/app" -w /app php:8.4-cli vendor/bin/phpcs
.\scripts\cors-check.ps1
```
