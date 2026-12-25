# SoundCloud / YouTube / TikTok / Universal media Telegram bot

Laravel 13, PHP 8.3, PostgreSQL, Redis, FFmpeg и yt-dlp.
Бот скачивает SoundCloud, YouTube, TikTok и медиа с других площадок, которые
поддерживает yt-dlp: Instagram, X (Twitter), Facebook, VK, Reddit, Vimeo, Twitch,
Pinterest и тысячи других экстракторов. Ссылку можно отправить в личные сообщения
или использовать в inline-режиме (`@bot ссылка`). Для обычных ссылок доступны
выбор видеоформата и извлечение MP3; для inline — результаты «Скачать медиа» и
«Скачать аудио (MP3)».

Ограничения: файл должен быть публичным (для закрытых страниц нужны cookies),
итоговый размер — до 50 МБ (`YTDLP_MAX_BYTES`), DRM-защита не обходится.
Плейлисты и профили SoundCloud скачиваются по ссылке в личных сообщениях
отдельными треками (по умолчанию до 50 треков в плейлисте,
`YTDLP_PLAYLIST_MAX_TRACKS`, и до 100 треков профиля, `YTDLP_PROFILE_MAX_TRACKS`):
бот сначала показывает rich-карточку с кнопкой подтверждения, а затем в одном
сообщении обновляет прогресс-бар и добавляет загруженные треки прямо в
rich-сообщение как аудио-блоки. Уже загруженные треки переиспользуются из кэша
Telegram (`file_id`) по `soundcloud_id`, без повторного скачивания и без запроса
метаданных yt-dlp.
Кастомные emoji в сообщениях требуют Telegram Premium у владельца бота
(`TELEGRAM_CUSTOM_EMOJI`); остальные плейлисты не скачиваются целиком
(`--no-playlist`). TikTok-фотоальбомы и поиск
TikTok по названию не поддерживаются. Доступность зависит от региона сервера,
IP и ограничений площадки.

## Деплой через Docker Compose

Нужны Linux-сервер, Git, Docker Engine с Compose v2 и домен с HTTPS.
Команды выполняются из корня репозитория. HTTPS завершается на внешнем
reverse proxy, который направляет запросы на порт NGINX_HTTP (например, 8080).

1. Подготовить окружение:

   ```bash
   cp .env.example .env
   cp docker/.env.example docker/.env
   mkdir -p storage/app/tmp storage/framework/cache storage/framework/sessions storage/framework/views bootstrap/cache docker/ytdlp
   chmod 700 docker/ytdlp
   ```

   В `docker/.env` указать HOST_UID/HOST_GID владельца файлов (`id -u`, `id -g`),
   POSTGRES_USER, POSTGRES_PASSWORD, POSTGRES_DB и NGINX_HTTP.
   STORAGE_APP по умолчанию указывает на корень проекта относительно `docker/`.
   Каталог `docker/ytdlp` — отдельный bind mount для управляемого бинарника
   yt-dlp: он записывается только контейнерами `setup` и `scheduler` и
   подключается read-only в `fpm`, `queue`, `downloads`.

   В `.env` заполнить:

   ```dotenv
   APP_NAME=ScdlBot
   APP_ENV=production
   APP_DEBUG=false
   APP_URL=https://bot.example.com
   APP_TIMEZONE=UTC
   DB_CONNECTION=pgsql
   DB_HOST=postgres
   DB_PORT=5432
   DB_DATABASE=scdl
   DB_USERNAME=scdl
   DB_PASSWORD=replace-with-docker-postgres-password
   REDIS_HOST=redis
   CACHE_STORE=redis
   QUEUE_CONNECTION=redis
   REDIS_QUEUE_RETRY_AFTER=1020
   DB_QUEUE_RETRY_AFTER=1020
   TELEPATH_TOKEN=replace-with-botfather-token
   TELEPATH_WEBHOOK_SECRET=replace-with-random-secret
   TELEPATH_USERNAME=your_bot
   TELEPATH_STORAGE_CHAT_ID=replace-with-storage-chat-id
   YTDLP_AUTO_UPDATE=true
   # YTDLP_UPDATE_CRON="17 */6 * * *"
   # YTDLP_GITHUB_TOKEN=
   # Optional: managed cookie refresher writes storage/app/cookies.txt automatically.
   # YTDLP_COOKIES_FILE=/var/www/html/storage/app/cookies.txt
   ```

   Бот должен иметь право отправлять сообщения в TELEPATH_STORAGE_CHAT_ID
   (хранилище файлов для inline-режима). В BotFather включить inline mode.
   Для отчётов об ошибках можно заполнить TELEPATH_CHAT_ID_FALLBACK.

