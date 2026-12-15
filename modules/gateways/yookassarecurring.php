<?php
/**
 * YooKassa (ЮKassa) recurring payments gateway for WHMCS.
 *
 * Tokenised remote-input gateway: the client binds a card through the
 * YooKassa checkout widget, WHMCS stores only the YooKassa payment method id,
 * and renewals are charged automatically by the WHMCS cron via _capture().
 *
 * @license MIT
 */

use WHMCS\Billing\Payment\Transaction\Information;
use WHMCS\Carbon;
use YooKassaRecurring\Helpers;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/yookassarecurring/lib/Helpers.php';

function yookassarecurring_MetaData()
{
    return [
        'DisplayName' => 'ЮKassa (рекуррентные платежи)',
        'APIVersion' => '1.1',
    ];
}

function yookassarecurring_config()
{
    return [
        'FriendlyName' => [
            'Type' => 'System',
            'Value' => 'ЮKassa: карта с автоплатежом',
        ],
        'shopID' => [
            'FriendlyName' => 'Shop ID',
            'Type' => 'text',
            'Size' => '25',
            'Description' => 'Идентификатор магазина в личном кабинете ЮKassa',
        ],
        'secretKey' => [
            'FriendlyName' => 'Secret Key',
            'Type' => 'password',
            'Size' => '60',
            'Description' => 'Секретный ключ API (test_… или live_…)',
        ],
        'bindingAmount' => [
            'FriendlyName' => 'Сумма привязки карты',
            'Type' => 'text',
            'Size' => '6',
            'Default' => '11',
            'Description' => 'Холдируется при добавлении карты без счёта и сразу отменяется',
        ],
        'vatCode' => [
            'FriendlyName' => 'Код НДС (54-ФЗ)',
            'Type' => 'dropdown',
            'Options' => [
                '1' => '1: без НДС',
                '2' => '2: 0%',
                '3' => '3: 10%',
                '4' => '4: 20%',
            ],
            'Default' => '1',
        ],
        'paymentSubject' => [
            'FriendlyName' => 'Предмет расчёта',
            'Type' => 'dropdown',
            'Options' => [
                'service' => 'Услуга',
                'commodity' => 'Товар',
            ],
            'Default' => 'service',
        ],
        'checkNotificationIp' => [
            'FriendlyName' => 'Проверять IP уведомлений',
            'Type' => 'yesno',
            'Default' => 'on',
            'Description' => 'Принимать вебхуки только с адресов ЮKassa. Выключите, если WHMCS за прокси без X-Forwarded-For.',
        ],
    ];
}

/**
 * The card data never touches WHMCS: it is entered in the YooKassa widget.
 */
function yookassarecurring_nolocalcc()
{
}

/**
 * Renders the YooKassa checkout widget.
 *
 * With an invoice amount: pays the invoice and saves the card for renewals.
 * Without an amount (client adds a card in the client area): holds a small
 * amount that the webhook cancels once the card is saved.
 */
function yookassarecurring_remoteinput($params)
{
    $client = Helpers::client($params);
    $systemUrl = rtrim($params['systemurl'], '/') . '/';
    $invoiceId = (int) $params['invoiceid'];
    $clientDetails = $params['clientdetails'];
    $amount = (float) $params['amount'];

    if ($amount > 0) {
        $request = [
            'amount' => [
                'value' => number_format($amount, 2, '.', ''),
                'currency' => $params['currency'] ?: 'RUB',
            ],
            'capture' => true,
            'description' => 'Счёт №' . $invoiceId,
            'receipt' => Helpers::buildReceipt($invoiceId, $clientDetails, $params),
        ];
        $returnUrl = $systemUrl . 'viewinvoice.php?id=' . $invoiceId;
    } else {
        $bindingAmount = (float) ($params['bindingAmount'] ?: 11);
        $request = [
            'amount' => [
                'value' => number_format($bindingAmount, 2, '.', ''),
                'currency' => 'RUB',
            ],
            'capture' => false,
            'description' => 'Привязка карты',
            'receipt' => Helpers::bindingReceipt($clientDetails, $bindingAmount, $params),
        ];
        $returnUrl = $systemUrl . 'index.php?rp=/account/paymentmethods';
    }

    $request += [
        'confirmation' => ['type' => 'embedded'],
        'save_payment_method' => true,
        'metadata' => [
            'invoiceid' => (string) $invoiceId,
            'userid' => (string) $clientDetails['id'],
            'purpose' => $amount > 0 ? 'invoice' : Helpers::PURPOSE_CARD_BINDING,
        ],
    ];

    try {
        $payment = Helpers::toArray($client->createPayment($request, Helpers::idempotenceKey()));
    } catch (\Exception $e) {
        logModuleCall(Helpers::MODULE, 'remoteinput', $request, $e->getMessage());

        return '<div class="alert alert-danger">Не удалось открыть форму оплаты. Попробуйте позже.</div>';
    }
    logModuleCall(Helpers::MODULE, 'remoteinput', $request, $payment);

    $token = json_encode($payment['confirmation']['confirmation_token'] ?? '');
    $returnUrl = json_encode($returnUrl);

    return <<<HTML
<div id="yookassa-payment-form"></div>
<script src="https://yookassa.ru/checkout-widget/v1/checkout-widget.js"></script>
<script>
  (function () {
    var checkout = new window.YooMoneyCheckoutWidget({
      confirmation_token: {$token},
      return_url: {$returnUrl},
      error_callback: function (error) { console.error(error); }
    });
    checkout.render('yookassa-payment-form');
  })();
</script>
HTML;
}

