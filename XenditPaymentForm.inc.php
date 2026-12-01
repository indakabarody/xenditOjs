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
            $paymentName = trim(strip_tags((string) $paymentManager->getPaymentName($this->_queuedPayment)));
            $paymentDescription = $this->_buildPaymentDescription($paymentName);
            $queuedPaymentId = (int) $this->_queuedPayment->getId();
            $externalId = $this->_xenditPaymentPlugin->buildExternalId($journal->getId(), $queuedPaymentId);

            $client = $this->_xenditPaymentPlugin->getApiClient($journal->getId());

            // Reuse an existing matching PENDING invoice, or fulfill if already PAID/SETTLED.
            try {
                $existingInvoice = $client->getLatestInvoiceByExternalId($externalId);
                if (is_array($existingInvoice) && !empty($existingInvoice['status'])) {
                    $existingStatus = strtoupper((string) $existingInvoice['status']);
                    $existingCurrency = isset($existingInvoice['currency']) ? strtoupper((string) $existingInvoice['currency']) : '';
                    $existingAmount = isset($existingInvoice['paid_amount']) ? $existingInvoice['paid_amount'] : (isset($existingInvoice['amount']) ? $existingInvoice['amount'] : null);
                    $isCurrencyMatch = $existingCurrency === '' || $existingCurrency === $currencyCode;
                    $isAmountMatch = $existingAmount !== null && XenditApiClient::isAmountMatching($paymentAmount, $existingAmount);

                    if (XenditApiClient::isPaidStatus($existingStatus) && $isCurrencyMatch && $isAmountMatch) {
                        $this->_xenditPaymentPlugin->_fulfillPaymentSafely($request, $journal, $this->_queuedPayment);
                        $request->redirectUrl($this->_queuedPayment->getRequestUrl());
                        return;
                    }

                    if ($existingStatus === XENDIT_STATUS_PENDING) {
                        if ($isCurrencyMatch && $isAmountMatch && !empty($existingInvoice['invoice_url'])) {
                            $request->redirectUrl($existingInvoice['invoice_url']);
                            return;
                        }
                        if (!empty($existingInvoice['id'])) {
                            $client->expireInvoice($existingInvoice['id']);
                        }
                    }
                }
            } catch (\Exception $e) {
                error_log(__('plugins.paymethod.xendit.error.transactionException', ['message' => $e->getMessage()]));
            }

            $user = $request->getUser();
            if (!$user && $this->_queuedPayment->getUserId()) {
                $userDao = DAORegistry::getDAO('UserDAO'); /* @var $userDao UserDAO */
                $user = $userDao->getById($this->_queuedPayment->getUserId());
            }

            $email = $user && $user->getEmail() ? trim((string) $user->getEmail()) : trim((string) $journal->getData('contactEmail'));
            $givenNames = $user ? trim((string) $user->getLocalizedGivenName()) : '';
            $surname = $user ? trim((string) $user->getLocalizedFamilyName()) : '';
            $phoneNumber = $user ? trim((string) $user->getPhone()) : '';
            $country = $user ? trim((string) $user->getCountry()) : '';
            $affiliation = $user ? trim((string) $user->getLocalizedAffiliation()) : '';

            $customerData = [
                'given_names' => $givenNames,
                'surname' => $surname,
                'email' => $email,
                'mobile_number' => $phoneNumber,
            ];
            if ($country !== '' || $affiliation !== '') {
                $address = [];
                if ($country !== '') {
                    $address['country'] = $country;
                }
                if ($affiliation !== '') {
                    $address['street_line1'] = $affiliation;
                }
                $customerData['addresses'] = [$address];
            }

            $successRedirectUrl = $request->url($journal->getPath(), 'payment', 'plugin', [$this->_xenditPaymentPlugin->getName(), 'return', $queuedPaymentId, $externalId]);
            $failureRedirectUrl = $request->url($journal->getPath(), 'payment', 'plugin', [$this->_xenditPaymentPlugin->getName(), 'failure', $queuedPaymentId, $externalId]);

            $invoiceDurationSeconds = $this->_xenditPaymentPlugin->getInvoiceDurationMinutes($journal->getId()) * 60;

            $payload = [
                'external_id' => $externalId,
                'amount' => $paymentAmount,
                'currency' => $currencyCode,
                'description' => $paymentDescription,
                'invoice_duration' => $invoiceDurationSeconds,
                'payer_email' => $email,
                'customer' => $customerData,
                'items' => [
                    [
                        'name' => $paymentName,
                        'quantity' => 1,
                        'price' => $paymentAmount,
                        'url' => $this->_queuedPayment->getRequestUrl(),
                    ],
                ],
                'success_redirect_url' => $successRedirectUrl,
                'failure_redirect_url' => $failureRedirectUrl,
                'metadata' => [
                    'ojs_context_id' => (string) $journal->getId(),
                    'ojs_queued_payment_id' => (string) $queuedPaymentId,
                    'ojs_payment_type' => (string) $this->_queuedPayment->getType(),
                    'ojs_assoc_id' => (string) $this->_queuedPayment->getAssocId(),
                ],
            ];

            $notificationChannels = $this->_xenditPaymentPlugin->getNotificationChannels($journal->getId());
            if (!empty($notificationChannels)) {
                $payload['customer_notification_preference'] = [
                    'invoice_created' => $notificationChannels,
                    'invoice_reminder' => $notificationChannels,
                    'invoice_paid' => $notificationChannels,
                ];
            }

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

    /**
     * Build a descriptive invoice description including article or issue title when applicable.
     *
     * @param $baseName string Base payment name from OJSPaymentManager
     * @return string
     */
    function _buildPaymentDescription($baseName)
    {
        $description = $baseName;
        $paymentType = (int) $this->_queuedPayment->getType();
        $assocId = (int) $this->_queuedPayment->getAssocId();

        if ($assocId <= 0) {
            return $description;
        }

        if ((defined('PAYMENT_TYPE_PUBLICATION') && $paymentType === PAYMENT_TYPE_PUBLICATION) || (defined('PAYMENT_TYPE_PURCHASE_ARTICLE') && $paymentType === PAYMENT_TYPE_PURCHASE_ARTICLE)) {
            $submission = Services::get('submission')->get($assocId);
            if ($submission) {
                $title = trim(strip_tags((string) $submission->getLocalizedTitle()));
                if ($title !== '') {
                    $description .= ': ' . $title;
                }
            }
        } elseif (defined('PAYMENT_TYPE_PURCHASE_ISSUE') && $paymentType === PAYMENT_TYPE_PURCHASE_ISSUE) {
            $issueDao = DAORegistry::getDAO('IssueDAO'); /* @var $issueDao IssueDAO */
            $issue = $issueDao->getById($assocId);
            if ($issue) {
                $title = trim(strip_tags((string) $issue->getIssueIdentification()));
                if ($title !== '') {
                    $description .= ': ' . $title;
                }
            }
        }

        return $description;
    }
}
