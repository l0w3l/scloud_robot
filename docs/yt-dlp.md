# yt-dlp: архитектура, поддержка площадок и оптимизация

Документ фиксирует решения, принятые после ревью и изучения официальной
документации yt-dlp (декабрь 2026). Актуальный стабильный релиз на момент
проверки — `2026.12.12`; обновление выполняется автоматически (`ytdlp:update`).

## 1. Где используется yt-dlp

| Сервис / место | Назначение | Особенности |
| --- | --- | --- |
| `SoundcloudService` | метаданные, поиск, плейлисты, профили, скачивание MP3, preview URL | inline-поиск ограничен 4 с, плейлисты через API `/resolve` с fallback на `--flat-playlist`, профили через `/users/{id}/tracks` с пагинацией, лимиты `YTDLP_PLAYLIST_MAX_TRACKS` / `YTDLP_PROFILE_MAX_TRACKS`, общий кэш |
| `YoutubeService` | метаданные и видео YouTube/Shorts | `filesize`/`filesize_approx`, форматы до 50 МБ, приоритет оригинальной аудиодорожки (`language_preference`/`format_note`), выбор языка в чате |
| `YoutubeMusicService` | аудиодорожка YouTube → MP3 | `-x --audio-format mp3 --audio-quality 0 --add-metadata` |
| `TiktokService` | видео TikTok | `--remux-video mp4`, проверка размера после загрузки |
| `GenericMediaService` | все остальные экстракторы yt-dlp | `-J --no-playlist`, кнопки форматов, audio/video/image, inline |
| `youtube-cookies` (sidecar) | автономное поддержание cookies YouTube | headless Chromium + постоянный профиль, noVNC для однократного входа, атомарный экспорт в `storage/app/cookies.txt` |

Все запуски идут через `App\Services\YtDlp\YtDlpClient` и массив аргументов
(без shell), с `--` перед пользовательским URL. Бинарник выбирается
`YtDlpBinary::path()`: доверенный managed-файл `/var/lib/ytdlp/yt-dlp`, иначе
системный `YTDLP_BINARY`.

## 2. Автообновление

- Scheduler (`php artisan schedule:work --whisper`) запускает `ytdlp:update` по
  `YTDLP_UPDATE_CRON` (по умолчанию `17 */6 * * *`, `APP_TIMEZONE`, UTC).
- `ytdlp:update` идемпотентна (сравнение версий), поддерживает `--check`/`--force`,
  проверяет SHA-256 из `SHA2-256SUMS` и вывод `--version`, пишет метаданные в
  `yt-dlp.json`, сохраняет предыдущую версию в `yt-dlp.previous`, использует
  уникальные временные файлы и `flock`.
- `setup`/деплой выполняет `ytdlp:update` best-effort, поэтому после выката
  используется свежий бинарник, а не только системный из образа.
- В Docker managed-каталог вынесен из app bind mount (`docker/ytdlp` →
  `/var/lib/ytdlp`), read-write только для `setup`/`scheduler`, read-only для
  `fpm`/`queue`/`downloads`. Это защищает от подмены бинарника через запись в
  `storage/` и предотвращает root-owned файлы (`docker/dc` больше не запускает
  artisan от root).
- `YTDLP_AUTO_UPDATE=false` требует пересборки config cache (`setup` или
  `php artisan config:cache`), так как расписание читает кэшированный конфиг.
- Откат: скопировать `yt-dlp.previous` в `yt-dlp`; удалить managed-файл, чтобы
  вернуться к системному бинарнику.

## 3. Флаги стабильности и производительности

Базовые аргументы `YtDlpClient`:

```text
--ignore-config --cache-dir <shared> --color never
--socket-timeout 20 --retries 5 --fragment-retries 5
--extractor-retries 2 --file-access-retries 3
--concurrent-fragments 4
--retry-sleep http:exp=2:60 --retry-sleep fragment:exp=1:15 --retry-sleep extractor:exp=3:60
--no-remote-components
```

Дополнительно:

- **JS runtime и EJS.** В образе установлены `yt-dlp[default,curl-cffi]`,
  `yt-dlp-ejs` и Deno; `DENO_DIR`/`XDG_CACHE_HOME` направлены в общий кэш.
  Официальный standalone `yt-dlp` запускается через Python venv образа, поэтому
  видит `curl_cffi`, EJS и плагины (проверено локально: `--list-impersonate-targets`
  показывает цели `curl_cffi`, debug перечисляет `yt_dlp_ejs`, `curl_cffi`).
- **PO Token.** Установлен `bgutil-ytdlp-pot-provider==2.0.2`, в Compose добавлен
  внутренний сервис `ytdlp-pot` (порт 4416 не публикуется), PHP-сервисам задан
  `YTDLP_POT_PROVIDER_URL=${YTDLP_POT_PROVIDER_URL-http://ytdlp-pot:4416}`:
  значение переопределяется в `docker/.env`, пустое значение отключает
  extractor-arg. Плагин добавляет
  `--extractor-args youtubepot-bgutilhttp:base_url=...`. Это снижает вероятность
  bot-check/403 на datacenter IP, но не заменяет cookies и хороший egress IP.
