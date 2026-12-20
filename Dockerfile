FROM node:20-slim AS frontend

WORKDIR /app/frontend

# Install deps first so this layer is cached until package*.json change.
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci --no-audit --no-fund

COPY frontend/ ./
# The docker configuration calls the API on the page's own origin, which here is Flask.
RUN npx ng build --configuration docker
# Output: /app/frontend/dist/smell-risk-dashboard/browser

# ---------------------------------------------------------------------------
# Stage 2: Flask API + built frontend
# ---------------------------------------------------------------------------
# Python 3.13 matches CI and the training stack (numpy 2.5.x needs >=3.12, D9.4).
FROM python:3.13-slim AS runtime

ENV PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    PIP_NO_CACHE_DIR=1 \
    PIP_DISABLE_PIP_VERSION_CHECK=1 \
    FRONTEND_DIR=/app/frontend

# xgboost needs the OpenMP runtime, which the slim image does not ship.
RUN apt-get update \
    && apt-get install -y --no-install-recommends libgomp1 \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app/backend

# Same pinned requirements as CI, so model.joblib deserializes (CLAUDE.md rule 6).
COPY backend/requirements.txt ./
RUN pip install -r requirements.txt

COPY backend/ ./
COPY --from=frontend /app/frontend/dist/smell-risk-dashboard/browser /app/frontend

# Run as an unprivileged user.
RUN useradd --create-home --uid 10001 appuser \
    && chown -R appuser:appuser /app
USER appuser

EXPOSE 5000

HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
    CMD python -c "import urllib.request,sys; sys.exit(0 if urllib.request.urlopen('http://127.0.0.1:5000/api/health', timeout=4).status == 200 else 1)"

# 2 workers: each loads the ~3 MB model once at startup.
CMD ["gunicorn", "--bind", "0.0.0.0:5000", "--workers", "2", "--timeout", "60", "--access-logfile", "-", "app:app"]