2. Собрать контейнеры и подготовить приложение:

   ```bash
   docker compose --env-file docker/.env -f docker/compose.yaml build
   docker compose --env-file docker/.env -f docker/compose.yaml up -d postgres redis ytdlp-pot youtube-cookies
   docker compose --env-file docker/.env -f docker/compose.yaml run --rm --entrypoint bash setup -c 'composer install --no-dev --no-interaction --optimize-autoloader && php artisan key:generate'
   docker compose --env-file docker/.env -f docker/compose.yaml run --rm setup
   docker compose --env-file docker/.env -f docker/compose.yaml run --rm --entrypoint php setup artisan storage:link
   docker compose --env-file docker/.env -f docker/compose.yaml up -d fpm nginx queue downloads scheduler ytdlp-pot youtube-cookies
   ```

   Compose содержит healthcheck для PostgreSQL и Redis, поэтому `fpm`, `queue`, `downloads`, `scheduler` и `setup` ждут готовности зависимостей (ошибки `getaddrinfo for redis failed` при старте больше не появляются). Перед setup при необходимости дождаться готовности PostgreSQL (`docker compose ... logs postgres`).
   Setup устанавливает зависимости, собирает assets, выполняет миграции и кэширование,
   а также пытается автоматически установить свежий yt-dlp (ошибка сети не блокирует
   запуск — останется предыдущий/системный бинарник). Файлы storage и
   bootstrap/cache должны быть доступны на запись HOST_UID/HOST_GID.

   **Однократный вход в YouTube для автообновления cookies.**
   Контейнер `youtube-cookies` держит постоянный Chromium-профиль (volume
   `youtube-cookies-profile`) и раз в час сам экспортирует свежие cookies в
   `storage/app/cookies.txt`. При первом запуске (и если Google позже попросит
   войти снова) нужно один раз войти вручную через noVNC. Порт noVNC по
   умолчанию опубликован только на `127.0.0.1:6080`, поэтому откройте SSH-туннель:

   ```bash
   ssh -L 6080:127.0.0.1:6080 user@your-server
   ```

   Затем откройте `http://127.0.0.1:6080/vnc.html`, войдите в YouTube отдельным
   (burner) Google-аккаунтом и не закрывайте окно входа до редиректа на YouTube.
   В логах `docker compose ... logs -f youtube-cookies` появится
   `Exported ... YouTube cookies ...`, после чего файл `storage/app/cookies.txt`
   начнёт использоваться автоматически (явно задавать `YTDLP_COOKIES_FILE` не
   обязательно). Не используйте этот же Google-аккаунт на других устройствах:
   Google ротирует сессию, и одна из копий перестаёт работать. Пароль и 2FA не
   хранятся в контейнере; вход намеренно ручной, чтобы Google не блокировал
   автоматический логин. Если сессия когда-нибудь истечёт, в статусе появится
   `waiting_for_login` — повторите вход через тот же noVNC. Проверить состояние:
   `docker compose ... exec fpm php artisan ytdlp:status`. В обычном режиме
   refresher работает на облегчённом headless Chromium, а для входа сам
   переключается на полноценный Chromium с окном noVNC и после экспорта
   возвращается обратно в headless-режим.

3. Настроить HTTPS reverse proxy и зарегистрировать webhook:

   ```bash
   docker compose --env-file docker/.env -f docker/compose.yaml exec fpm php artisan telegram:webhook
   docker compose --env-file docker/.env -f docker/compose.yaml exec fpm php artisan telepath:hook:status
   ```

   Webhook: `https://bot.example.com/api/webhook`. Проверить `/up`, `/start`,
   SoundCloud, YouTube, TikTok и, например, Instagram ссылками. Не запускать polling
   одновременно с webhook.

## Поддерживаемые медиа и cookies

- **YouTube** (видео и Shorts): выбор разрешения/MP3 в личных сообщениях и inline.
  Для видео с несколькими аудиодорожками по умолчанию выбирается оригинальная
  дорожка, а в личном чате кнопка языка позволяет переключиться на другую
  доступную дорожку.
