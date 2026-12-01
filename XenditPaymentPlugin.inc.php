<?php

/**
 * @file plugins/paymethod/xendit/XenditPaymentPlugin.inc.php
 *
 * Copyright (c) 2026 Indaka Barody
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class XenditPaymentPlugin
 * @ingroup plugins_paymethod_xendit
 *
 * @brief Xendit payment plugin class.
 */

import('lib.pkp.classes.plugins.PaymethodPlugin');

class XenditPaymentPlugin extends PaymethodPlugin
{
    /**
     * @copydoc Plugin::getName()
     */
    function getName()
    {
        return 'XenditPayment';
    }

    /**
     * @copydoc Plugin::getDisplayName()
     */
    function getDisplayName()
    {
        return __('plugins.paymethod.xendit.displayName');
    }

    /**
     * @copydoc Plugin::getDescription()
     */
    function getDescription()
    {
        return __('plugins.paymethod.xendit.description');
    }

    /**
     * @copydoc Plugin::getInstallMigration()
     */
    function getInstallMigration()
    {
        $this->import('classes.migration.XenditPaymentSchemaMigration');
        return new XenditPaymentSchemaMigration();
    }

    /**
     * @copydoc Plugin::register()
     */
    function register($category, $path, $mainContextId = null)
    {
        if (parent::register($category, $path, $mainContextId)) {
            $this->addLocaleData();
            $this->import('classes.XenditApiClient');
            \HookRegistry::register('Form::config::before', [$this, 'addSettings']);
            return true;
        }
        return false;
    }

