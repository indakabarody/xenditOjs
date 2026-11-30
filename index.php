<?php

/**
 * @defgroup plugins_paymethod_xendit Xendit Payment Processing Plugin
 */

/**
 * @file plugins/paymethod/xendit/index.php
 *
 * Copyright (c) 2026 Indaka Barody
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @ingroup plugins_paymethod_xendit
 * @brief Wrapper for Xendit payment plugin.
 */

require_once 'XenditPaymentPlugin.inc.php';

return new XenditPaymentPlugin();