- **SoundCloud**: треки, плейлисты, профили, поиск и 30-секундное превью в inline.
- **TikTok**: видео по обычной или короткой ссылке в личных сообщениях и inline.
- **Все остальные экстракторы yt-dlp** (Instagram Reels/посты, X/Twitter,
  Facebook, VK, Reddit, Vimeo, Twitch, Pinterest, LinkedIn и т.д.):
  в личных сообщениях бот показывает кнопки доступных форматов (до 50 МБ) и
  «Аудио (MP3)»; в inline возвращает «Скачать медиа» и «Скачать аудио (MP3)».
  Если экстрактор отдаёт изображение как формат, оно отправляется как фото.
- **Cookies для закрытого контента / YouTube**: сервис `youtube-cookies`
  (headless Chromium + noVNC) сам поддерживает авторизованную сессию YouTube и
  периодически (по умолчанию раз в час) атомарно обновляет
  `storage/app/cookies.txt`; старый файл не перезаписывается, если сессия не
  авторизована. Укажите `YOUTUBE_COOKIES_REFRESH_INTERVAL` (секунды) или
  `YOUTUBE_COOKIES_VNC_PORT` в `docker/.env`. Приложение копирует общий файл во
  временный файл на каждый вызов yt-dlp и удаляет после процесса, поэтому
  параллельные воркеры не портят общий cookie jar. Файл подхватывается
  автоматически; `YTDLP_COOKIES_FILE` нужен только если вы хотите использовать
  другой путь или обычный ручной экспорт Netscape cookies (например, для других
  площадок). Используйте отдельный Google-аккаунт: возможна блокировка аккаунта
  площадкой. Профиль браузера и cookies — секреты: не публикуйте noVNC в интернет
  без пароля/туннеля.
- **Impersonation**: в образе установлен `curl_cffi`, поэтому Instagram/TikTok и
  сайты с TLS-фингерпринтом работают без глобального `--impersonate`. При
  необходимости можно задать `YTDLP_GENERIC_IMPERSONATE="safari,chrome"` (добавит
  `generic:impersonate=...` только для generic-экстрактора) или
  `YTDLP_IMPERSONATE=chrome` (глобально, может замедлить загрузку).
- **Прокси и регион**: `YTDLP_PROXY=socks5://user:pass@host:1080`,
  при необходимости `YTDLP_XFF=US` (работает только для площадок, уважающих
  X-Forwarded-For; реальный geo-block требует proxy в нужном регионе).
- **Extractor args**: `YTDLP_EXTRACTOR_ARGS` — значения через `|`, например
  `youtube:player_client=default,-tv_samsung|twitter:api=legacy|instagram:app_id=web`.
  Не задавайте постоянный список YouTube-клиентов без проверки: yt-dlp меняет их
  почти в каждом релизе.
- **PO Token для YouTube**: в образ установлен `bgutil-ytdlp-pot-provider`, а в
  Compose добавлен сервис `ytdlp-pot` (`brainicism/bgutil-ytdlp-pot-provider:2.0.2`,
  только внутренняя сеть backend). PHP-сервисы получают
  `YTDLP_POT_PROVIDER_URL=http://ytdlp-pot:4416`; значение можно переопределить
  в `docker/.env`, а пустое значение (`YTDLP_POT_PROVIDER_URL=`) отключает
  аргумент. yt-dlp передаёт `--extractor-args "youtubepot-bgutilhttp:base_url=..."`.
  Это помогает при «Sign in to confirm you're not a bot»/403 на datacenter IP;
  полностью не заменяет cookies и чистый IP. Проверить можно по verbose-логу
  yt-dlp: `PO Token Providers: bgutil:http-2.0.2` и строке
  `Generating a gvs PO Token`. Если сервис не нужен, уберите `ytdlp-pot` из
  compose и установите `YTDLP_POT_PROVIDER_URL=` в `docker/.env`.

## Обновление приложения

Сохранить резервную копию PostgreSQL и `.env`, затем получить новую версию кода.
Остановить `queue downloads scheduler`, повторить build и `run --rm setup`, затем
`up -d --force-recreate fpm nginx queue downloads scheduler ytdlp-pot youtube-cookies`. Для отката
восстановить код, образ и совместимую резервную копию БД; миграции автоматически
не откатываются. Хранить резервные копии вне сервера. Не удалять каталог данных
PostgreSQL.

