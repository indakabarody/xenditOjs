<?php

/**
 * @file plugins/paymethod/xendit/classes/XenditApiClient.inc.php
 *
 * Copyright (c) 2026 Indaka Barody
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class XenditApiClient
 * @ingroup plugins_paymethod_xendit
 *
 * @brief HTTP client for communicating with the Xendit Invoices API v2.
 */

define('XENDIT_API_BASE_URL', 'https://api.xendit.co');
define('XENDIT_ENDPOINT_INVOICES', '/v2/invoices');

define('XENDIT_STATUS_PENDING', 'PENDING');
define('XENDIT_STATUS_PAID', 'PAID');
define('XENDIT_STATUS_SETTLED', 'SETTLED');
define('XENDIT_STATUS_EXPIRED', 'EXPIRED');

define('XENDIT_DEFAULT_INVOICE_DURATION_MINUTES', 1440);
define('XENDIT_MIN_INVOICE_DURATION_MINUTES', 1);
define('XENDIT_MAX_INVOICE_DURATION_MINUTES', 525600);
define('XENDIT_HTTP_TIMEOUT', 30);

class XenditApiClient
{
    /** @var string Secret API key issued by Xendit (xnd_development_... or xnd_production_...) */
    var $_secretApiKey;

    /** @var string Webhook verification token issued by Xendit */
    var $_webhookToken;

    /**
     * Constructor.
     *
     * @param $secretApiKey string Xendit Secret API Key
     * @param $webhookToken string Optional Xendit Webhook Verification Token
     */
    function __construct($secretApiKey, $webhookToken = '')
    {
        $this->_secretApiKey = trim((string) $secretApiKey);
        $this->_webhookToken = trim((string) $webhookToken);
    }

    /**
     * Get the list of ISO 4217 currency codes supported by Xendit Invoices API v2.
     *
     * @return array
     */
    static function getSupportedCurrencies()
    {
        return ['IDR', 'PHP', 'USD', 'VND', 'THB', 'MYR', 'SGD'];
    }

    /**
     * Get the list of customer notification channels supported by Xendit Invoices API v2.
     *
     * @return array
     */
    static function getAllowedNotificationChannels()
    {
        return ['email', 'whatsapp', 'sms', 'viber'];
    }

    /**
     * Determine whether the given currency code is supported by Xendit Invoices API v2.
     *
     * @param $currencyCode string Three-letter ISO 4217 currency code
     * @return boolean
     */
    static function isCurrencySupported($currencyCode)
    {
        return in_array(strtoupper(trim((string) $currencyCode)), self::getSupportedCurrencies(), true);
    }

    /**
     * Format a payment amount according to the currency's decimal conventions.
     *
     * @param $amount float|int|string Raw payment amount
     * @param $currencyCode string Three-letter ISO 4217 currency code
     * @return int|float
     */
    static function formatAmount($amount, $currencyCode)
    {
        $currency = strtoupper(trim((string) $currencyCode));
        $zeroDecimalCurrencies = ['IDR', 'VND'];
        if (in_array($currency, $zeroDecimalCurrencies, true)) {
            return (int) round((float) $amount);
        }
        return round((float) $amount, 2);
    }

    /**
     * Determine whether two monetary amounts match within rounding precision.
     *
     * @param $expectedAmount float|int|string Expected amount from OJS
     * @param $receivedAmount float|int|string Received amount from Xendit
     * @return boolean
     */
    static function isAmountMatching($expectedAmount, $receivedAmount)
    {
        return abs(round((float) $expectedAmount, 2) - round((float) $receivedAmount, 2)) < 0.01;
    }

    /**
     * Determine whether a Xendit invoice status represents a completed payment.
     *
     * @param $status string Invoice status returned by Xendit
     * @return boolean
     */
    static function isPaidStatus($status)
    {
        $normalized = strtoupper(trim((string) $status));
        return $normalized === XENDIT_STATUS_PAID || $normalized === XENDIT_STATUS_SETTLED;
    }