/**
 * Charges a saved card. Called by the WHMCS cron for renewal invoices and
 * when the client pays with a stored pay method.
 */
function yookassarecurring_capture($params)
{
    if (empty($params['gatewayid'])) {
        return ['status' => 'declined', 'declinereason' => 'No saved YooKassa payment method'];
    }

    $client = Helpers::client($params);
    $invoiceId = (int) $params['invoiceid'];
    $request = [
        'payment_method_id' => $params['gatewayid'],
        'amount' => [
            'value' => number_format((float) $params['amount'], 2, '.', ''),
            'currency' => $params['currency'] ?: 'RUB',
        ],
        'capture' => true,
        'description' => 'Счёт №' . $invoiceId,
        'metadata' => [
            'invoiceid' => (string) $invoiceId,
            'userid' => (string) $params['clientdetails']['id'],
            'purpose' => 'renewal',
        ],
        'receipt' => Helpers::buildReceipt($invoiceId, $params['clientdetails'], $params),
    ];

    try {
        $payment = Helpers::toArray($client->createPayment($request, Helpers::idempotenceKey()));
    } catch (\Exception $e) {
        return ['status' => 'error', 'rawdata' => $e->getMessage()];
    }

    $status = $payment['status'] ?? '';
    if ($status === 'succeeded') {
        return [
            'status' => 'success',
            'transid' => $payment['id'],
            'fee' => isset($payment['income_amount'])
                ? (float) $payment['amount']['value'] - (float) $payment['income_amount']['value']
                : 0,
            'rawdata' => $payment,
        ];
    }
    if ($status === 'pending') {
        // Final status arrives via the payment.succeeded webhook.
        return ['status' => 'pending', 'transid' => $payment['id'], 'rawdata' => $payment];
    }

    return [
        'status' => 'declined',
        'declinereason' => $payment['cancellation_details']['reason'] ?? $status,
        'rawdata' => $payment,
    ];
}

function yookassarecurring_refund($params)
{
    $client = Helpers::client($params);
    $request = [
        'payment_id' => $params['transid'],
        'amount' => [
            'value' => number_format((float) $params['amount'], 2, '.', ''),
            'currency' => $params['currency'] ?: 'RUB',
        ],
    ];

    try {
        $refund = Helpers::toArray($client->createRefund($request, Helpers::idempotenceKey()));
    } catch (\Exception $e) {
        return ['status' => 'error', 'rawdata' => $e->getMessage()];
    }

    return [
        'status' => ($refund['status'] ?? '') === 'succeeded' ? 'success' : 'error',
        'transid' => $refund['id'] ?? '',
        'rawdata' => $refund,
    ];
}

function yookassarecurring_adminstatusmsg($params)
{
    if (empty($params['gatewayid'])) {
        return [];
    }

    return [
        'type' => 'info',
        'title' => 'ЮKassa: автоплатёж',
        'msg' => 'У клиента привязана карта для автоматического списания, payment_method_id: '
            . htmlspecialchars($params['gatewayid']),
    ];
}

function yookassarecurring_TransactionInformation(array $params = []): Information
{
    $client = Helpers::client($params);
    $payment = Helpers::toArray($client->getPaymentInfo($params['transactionId']));

    $amount = (float) ($payment['amount']['value'] ?? 0);
    $income = (float) ($payment['income_amount']['value'] ?? $amount);

    return (new Information())
        ->setTransactionId($payment['id'] ?? $params['transactionId'])
        ->setAmount($amount)
        ->setCurrency($payment['amount']['currency'] ?? 'RUB')
        ->setType($payment['payment_method']['type'] ?? '')
        ->setCreated(Carbon::parse($payment['created_at'] ?? 'now'))
        ->setDescription($payment['description'] ?? '')
        ->setFee($amount - $income)
        ->setStatus($payment['status'] ?? '')
        ->setAdditionalDatum('metadata', json_encode($payment['metadata'] ?? []));
}