- **Impersonation.** Не включаем глобально (может замедлять); `curl_cffi`
  используется экстракторами Instagram/TikTok автоматически. Для generic-сайтов
  можно задать `YTDLP_GENERIC_IMPERSONATE`; для всех — `YTDLP_IMPERSONATE`.
- **Cookies.** Автономный сервис `youtube-cookies` (dedicated Chromium с
  постоянным профилем в volume `youtube-cookies-profile`) раз в
  `YOUTUBE_COOKIES_REFRESH_INTERVAL` секунд (по умолчанию 3600) экспортирует
  актуальные `youtube.com` cookies в `storage/app/cookies.txt`. Первый вход в
  YouTube выполняется один раз вручную через noVNC (`127.0.0.1:6080`, в
  `docker/.env` можно поменять bind/port); пароль и 2FA в контейнере не
  хранятся, автоматический логин намеренно не скриптуется. Экспорт пишется во
  временный файл с `0600` и атомарно переименовывается; если сессии нет,
  предыдущий рабочий файл не перезаписывается. После каждого экспорта браузер
  паркуется на `about:blank`, чтобы активная вкладка YouTube не ротировала
  только что сохранённую сессию; при необходимости сервис сам переоткрывает
  YouTube для следующего цикла. В штатном режиме используется облегчённый
  `chromium_headless_shell` (существенно меньше RAM), а при отсутствии входа
  refresher временно поднимает полноценный Chromium с окном noVNC для ручного
  логина и после успешного экспорта возвращается в headless-режим; headless-процесс
  после каждого экспорта перезапускается на том же профиле, чтобы освободить
  renderer-память страницы YouTube.
  `YtDlpClient` копирует общий файл в уникальный
  временный файл (0600) на каждый процесс и удаляется после; параллельные
  воркеры не портят общий cookie jar. Без явного `YTDLP_COOKIES_FILE`
  приложение автоматически использует `storage/app/cookies.txt`, если он есть;
  явный `YTDLP_COOKIES_FILE` по-прежнему поддерживается для ручного экспорта
  или других площадок. `--cookies-from-browser` на сервере не используется.
  Использовать нужно отдельный burner-аккаунт и не входить в него с других
  устройств (Google ротирует сессию). Известное ограничение: Google может
  потребовать повторный вход через недели/месяцы — тогда статус станет
  `waiting_for_login`, нужно снова войти через noVNC; совсем без ручного шага
  обойтись нельзя без хрупкого/небезопасного скриптового логина.
- **Retries/429.** Конечные retry-лимиты и экспоненциальные паузы из README
  yt-dlp; `--concurrent-fragments 4` — компромисс для DASH/HLS. Для
  rate-limited площадок можно включить `YTDLP_SLEEP_REQUESTS`/`YTDLP_SLEEP_INTERVAL`
  (по умолчанию выключено, чтобы не ломать 4-секундный inline-бюджет).
- **Размер.** `--max-filesize` + жёсткая проверка фактического размера после
  скачивания (важно для HLS/combined, где размер заранее неизвестен). Файлы
  пишутся в уникальный каталог задачи и удаляются в `finally`.
- **Плейлисты и профили.** Для обычных ссылок используется `--no-playlist`; для
  каруселей берётся первый элемент с медиа. Плейлисты SoundCloud (`/user/sets/...`
  и короткие `on.soundcloud.com`) резолвятся через API `/resolve`, профили
  (`soundcloud.com/username`) — через `/resolve` + `/users/{id}/tracks` с
  cursor-пагинацией (`next_href`); DRM/короткие треки отфильтровываются.
  Бот отправляет rich-сообщение (`sendRichMessage`)
  с кнопкой подтверждения (`success`/`danger` + custom emoji из официального
  набора Topics), после подтверждения в очередь `downloads` ставятся отдельные
  задачи на каждый трек. Одно rich-сообщение обновляется через `editMessageText`
  с `rich_message`: ползунок прогресса, текущий трек, а загруженные треки
  встраиваются в него как аудио-блоки (`<audio src="tg://audio?id=...">` +
  `rich_message.media` с `file_id`), плюс чек-лист проблемных/пропущенных треков
  (состояние хранится в кэше `soundcloud:playlist:run:<token>`).
  Перед обращением к yt-dlp задача ищет трек в `soundcloud_tracks` по
  `soundcloud_id` из плейлиста; найденный `file_id` сразу встраивается в rich
  сообщение, поэтому повторные треки не скачиваются заново. По умолчанию
  обрабатываются первые `YTDLP_PLAYLIST_MAX_TRACKS` (50) для плейлиста или
  `YTDLP_PROFILE_MAX_TRACKS` (100) для профиля. Остальные плейлисты/каналы не
  поддерживаются намеренно (нагрузка/лимит).
