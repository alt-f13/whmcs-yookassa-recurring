<?php
/**
 * YooKassa webhook endpoint for the yookassarecurring gateway.
 *
 * Subscribe to payment.succeeded and payment.waiting_for_capture in the
 * YooKassa dashboard and point them to:
 *   https://<whmcs>/modules/gateways/callback/yookassarecurring.php
 *
 * The webhook body is never trusted: only the payment id is taken from it,
 * and the payment itself is re-read from the YooKassa API.
 *
 * @license MIT
 */

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';
require_once __DIR__ . '/../yookassarecurring/lib/Helpers.php';

use YooKassaRecurring\Helpers;

$gatewayModule = Helpers::MODULE;
$gateway = getGatewayVariables($gatewayModule);
if (!$gateway['type']) {
    http_response_code(404);
    exit('Module not activated');
}

$client = Helpers::client($gateway);

if ($gateway['checkNotificationIp'] === 'on' && !$client->isNotificationIPTrusted($_SERVER['REMOTE_ADDR'] ?? '')) {
    logTransaction($gateway['name'], ['ip' => $_SERVER['REMOTE_ADDR'] ?? ''], 'Untrusted IP');
    http_response_code(403);
    exit;
}

$body = json_decode(file_get_contents('php://input'), true);
$paymentId = $body['object']['id'] ?? '';
if (($body['type'] ?? '') !== 'notification' || !preg_match('/^[0-9a-f-]{36}$/i', $paymentId)) {
    http_response_code(400);
    exit;
}

try {
    $payment = Helpers::toArray($client->getPaymentInfo($paymentId));
} catch (\Exception $e) {
    logTransaction($gateway['name'], $e->getMessage(), 'API error');
    http_response_code(500); // YooKassa will retry
    exit;
}

$status = $payment['status'] ?? '';
$metadata = $payment['metadata'] ?? [];
$userId = (int) ($metadata['userid'] ?? 0);
$method = $payment['payment_method'] ?? [];

/** Saves the card as a WHMCS pay method unless it is already stored. */
$saveCard = function () use ($userId, $method, $gatewayModule) {
    if (!$userId || empty($method['saved']) || ($method['type'] ?? '') !== 'bank_card') {
        return;
    }
    $whmcsClient = \WHMCS\User\Client::find($userId);
    if ($whmcsClient) {
        foreach ($whmcsClient->payMethods as $payMethod) {
            if ($payMethod->gateway_name === $gatewayModule
                && $payMethod->payment->getRemoteToken() === $method['id']) {
                return;
            }
        }
    }
    $card = $method['card'];
    createCardPayMethod(
        $userId,
        $gatewayModule,
        $card['last4'],
        $card['expiry_month'] . substr($card['expiry_year'], -2),
        $card['card_type'] ?? 'Card',
        null,
        null,
        $method['id']
    );
};

if ($status === 'waiting_for_capture'
    && ($metadata['purpose'] ?? '') === Helpers::PURPOSE_CARD_BINDING) {
    try {
        $saveCard();
        $cancel = $client->cancelPayment($paymentId, Helpers::idempotenceKey());
        logTransaction($gateway['name'], Helpers::toArray($cancel), 'Card saved, hold cancelled');
    } catch (\Exception $e) {
        logTransaction($gateway['name'], $e->getMessage(), 'Card binding error');
    }
    exit;
}

if ($status !== 'succeeded' || empty($payment['paid'])) {
    exit;
}

$invoiceId = checkCbInvoiceID((int) ($metadata['invoiceid'] ?? 0), $gateway['name']);
checkCbTransID($paymentId);

$amount = (float) $payment['amount']['value'];
$invoice = \WHMCS\Billing\Invoice::find($invoiceId);
if ($gateway['convertto']) {
    $currency = getCurrency($invoice->userid);
    $amount = convertCurrency($amount, $gateway['convertto'], $currency['id']);
}
// Rounding after currency conversion must not leave a 0.01 balance.
if ($invoice && abs((float) $invoice->total - $amount) < 1) {
    $amount = (float) $invoice->total;
}

try {
    $saveCard();
} catch (\Exception $e) {
    logTransaction($gateway['name'], $e->getMessage(), 'Card save error');
}

addInvoicePayment($invoiceId, $paymentId, $amount, 0, $gatewayModule);
logTransaction($gateway['name'], $payment, 'Successful');