    /**
     * Add Xendit configuration fields to the payments settings form.
     *
     * @param $hookName string
     * @param $form FormComponent
     */
    public function addSettings($hookName, $form)
    {
        import('lib.pkp.classes.components.forms.context.PKPPaymentSettingsForm'); // Load constant
        if ($form->id !== FORM_PAYMENT_SETTINGS) {
            return;
        }

        $request = Application::get()->getRequest();
        $context = $request->getContext();
        if (!$context) {
            return;
        }

        $callbackUrl = $this->getCallbackUrl($request, $context);
        $invoiceDurationMinutes = $this->getInvoiceDurationMinutes($context->getId());
        $notificationChannels = $this->getNotificationChannels($context->getId());

        $escapedCallbackUrl = htmlspecialchars($callbackUrl, ENT_QUOTES, 'UTF-8');
        $copyLabel = htmlspecialchars(__('plugins.paymethod.xendit.settings.callbackUrl.copy'), ENT_QUOTES, 'UTF-8');
        $copiedLabel = htmlspecialchars(__('plugins.paymethod.xendit.settings.callbackUrl.copied'), ENT_QUOTES, 'UTF-8');
        $callbackHtml = '<p style="margin:0 0 8px 0;">' . __('plugins.paymethod.xendit.settings.callbackUrl.description') . '</p>' . '<div style="display:flex;gap:8px;align-items:center;max-width:100%;">' . '<input type="text" readonly="readonly" value="' . $escapedCallbackUrl . '" ' . 'class="pkpFormField__input pkpFormField--text__input xendit-callback-url-input" ' . 'style="flex:1;min-width:0;width:100%;font-family:monospace;font-size:12px;background:#f8f9fa;" />' . '<button type="button" class="pkpButton xendit-copy-callback-btn" style="white-space:nowrap;flex-shrink:0;" ' . 'data-copy-label="' . $copyLabel . '" data-copied-label="' . $copiedLabel . '">' . $copyLabel . '</button>' . '</div>';

        $templateMgr = TemplateManager::getManager($request);
        $templateMgr->addJavaScript('xenditCallbackCopy', '(function(){if(window.__xenditCopyBound)return;window.__xenditCopyBound=true;document.addEventListener("click",function(e){var inp=e.target.closest(".xendit-callback-url-input");if(inp){inp.select();return;}var btn=e.target.closest(".xendit-copy-callback-btn");if(!btn)return;var target=btn.previousElementSibling;if(!target)return;target.select();target.setSelectionRange(0,99999);if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(target.value);}else{document.execCommand("copy");}btn.textContent=btn.getAttribute("data-copied-label");setTimeout(function(){btn.textContent=btn.getAttribute("data-copy-label");},2000);});})();', [
            'inline' => true,
            'contexts' => 'backend',
        ]);

        $form
            ->addGroup([
                'id' => 'xenditpayment',
                'label' => __('plugins.paymethod.xendit.displayName'),
                'showWhen' => 'paymentsEnabled',
            ])
            ->addField(
                new \PKP\components\forms\FieldText('xenditSecretApiKey', [
                    'label' => __('plugins.paymethod.xendit.settings.secretApiKey'),
                    'description' => __('plugins.paymethod.xendit.settings.secretApiKey.description'),
                    'value' => (string) $this->getSetting($context->getId(), 'xenditSecretApiKey'),
                    'groupId' => 'xenditpayment',
                ]),
            )
            ->addField(
                new \PKP\components\forms\FieldText('xenditWebhookToken', [
                    'label' => __('plugins.paymethod.xendit.settings.webhookToken'),
                    'description' => __('plugins.paymethod.xendit.settings.webhookToken.description'),
                    'value' => (string) $this->getSetting($context->getId(), 'xenditWebhookToken'),
                    'groupId' => 'xenditpayment',
                ]),
            )
            ->addField(
                new \PKP\components\forms\FieldText('xenditInvoiceDuration', [
                    'label' => __('plugins.paymethod.xendit.settings.invoiceDuration'),
                    'description' => __('plugins.paymethod.xendit.settings.invoiceDuration.description'),
                    'inputType' => 'number',
                    'size' => 'small',
                    'value' => (string) $invoiceDurationMinutes,
                    'groupId' => 'xenditpayment',
                ]),
            )
            ->addField(
                new \PKP\components\forms\FieldOptions('xenditNotificationChannels', [
                    'label' => __('plugins.paymethod.xendit.settings.notificationChannels'),
                    'description' => __('plugins.paymethod.xendit.settings.notificationChannels.description'),
                    'type' => 'checkbox',
                    'options' => [['value' => 'email', 'label' => 'Email'], ['value' => 'whatsapp', 'label' => 'WhatsApp'], ['value' => 'sms', 'label' => 'SMS'], ['value' => 'viber', 'label' => 'Viber']],
                    'value' => $notificationChannels,
                    'groupId' => 'xenditpayment',
                ]),
            )
            ->addField(
                new \PKP\components\forms\FieldOptions('xenditNotificationChannels', [
                    'label' => __('plugins.paymethod.xendit.settings.notificationChannels'),
                    'description' => __('plugins.paymethod.xendit.settings.notificationChannels.description'),
                    'type' => 'checkbox',
                    'options' => [
                        ['value' => 'email', 'label' => 'Email'],
                        ['value' => 'whatsapp', 'label' => 'WhatsApp'],
                        ['value' => 'sms', 'label' => 'SMS'],
                        ['value' => 'viber', 'label' => 'Viber'],
                    ],
                    'value' => $notificationChannels,
                    'groupId' => 'xenditpayment',
                ]),
            )
            ->addField(
                new \PKP\components\forms\FieldHTML('xenditCallbackUrlInfo', [
                    'label' => __('plugins.paymethod.xendit.settings.callbackUrl'),
                    'description' => $callbackHtml,
                    'groupId' => 'xenditpayment',
                ]),
            );
    }

