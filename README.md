# theLUMA

Первый этап проверяет готовность инфраструктуры. Предметных операций пока нет.

## Запуск

Нужен Docker с Compose v2 и доступом к реестрам и пакетам при первой сборке. PHP на хосте и ключи API не нужны. Из корня репозитория выполните

```sh
docker compose up -d --build --wait
```

Откройте http://127.0.0.1:18228/api/ready. Ожидается HTTP 200 и `{"ready":true}`.
Порт открыт только на хосте. Это локальный стенд с однопоточным сервером PHP и демонстрационным паролем. Для смены порта, подсети или пароля скопируйте .env.example в .env до первого запуска.

Команда запуска повторяема. После изменения файлов пересоберите тем же способом. Для остановки используйте `docker compose down`. Тома сохраняют БД, Redis и автоматически созданный общий ключ Laravel. Удаление томов уничтожит данные и ключ.

## Проверка

[Контроллер](app/Http/ReadyController.php) запускает [проверку](tools/probe.php) в отдельном процессе. SELECT 1 и PING должны пройти за четыре секунды суммарно. Это дороже прямых вызовов, зато ограничивает ожидание даже при зависшем чтении. При ошибке или превышении лимита ответ HTTP 503 и `{"ready":false}`. Пока идёт проверка, другие запросы могут ждать. Проверка не гарантирует возможность записи, наличие таблиц или работу обработчика очереди.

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
