# theLUMA

Первый этап проверяет готовность инфраструктуры. Предметных операций пока нет.

## Запуск

Нужен Docker с Compose v2 и доступом к реестрам и пакетам при первой сборке. PHP на хосте и ключи API не нужны. Из корня репозитория выполните

```sh
docker compose up -d --build --wait
```

Откройте http://127.0.0.1:18228/api/ready. Ожидается HTTP 200 и `{"ready":true}`.
Порт открыт только на хосте. Это локальный стенд с тестовым сервером PHP и демонстрационным паролем. Для смены порта, подсети или пароля скопируйте .env.example в .env до первого запуска.

Команда запуска повторяема. После изменения файлов пересоберите тем же способом. Для остановки используйте `docker compose down`. Тома сохраняют БД, Redis и автоматически созданный общий ключ Laravel. Удаление томов уничтожит данные и ключ.

При запуске app и worker [скрипт старта](tools/start.php) под блокировкой создаёт ключ на общем томе и передаёт его процессу через APP_KEY. При повторном запуске читает тот же ключ. Повреждённый ключ останавливает запуск. В этом случае восстановите файл из резервной копии. Для новых команд Artisan, которым нужен ключ, используйте `docker compose run --rm app php artisan …`. Команда exec не наследует переменные, установленные скриптом старта.

## Проверка

[Контроллер](app/Http/ReadyController.php) запускает [проверку](tools/probe.php) в отдельном процессе. SELECT 1 и PING должны пройти за четыре секунды суммарно. Это дороже прямых вызовов, зато ограничивает ожидание даже при зависшем чтении. При ошибке или превышении лимита ответ HTTP 503 и `{"ready":false}`. Несколько процессов HTTP позволяют обслужить запрос одновременно с проверкой Docker. Под нагрузкой ожидание свободного процесса в этот лимит не входит. Проверка не гарантирует возможность записи, наличие таблиц или работу обработчика очереди.

[Тест HTTP](tests/ready.php) проверяет точный ответ с таймаутом шесть секунд.

[Тест очереди](tests/worker.php) отправляет подписанное задание и проверяет, что уникальную метку записал другой контейнер с именем хоста worker. Тест читает ключ из общего тома. На отправку и получение метки отведено десять секунд по монотонным часам. Последний запрос к Redis или пауза опроса могут задержать выход. Таймауты подключения и чтения для теста составляют по секунде. Успех обозначает код выхода 0. В журнале worker виден DONE.

```sh
docker compose exec -T app php tests/ready.php 200
docker compose exec -T app php tests/worker.php
docker compose logs worker
```

При отказе выполните `docker compose logs app`. Поле readiness показывает причину (dependency, timeout, process или unexpected), stage — последнюю известную стадию (postgres, redis или unknown). В HTTP остаётся только признак готовности.

На отдельном стенде воспроизведите зависание и восстановление. Если прервали тест, выполните unpause для приостановленного сервиса.

```sh
docker compose pause db
docker compose exec -T app php tests/ready.php 503
docker compose unpause db
docker compose exec -T app php tests/ready.php 200
docker compose pause redis
docker compose exec -T app php tests/ready.php 503
docker compose unpause redis
docker compose exec -T app php tests/ready.php 200
```

### Отрицательные проверки очереди

На отдельном стенде первые три запуска теста должны вернуть 1, последний — 0. Код 124 означает, что внешний лимит остановил зависший тест. Задание, отправленное при паузе worker, может выполниться позже. Метка уникальна и удаляется через минуту.

~~~sh
docker compose exec -T -e QUEUE_CONNECTION=sync app timeout 12 php tests/worker.php
docker compose pause worker
docker compose exec -T app timeout 12 php tests/worker.php
docker compose unpause worker
docker compose pause redis
docker compose exec -T app timeout 12 php tests/worker.php
docker compose unpause redis
docker compose exec -T app php tests/worker.php
~~~

## Swagger и CI

Откройте http://127.0.0.1:18228/docs/ и разверните GET /api/ready. Нажмите Try it out и Execute. Сравните результат с примерами 200 и 503. Стили и скрипт поставляются из Composer, внешний валидатор отключён.

[Генератор](tools/openapi.php) читает атрибуты из app и [русский каталог](resources/openapi.ru.php). После сборки контейнер schema работает без сети, ключа и подключения к сервисам. Первая команда обновляет [OpenAPI 3.0.3](public/openapi.json), вторая сверяет файл побайтно. После обновления пересоберите приложение.

~~~sh
docker compose run --build --rm schema
docker compose run --build --rm schema --check
docker compose up -d --build --wait
docker compose exec -T app php tests/language.php
~~~

Для ручной проверки уберите ключ summary из каталога и запустите генерацию. Ожидается ошибка с именем ключа. Верните ключ, измените его текст и выполните проверку с --check. Ожидается код 1 до обновления схемы или возврата исходного текста.

[GitHub Actions](.github/workflows/check.yml) сверяет схему, запускает стенд, проверяет кириллицу в PHP вне комментариев, очередь и реальные ответы с примерами при обоих состояниях зависимостей. Доступность файлов проверяется в Linux при стандартном порте следующими командами. Работу кнопки Execute проверяем вручную.

~~~sh
curl -fsS http://127.0.0.1:18228/docs/ > /dev/null
curl -fsS http://127.0.0.1:18228/docs/swagger-ui-bundle.js > /dev/null
curl -fsS http://127.0.0.1:18228/docs/swagger-ui.css > /dev/null
curl -fsS http://127.0.0.1:18228/openapi.json | cmp - public/openapi.json
~~~
