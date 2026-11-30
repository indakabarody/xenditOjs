<?php

/**
 * @file plugins/paymethod/xendit/XenditPaymentForm.inc.php
 *
 * Copyright (c) 2026 Indaka Barody
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class XenditPaymentForm
 * @ingroup plugins_paymethod_xendit
 *
 * @brief Form for Xendit-based payments.
 */

import('lib.pkp.classes.form.Form');

class XenditPaymentForm extends Form
{
    /** @var XenditPaymentPlugin */
    var $_xenditPaymentPlugin;

    /** @var QueuedPayment */
    var $_queuedPayment;

    /**
     * Constructor.
     *
     * @param $xenditPaymentPlugin XenditPaymentPlugin
     * @param $queuedPayment QueuedPayment
     */
    function __construct($xenditPaymentPlugin, $queuedPayment)
    {
        $this->_xenditPaymentPlugin = $xenditPaymentPlugin;
        $this->_queuedPayment = $queuedPayment;
        parent::__construct(null);
    }

    /**
     * @copydoc Form::display()
     */
    function display($request = null, $template = null)
    {
        try {
            $journal = $request->getJournal();
            if (!$journal) {
                throw new \Exception(__('plugins.paymethod.xendit.error.missingContext'));
            }

            $currencyCode = strtoupper(trim((string) $this->_queuedPayment->getCurrencyCode()));
            if (!XenditApiClient::isCurrencySupported($currencyCode)) {
                throw new \Exception(
                    __('plugins.paymethod.xendit.error.unsupportedCurrency', [
                        'currency' => $currencyCode,
                        'supportedCurrencies' => implode(', ', XenditApiClient::getSupportedCurrencies()),
                    ]),
                );
            }

            $paymentAmount = XenditApiClient::formatAmount($this->_queuedPayment->getAmount(), $currencyCode);
            if ($paymentAmount <= 0) {
                throw new \Exception(
                    __('plugins.paymethod.xendit.error.invalidAmount', [
                        'amount' => $this->_queuedPayment->getAmount(),
                    ]),
                );
            }

            $paymentManager = Application::getPaymentManager($journal);
            $paymentName = $paymentManager->getPaymentName($this->_queuedPayment);
            $queuedPaymentId = (int) $this->_queuedPayment->getId();
            $externalId = $this->_xenditPaymentPlugin->buildExternalId($journal->getId(), $queuedPaymentId);

            $user = $request->getUser();
            if (!$user && $this->_queuedPayment->getUserId()) {
                $userDao = DAORegistry::getDAO('UserDAO'); /* @var $userDao UserDAO */
                $user = $userDao->getById($this->_queuedPayment->getUserId());
            }

            $email = $user && $user->getEmail() ? trim((string) $user->getEmail()) : trim((string) $journal->getData('contactEmail'));
            $givenNames = $user ? trim((string) $user->getLocalizedGivenName()) : '';
            $surname = $user ? trim((string) $user->getLocalizedFamilyName()) : '';
            $phoneNumber = $user ? trim((string) $user->getPhone()) : '';

            $successRedirectUrl = $request->url($journal->getPath(), 'payment', 'plugin', [$this->_xenditPaymentPlugin->getName(), 'return', $queuedPaymentId, $externalId]);
            $failureRedirectUrl = $request->url($journal->getPath(), 'payment', 'plugin', [$this->_xenditPaymentPlugin->getName(), 'failure', $queuedPaymentId, $externalId]);

            $invoiceDurationSeconds = $this->_xenditPaymentPlugin->getInvoiceDurationMinutes($journal->getId()) * 60;

            $payload = [
                'external_id' => $externalId,
                'amount' => $paymentAmount,
                'currency' => $currencyCode,
                'description' => $paymentName,
                'invoice_duration' => $invoiceDurationSeconds,
                'payer_email' => $email,
                'customer' => [
                    'given_names' => $givenNames,
                    'surname' => $surname,
                    'email' => $email,
                    'mobile_number' => $phoneNumber,
                ],
                'items' => [
                    [
                        'name' => $paymentName,
                        'quantity' => 1,
                        'price' => $paymentAmount,
                    ],
                ],
                'success_redirect_url' => $successRedirectUrl,
                'failure_redirect_url' => $failureRedirectUrl,
            ];

            $client = $this->_xenditPaymentPlugin->getApiClient($journal->getId());
            $response = $client->createInvoice($payload);

            if (!empty($response['invoice_url'])) {
                $request->redirectUrl($response['invoice_url']);
                return;
            }

            throw new \Exception(
                __('plugins.paymethod.xendit.error.missingInvoiceUrl', [
                    'status' => isset($response['status']) ? (string) $response['status'] : '',
                ]),
            );
        } catch (\Exception $e) {
            error_log(__('plugins.paymethod.xendit.error.transactionException', ['message' => $e->getMessage()]));
            $templateMgr = TemplateManager::getManager($request);
            $templateMgr->assign([
                'pageTitle' => 'plugins.paymethod.xendit.error.title',
                'message' => 'plugins.paymethod.xendit.error',
            ]);
            $templateMgr->display('frontend/pages/message.tpl');
        }
    }
}
