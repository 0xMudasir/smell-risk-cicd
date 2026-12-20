# Web app: the Angular build served by nginx, which also proxies /api to the PHP API.
# Build context: frontend/

# ---- Stage 1: build ----
FROM node:22-slim AS build
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY . .
# CI passes these so the top bar shows which commit is running.
ARG BUILD_SHA=local
ARG BUILD_RUN=0
ARG BUILD_TIME=
RUN printf "export const buildInfo = { sha: '%s', runNumber: %s, builtAt: '%s' };\n" \
        "$BUILD_SHA" "$BUILD_RUN" "$BUILD_TIME" > src/environments/build-info.ts \
    && npx ng build --configuration docker

# ---- Stage 2: runtime ----
FROM nginx:1.30.9
COPY nginx.conf /etc/nginx/conf.d/default.conf
COPY --from=build /app/dist/smell-risk-dashboard/browser /usr/share/nginx/html

EXPOSE 80
HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --start-interval=1s --retries=3 \
    CMD ["curl", "-fsS", "-o", "/dev/null", "http://127.0.0.1/"]