    /**
     * @copydoc PaymethodPlugin::saveSettings()
     */
    public function saveSettings($params, $slimRequest, $request)
    {
        $allParams = (array) $slimRequest->getParsedBody();
        $saveParams = [];
        $errors = [];

        $paymentsEnabled = isset($params['paymentsEnabled']) ? (bool) $params['paymentsEnabled'] : isset($allParams['paymentsEnabled']) && ($allParams['paymentsEnabled'] === 'true' || $allParams['paymentsEnabled'] === true);
        $selectedPlugin = isset($allParams['paymentPluginName']) ? (string) $allParams['paymentPluginName'] : '';
        $isXenditSelected = $paymentsEnabled && $selectedPlugin === $this->getName();

        foreach ($allParams as $param => $val) {
            switch ($param) {
                case 'xenditSecretApiKey':
                case 'xenditWebhookToken':
                    $saveParams[$param] = trim((string) $val);
                    break;
                case 'xenditInvoiceDuration':
                    $trimmed = trim((string) $val);
                    if ($trimmed === '') {
                        $saveParams[$param] = XENDIT_DEFAULT_INVOICE_DURATION_MINUTES;
                    } elseif (!ctype_digit($trimmed) || (int) $trimmed < XENDIT_MIN_INVOICE_DURATION_MINUTES || (int) $trimmed > XENDIT_MAX_INVOICE_DURATION_MINUTES) {
                        $errors['xenditInvoiceDuration'] = [__('plugins.paymethod.xendit.settings.invoiceDuration.invalid')];
                    } else {
                        $saveParams[$param] = (int) $trimmed;
                    }
                    break;
                case 'xenditNotificationChannels':
                    $allowedChannels = XenditApiClient::getAllowedNotificationChannels();
                    $filteredChannels = [];
                    if (is_array($val)) {
                        foreach ($val as $channel) {
                            $normalized = strtolower(trim((string) $channel));
                            if (in_array($normalized, $allowedChannels, true) && !in_array($normalized, $filteredChannels, true)) {
                                $filteredChannels[] = $normalized;
                            }
                        }
                    }
                    $saveParams[$param] = $filteredChannels;
                    break;
            }
        }

        if (!array_key_exists('xenditNotificationChannels', $saveParams) && array_key_exists('xenditSecretApiKey', $allParams)) {
            $saveParams['xenditNotificationChannels'] = [];
        }

        $contextId = $request->getContext()->getId();

        if ($isXenditSelected) {
            $effectiveSecretApiKey = array_key_exists('xenditSecretApiKey', $saveParams) ? $saveParams['xenditSecretApiKey'] : trim((string) $this->getSetting($contextId, 'xenditSecretApiKey'));
            $effectiveWebhookToken = array_key_exists('xenditWebhookToken', $saveParams) ? $saveParams['xenditWebhookToken'] : trim((string) $this->getSetting($contextId, 'xenditWebhookToken'));

            if ($effectiveSecretApiKey === '') {
                $errors['xenditSecretApiKey'] = [__('plugins.paymethod.xendit.settings.secretApiKey.required')];
            }
            if ($effectiveWebhookToken === '') {
                $errors['xenditWebhookToken'] = [__('plugins.paymethod.xendit.settings.webhookToken.required')];
            }
        }

        if (!empty($errors)) {
            return $errors;
        }

        foreach ($saveParams as $param => $val) {
            $this->updateSetting($contextId, $param, $val);
        }

        return [];
    }

    /**
     * @copydoc PaymethodPlugin::getPaymentForm()
     */
    function getPaymentForm($context, $queuedPayment)
    {
        if (!$this->isConfigured($context)) {
            return null;
        }
        $this->import('XenditPaymentForm');
        return new XenditPaymentForm($this, $queuedPayment);
    }

    /**
     * @copydoc PaymethodPlugin::isConfigured()
     */
    function isConfigured($context)
    {
        if (!$context) {
            return false;
        }
        $secretApiKey = trim((string) $this->getSetting($context->getId(), 'xenditSecretApiKey'));
        $webhookToken = trim((string) $this->getSetting($context->getId(), 'xenditWebhookToken'));
        return $secretApiKey !== '' && $webhookToken !== '';
    }

    /**
     * Build a configured Xendit API client for the given journal context.
     *
     * @param $contextId int Journal context ID
     * @return XenditApiClient
     */
    function getApiClient($contextId)
    {
        return new XenditApiClient($this->getSetting($contextId, 'xenditSecretApiKey'), $this->getSetting($contextId, 'xenditWebhookToken'));
    }