Логи: `docker compose --env-file docker/.env -f docker/compose.yaml logs --tail=100 queue downloads scheduler ytdlp-pot`.
Ошибочные задания: `exec fpm php artisan queue:failed` с тем же compose-префиксом.

## Автообновление yt-dlp

- Контейнер `scheduler` запускает Laravel Scheduler (`php artisan schedule:work
  --whisper`), который выполняет `ytdlp:update` по cron-выражению
  `YTDLP_UPDATE_CRON` (по умолчанию `17 */6 * * *`, 4 раза в сутки, в
  `APP_TIMEZONE`, по умолчанию UTC). Это контейнерный аналог cron; вне Docker
  можно добавить системный cron: `* * * * * cd /var/www/html && php artisan schedule:run >> /dev/null 2>&1`.
- Команда идемпотентна: запрашивает последний stable-релиз через GitHub API,
  сравнивает с версией установленного бинарника и пропускает скачивание, если
  версия уже актуальна. Поддерживаются `--check` (только проверить) и `--force`.
- Скачивается официальный `yt-dlp` и `SHA2-256SUMS`, проверяется SHA-256,
  запускается `--version` и сверяется с тегом релиза. Только после этого файл
  атомарно заменяется в `/var/lib/ytdlp/yt-dlp`; предыдущая версия сохраняется в
  `/var/lib/ytdlp/yt-dlp.previous`, метаданные — в `yt-dlp.json`.
- Блокировка — `flock` на файле в managed-каталоге, временные файлы уникальны
  для каждого запуска, ошибки не повреждают рабочий бинарник. `setup`/деплой
  также запускает `ytdlp:update` (best-effort), поэтому свежий сервер не ждёт
  первого запуска по расписанию.
- Managed-бинарник лежит вне кода приложения: каталог `docker/ytdlp` (на сервере
  создаётся deploy-скриптом с правами `700`) монтируется как `/var/lib/ytdlp`.
  В `scheduler`/`setup` он read-write, в `fpm`/`queue`/`downloads` — read-only.
  Бинарник проверяется на symlink, executable-бит и отсутствие group/world-write.
- Ручные команды:

  ```bash
  docker compose --env-file docker/.env -f docker/compose.yaml exec scheduler php artisan ytdlp:update --check
  docker compose --env-file docker/.env -f docker/compose.yaml exec scheduler php artisan ytdlp:update
  docker compose --env-file docker/.env -f docker/compose.yaml exec scheduler php artisan ytdlp:status --json
  ```

  В `docker/dc` та же операция: `./dc prod ytdlp` (не запускайте обновление
  вручную от root — иначе файлы станут недоступны для записи scheduler).
- Отключение: `YTDLP_AUTO_UPDATE=false`, затем пересоздать конфиг
  (`run --rm setup` или `php artisan config:cache`) — `config('ytdlp.auto_update')`
  читается из кэша конфигурации. Откат: скопировать `yt-dlp.previous` в `yt-dlp`
  (или удалить managed-файл, чтобы использовался системный `YTDLP_BINARY`).
- Для GitHub API можно задать `YTDLP_GITHUB_TOKEN` (избегает лимита 60 запросов/час
  без авторизации); можно сменить репозиторий релизов через
  `YTDLP_UPDATE_REPOSITORY`, но по умолчанию используется `yt-dlp/yt-dlp`.
- Зависимости Python/Deno/FFmpeg обновляются пересборкой образа; managed-бинарник
  использует Python venv образа (`/opt/venv/bin/python3`, `curl_cffi`).

## Оптимизация и стабильность yt-dlp

Все вызовы идут через `App\Services\YtDlp\YtDlpClient` с едиными флагами:

- `--ignore-config`, общий `--cache-dir storage/app/yt-dlp-cache` (и `DENO_DIR`
  внутри него), `--color never`;
- `--socket-timeout 20`, `--retries 5`, `--fragment-retries 5`,
  `--extractor-retries 2`, `--file-access-retries 3`,
  экспоненциальные паузы `http:exp=2:60|fragment:exp=1:15|extractor:exp=3:60`;
