# Миграция с 3.x на 4.0

Платформа, API и конфигурация те же, что в 3.x. Мажорная версия — из-за двух изменений поведения по умолчанию:
срока подключения и меток пулов. Ниже — что проверить в приложении.

## 1. Пакет

```bash
composer require efureev/swoole-doctrine-dbal-pgsql-driver:^4.0
```

## 2. Срок подключения — 2 секунды по умолчанию

В 3.x подключение под хуком ждало ответа сервера без срока: коннект к зависшему Postgres/pgbouncer висел вечно,
держал слот пула и не давал воркеру завершиться на рецикле. В 4.0 его ограничивает `connect_timeout`, по
умолчанию 2.0 с. По истечении приложение получает `PoolConnectTimeoutException`.

- Если подключение у вас законно дольше (TLS и `auth_query` pgbouncer под нагрузкой, межрегиональная сеть),
  поднимите `connect_timeout`. Внутри одной сети хватает долей секунды:

  ```yaml
  swoole_doctrine_pool:
    connections:
      default:
        connect_timeout: 0.5
  ```

- `acquire_timeout + connect_timeout` держите ниже `max_wait_time` Swoole, иначе воркер на рецикле убивается вместе
  с запросами в полёте.
- `PoolConnectTimeoutException` наследует `Doctrine\DBAL\Exception\ConnectionException`, но не `ConnectionLost`:
  повтор, настроенный на `ConnectionLost`, по нему не сработает — и не должен, при зависшем Postgres повторы только
  множат коннекты.
- Прежнее поведение — `connect_timeout: .inf`. Не рекомендуется.

Срок действует только в корутинах. Подробности — [docs/configuration.ru.md](docs/configuration.ru.md).

## 3. Метки пулов с `application_name`

Метка пула — в событиях, логах, исключениях и ключах `PoolRegistry::stats()`. Если в параметрах соединения задан
`application_name`, она теперь его включает:

```
app@db:5432/quiz                        # 3.x
app@db:5432/quiz?application_name=api   # 4.0
```

Без `application_name` метка прежняя. Если он задан, обновите дашборды и алерты, которые фильтруют по метке.

Пулы с одной меткой (различаются только TLS-параметрами или `driverOptions`) получают в ключе `stats()` и в
`PoolStats::$label` суффикс `#` и начало хеша. В 3.x `stats()` оставлял из них только последний. Чтобы метки
были читаемыми, разведите такие пулы разными `application_name`.

## 4. `maintenance_interval`

`.inf` и значения больше 1e15 с отвергаются ошибкой конфигурации, в бандле — при сборке контейнера. В 3.x
`.inf` вырождался в 1 мс, и обслуживание крутилось без пауз. Без обслуживания по таймеру — `0`.

## 5. Своя реализация `CoroutineApi`

Срок подключения работает через `SwooleDoctrinePool\Coroutine\CancellableCoroutineApi` — `CoroutineApi` с методом
`cancel(int $cid): bool`: прервать ожидание ввода-вывода корутины, `false` — если прерывать нечего. Своя реализация без него продолжает
работать, но подключается без срока, а реестр один раз пишет об этом warning.

## 6. `LostConnectionClassifier::isLost()`

Отказы пула — `AcquireTimeoutException`, `ConnectTimeoutException`, `PoolClosedException` — больше не считаются
потерей соединения: соединения в них не было. Если ваш повтор опирался на `isLost()` для них, обрабатывайте эти
исключения явно.
