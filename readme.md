
---

Реализация в этом проекте

Сделано:
- `docker-compose.yml` поднимает контейнер `envoy`, тестовый контейнер `tester` (Python) и `php-tester`.
- `envoy/envoy.yaml`:
  - listener на Unix socket: `/socket/envoy_proxy.sock`;
  - dynamic forward proxy;
  - маршрут с `connect_matcher` и `upgrade_configs` для `CONNECT`;
  - обычный маршрут для `http://...`.
- `tester/test_proxy.py` проверяет:
  - HTTP запрос через прокси по UDS (`GET http://example.com/ ...`);
  - HTTPS через `CONNECT example.com:443` + TLS поверх туннеля.
- `php-tester/test_proxy.php` проверяет:
  - HTTP запрос через прокси по UDS;
  - установку HTTPS-туннеля через `CONNECT` (статус `200`).

Как запускать:
1. `docker compose up -d envoy`
2. `docker compose run --rm tester`
3. `docker compose run --rm php-tester`

Ожидаемый результат:
- `[OK] HTTP endpoint via proxy socket, status=200`
- `[OK] HTTPS endpoint via CONNECT over proxy socket, status=200`
- `[OK] All proxy tests passed`
- `[OK] PHP HTTP endpoint via proxy socket, status=200`
- `[OK] PHP CONNECT tunnel to HTTPS endpoint established, status=200`
- `[OK] PHP proxy tests passed`

Чего эта реализация не даёт

- Для `https://...` через `CONNECT` Envoy строит «прозрачный» TCP-туннель: внутри него идёт TLS от клиента (например, PHP) до конечного API, а не TLS, завершённый на Envoy.
- Envoy не видит содержимое HTTP внутри этого TLS и не может нормально агрегировать запросы разных клиентов и переиспользовать одно upstream-соединение как пул к одному API. Обычно получается схема «один CONNECT-туннель ≈ одно TCP-соединение до origin».
- То есть если цель — уменьшить число соединений от прокси до одного и того же внешнего API за счёт pooling на прокси, **эта конфигурация forward proxy + CONNECT к произвольным хостам этой задачи не решает**. Для реального pooling нужны другие модели (например, TLS termination на прокси, фиксированные egress-кластеры с TLS origination, или HTTP без tunneling, когда прокси видит L7).