- `--concurrent-fragments 4` только для фрагментированных DASH/HLS (не стоит
  поднимать без нужды — растёт риск 429);
- `--no-remote-components` (EJS уже установлен в образе, лишние загрузки из сети
  запрещены), Deno включён по умолчанию; при необходимости `YTDLP_JS_RUNTIMES`.
- `--max-filesize` (плюс жёсткая проверка размера после скачивания: yt-dlp не
  всегда знает размер заранее, особенно для HLS/combined);
- `--no-playlist` для одиночных ссылок (плейлисты SoundCloud обрабатываются
  отдельным резолвером и очередью треков), `--` перед пользовательским URL
  (защита от подмены аргументов),
  `-P` в уникальный временный каталог на задачу (`storage/app/generic/<uuid>`,
  `storage/app/tiktok/<uuid>`), гарантированная очистка в `finally`;
- аудио: `-x --audio-format mp3 --audio-quality 0 --add-metadata`; видео:
  `--merge-output-format mp4` без перекодирования; для YouTube/TikTok — только
  remux/merge, не recode;
- cookies копируются во временный файл на процесс; `DENO_DIR` и `XDG_CACHE_HOME`
  указывают в общий кэш; в `[www]` FPM явно `clear_env = no`, чтобы PATH с venv,
  Deno и ffmpeg был доступен воркерам.

Дополнительно для стабильности:

- Telegram HTTP-транспорт имеет connect/timeout (5/30 с, загрузка файлов 180 с),
  inline-ответы ограничены общим бюджетом 8 с; прогресс-апдейты Telegram
  обёрнуты в try/catch и не могут прервать скачивание;
- дедупликация `update_id` вебхука (10 минут) и блокировки по формату/URL не дают
  повторным нажатиям и ретраям Telegram запускать параллельные загрузки;
- задания скачивания не оборачивают сетевые операции в DB-транзакции; сеть и
  Telegram-загрузка выполняются до короткой транзакции записи метаданных;
- очередь: download-jobs — 900 с, `PullMetadataJob` — 240 с,
  `PrepareGenericMediaJob` — 180 с, worker timeout 960 с, `retry_after=1020` с,
  `--max-jobs=100 --max-time=3600 --memory=256`; `downloads` — отдельный воркер;
  блокировки по URL/формату живут 1050 с и при занятости показывают пользователю
  статус «уже скачивается», а не зависшую надпись; устаревшие Telegram `file_id`
  сбрасываются и загрузка повторяется;
- SoundCloud inline-поиск ускорен: вместо `yt-dlp scsearch` (7–11 с из-за
  HEAD-проверок обложек по каждому треку) используется SoundCloud API v2
  (`/search/tracks`, ~0.9 с warm / ~1.8 с cold); `client_id` скрапится с сайта и
  кэшируется на 12 часов (можно задать `SOUNDCLOUD_CLIENT_ID`), результаты — на
  5 минут; при сбое API есть fallback на прежний yt-dlp-поиск.
- `media:cleanup` запускается ежечасно по расписанию и удаляет временные файлы и
  каталоги старше `YTDLP_TEMP_TTL_HOURS` (24 ч) в `tmp`, `generic`, `tiktok`,
  `public/youtube`, `public/soundcloud`, `hls`, не трогая активные загрузки;
- удалён по-строчный лог каждого прогресс-события (был лишний I/O); логи Docker
  ограничены `10m × 3`, FPM `display_errors=off`;
- пользовательские URL проверяются до запуска yt-dlp: только http/https,
  порты 80/443, запрет credentials/localhost/private/reserved/CGNAT/TEST-NET/
  multicast/IPv6 special-range IP и private DNS-ответов; DNS-проверка выполняется
  в фоновом job, а не в webhook (быстрый inline-ответ). Это снижает SSRF-риск,
  но не заменяет egress firewall/прокси, запрещающий контейнерам ходить в
  приватные сети (yt-dlp сам следует редиректам и загружает встроенные URL);
  Nginx закрывает `/storage/`, `/tests/`, `/database/`, `/resources/`, dotfiles
  через `^~` до regex-статики.