    /**
     * Create a Xendit hosted invoice via POST /v2/invoices.
     *
     * @param $payload array Invoice parameters conforming to Xendit Invoices API v2
     * @return array Decoded JSON response from Xendit
     * @throws \Exception If the API request fails or returns an invalid payload
     */
    function createInvoice($payload)
    {
        $sanitizedPayload = $this->sanitizePayload($payload);
        $url = XENDIT_API_BASE_URL . XENDIT_ENDPOINT_INVOICES;
        return $this->_sendRequest('POST', $url, $sanitizedPayload);
    }

    /**
     * Retrieve a single Xendit invoice by its Xendit invoice ID.
     *
     * @param $invoiceId string Xendit invoice ID
     * @return array Decoded JSON invoice object
     * @throws \Exception If the API request fails or returns an invalid payload
     */
    function getInvoiceById($invoiceId)
    {
        $invoiceId = trim((string) $invoiceId);
        if ($invoiceId === '') {
            throw new \Exception(__('plugins.paymethod.xendit.error.invalidApiResponse'));
        }
        $url = XENDIT_API_BASE_URL . XENDIT_ENDPOINT_INVOICES . '/' . rawurlencode($invoiceId);
        return $this->_sendRequest('GET', $url);
    }

    /**
     * Retrieve the most recent Xendit invoice matching the given external_id.
     *
     * @param $externalId string Unique external_id generated by OJS
     * @return array|null Latest invoice array, or null if no invoice is found
     * @throws \Exception If the API request fails or returns an invalid payload
     */
    function getLatestInvoiceByExternalId($externalId)
    {
        $externalId = trim((string) $externalId);
        if ($externalId === '') {
            return null;
        }
        $url = XENDIT_API_BASE_URL . XENDIT_ENDPOINT_INVOICES . '?external_id=' . rawurlencode($externalId);
        $invoices = $this->_sendRequest('GET', $url);

        if (!is_array($invoices) || empty($invoices)) {
            return null;
        }

        // Xendit returns an array of invoices ordered by creation time (newest first).
        if (isset($invoices[0]) && is_array($invoices[0])) {
            return $invoices[0];
        }

        return null;
    }

    /**
     * Expire an existing PENDING Xendit invoice via POST /invoices/{id}/expire!.
     *
     * @param $invoiceId string Xendit invoice ID
     * @return array Decoded JSON invoice object
     * @throws \Exception If the API request fails or returns an invalid payload
     */
    function expireInvoice($invoiceId)
    {
        $invoiceId = trim((string) $invoiceId);
        if ($invoiceId === '') {
            throw new \Exception(__('plugins.paymethod.xendit.error.invalidApiResponse'));
        }
        $url = XENDIT_API_BASE_URL . '/invoices/' . rawurlencode($invoiceId) . '/expire!';
        return $this->_sendRequest('POST', $url);
    }

    /**
     * Validate the incoming x-callback-token header against the configured webhook token.
     *
     * @param $incomingToken string|null Token received in the x-callback-token HTTP header
     * @return boolean
     */
    function isCallbackTokenValid($incomingToken)
    {
        if ($this->_webhookToken === '' || !is_string($incomingToken) || $incomingToken === '') {
            return false;
        }
        return hash_equals($this->_webhookToken, $incomingToken);
    }

    /**
     * Sanitize an invoice payload according to Xendit Invoices API v2 constraints.
     *
     * @param $payload array Raw invoice payload
     * @return array Sanitized invoice payload
     */
    function sanitizePayload($payload)
    {
        $sanitized = [];
        $currency = isset($payload['currency']) ? strtoupper(trim((string) $payload['currency'])) : 'IDR';

        if (isset($payload['external_id'])) {
            $sanitized['external_id'] = $this->_truncateString($payload['external_id'], 255);
        }
        if (isset($payload['amount'])) {
            $sanitized['amount'] = self::formatAmount($payload['amount'], $currency);
        }
        if ($currency !== '') {
            $sanitized['currency'] = $currency;
        }
        if (isset($payload['description']) && trim((string) $payload['description']) !== '') {
            $sanitized['description'] = $this->_truncateString($payload['description'], 255);
        }
        if (isset($payload['invoice_duration'])) {
            $sanitized['invoice_duration'] = max(60, (int) $payload['invoice_duration']);
        }
        if (isset($payload['payer_email'])) {
            $email = trim((string) $payload['payer_email']);
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $sanitized['payer_email'] = $email;
            }
        }
        if (isset($payload['success_redirect_url']) && trim((string) $payload['success_redirect_url']) !== '') {
            $sanitized['success_redirect_url'] = trim((string) $payload['success_redirect_url']);
        }
        if (isset($payload['failure_redirect_url']) && trim((string) $payload['failure_redirect_url']) !== '') {
            $sanitized['failure_redirect_url'] = trim((string) $payload['failure_redirect_url']);
        }

