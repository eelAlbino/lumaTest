# Как проверять MVP

Начните с [проекта, импорта и замера через HTTP](projects.php). Скрипт отправляет файл, повторяет запрос с тем же ключом и ждёт шесть успешных ответов на три строки. Если итог расходится с ожиданием, выберите этап в таблицах ниже. Ссылки на строки ведут к методам PHPUnit.

## Что запускает CI

[Сценарий GitHub Actions](../.github/workflows/check.yml) проверяет сборку OpenAPI, миграции с откатом, PHPUnit, отдельные PHP-скрипты и доступность Swagger UI. Для PHPUnit нужна отдельная PostgreSQL `luma_test`. **Тесты очищают таблицы.** Сквозные скрипты работают в приложении с основной БД стенда. Используйте изолированный Compose с отключёнными внешними вызовами.

### Запуск демо

Сразу после `docker compose up -d --build --wait`, до дополнительных миграций, CI выполняет `docker compose exec -T app php tests/projects.php`. Ожидаются 201 на проект, импорт, 202 и 200 с одним ID замера, 409 при смене импорта и 6 из 6 разобранных ответов в отчёте. Скрипт использует настоящие HTTP, PostgreSQL, Redis и worker с синтетическими ответами. Данные остаются в luma.

Вручную на отдельном стенде с новыми томами повторите запуск, сравните ID проекта, отчёт и контрольную сумму /run/luma/key внутри app. Затем выполните `docker compose up -d --wait --scale worker=2` и повторите сквозной тест. Для проверки отказа на отдельной БД со схемой до 000007 остановите app, dispatcher и worker и повторите запуск нового релиза. Ожидаются ненулевой код, запись в `docker compose logs init`, те же семь миграций и отсутствие работающих процессов приложения. После [поэтапного обновления](../README.md#обновление-и-восстановление) проверьте прежний проект и отчёт.

### Проект и импорт

| Что проверяем | Штатный случай | Ошибка или граница | Где принято решение |
|---|---|---|---|
| Словарь | [Проект с алиасами](ProjectsTest.php#L49) и [без конкурентов](ProjectsTest.php#L148) | [Коллизия](ProjectsTest.php#L71), [типы и лишние поля](ProjectsTest.php#L82), [NFC и домены](ProjectsTest.php#L129) | [Поля](../app/Http/ProjectRequest.php), [нормализация](../app/Projects/Dictionary.php) |
| Чтение проектов | [Страницы за один запрос](ProjectsTest.php#L251), [словарь как в POST](ProjectsTest.php#L283) | [Параметры страницы](ProjectsTest.php#L274), [неверные ID](ProjectsTest.php#L297) | [Выборка](../app/Projects/ReadProjects.php), [оба GET по HTTP и схемы](projects.php#L125) |
| Целостность | [1071 имя за 53 запроса](ProjectsTest.php#L160) | [Прямая запись в БД](ProjectsTest.php#L188), [откат после вставки](ProjectsTest.php#L223) | [Создание проекта](../app/Projects/CreateProject.php) |
| ID в URL | [Проверка диапазона](ImportsTest.php#L120) и [максимум bigint в SQL](ImportsTest.php#L152) | [Переполнение даёт 404 без SQL](ImportsTest.php#L147) | [Маршруты](../routes/api.php), [диапазон](../app/Http/PositiveBigint.php) |
| Регистрация файла | [Один ключ через HTTP и CLI](ImportsTest.php#L67) | [Неверный ключ и чужой проект](ImportsTest.php#L241), [сбой загрузки](ImportsTest.php#L260), [размер тела](ImportsTest.php#L275) | [Контроллер](../app/Http/ImportController.php), [регистрация](../app/Imports/RegisterImport.php) |
| Размер строки TXT | [До 16 384 байт UTF-8 через HTTP и CLI](ImportsTest.php#L162) | [16 385 байт](ImportsTest.php#L167), [неверный лимит в POST импорта](OpenApiTest.php#L191) | [Подсчёт байтов](../app/Imports/ImportBatch.php#L74), [описание POST](../public/openapi.json#L11) |
| Чтение пачки | [Пробелы, повторы и строка «0»](ImportsTest.php#L67) | [Ошибка на строке 502](ImportsTest.php#L166), [откат позиции](ImportsTest.php#L292), [потеря копии](ImportsTest.php#L199) | [Чтение и фиксация](../app/Imports/ImportBatch.php) |
| Доставка | [Очистка сохраняет активный файл](ImportsTest.php#L94) | [Сбой публикации после commit](ImportsTest.php#L218) | [Диспетчер](../app/Console/Commands/DispatchWork.php), [очистка](../app/Console/Commands/CleanImports.php) |

В тестах импорта диск и PostgreSQL настоящие. Загрузку файла имитирует UploadedFile, обработчик вызывается напрямую. Подмена очереди позволяет увидеть публикацию даже при отсутствии worker.

### Замер и стоимость повторов

Пара — одна строка импорта у одного провайдера. Две одинаковые строки при двух провайдерах дают четыре пары. Дубликат сообщения очереди несёт прежний номер попытки. Новый номер появляется только по решению о повторе.

| Что проверяем | Штатный случай | Ошибка или граница | Где принято решение |
|---|---|---|---|
| Запуск | [Повтор читает сохранённый замер](RunsTest.php#L89) | [Конфликт и неготовый импорт](RunsTest.php#L246), [чужие связи](RunsTest.php#L370) | [Регистрация](../app/Runs/RegisterRun.php) |
| Доставка | [Одна попытка при дубле](RunsTest.php#L228) | [Просроченный владелец](RunsTest.php#L291), [откат ответа](RunsTest.php#L317), [исключение исполнителя](RunsTest.php#L342) | [Задание](../app/Runs/ExecuteRequest.php), [восстановление](../app/Runs/Delivery.php#L172) |
| Допуск | [Резерв для каждой строки](RunsTest.php#L413) | [Смена режима](RunsTest.php#L394), [лимит ниже числа строк](RunsTest.php#L444), [потеря процесса после допуска](RunsTest.php#L599) | [Списание вызова](../app/Runs/Delivery.php#L102), [расход токенов](../app/Runs/RunProgress.php) |
| Общая квота | [Границы минуты и суток в Redis](RunsTest.php#L557) | [Откат SQL после Redis](RunsTest.php#L532), [смена группы](RunsTest.php#L581) | [Две проверки допуска](../app/Runs/Quota.php) |
| Повторы | [Смешанная серия до успеха](RunsTest.php#L507) | [Пределы 429 и 5xx](RetryTest.php#L14), [пауза и ручная блокировка](RunsTest.php#L472) | [Задержки](../app/Runs/Retry.php), [снятие блокировки](../app/Console/Commands/QuotaStatus.php) |

В RunsTest настоящие PostgreSQL и Redis. Сроки меняем в БД, для проверки окон подставляем время в Lua. Внешний HTTP подменён. После потери worker до допуска можно вернуть пару в очередь. После допуска провайдер мог принять запрос. Тогда `unknown` сохраняет расход вызова, а неизвестное число токенов остаётся `null`.

### Провайдеры, разбор и контракт

| Что проверяем | Штатный случай | Ошибка или граница | Где принято решение |
|---|---|---|---|
| Внешний HTTP | [Запросы и ответы обоих API](ProvidersTest.php#L58) | [Отказ и усечение](ProvidersTest.php#L90), [статусы и редирект](ProvidersTest.php#L128), [обрыв](ProvidersTest.php#L151) | [OpenAI](../app/Providers/OpenAI.php), [Gemini](../app/Providers/Gemini.php), [транспорт](../app/Providers/Transport.php) |
| Защита от случайного вызова | [Запрет неподменённых запросов](ProvidersTest.php#L185) | [Нет ключа для сохранённого провайдера](ProvidersTest.php#L194) | [Допуск по снимку](../app/Providers/Access.php) |
| Учёт | [Детализация без двойного счёта](ProvidersTest.php#L241) | [Финансовое ограничение при 429](ProvidersTest.php#L39) | [Результат попытки](../app/Providers/Result.php), [коды OpenAI](../app/Providers/OpenAI.php) |
| Заглушка | [Выбор из словаря проекта](ProvidersTest.php#L219) | [Границы случайных 429 и 500](ProvidersTest.php#L161) | [Режимы demo и random](../app/Providers/Stub.php) |
| Факты ответа | [Повторный разбор без генерации](RunsTest.php#L106) | [Сбой первого разбора](RunsTest.php#L160), [чужой бренд](RunsTest.php#L191) | [Замена фактов](../app/Parser/ParseAnswer.php), [команда восстановления](../app/Console/Commands/ParseAnswers.php) |
| OpenAPI | [Маршруты и параметры](OpenApiTest.php#L90), [статусы и Location](OpenApiTest.php#L13) | [Испорченные примеры](OpenApiTest.php#L49), [реальные ошибки ядра](ChecksError.php) | [Сборка](../tools/openapi.php), [операции](../app/OpenApi/Operations/), [публичная схема](../public/openapi.json) |

### Отчёт и миграции

- [Расчёт отчёта](ReportTest.php#L38) сверяет [ожидания](fixtures/report/expected.json) с [результатом SQL](../app/Runs/RunReport.php). Важно различать нулевую видимость и отсутствие разобранных ответов. [Пояснения к примеру](../docs/report.md).
- [Миграции тональности](sentiment.php) проверяют схему в отдельной БД. [Отмена сборки индекса и восстановление](../docs/migrations/answers-sentiment.md) проверяются вручную.
- [Оценка парсера](../docs/quality.md) сравнивает результат с зафиксированной выборкой. Совпадение с сохранёнными метриками не исключает ложных упоминаний.

### Отказы в CI

- [Готовность](ready.php) проверяет [ответ сервиса](../app/Http/ReadyController.php) до паузы PostgreSQL или Redis, во время неё и после восстановления. Ожидаемые статусы идут в порядке 200 → 503 → 200.
- [Отдельный worker](worker.php) оставляет в Redis имя исполнителя. При sync, паузе worker или Redis ожидается выход 1. Зависание проваливает проверку. [Поиск отказа по UUID](FailedJobsTest.php#L17) проверяет драйвер PostgreSQL без запуска worker.
- [Проверка языка](language.php) обнаруживает кириллицу в исполняемом PHP вне комментариев. Примеры и переводы лежат в [ресурсах](../resources/).

## Ручные проверки вне CI

Для опытов с процессами используйте отдельный стенд. Некоторые сценарии останавливают worker, меняют историю попыток или требуют пустой очереди. Условия запуска указаны в документации и начале скриптов.

| Что воспроизвести | Сценарий и контрольный результат |
|---|---|
| Гонка за ключ | [run-lab](run-lab.php) блокирует обе вставки до выбора победителя. Для одного импорта ждём 202 и 200, для разных — 202 и 409. [Порядок запуска](../docs/runs.md) |
| Потеря worker | [failure-lab](failure-lab.php) завершает процесс до и после приёма. Две записи failed_jobs, один успешный ответ и один unknown. [Восстановление](../docs/queue-failures.md) |
| Конкуренция и потеря Redis | [quota-lab](quota-lab.php) проверяет запас первых вызовов и защиту SQL при исчезновении ключа. [Отключение Redis](quota-outage.php) оставляет пару без попытки. [План SQL](quota-plan.sql) измеряется отдельно. [Условия](../docs/limits.md) |
| Частичный отказ | [provider-lab](provider-lab.php) запускает два worker с подменой HTTP. При одном 429 остаются пять ответов из шести. |
| Омонимы и URL | [Два примера про северный ветер](Parser/pairs.json#L2) → [точные проверки](Parser/check.php) → [контекст](../app/Parser/Context.php) и [адреса](../app/Parser/Addresses.php). В прогнозе упоминания нет, у компании есть. |
| Качество и скорость | [Оценка наборов](Parser/quality.php) и [метрики](Parser/score.php) показывают пропуски и ложные совпадения. [Профиль](Parser/profile.php) сравнивает время и память [парсера](../app/Parser/AnswerParser.php). Числового порога прохождения нет. |
| Сбой после генерации | [Режим parser](Parser/lab.php) запускается через provider-lab. Проверяем восстановление без повторного вызова и чтение во время конкурентной замены фактов. [Методика](../docs/parser.md) |
