# SoundCloud / YouTube / TikTok Telegram bot

Laravel 12, PHP 8.3, PostgreSQL, Redis, FFmpeg и yt-dlp.
Бот скачивает SoundCloud и YouTube, ищет треки inline и отправляет
публичные TikTok-видео по обычной или короткой ссылке в личных сообщениях.
Аудиопревью в inline-поиске — первые 30 секунд трека.
TikTok поддерживается в личных сообщениях и inline по ссылке.
TikTok-фотоальбомы и поиск TikTok по названию не поддерживаются. Лимит видео — 50 МБ.
Доступность скачивания зависит от региона сервера и ограничений площадки.

## Деплой через Docker Compose

Нужны Linux-сервер, Git, Docker Engine с Compose v2 и домен с HTTPS.
Команды выполняются из корня репозитория. HTTPS завершается на внешнем
reverse proxy, который направляет запросы на порт NGINX_HTTP (например, 8080).

1. Подготовить окружение:

   ```bash
   cp .env.example .env
   cp docker/.env.example docker/.env
   mkdir -p storage/app/tmp storage/framework/cache storage/framework/sessions storage/framework/views bootstrap/cache
   ```

   В `docker/.env` указать HOST_UID/HOST_GID владельца файлов (`id -u`, `id -g`),
   POSTGRES_USER, POSTGRES_PASSWORD, POSTGRES_DB и NGINX_HTTP.
   STORAGE_APP по умолчанию указывает на корень проекта относительно `docker/`.

   В `.env` заполнить:

   ```dotenv
   APP_NAME=ScdlBot
   APP_ENV=production
   APP_DEBUG=false
   APP_URL=https://bot.example.com
   DB_CONNECTION=pgsql
   DB_HOST=postgres
   DB_PORT=5432
   DB_DATABASE=scdl
   DB_USERNAME=scdl
   DB_PASSWORD=replace-with-docker-postgres-password
   REDIS_HOST=redis
   CACHE_STORE=redis
   QUEUE_CONNECTION=redis
   REDIS_QUEUE_RETRY_AFTER=720
   DB_QUEUE_RETRY_AFTER=720
   TELEPATH_TOKEN=replace-with-botfather-token
   TELEPATH_WEBHOOK_SECRET=replace-with-random-secret
   TELEPATH_USERNAME=your_bot
   TELEPATH_STORAGE_CHAT_ID=replace-with-storage-chat-id
   YTDLP_AUTO_UPDATE=true
   ```

   Бот должен иметь право отправлять сообщения в TELEPATH_STORAGE_CHAT_ID
   (хранилище файлов для inline-режима). В BotFather включить inline mode.
   Для отчётов об ошибках можно заполнить TELEPATH_CHAT_ID_FALLBACK.

2. Собрать контейнеры и подготовить приложение:

   ```bash
   docker compose --env-file docker/.env -f docker/compose.yaml build
   docker compose --env-file docker/.env -f docker/compose.yaml up -d postgres redis
   docker compose --env-file docker/.env -f docker/compose.yaml run --rm --entrypoint bash setup -c 'composer install --no-dev --no-interaction --optimize-autoloader && php artisan key:generate'
   docker compose --env-file docker/.env -f docker/compose.yaml run --rm setup
   docker compose --env-file docker/.env -f docker/compose.yaml run --rm --entrypoint php setup artisan storage:link
   docker compose --env-file docker/.env -f docker/compose.yaml run --rm --entrypoint php setup artisan ytdlp:update
   docker compose --env-file docker/.env -f docker/compose.yaml up -d fpm nginx queue downloads scheduler
   ```

   Перед setup дождаться готовности PostgreSQL (`docker compose ... logs postgres`).
   Setup устанавливает зависимости, собирает assets, выполняет миграции и кэширование.
   Файлы storage и bootstrap/cache должны быть доступны на запись HOST_UID/HOST_GID.

3. Настроить HTTPS reverse proxy и зарегистрировать webhook:

   ```bash
   docker compose --env-file docker/.env -f docker/compose.yaml exec fpm php artisan telegram:webhook
   docker compose --env-file docker/.env -f docker/compose.yaml exec fpm php artisan telepath:hook:status
   ```

   Webhook: `https://bot.example.com/api/webhook`. Проверить `/up`, `/start`,
   SoundCloud, YouTube и TikTok ссылками. Не запускать polling одновременно с webhook.

## Обновление приложения

