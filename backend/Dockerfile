# ML service (internal): Flask + gunicorn + the trained XGBoost pipeline.
# Build context: backend/

# ---- Stage 1: collect the pinned wheels ----
FROM python:3.13-slim AS wheels
WORKDIR /build
COPY requirements.txt ./
# The test runner is not needed at run time. XGBoost is fetched without its dependencies: the
# only one scikit-learn does not bring already is a 300+ MB NVIDIA library for multi-GPU
# training (DECISIONS C4.2).
RUN --mount=type=cache,target=/root/.cache/pip \
    grep -v -e '^pytest' -e '^xgboost' requirements.txt > runtime.txt \
    && grep '^xgboost' requirements.txt > xgboost.txt \
    && pip wheel --wheel-dir /wheels -r runtime.txt \
    && pip wheel --wheel-dir /wheels --no-deps -r xgboost.txt

# ---- Stage 2: runtime ----
FROM python:3.13-slim
ENV PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1

# xgboost needs the OpenMP runtime, which the slim image does not ship.
RUN apt-get update \
    && apt-get install -y --no-install-recommends libgomp1 \
    && rm -rf /var/lib/apt/lists/*

# Mounted, not copied, so the wheel files never become part of the image.
RUN --mount=type=bind,from=wheels,source=/wheels,target=/wheels \
    pip install --no-cache-dir --no-index --no-deps /wheels/*.whl

WORKDIR /app
COPY app.py predictor.py ./
COPY model/ model/

RUN useradd --no-create-home --uid 10001 appuser
USER appuser

EXPOSE 5000
HEALTHCHECK --interval=30s --timeout=5s --start-period=60s --start-interval=2s --retries=3 \
    CMD ["python", "-c", "import urllib.request; urllib.request.urlopen('http://127.0.0.1:5000/api/health', timeout=4)"]

CMD ["gunicorn", "--bind", "0.0.0.0:5000", "--workers", "2", "--timeout", "60", "--worker-tmp-dir", "/dev/shm", "app:app"]