    /**
     * Get the configured invoice expiry duration in minutes for a journal context.
     *
     * @param $contextId int Journal context ID
     * @return int
     */
    function getInvoiceDurationMinutes($contextId)
    {
        $durationMinutes = (int) $this->getSetting($contextId, 'xenditInvoiceDuration');
        if ($durationMinutes < XENDIT_MIN_INVOICE_DURATION_MINUTES || $durationMinutes > XENDIT_MAX_INVOICE_DURATION_MINUTES) {
            return XENDIT_DEFAULT_INVOICE_DURATION_MINUTES;
        }
        return $durationMinutes;
    }

    /**
     * Get the configured Xendit customer notification channels for a journal context.
     *
     * @param $contextId int Journal context ID
     * @return array
     */
    function getNotificationChannels($contextId)
    {
        $saved = $this->getSetting($contextId, 'xenditNotificationChannels');
        if ($saved === null) {
            return ['email'];
        }
        if (!is_array($saved)) {
            return [];
        }
        $allowedChannels = XenditApiClient::getAllowedNotificationChannels();
        return array_values(array_intersect($saved, $allowedChannels));
    }

    /**
     * Generate the webhook callback URL for a given journal context.
     *
     * @param $request PKPRequest
     * @param $context Context
     * @return string
     */
    function getCallbackUrl($request, $context)
    {
        return $request->url($context->getPath(), 'payment', 'plugin', [$this->getName(), 'callback']);
    }

    /**
     * Construct a deterministic Xendit external_id encoding journal and queued payment IDs.
     *
     * @param $contextId int Journal context ID
     * @param $queuedPaymentId int Queued payment ID
     * @return string
     */
    function buildExternalId($contextId, $queuedPaymentId)
    {
        return sprintf('OJS-%d-%d', (int) $contextId, (int) $queuedPaymentId);
    }

    /**
     * Parse a Xendit external_id generated by buildExternalId() (including legacy timestamped formats).
     *
     * @param $externalId string External invoice identifier
     * @return array|null Associative array with contextId and queuedPaymentId, or null if invalid
     */
    function parseExternalId($externalId)
    {
        if (!is_string($externalId)) {
            return null;
        }
        if (!preg_match('/^OJS-(\d+)-(\d+)(?:-(\d+))?(?:-(\d+))?$/', $externalId, $matches)) {
            return null;
        }
        return [
            'contextId' => (int) $matches[1],
            'queuedPaymentId' => (int) $matches[2],
        ];
    }

    /**
     * Handle incoming Xendit webhooks and customer browser redirects.
     *
     * @param $args array URL path arguments
     * @param $request PKPRequest
     */
    function handle($args, $request)
    {
        $op = isset($args[0]) ? $args[0] : null;
        switch ($op) {
            case 'callback':
                $this->_handleCallback($request);
                return;
            case 'return':
                $this->_handleReturn($args, $request, false);
                return;
            case 'failure':
                $this->_handleReturn($args, $request, true);
                return;
            default:
                $request->redirect(null, 'index');
                return;
        }
    }