Сохранить резервную копию PostgreSQL и `.env`, затем получить новую версию кода.
Остановить `queue downloads scheduler`, повторить build и `run --rm setup`, затем
`up -d --force-recreate fpm nginx queue downloads scheduler`. Для отката восстановить код,
образ и совместимую резервную копию БД; миграции автоматически не откатываются.
Хранить резервные копии вне сервера. Не удалять каталог данных PostgreSQL.

Логи: `docker compose --env-file docker/.env -f docker/compose.yaml logs --tail=100 queue scheduler`.
Ошибочные задания: `exec fpm php artisan queue:failed` с тем же compose-префиксом.

## Обновление yt-dlp

Scheduler ежедневно в 03:00 (часовой пояс приложения) запускает `ytdlp:update`.
Команду можно запустить вручную через `exec fpm php artisan ytdlp:update`.
Скачивается stable-релиз из официального GitHub, проверяются SHA-256 и запуск
`--version`, затем файл атомарно заменяется в `storage/app/bin/yt-dlp`.
При ошибке рабочий файл сохраняется, команда возвращает ненулевой код и пишет ошибку в лог.
Все контейнеры используют общий storage; root для обновления не нужен.
Необходимы доступ к GitHub и Python 3. Docker-образ также содержит FFmpeg и Deno.

Отключение: `YTDLP_AUTO_UPDATE=false` и повторный setup/config:cache.
До первой установки используется системный `YTDLP_BINARY` (по умолчанию `yt-dlp`).
Для возврата к системному бинарнику переместить `storage/app/bin/yt-dlp` за пределы этого пути.
Зависимости Python/Deno обновляются пересборкой образа.
См. [официальную инструкцию yt-dlp](https://github.com/yt-dlp/yt-dlp/wiki/Installation).

## Проверки

```bash
composer install
php artisan test
vendor/bin/pint --test
```

Тесты загрузчиков используют подмену процессов и HTTP: они не скачивают реальные видео.

Деплой из GitHub: [инструкция по GitHub Actions](docs/github-actions-deploy.md).

Webhook требует TELEPATH_WEBHOOK_SECRET. После изменения секрета выполнить config:cache
и `php artisan telegram:webhook`. Эта команда регистрирует наш `/api/webhook`: inline обрабатывается сразу в HTTP-запросе, без очереди.
Команда Telepath 1 `telepath:hook:set` регистрирует собственный `/telepath/webhook` с синхронной обработкой.

Проверка рисков и диагностика audio preview: [review-and-preview.md](docs/review-and-preview.md).
При запуске вне Docker нужен worker `--queue=downloads`. `default` оставлен только для завершения старых заданий.

Зависимости обновлены: Telepath 1.0.0, Laravel 12.71.0, Bot API SDK 0.22.1.
Приложение требует PHP 8.3+. Frontend обновлён в совместимых ветках Vite 7 / Tailwind 4.
После обновления зависимостей очищать старый route cache перед повторным кэшированием.

TikTok inline: `@your_bot https://vm.tiktok.com/...` → выбрать результат → дождаться видео.
В BotFather включить `/setinline` и `/setinlinefeedback` → `100%`.
Для замены inline-сообщения нужен доступ бота к TELEPATH_STORAGE_CHAT_ID:
файл сначала загружается в этот чат, затем используется Telegram file_id.
Повторные запросы по той же ссылке используют кэш file_id до 7 дней.

## Inline и несколько пользователей

Поиск выполняется непосредственно в webhook, параллельно через PHP-FPM.
В очередь downloads попадают только загрузка и подготовка файлов. Scheduler
занимается обновлением yt-dlp и уборкой, в обработке поиска он не участвует.

Новый запрос пользователя отменяет незавершённый старый поиск этого пользователя.
Для других пользователей состояние независимо. Запросы короче 3 символов
(кроме пустой истории) не запускают поиск. Холодный поиск ограничен 4 секундами,
ответ Telegram — 2 секундами с одной повторной попыткой при сетевой ошибке,
общий бюджет inline — 8 секунд. При слишком медленном источнике возвращается
пустой результат; это не обещание мгновенного поиска на стороне SoundCloud.
Результаты поиска кэшируются 60 секунд. Кэш yt-dlp хранится в storage/app/yt-dlp-cache.

Основной FPM-пул: FPM_WEB_WORKERS=12 (docker/.env), порт 9000.
Превью: отдельный пул на 9001, максимум 2 процесса. Нельзя обновлять только Nginx:
новый маршрут превью требует нового FPM-конфига и пересборки PHP-образа.
Число HTTP-воркеров подбирать по памяти и замерам нагрузки.
Загрузчик Redis использует blocking pop и --sleep=0 без периодической задержки polling.
