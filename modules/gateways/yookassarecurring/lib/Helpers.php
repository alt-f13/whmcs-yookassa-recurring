<?php
/**
 * Shared helpers for the YooKassa recurring gateway module for WHMCS.
 *
 * @license MIT
 */

namespace YooKassaRecurring;

use WHMCS\Database\Capsule;
use YooKassa\Client;

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

class Helpers
{
    public const MODULE = 'yookassarecurring';

    /** Metadata marker for the "bind a card" hold payment. */
    public const PURPOSE_CARD_BINDING = 'card_binding';

    public static function loadSdk(): void
    {
        if (class_exists('\YooKassa\Client')) {
            return;
        }
        $autoload = ROOTDIR . '/modules/gateways/yookassarecurring/vendor/autoload.php';
        if (!is_file($autoload)) {
            throw new \RuntimeException(
                'YooKassa SDK not found. Run "composer install" in modules/gateways/yookassarecurring.'
            );
        }
        require_once $autoload;
    }

    public static function client(array $gateway): Client
    {
        self::loadSdk();
        $client = new Client();
        $client->setAuth($gateway['shopID'], $gateway['secretKey']);

        return $client;
    }

    /** Converts SDK response objects to plain arrays. */
    public static function toArray($object): array
    {
        return json_decode(json_encode($object), true) ?: [];
    }

    public static function idempotenceKey(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Builds a 54-FZ receipt from WHMCS invoice items.
     *
     * - "DD/MM/YYYY - DD/MM/YYYY" service periods become "оплата за N мес."
     * - AddFunds items (balance top-up) are sent as an advance payment.
     */
    public static function buildReceipt(int $invoiceId, array $client, array $gateway): array
    {
        $items = Capsule::table('tblinvoiceitems')
            ->select(['type', 'description', 'amount'])
            ->where('invoiceid', $invoiceId)
            ->get();

        $vatCode = (int) ($gateway['vatCode'] ?: 1);
        $subject = $gateway['paymentSubject'] ?: 'service';

        $out = [];
        foreach ($items as $item) {
            if ((float) $item->amount <= 0) {
                continue;
            }
            $isTopUp = $item->type === 'AddFunds';
            $out[] = [
                'description' => self::receiptDescription($item->description, $isTopUp),
                'quantity' => '1.00',
                'amount' => [
                    'value' => number_format((float) $item->amount, 2, '.', ''),
                    'currency' => 'RUB',
                ],
                'vat_code' => $vatCode,
                'payment_mode' => $isTopUp ? 'advance' : 'full_payment',
                'payment_subject' => $isTopUp ? 'payment' : $subject,
            ];
        }

        return [
            'customer' => self::receiptCustomer($client),
            'items' => $out,
        ];
    }

    /** Receipt for the card binding hold, which is cancelled right away. */
    public static function bindingReceipt(array $client, float $amount, array $gateway): array
    {
        return [
            'customer' => self::receiptCustomer($client),
            'items' => [[
                'description' => 'Привязка карты (платёж будет отменён)',
                'quantity' => '1.00',
                'amount' => [
                    'value' => number_format($amount, 2, '.', ''),
                    'currency' => 'RUB',
                ],
                'vat_code' => (int) ($gateway['vatCode'] ?: 1),
                'payment_mode' => 'full_prepayment',
                'payment_subject' => $gateway['paymentSubject'] ?: 'service',
            ]],
        ];
    }

    private static function receiptCustomer(array $client): array
    {
        $customer = [
            'full_name' => trim(($client['firstname'] ?? '') . ' ' . ($client['lastname'] ?? '')),
        ];
        if (!empty($client['email'])) {
            $customer['email'] = $client['email'];
        }
        $phone = preg_replace('/\D+/', '', (string) ($client['phonenumber'] ?? ''));
        if ($phone !== '') {
            $customer['phone'] = $phone;
        }

        return $customer;
    }

    private static function receiptDescription(string $description, bool $isTopUp): string
    {
        if ($isTopUp) {
            return 'Пополнение баланса';
        }
        $pattern = '/(\d{2}\/\d{2}\/\d{4}) - (\d{2}\/\d{2}\/\d{4})/';
        if (preg_match($pattern, $description, $m)) {
            $start = \DateTime::createFromFormat('d/m/Y', $m[1]);
            $end = \DateTime::createFromFormat('d/m/Y', $m[2]);
            if ($start && $end) {
                $diff = $start->diff($end);
                $months = $diff->y * 12 + $diff->m + 1;
                $description = preg_replace($pattern, "оплата за {$months} мес.", $description);
            }
        }
        // YooKassa limits receipt item descriptions to 128 characters.
        $description = trim(preg_replace('/\s+/u', ' ', $description));

        return mb_substr($description, 0, 128);
    }
}