    /**
     * Process a server-to-server invoice webhook notification from Xendit.
     *
     * @param $request PKPRequest
     */
    function _handleCallback($request)
    {
        $journal = $request->getJournal();
        $queuedPaymentDao = DAORegistry::getDAO('QueuedPaymentDAO'); /* @var $queuedPaymentDao QueuedPaymentDAO */
        import('classes.payment.ojs.OJSPaymentManager'); // Class definition required for unserializing

        try {
            if (!$journal) {
                throw new \Exception(__('plugins.paymethod.xendit.error.missingContext'));
            }

            $client = $this->getApiClient($journal->getId());
            $incomingToken = $this->_extractCallbackToken();
            if (!$client->isCallbackTokenValid($incomingToken)) {
                error_log(__('plugins.paymethod.xendit.error.callbackException', ['message' => __('plugins.paymethod.xendit.error.invalidCallbackToken')]));
                $this->_sendCallbackResponse(403, 'error', __('plugins.paymethod.xendit.error.invalidCallbackToken'));
                return;
            }

            $payload = $this->_extractCallbackPayload();
            if (empty($payload['id']) || empty($payload['external_id']) || empty($payload['status'])) {
                throw new \Exception(__('plugins.paymethod.xendit.error.invalidCallbackRequest'));
            }

            $parsedOrder = $this->parseExternalId((string) $payload['external_id']);
            if (!$parsedOrder) {
                throw new \Exception(__('plugins.paymethod.xendit.error.missingExternalId'));
            }

            if ($parsedOrder['contextId'] !== (int) $journal->getId()) {
                throw new \Exception(__('plugins.paymethod.xendit.error.contextMismatch'));
            }

            $queuedPayment = $queuedPaymentDao->getById($parsedOrder['queuedPaymentId']);
            if (!$queuedPayment) {
                // Payment has already been fulfilled or expired; acknowledge receipt idempotently.
                $this->_sendCallbackResponse(200, 'ok', __('plugins.paymethod.xendit.callback.ok'));
                return;
            }

            if ((int) $queuedPayment->getContextId() !== (int) $journal->getId()) {
                throw new \Exception(__('plugins.paymethod.xendit.error.contextMismatch'));
            }

            if (!empty($payload['currency']) && strtoupper((string) $payload['currency']) !== strtoupper((string) $queuedPayment->getCurrencyCode())) {
                throw new \Exception(
                    __('plugins.paymethod.xendit.error.currencyMismatch', [
                        'expected' => strtoupper((string) $queuedPayment->getCurrencyCode()),
                        'received' => strtoupper((string) $payload['currency']),
                    ]),
                );
            }

            $status = strtoupper((string) $payload['status']);
            if (XenditApiClient::isPaidStatus($status)) {
                $receivedAmount = isset($payload['paid_amount']) ? $payload['paid_amount'] : (isset($payload['amount']) ? $payload['amount'] : null);
                if ($receivedAmount === null || !XenditApiClient::isAmountMatching($queuedPayment->getAmount(), $receivedAmount)) {
                    throw new \Exception(
                        __('plugins.paymethod.xendit.error.amountMismatch', [
                            'expected' => (string) $queuedPayment->getAmount(),
                            'received' => (string) $receivedAmount,
                        ]),
                    );
                }

                $this->_fulfillPaymentSafely($request, $journal, $queuedPayment);
            } else {
                error_log(
                    __('plugins.paymethod.xendit.callback.nonPaidLog', [
                        'status' => $status,
                        'externalId' => (string) $payload['external_id'],
                    ]),
                );
            }

            $this->_sendCallbackResponse(200, 'ok', __('plugins.paymethod.xendit.callback.ok'));
        } catch (\Exception $e) {
            error_log(__('plugins.paymethod.xendit.error.callbackException', ['message' => $e->getMessage()]));
            $this->_sendCallbackResponse(400, 'error', $e->getMessage());
        }
    }

