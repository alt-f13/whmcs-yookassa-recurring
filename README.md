# ЮKassa для WHMCS: оплата картой и автоплатежи

Платёжный модуль WHMCS, который принимает оплату картой через [ЮKassa](https://yookassa.ru/developers/payment-acceptance/scenario-extensions/recurring-payments) и сам списывает деньги за продление услуг с сохранённой карты. Данные карты в WHMCS не попадают: клиент вводит их в виджете ЮKassa, а WHMCS хранит только `payment_method_id`.

Модуль написан в 2022–2023 годах для биллинга хостинг-провайдера (облачные серверы и аренда dedicated) и работал в продакшене. В 2026 году переписан для публикации: вычищен шаблонный код, закрыта проверка вебхуков, SDK обновлён до v3.

## Что умеет

- **Оплата счёта с сохранением карты.** Клиент платит счёт во встроенном виджете ЮKassa, карта сохраняется как способ оплаты в WHMCS.
- **Привязка карты без счёта.** Если клиент добавляет карту в личном кабинете, модуль холдирует небольшую сумму (по умолчанию 11 ₽), сохраняет карту и сразу отменяет холд.
- **Автоплатежи.** Крон WHMCS вызывает `_capture` для счетов на продление, модуль списывает деньги по `payment_method_id` без участия клиента.
- **Чеки по 54-ФЗ.** Позиции чека строятся из строк счёта: период «01/01/2026 - 31/03/2026» превращается в «оплата за 3 мес.», пополнение баланса уходит как аванс.
- **Возвраты** из админки WHMCS и **просмотр транзакции** (`TransactionInformation`) с комиссией ЮKassa.
- **Безопасные вебхуки.** Тело уведомления не используется как источник правды: модуль берёт из него только id платежа и перечитывает платёж через API. Дополнительно проверяется, что запрос пришёл с IP ЮKassa.

## Как это работает

```mermaid
sequenceDiagram
    participant C as Клиент
    participant W as WHMCS
    participant Y as ЮKassa
    C->>W: Оплатить счёт / добавить карту
    W->>Y: createPayment (save_payment_method, confirmation=embedded)
    Y-->>W: confirmation_token
    W-->>C: Виджет ЮKassa
    C->>Y: Данные карты, 3-D Secure
    Y->>W: Вебхук payment.succeeded / waiting_for_capture
    W->>Y: getPaymentInfo (проверка)
    W->>W: addInvoicePayment, createCardPayMethod
    Note over W,Y: Через месяц
    W->>Y: Крон: createPayment(payment_method_id)
    Y-->>W: succeeded
```

## Установка

Нужны WHMCS 8.x, PHP 8.0+ и Composer.

```bash
cp -r modules/gateways/* /path/to/whmcs/modules/gateways/
cd /path/to/whmcs
composer require yoomoney/yookassa-sdk-php:^3.0 --working-dir=modules/gateways/yookassarecurring
```

Либо выполните `composer install` в корне этого репозитория и скопируйте `modules/` вместе с `vendor`.

1. В WHMCS: **Setup → Payments → Payment Gateways → All Payment Gateways**, активируйте «ЮKassa: карта с автоплатежом».
2. Укажите Shop ID и секретный ключ из личного кабинета ЮKassa (для проверки подойдёт тестовый магазин с ключом `test_…`).
3. В кабинете ЮKassa: **Интеграция → HTTP-уведомления**, адрес `https://ваш-whmcs/modules/gateways/callback/yookassarecurring.php`, события `payment.succeeded` и `payment.waiting_for_capture`.
4. Автоплатежи нужно отдельно включить у менеджера ЮKassa: без этого `save_payment_method` вернёт ошибку.

## Настройки

| Параметр | По умолчанию | Назначение |
|---|---|---|
| Shop ID, Secret Key | | Доступ к API ЮKassa |
| Сумма привязки карты | 11 | Холд при добавлении карты без счёта |
| Код НДС | 1 (без НДС) | `vat_code` в чеке |
| Предмет расчёта | Услуга | `payment_subject` в чеке |
| Проверять IP уведомлений | Да | Отклонять вебхуки не с адресов ЮKassa. Выключите, если WHMCS стоит за прокси и не видит реальный IP |

## Структура

```
modules/gateways/
├── yookassarecurring.php            # модуль: config, remoteinput, capture, refund
├── yookassarecurring/lib/Helpers.php # клиент API, построение чека
└── callback/yookassarecurring.php   # обработчик вебхуков
```

## Скриншоты

<!-- Добавьте снимки из тестового магазина в docs/screenshots/ -->
| Виджет оплаты | Сохранённая карта | Транзакция в админке |
|---|---|---|
| ![](docs/screenshots/widget.png) | ![](docs/screenshots/paymethod.png) | ![](docs/screenshots/admin.png) |

## Ограничения

- Только рубли и только банковские карты (СБП и ЮMoney для автоплатежей не подключены).
- Если списание возвращает `pending`, счёт закрывается по вебхуку, а не сразу.
- Модуль не обновляет срок действия карты: при перевыпуске клиент привязывает её заново.

## Лицензия

MIT, см. [LICENSE](LICENSE).