Настройки можно переопределить через `.env`:
`YTDLP_MAX_BYTES`, `YTDLP_SOCKET_TIMEOUT`, `YTDLP_RETRIES`,
`YTDLP_FRAGMENT_RETRIES`, `YTDLP_EXTRACTOR_RETRIES`, `YTDLP_CONCURRENT_FRAGMENTS`,
`YTDLP_RETRY_SLEEP`, `YTDLP_PROXY`, `YTDLP_COOKIES_FILE`, `YTDLP_XFF`,
`YTDLP_EXTRACTOR_ARGS`, `YTDLP_GENERIC_IMPERSONATE`, `YTDLP_IMPERSONATE`,
`YTDLP_JS_RUNTIMES`, `YTDLP_REMOTE_COMPONENTS`, `YTDLP_POT_PROVIDER_URL`,
`YTDLP_TEMP_TTL_HOURS`. Подробнее и источники — в
[docs/yt-dlp.md](docs/yt-dlp.md).

## Версии зависимостей

- Backend: Laravel 13.48, PHP 8.3+, Telepath 1.1.0, phptg/bot-api 0.25,
  Spatie Laravel Data 4.24.1, Pest 4.7, PHPUnit 12.5, PHPStan 2.4 / Larastan 3.16.
- Frontend: Vite 8.4.5, Laravel Vite Plugin 3.2.1, Tailwind CSS и
  `@tailwindcss/vite` 4.3.5, Axios 1.22, Concurrently 10.1. Требуется Node 22+
  (в Docker используется Node 24).
- Для Laravel 13 в `config/cache.php` задан allow-list `serializable_classes`
  для кэшируемых DTO, а в `bootstrap/app.php` используется
  `preventRequestForgery()`. В `config/telepath.php` добавлены настройки
  Telepath 1.1: `store`, `log_api_calls`, `http.*`, `async_*`; новые
  HTTP-таймауты по умолчанию 30/120/5 с, `TELEPATH_CACHE_STORE=file`.

## Проверки

```bash
composer install
php artisan test
vendor/bin/pint --test
vendor/bin/phpstan analyse --memory-limit=1G
```

Тесты загрузчиков используют подмену процессов и HTTP: они не скачивают реальные
видео. Перед релизом стоит вручную проверить реальные публичные ссылки
(YouTube, Instagram, TikTok, SoundCloud, X) из региона VPS.

Деплой из GitHub: [инструкция по GitHub Actions](docs/github-actions-deploy.md).

Webhook требует TELEPATH_WEBHOOK_SECRET. После изменения секрета выполнить config:cache
и `php artisan telegram:webhook`. Эта команда регистрирует наш `/api/webhook`: inline обрабатывается сразу в HTTP-запросе, без очереди.
Telepath 1.1 также регистрирует `/telepath/webhook`, но и он защищён проверкой
секрета и не допускает пустой секрет. Команда `telepath:hook:set` не нужна для
работы нашего webhook.

Проверка рисков и диагностика audio preview: [review-and-preview.md](docs/review-and-preview.md).
При запуске вне Docker нужен worker `--queue=downloads --sleep=0 --timeout=960`
с `retry_after=1020` и `block_for=5`.

## Inline и несколько пользователей

Поиск выполняется непосредственно в webhook, параллельно через PHP-FPM.
В очередь `downloads` попадают только загрузка и подготовка файлов. Scheduler
занимается обновлением yt-dlp и уборкой, в обработке поиска он не участвует.

Новый запрос пользователя отменяет незавершённый старый поиск этого пользователя.
Для других пользователей состояние независимо. Запросы короче 3 символов
(кроме пустой истории) не запускают поиск. Холодный поиск ограничен 4 секундами,
ответ Telegram — 2 секундами с одной повторной попыткой при сетевой ошибке,
общий бюджет inline — 8 секунд. При слишком медленном источнике возвращается
пустой результат; это не обещание мгновенного поиска на стороне SoundCloud.
Результаты поиска кэшируются 60 секунд. Кэш yt-dlp хранится в `storage/app/yt-dlp-cache`.

Основной FPM-пул: `FPM_WEB_WORKERS=12` (docker/.env), порт 9000.
Превью: отдельный пул на 9001, максимум 2 процесса. Нельзя обновлять только Nginx:
новый маршрут превью требует нового FPM-конфига и пересборки PHP-образа.
Число HTTP-воркеров подбирать по памяти и замерам нагрузки.
Загрузчик Redis использует blocking pop и `--sleep=0` без периодической задержки polling.