    /**
     * Handle the customer browser redirect back from Xendit hosted invoice checkout.
     *
     * Verifies authoritative invoice status directly against the Xendit API rather than
     * trusting the redirect path or query parameters.
     *
     * @param $args array URL path arguments
     * @param $request PKPRequest
     * @param $isFailureRedirect boolean True if redirected via failure_redirect_url
     */
    function _handleReturn($args, $request, $isFailureRedirect = false)
    {
        $journal = $request->getJournal();
        $queuedPaymentDao = DAORegistry::getDAO('QueuedPaymentDAO'); /* @var $queuedPaymentDao QueuedPaymentDAO */
        import('classes.payment.ojs.OJSPaymentManager'); // Class definition required for unserializing

        try {
            if (!$journal) {
                throw new \Exception(__('plugins.paymethod.xendit.error.missingContext'));
            }

            $queuedPaymentId = isset($args[1]) ? (int) $args[1] : (int) $request->getUserVar('queuedPaymentId');
            $externalId = isset($args[2]) ? (string) $args[2] : (string) $request->getUserVar('externalId');

            if ($queuedPaymentId <= 0 && $externalId !== '') {
                $parsedOrder = $this->parseExternalId($externalId);
                if ($parsedOrder) {
                    $queuedPaymentId = $parsedOrder['queuedPaymentId'];
                }
            }

            if ($queuedPaymentId <= 0) {
                throw new \Exception(
                    __('plugins.paymethod.xendit.error.invalidQueuedPayment', [
                        'queuedPaymentId' => (string) $queuedPaymentId,
                    ]),
                );
            }

            $queuedPayment = $queuedPaymentDao->getById($queuedPaymentId);
            if (!$queuedPayment) {
                // The server-to-server webhook may have already fulfilled this queued payment.
                $this->_displayMessagePage($request, 'plugins.paymethod.xendit.paymentComplete.title', 'plugins.paymethod.xendit.paymentComplete.message', $request->url(null, 'index'));
                return;
            }

            if ((int) $queuedPayment->getContextId() !== (int) $journal->getId()) {
                throw new \Exception(__('plugins.paymethod.xendit.error.contextMismatch'));
            }

            if ($externalId === '') {
                throw new \Exception(__('plugins.paymethod.xendit.error.missingExternalId'));
            }

            $parsedOrder = $this->parseExternalId($externalId);
            if (!$parsedOrder || $parsedOrder['contextId'] !== (int) $journal->getId() || $parsedOrder['queuedPaymentId'] !== $queuedPaymentId) {
                throw new \Exception(__('plugins.paymethod.xendit.error.missingExternalId'));
            }

            $client = $this->getApiClient($journal->getId());
            $invoice = $client->getLatestInvoiceByExternalId($externalId);
            $status = is_array($invoice) && isset($invoice['status']) ? strtoupper((string) $invoice['status']) : '';

            if (XenditApiClient::isPaidStatus($status)) {
                if (!empty($invoice['currency']) && strtoupper((string) $invoice['currency']) !== strtoupper((string) $queuedPayment->getCurrencyCode())) {
                    throw new \Exception(
                        __('plugins.paymethod.xendit.error.currencyMismatch', [
                            'expected' => strtoupper((string) $queuedPayment->getCurrencyCode()),
                            'received' => strtoupper((string) $invoice['currency']),
                        ]),
                    );
                }

                $receivedAmount = isset($invoice['paid_amount']) ? $invoice['paid_amount'] : (isset($invoice['amount']) ? $invoice['amount'] : null);
                if ($receivedAmount === null || !XenditApiClient::isAmountMatching($queuedPayment->getAmount(), $receivedAmount)) {
                    throw new \Exception(
                        __('plugins.paymethod.xendit.error.amountMismatch', [
                            'expected' => (string) $queuedPayment->getAmount(),
                            'received' => (string) $receivedAmount,
                        ]),
                    );
                }

                // Re-check queued payment immediately before fulfillment to avoid double completion.
                $freshQueuedPayment = $queuedPaymentDao->getById($queuedPaymentId);
                if ($freshQueuedPayment) {
                    $this->_fulfillPaymentSafely($request, $journal, $freshQueuedPayment);
                }

                $request->redirectUrl($queuedPayment->getRequestUrl());
                return;
            }

            if ($status === XENDIT_STATUS_PENDING && !$isFailureRedirect) {
                $this->_displayMessagePage($request, 'plugins.paymethod.xendit.paymentPending.title', 'plugins.paymethod.xendit.paymentPending.message', $queuedPayment->getRequestUrl());
                return;
            }

            $this->_displayMessagePage($request, 'plugins.paymethod.xendit.paymentFailed.title', 'plugins.paymethod.xendit.paymentFailed.message', $queuedPayment->getRequestUrl());
        } catch (\Exception $e) {
            error_log(__('plugins.paymethod.xendit.error.transactionException', ['message' => $e->getMessage()]));
            $this->_displayMessagePage($request, 'plugins.paymethod.xendit.error.title', 'plugins.paymethod.xendit.error');
        }
    }

