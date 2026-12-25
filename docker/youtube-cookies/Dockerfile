FROM mcr.microsoft.com/playwright:v1.66.1-noble

ARG HOST_UID=1000
ARG HOST_GID=1000

ENV PLAYWRIGHT_BROWSERS_PATH=/ms-playwright \
    HOME=/home/cookies \
    COOKIES_FILE=/var/www/html/storage/app/cookies.txt \
    STATUS_FILE=/var/www/html/storage/app/youtube-cookies-status.json \
    PROFILE_DIR=/profile \
    REFRESH_INTERVAL=3600 \
    LOGIN_POLL=15 \
    VNC_PORT=6080

RUN apt-get -o APT::Update::Error-Mode=any -o Acquire::Retries=1 \
        -o Acquire::http::Timeout=20 -o Acquire::https::Timeout=20 update \
    && apt-get install -y --no-install-recommends \
        xvfb \
        x11vnc \
        novnc \
        websockify \
        openbox \
        ca-certificates \
        curl \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

RUN mkdir -p /profile /home/cookies /app \
    && chown -R "${HOST_UID}:${HOST_GID}" /profile /home/cookies

WORKDIR /app

COPY package.json /app/package.json
RUN npm install --omit=dev --no-audit --no-fund

COPY cookies.mjs refresh.mjs entrypoint.sh /app/
RUN chmod +x /app/entrypoint.sh

EXPOSE 6080

ENTRYPOINT ["/app/entrypoint.sh"]
