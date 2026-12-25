# Деплой через GitHub Actions на VPS

В репозитории есть `.github/workflows/deploy.yml` и `scripts/deploy.sh`.
Push в `main` запускает тесты, затем SSH-деплой точного SHA. PR запускает только тесты.
Ручной запуск: Actions → Test and deploy → Run workflow → main.
Если основная ветка называется иначе, поменять `main` в workflow и deploy.sh.

## 1. Сервер

Сначала выполнить первоначальный деплой по README: клонировать репозиторий,
настроить `.env`, `docker/.env`, HTTPS, базу и webhook. Actions рассчитан
на уже работающую установку: перед обновлением он делает pg_dump.

У пользователя деплоя должны быть bash, Git, flock (util-linux), Docker Compose v2,
доступ к Docker daemon и права владельца репозитория/storage. Доступ к Docker
фактически даёт административные права на сервер; использовать отдельный ключ.
На сервере не должно быть изменений отслеживаемых файлов.
Все `.env` остаются на сервере, APP_KEY при обновлениях не меняется.

Для приватного репозитория серверу нужен отдельный read-only GitHub Deploy key
(Settings → Deploy keys). Этот ключ нужен для `git fetch origin main`,
он отличается от ключа GitHub Actions → сервер. Проверить `git fetch origin main`
под тем же пользователем. Origin должен поддерживать неинтерактивный доступ.

## 2. SSH-ключ Actions → сервер

На своей машине создать отдельную пару:

```bash
ssh-keygen -t ed25519 -f ./scdl-actions -C github-actions-scdl
```

Для неинтерактивного workflow оставить passphrase пустой.
Публичный `scdl-actions.pub` добавить в `~/.ssh/authorized_keys` пользователя сервера.
Приватную часть сохранить в GitHub secret ниже, не коммитить.

Получить SSH host key сервера и сверить fingerprint через консоль провайдера
или другой доверенный канал. Затем сохранить строку known_hosts.
Для нестандартного порта строка должна иметь вид `[host]:port ssh-ed25519 ...`.
Не выполнять непроверенный `ssh-keyscan` непосредственно перед деплоем.

## 3. Настройки GitHub