        if (isset($payload['customer']) && is_array($payload['customer'])) {
            $customer = [];
            if (!empty($payload['customer']['given_names'])) {
                $customer['given_names'] = $this->_truncateString($payload['customer']['given_names'], 100);
            }
            if (!empty($payload['customer']['surname'])) {
                $customer['surname'] = $this->_truncateString($payload['customer']['surname'], 100);
            }
            if (!empty($payload['customer']['email'])) {
                $customerEmail = trim((string) $payload['customer']['email']);
                if (filter_var($customerEmail, FILTER_VALIDATE_EMAIL)) {
                    $customer['email'] = $customerEmail;
                }
            }
            if (!empty($payload['customer']['mobile_number'])) {
                $mobile = $this->_sanitizePhoneNumber($payload['customer']['mobile_number']);
                if ($mobile !== '') {
                    $customer['mobile_number'] = $mobile;
                }
            }
            if (!empty($payload['customer']['addresses']) && is_array($payload['customer']['addresses'])) {
                $addresses = [];
                foreach ($payload['customer']['addresses'] as $addr) {
                    if (!is_array($addr)) {
                        continue;
                    }
                    $sanitizedAddr = [];
                    if (!empty($addr['country'])) {
                        $sanitizedAddr['country'] = $this->_truncateString($addr['country'], 64);
                    }
                    if (!empty($addr['street_line1'])) {
                        $sanitizedAddr['street_line1'] = $this->_truncateString($addr['street_line1'], 255);
                    }
                    if (!empty($sanitizedAddr)) {
                        $addresses[] = $sanitizedAddr;
                    }
                }
                if (!empty($addresses)) {
                    $customer['addresses'] = $addresses;
                }
            }
            if (!empty($customer)) {
                $sanitized['customer'] = $customer;
            }
        }

        if (isset($payload['items']) && is_array($payload['items'])) {
            $items = [];
            foreach ($payload['items'] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $itemName = isset($item['name']) ? $this->_truncateString($item['name'], 255) : '';
                $itemPrice = isset($item['price']) ? self::formatAmount($item['price'], $currency) : 0;
                $itemQuantity = isset($item['quantity']) ? max(1, (int) $item['quantity']) : 1;
                if ($itemName !== '' && $itemPrice > 0) {
                    $sanitizedItem = [
                        'name' => $itemName,
                        'quantity' => $itemQuantity,
                        'price' => $itemPrice,
                    ];
                    if (!empty($item['url']) && filter_var(trim((string) $item['url']), FILTER_VALIDATE_URL)) {
                        $sanitizedItem['url'] = trim((string) $item['url']);
                    }
                    $items[] = $sanitizedItem;
                }
            }
            if (!empty($items)) {
                $sanitized['items'] = $items;
            }
        }

        if (isset($payload['customer_notification_preference']) && is_array($payload['customer_notification_preference'])) {
            $allowedChannels = self::getAllowedNotificationChannels();
            $allowedEvents = ['invoice_created', 'invoice_reminder', 'invoice_paid'];
            $notifPref = [];
            foreach ($allowedEvents as $event) {
                if (isset($payload['customer_notification_preference'][$event]) && is_array($payload['customer_notification_preference'][$event])) {
                    $channels = [];
                    foreach ($payload['customer_notification_preference'][$event] as $channel) {
                        $normalizedChannel = strtolower(trim((string) $channel));
                        if (in_array($normalizedChannel, $allowedChannels, true) && !in_array($normalizedChannel, $channels, true)) {
                            $channels[] = $normalizedChannel;
                        }
                    }
                    if (!empty($channels)) {
                        $notifPref[$event] = $channels;
                    }
                }
            }
            if (!empty($notifPref)) {
                $sanitized['customer_notification_preference'] = $notifPref;
            }
        }