- **Кэш.** Общий `storage/app/yt-dlp-cache` для экстракторов и Deno; метаданные
  generic-медиа кэшируются в Laravel Cache на 5 минут; результаты SoundCloud
  поиска — 60 секунд; готовые SoundCloud-треки (включая треки из плейлистов)
  переиспользуются по `file_id` из `soundcloud_tracks`.
- **Очередь.** Job timeout 900 с, worker timeout 960 с, `retry_after` 1020 с
  (минимум принудительно 1020 в `config/queue.php`), `--max-jobs=100`,
  `--max-time=3600`, `--memory=256`. Задания скачивания `tries=1` (неидемпотентны),
  с блокировками по URL/формату и дедупликацией `update_id`.
- **Telegram.** Свой cURL-транспорт с connect 5 с / request 30 с / upload 180 с;
  inline-ответы по-прежнему ограничены 2 с на попытку и общим бюджетом 8 с.
  Прогресс-обновления не роняют скачивание при ошибке/таймауте.
- **Чистка.** `media:cleanup` удаляет старые (`YTDLP_TEMP_TTL_HOURS`, 24 ч)
  файлы/каталоги в tmp/generic/tiktok/public медиа/hls, не трогая свежие и
  активные загрузки; старые `*.new` от неудачного updater удаляются через час.
- **Безопасность.** Пользовательские URL проверяются на схему http/https,
  отсутствие credentials, стандартные порты 80/443, запрет localhost/private/
  reserved IP и private DNS-ответов (кэш 5 минут) до запуска yt-dlp. Nginx
  закрывает `/storage/` и служебные каталоги через `^~` до regex-правил статики,
  `sites-enabled/default.conf` синхронизирован с `sites-available`.

## 4. Поддержка площадок

Generic-обработчик `DownloadGenericMediaHandler` ловит любые HTTP(S)-ссылки
после специализированных маршрутов SoundCloud/YouTube/TikTok. В личном чате
`PrepareGenericMediaJob` получает `-J`-метаданные, сохраняет `generic_media` и
`generic_media_formats`, показывает кнопки форматов (до 5 видеоразрешений до
50 МБ + MP3). `DownloadGenericMediaJob` скачивает выбранный формат, загружает
в Telegram и сохраняет `file_id` для повторной отправки. В inline
`GenericInlineService` возвращает два результата: медиа (видео/фото) и MP3;
после выбора `DownloadGenericInlineJob` загружает файл в storage chat и
подменяет inline-сообщение через `editMessageMedia`. Кэшированные `file_id`
отдаются сразу как `InlineQueryResultCachedVideo/CachedAudio`.

Практические ограничения площадок:

- **Instagram**: публичные Reels/посты обычно требуют `curl_cffi` (установлен);
  приватные/ограниченные — cookies; анонимные лимиты зависят от IP. Карусель
  обрабатывается как первый видео/медиа-элемент.
- **TikTok**: web-экстрактор использует impersonation; cookies помогают для
  login-gated контента.
- **X/Twitter**: по умолчанию `api=graphql`; при 403 можно попробовать
  `YTDLP_EXTRACTOR_ARGS="twitter:api=legacy"` (или `syndication` как fallback).
- **YouTube**: Deno + EJS + curl_cffi + опциональный PO provider + автономный
  `youtube-cookies` для age-restricted/private/бот-проверок; не пиннить
  `player_client` навсегда, при CPU-нагрузке на обфусцированном JS можно
  временно `youtube:player_client=default,-tv_samsung`.
- **Плагины**: yt-dlp plugins не проверяются; устанавливать только доверенные.
  В образе намеренно только `bgutil-ytdlp-pot-provider`.

## 5. Источники

- [yt-dlp README (dependencies, impersonation, options)](https://github.com/yt-dlp/yt-dlp#readme)
- [yt-dlp EJS wiki](https://github.com/yt-dlp/yt-dlp/wiki/EJS)
- [PO Token Guide](https://github.com/yt-dlp/yt-dlp/wiki/PO-Token-Guide)
- [bgutil-ytdlp-pot-provider](https://github.com/Brainicism/bgutil-ytdlp-pot-provider)
- [yt-dlp FAQ / cookies](https://github.com/yt-dlp/yt-dlp/wiki/FAQ)
- [yt-dlp Extractor wiki / YouTube errors](https://github.com/yt-dlp/yt-dlp/wiki/Extractors)
- [Instagram extractor](https://github.com/yt-dlp/yt-dlp/blob/master/yt_dlp/extractor/instagram.py)
- [supported sites](https://github.com/yt-dlp/yt-dlp/blob/master/supportedsites.md)