Создать environment `production` в Settings → Environments.
Разрешить deployment только из `main`; при необходимости включить reviewers,
если это доступно в вашем тарифе. Настройки environments описаны в
[GitHub Docs](https://docs.github.com/en/actions/reference/workflows-and-actions/deployments-and-environments).

Добавить environment secrets:

| Secret | Значение |
| --- | --- |
| DEPLOY_HOST | DNS-имя или IPv4 сервера |
| DEPLOY_PORT | SSH-порт, например 22 |
| DEPLOY_USER | Пользователь, владеющий проектом |
| DEPLOY_SSH_KEY | Полный приватный SSH-ключ Actions → сервер |
| DEPLOY_KNOWN_HOSTS | Проверенная строка или строки known_hosts |

Добавить environment variable `DEPLOY_PATH`, например `/srv/scdl_ebot`.
Путь должен быть абсолютным, без пробелов. Доступ к production secrets получают
только deployment jobs, тесты PR их не используют.

## 4. Что делает workflow

1. Собирает PHP Docker-образ, устанавливает зависимости, запускает тесты.
2. Проверяет shell-синтаксис и Compose-конфигурацию.
3. Подключается по SSH с проверкой host key.
4. На сервере блокирует параллельный деплой через flock, создаёт `docker/ytdlp`
   (managed-бинарник yt-dlp вне кода), получает `main`, проверяет SHA.
5. Делает PostgreSQL dump в `storage/app/backups`.
6. Останавливает HTTP и scheduler, ждёт завершения текущих заданий до 1000 секунд,
   останавливает PHP и переключает код на SHA прошедшего CI коммита.
7. Собирает образы, запускает setup (dependencies/assets/migrations/cache + попытка
   `ytdlp:update`), пересоздаёт сервисы (включая `ytdlp-pot` и `youtube-cookies`) и
   проверяет локальный `/up` и `php artisan ytdlp:status --json`. Volume
   `youtube-cookies-profile` и `storage/app/cookies.txt` сохраняются между деплоями;
   однократный вход в YouTube через noVNC нужен только при первом запуске или если
   Google попросит войти снова (см. README).

**Это деплой с простоем**, включая время сборки образа и установки зависимостей.
Для первого небольшого VPS это простой воспроизводимый вариант. Для минимального
простоя следующий шаг — собирать неизменяемые application images в CI и переключать
готовые releases. Текущий проект использует bind mount исходников и общий vendor.

Concurrency GitHub не отменяет текущий deployment при новом push; серверный flock
защищает также от ручного параллельного запуска. Не запускать `docker compose up`
без списка сервисов после setup: это может снова запустить одноразовый setup.

## 5. Сбой и откат

Ошибка setup/build оставляет сервисы остановленными, чтобы не запустить частично
обновлённое приложение. В логе указан предыдущий SHA и путь к dump. Проверить
`docker compose --env-file docker/.env -f docker/compose.yaml logs --tail=100`.
Исправить причину и повторить workflow на main. Если ошибка в миграции, сначала
оценить состояние схемы; слепой повтор может быть недостаточен.

Откат выполнять вручную: остановить сервисы, переключить предыдущий SHA, собрать
образы, восстановить совместимую БД при необходимости и повторить setup/start.
Восстановление dump удаляет более новые данные — решение принимает оператор.
Автоматического отката миграций нет. Копировать dumps вне сервера и настроить
срок хранения: workflow сам старые резервные копии не удаляет.

После деплоя проверить `/start`, inline-поиск, воспроизведение MP3-превью,
скачивание SoundCloud/YouTube/TikTok и generic-ссылку (например, Instagram).
`/up` проверяет запуск Laravel, но не гарантирует работоспособность Telegram,
Redis, площадок или очереди; `ytdlp:status` показывает активный бинарник,
FFmpeg/Deno и версию последнего обновления.

## Переход с предыдущей конфигурации

Перед первым запуском нового кода добавить TELEPATH_WEBHOOK_SECRET в серверный .env.
После успешного deploy выполнить `exec fpm php artisan telegram:webhook` с compose-префиксом.
До регистрации секрета старые входящие webhook будут отклоняться с 403, и Telegram
повторит доставку. После смены секрета всегда регистрировать webhook заново.

Telepath 1.1 (совместим с 1.0) использует новый API: handlers перенесены на методы контроллеров,
middleware — на Laravel handle(), клавиатуры — на getters/setters. Наш `/api/webhook`
сохранён и обрабатывает inline синхронно, без очереди. TELEPATH_HOOK_ASYNC больше не нужен.

Сервис `downloads` обязателен: он обслуживает загрузки/подготовку файлов.
Новые updates обрабатываются сразу в webhook. Вне Docker нужен процесс
`php artisan queue:work --queue=downloads --sleep=0 --timeout=960` с Redis
block_for=5 и retry_after=1020 (минимум 1020 также задан в конфиге). Сервис `queue` оставлен для завершения старых
заданий default; старые inline-запросы он не переотправляет.

При переходе на синхронный inline пересобрать PHP-образ и пересоздать fpm, nginx,
queue, downloads, scheduler и ytdlp-pot, выполнить setup для config/routes cache. Одного restart недостаточно:
Nginx отправляет preview-запросы на новый FPM-порт 9001. Основной пул 9000
использует FPM_WEB_WORKERS (по умолчанию 12), preview-пул ограничен 2 процессами.

При первом переходе на Redis volume пересоздание старого контейнера без volume
может потерять его очереди. Сначала остановить приём updates и дождаться пустой
очереди либо сохранить/перенести Redis dump. Уже существующий volume после перехода
не удалять через `docker compose down -v`.

## Сборка зависает на DNS Debian внутри Docker

Если хост разрешает `deb.debian.org`, а контейнер пишет `Temporary failure resolving`,
проверить DNS, полученный от VPN/NetBird. Пример диагностики без изменения daemon:

```bash
docker run --rm nginx:alpine cat /etc/resolv.conf
docker run --rm --dns 1.1.1.1 --dns 8.8.8.8 nginx:alpine nslookup deb.debian.org
```

Для Linux-сервера с работающим DNS хоста, но недоступным VPN DNS из bridge:

```bash
cp docker/compose.server.example.yaml docker/compose.server.yaml
```

Локальный override включает `build.network: host` для PHP-сборок и публичные DNS
для PHP-контейнеров. Он автоматически загружается `docker/dc` и `scripts/deploy.sh`,
игнорируется Git и сохраняется при обновлениях. Это настройка конкретного сервера;
применять её после диагностики, не требуется менять глобальный Docker daemon.
При обычных ручных командах docker compose добавить `-f docker/compose.server.yaml`.
После этого повторить build; уже собранные слои не удалять и `--no-cache` не добавлять.
APT настроен завершаться ошибкой при сбое обновления индексов, с ограниченными
повторами, вместо последующих вводящих в заблуждение `Unable to locate package`.