        if (isset($payload['metadata']) && is_array($payload['metadata'])) {
            $metadata = [];
            foreach ($payload['metadata'] as $metaKey => $metaVal) {
                if (count($metadata) >= 50) {
                    break;
                }
                $key = $this->_truncateString($metaKey, 40);
                if ($key === '' || $metaVal === null || is_array($metaVal) || is_object($metaVal)) {
                    continue;
                }
                $val = $this->_truncateString($metaVal, 500);
                if ($val !== '') {
                    $metadata[$key] = $val;
                }
            }
            if (!empty($metadata)) {
                $sanitized['metadata'] = $metadata;
            }
        }

        return $sanitized;
    }

    /**
     * Send an authenticated HTTP request to the Xendit API using OJS's HTTP client.
     *
     * @param $method string HTTP method ('GET' or 'POST')
     * @param $url string Target endpoint URL
     * @param $payload array|null Optional JSON-serializable request payload
     * @return array Decoded JSON response array
     * @throws \Exception If the HTTP request fails or the response cannot be decoded
     */
    function _sendRequest($method, $url, $payload = null)
    {
        $headers = [
            'Authorization' => 'Basic ' . base64_encode($this->_secretApiKey . ':'),
            'Accept' => 'application/json',
        ];

        $options = [
            'headers' => $headers,
            'timeout' => XENDIT_HTTP_TIMEOUT,
        ];

        if ($payload !== null) {
            $jsonBody = json_encode($payload);
            if ($jsonBody === false) {
                throw new \Exception(__('plugins.paymethod.xendit.error.invalidApiResponse'));
            }
            $options['headers']['Content-Type'] = 'application/json';
            $options['body'] = $jsonBody;
        }

        $httpClient = Application::get()->getHttpClient();

        try {
            $response = $httpClient->request($method, $url, $options);
        } catch (\GuzzleHttp\Exception\RequestException $e) {
            $errorDetail = $e->getMessage();
            if ($e->hasResponse()) {
                $errorResponse = $e->getResponse();
                $rawErrorBody = trim((string) $errorResponse->getBody());
                $decodedError = json_decode($rawErrorBody, true);
                if (is_array($decodedError) && isset($decodedError['message'])) {
                    $errorCode = isset($decodedError['error_code']) ? $decodedError['error_code'] . ': ' : '';
                    $errorDetail = $errorCode . $decodedError['message'] . ' (HTTP ' . $errorResponse->getStatusCode() . ')';
                } else {
                    $errorDetail = $rawErrorBody . ' (HTTP ' . $errorResponse->getStatusCode() . ')';
                }
            }
            throw new \Exception(__('plugins.paymethod.xendit.error.apiRequest', ['message' => $errorDetail]));
        } catch (\Exception $e) {
            throw new \Exception(__('plugins.paymethod.xendit.error.apiRequest', ['message' => $e->getMessage()]));
        }

        $rawBody = (string) $response->getBody();
        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded)) {
            throw new \Exception(__('plugins.paymethod.xendit.error.invalidApiResponse'));
        }

        return $decoded;
    }

    /**
     * Truncate a string safely to the specified maximum length.
     *
     * @param $value mixed Input value
     * @param $maxLength int Maximum string length
     * @return string
     */
    function _truncateString($value, $maxLength)
    {
        $string = trim((string) $value);
        if (function_exists('mb_substr')) {
            return mb_substr($string, 0, $maxLength, 'UTF-8');
        }
        return substr($string, 0, $maxLength);
    }

    /**
     * Sanitize a phone number for Xendit's E.164-like mobile_number format.
     *
     * Returns an empty string if the number does not contain enough digits to be valid.
     *
     * @param $phoneNumber mixed Raw phone number
     * @return string
     */
    function _sanitizePhoneNumber($phoneNumber)
    {
        $raw = trim((string) $phoneNumber);
        if ($raw === '') {
            return '';
        }

        $hasPlusPrefix = substr($raw, 0, 1) === '+';
        $digitsOnly = preg_replace('/\D/', '', $raw);
        if (strlen($digitsOnly) < 7 || strlen($digitsOnly) > 15) {
            return '';
        }

        return ($hasPlusPrefix ? '+' : '') . $digitsOnly;
    }
}
