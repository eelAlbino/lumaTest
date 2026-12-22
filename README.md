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

## Проверка

[Контроллер](app/Http/ReadyController.php) запускает [проверку](tools/probe.php) в отдельном процессе. SELECT 1 и PING должны пройти за четыре секунды суммарно. Это дороже прямых вызовов, зато ограничивает ожидание даже при зависшем чтении. При ошибке или превышении лимита ответ HTTP 503 и `{"ready":false}`. Несколько процессов HTTP позволяют обслужить запрос одновременно с проверкой Docker. Под нагрузкой ожидание свободного процесса в этот лимит не входит. Проверка не гарантирует возможность записи, наличие таблиц или работу обработчика очереди.

[Тест HTTP](tests/ready.php) проверяет точный ответ с таймаутом шесть секунд. [Тест очереди](tests/worker.php) отправляет подписанное задание и до десяти секунд ждёт уникальную метку в Redis. Успех обозначает код выхода 0. В журнале worker виден DONE.

```sh
docker compose exec -T app php tests/ready.php 200
docker compose exec -T app php tests/worker.php
docker compose logs worker
```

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