    /**
     * Fulfill a queued payment safely, supporting unauthenticated server-to-server webhooks.
     *
     * OJSPaymentManager::fulfillQueuedPayment() reads $request->getUser()->getId(), which is
     * null during an unauthenticated webhook request. Temporarily bind the payer User in the
     * Registry when no session user is present, then restore the Registry state afterward.
     *
     * @param $request PKPRequest
     * @param $journal Journal
     * @param $queuedPayment QueuedPayment
     * @throws \Exception If the payer user cannot be resolved
     */
    function _fulfillPaymentSafely($request, $journal, $queuedPayment)
    {
        $sessionUser = $request->getUser();
        $boundTemporaryUser = false;

        if (!$sessionUser) {
            $userDao = DAORegistry::getDAO('UserDAO'); /* @var $userDao UserDAO */
            $paymentUser = $userDao->getById($queuedPayment->getUserId());
            if (!$paymentUser) {
                throw new \Exception(
                    __('plugins.paymethod.xendit.error.userNotFound', [
                        'queuedPaymentId' => (string) $queuedPayment->getId(),
                    ]),
                );
            }
            Registry::set('user', $paymentUser);
            $boundTemporaryUser = true;
        }

        try {
            $paymentManager = Application::getPaymentManager($journal);
            $paymentManager->fulfillQueuedPayment($request, $queuedPayment, $this->getName());
        } finally {
            if ($boundTemporaryUser) {
                Registry::delete('user');
            }
        }
    }

    /**
     * Extract the X-Callback-Token header from the incoming HTTP request.
     *
     * @return string|null
     */
    function _extractCallbackToken()
    {
        if (function_exists('getallheaders')) {
            $headers = getallheaders();
            if (is_array($headers)) {
                foreach ($headers as $key => $value) {
                    if (strcasecmp($key, 'x-callback-token') === 0) {
                        return trim((string) $value);
                    }
                }
            }
        }

        if (isset($_SERVER['HTTP_X_CALLBACK_TOKEN'])) {
            return trim((string) $_SERVER['HTTP_X_CALLBACK_TOKEN']);
        }

        return null;
    }

    /**
     * Extract the JSON webhook payload from the HTTP POST request body.
     *
     * @return array
     */
    function _extractCallbackPayload()
    {
        $rawInput = file_get_contents('php://input');
        if (is_string($rawInput) && trim($rawInput) !== '') {
            $decoded = json_decode($rawInput, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }

    /**
     * Output a JSON HTTP response for Xendit webhook callbacks and terminate cleanly.
     *
     * @param $statusCode int HTTP status code
     * @param $status string Response status ('ok' or 'error')
     * @param $message string Human-readable status message
     */
    function _sendCallbackResponse($statusCode, $status, $message)
    {
        http_response_code((int) $statusCode);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode([
            'status' => (string) $status,
            'message' => (string) $message,
        ]);
        exit();
    }

    /**
     * Render a localized OJS frontend message page.
     *
     * @param $request PKPRequest
     * @param $pageTitleKey string Locale key for page title
     * @param $messageKey string Locale key for message body
     * @param $backLink string|null Optional continue URL
     */
    function _displayMessagePage($request, $pageTitleKey, $messageKey, $backLink = null)
    {
        $templateMgr = TemplateManager::getManager($request);
        $assign = [
            'pageTitle' => $pageTitleKey,
            'message' => $messageKey,
        ];
        if ($backLink) {
            $assign['backLink'] = $backLink;
            $assign['backLinkLabel'] = 'common.continue';
        }
        $templateMgr->assign($assign);
        $templateMgr->display('frontend/pages/message.tpl');
    }
}
