# syntax=docker/dockerfile:1.7
# HallVision web: builds the Vue SPA/PWA and serves it with nginx together with the reverse proxy for the API and
# Reverb (infra/nginx/hallvision.conf).  Build context: the REPOSITORY ROOT
#   docker build -f web/Dockerfile -t hallvision/web:1.0.0 \
#     --build-arg VITE_REVERB_APP_KEY=... --build-arg VITE_REVERB_HOST=app.example.com --build-arg VITE_REVERB_PORT=443 \
#     --build-arg VITE_REVERB_SCHEME=https --build-arg VITE_VAPID_PUBLIC_KEY=... .
FROM node:22-alpine AS build
WORKDIR /app
COPY web/package.json web/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY web/ ./
# Public (non-secret) client settings are baked into the bundle at build time
ARG VITE_API_URL=
ARG VITE_REVERB_APP_KEY=
ARG VITE_REVERB_HOST=
ARG VITE_REVERB_PORT=443
ARG VITE_REVERB_SCHEME=https
ARG VITE_VAPID_PUBLIC_KEY=
ENV VITE_API_URL=$VITE_API_URL VITE_REVERB_APP_KEY=$VITE_REVERB_APP_KEY VITE_REVERB_HOST=$VITE_REVERB_HOST \
    VITE_REVERB_PORT=$VITE_REVERB_PORT VITE_REVERB_SCHEME=$VITE_REVERB_SCHEME VITE_VAPID_PUBLIC_KEY=$VITE_VAPID_PUBLIC_KEY
RUN npm run build

FROM nginx:1.27-alpine
# the plain-HTTP server only redirects to HTTPS (self-signed certificates are fine for the local check)
RUN rm -f /etc/nginx/conf.d/default.conf
COPY infra/nginx/hallvision.conf /etc/nginx/conf.d/hallvision.conf
COPY --from=build /app/dist /var/www/web
EXPOSE 80 443
HEALTHCHECK --interval=30s --timeout=5s --retries=3 CMD wget -q --spider --no-check-certificate https://127.0.0.1/ || exit 1
