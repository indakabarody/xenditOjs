# Xendit Payment Plugin for OJS 3.3

A payment method (`paymethod`) plugin for **Open Journal Systems (OJS) 3.3** that integrates the [Xendit Payment Gateway](https://docs.xendit.co/docs) (Invoices API v2 hosted checkout) for processing journal fees such as Article Processing Charges (APC / publication fees), subscriptions, and article/issue purchases.

## Features

- **Native OJS 3.3 `PaymethodPlugin` integration** — adds Xendit configuration fields directly inside **Settings > Distribution > Payments**.
- **Zero external Composer dependencies** — communicates with the Xendit Invoices API v2 (`https://api.xendit.co/v2/invoices`) using OJS 3.3's built-in Guzzle HTTP client (`Application::get()->getHttpClient()`), avoiding Guzzle/PHP version conflicts and automatically honoring OJS proxy and SSL settings.
- **Test & Live Mode via Xendit API keys** — seamlessly targets Xendit Test Mode (`xnd_development_...`) or Live Mode (`xnd_production_...`) using the same unified Xendit endpoint.
- **Hosted multi-channel checkout (Xendit Invoices v2)** — supports Virtual Accounts, QRIS, e-wallets, retail outlets, credit/debit cards, and other channels enabled on your Xendit account across supported currencies (`IDR`, `PHP`, `USD`, `VND`, `THB`, `MYR`, `SGD`).
- **Dual verification & asynchronous fulfillment**:
  - **Server-to-server webhook callback** (`payment/plugin/XenditPayment/callback`) with timing-safe `x-callback-token` header verification (`hash_equals`), journal context check, currency check, amount check, and idempotent payment fulfillment (including safe handling of unauthenticated webhook requests in OJS 3.3).
  - **Customer return & failure verification** (`payment/plugin/XenditPayment/return` and `payment/plugin/XenditPayment/failure`) that queries Xendit's `GET /v2/invoices?external_id=...` API directly rather than trusting browser redirect parameters.
- **Configurable invoice expiry duration** — configure unpaid invoice lifetime (1 to 525,600 minutes; default 1,440 minutes / 24 hours).
- **Automatic schema migration for high-value currencies** — widens OJS 3.3's default `completed_payments.amount` column (`DOUBLE(8,2)`, capped at `999999.99`) to `DECIMAL(15,2)` / `NUMERIC(15,2)` on installation so IDR/VND fees ≥ 1,000,000 are recorded accurately.
- **Full localization support** — includes both `.po` (OJS 3.3 native) and `.xml` locale files in `en_US` (English / Singapore), `id_ID` (Indonesian), `th_TH` (Thai), `ms_MY` (Malay / Malaysia & Singapore), `zh_CN` (Simplified Chinese / Singapore), `vi_VN` (Vietnamese), and `fil_PH` (Filipino / Philippines) with zero hardcoded user-facing strings.

## Requirements

- **Open Journal Systems (OJS)**: `3.3.0-x` (tested against OJS 3.3.0-24 architecture)
- **PHP**: `7.3` – `8.2` (matching OJS 3.3 requirements) with `json` and `mbstring` extensions
- **Xendit Account**: Active Test or Live Secret API Key (`Settings > API Keys`) and Webhook Verification Token (`Settings > Webhooks`) from the [Xendit Dashboard](https://dashboard.xendit.co/)
- **Currency**: One of Xendit's supported currencies (`IDR`, `PHP`, `USD`, `VND`, `THB`, `MYR`, `SGD`) enabled on your Xendit account and configured in OJS payment settings
- **HTTPS**: Publicly reachable HTTPS URL for receiving Xendit server-to-server webhook notifications

## Installation

### Option 1: Upload via OJS Dashboard (Recommended)

1. Package the plugin folder named `xendit` as a `.tar.gz` archive:
   ```bash
   tar -czf xendit.tar.gz xendit/
   ```
2. Log in to OJS as a Site Administrator or Journal Manager.
3. Navigate to **Settings > Website > Plugins > Installed Plugins**.
4. Click **Upload A New Plugin**, select `xendit.tar.gz`, and confirm installation.

### Option 2: Manual Installation

1. Copy the plugin directory into your OJS installation at:
   ```text
   <OJS_ROOT>/plugins/paymethod/xendit/
   ```
2. Register the plugin version in OJS so it is recognized by `PluginRegistry` and runs the database migration:
   ```bash
   php lib/pkp/tools/installPluginVersion.php plugins/paymethod/xendit/version.xml
   ```
3. Clear OJS template and data caches if needed (**Administration > Clear Data Caches** and **Clear Template Cache**).

## Configuration

1. Log in as Journal Manager and go to **Settings > Distribution > Payments**.
2. Enable **Payments** (`Enable`).
3. Set **Currency** to a Xendit-supported currency (e.g., **Indonesian Rupiah (`IDR`)**).
4. Select **Xendit Fee Payment** as the **Payment Method**.
5. Configure the **Xendit Fee Payment** settings group:
   - **Secret API Key**: Your Xendit Secret API Key (`xnd_development_...` for Test Mode or `xnd_production_...` for Live Mode) with **Money-In (Invoices) Write & Read** permissions.
   - **Webhook Verification Token**: Your Xendit Webhook Verification Token from **Xendit Dashboard > Settings > Webhooks** (matching your active Test or Live mode).
   - **Invoice Expiry Duration (Minutes)**: Number of minutes before an unpaid Xendit invoice expires (default: `1440` = 24 hours; allowed range: `1`–`525600`).
   - **Webhook Callback URL**: Displayed automatically in the form with a **Copy** button (`https://<your-domain>/<journal-path>/payment/plugin/XenditPayment/callback`). Paste this URL into **Xendit Dashboard > Settings > Webhooks** under **Invoices paid**.
6. Click **Save**.

### Configuring Fee Amounts & Triggering Payments

Once payments are enabled, a **Payments** menu appears in the left navigation sidebar (`/<journal-path>/payments`):

1. Open **Payments > Payment Types** and enter your journal's fee amounts (for example, **Publication Fee** for APCs, **Purchase Article**, or **Purchase Issue**), then click **Save**.
2. To trigger a **Publication Fee** as an Author:
   - An Editor accepts a submission in the **Review** stage (**Accept Submission**) with **Request Publication Fee** enabled.
   - The Author logs in, opens **Tasks** (or the submission dashboard), and clicks **Pay Publication Fee**, which redirects directly to Xendit's hosted invoice checkout page.
3. Completed transactions appear under **Payments > Completed Payments**.

## Payment Flow

1. **Checkout Initiation**: When a reader or author initiates a payment, `XenditPaymentForm` validates the currency and amount, generates a unique `external_id` (`OJS-<contextId>-<queuedPaymentId>-<timestamp>-<rand>`), calls Xendit `POST /v2/invoices` using HTTP Basic Auth, and redirects the user to Xendit's `invoice_url`.
2. **Webhook Callback**: When Xendit sends a `POST` request to `/<journal-path>/payment/plugin/XenditPayment/callback`, `XenditPaymentPlugin` verifies the `x-callback-token` HTTP header using `hash_equals()`, validates the journal context, currency, and paid amount, fulfills the `QueuedPayment` into `completed_payments`, and returns HTTP `200` JSON `{"status":"ok","message":"OK"}`.
3. **Browser Return / Failure Redirect**: When the user is redirected back to `/<journal-path>/payment/plugin/XenditPayment/return/<queuedPaymentId>/<externalId>` (or `failure`), `XenditPaymentPlugin`:
   - Displays a payment completion confirmation if the webhook callback has already fulfilled the queued payment.
   - Otherwise queries Xendit's `GET /v2/invoices?external_id=<externalId>` endpoint to verify authoritative status (`PAID`/`SETTLED` = verified & fulfilled, `PENDING` = pending confirmation page, `EXPIRED`/other = failed/expired page).

## Directory Structure

```text
xendit/
├── index.php
├── version.xml
├── XenditPaymentPlugin.inc.php
├── XenditPaymentForm.inc.php
├── classes/
│   ├── XenditApiClient.inc.php
│   └── migration/
│       └── XenditPaymentSchemaMigration.inc.php
├── locale/
│   ├── en_US/
│   │   ├── locale.po
│   │   └── locale.xml
│   ├── fil_PH/
│   │   ├── locale.po
│   │   └── locale.xml
│   ├── id_ID/
│   │   ├── locale.po
│   │   └── locale.xml
│   ├── ms_MY/
│   │   ├── locale.po
│   │   └── locale.xml
│   ├── th_TH/
│   │   ├── locale.po
│   │   └── locale.xml
│   ├── vi_VN/
│   │   ├── locale.po
│   │   └── locale.xml
│   └── zh_CN/
│       ├── locale.po
│       └── locale.xml
├── LICENSE
└── README.md
```

## Supported Locales

| Locale | Language | Region / Country |
| :--- | :--- | :--- |
| `en_US` | English | International / Singapore / Philippines |
| `id_ID` | Bahasa Indonesia | Indonesia |
| `th_TH` | ภาษาไทย (Thai) | Thailand |
| `ms_MY` | Bahasa Melayu (Malay) | Malaysia / Singapore |
| `zh_CN` | 简体中文 (Simplified Chinese) | Singapore |
| `vi_VN` | Tiếng Việt (Vietnamese) | Vietnam |
| `fil_PH` | Filipino | Philippines |

## Troubleshooting

- **Xendit does not appear in the Payment Method dropdown**: Ensure the plugin is installed in `plugins/paymethod/xendit/` and registered via `php lib/pkp/tools/installPluginVersion.php plugins/paymethod/xendit/version.xml`.
- **Webhook returns HTTP 403 (`Invalid or missing Xendit webhook verification token`)**: Verify that the **Webhook Verification Token** in OJS matches the active Xendit Dashboard environment (Test vs. Live) and that your web server forwards the `x-callback-token` header to PHP.
- **Webhook not updating payment status**: Confirm your OJS site is accessible over public HTTPS (not `localhost`), that the Webhook Callback URL is saved under **Xendit Dashboard > Settings > Webhooks (Invoices paid)**, and inspect your PHP error log for entries prefixed with `Xendit callback exception:` or `Xendit transaction exception:`.
- **`SQLSTATE[22003]: Out of range value for column 'amount'` (IDR/VND ≥ 1,000,000)**: OJS 3.3's default `completed_payments.amount` column is `DOUBLE(8,2)` (max `999999.99`). This plugin includes `XenditPaymentSchemaMigration` to widen the column automatically on installation. If needed, run manually:
  ```sql
  -- MySQL / MariaDB
  ALTER TABLE completed_payments MODIFY COLUMN amount DECIMAL(15, 2) NOT NULL;
  -- PostgreSQL
  ALTER TABLE completed_payments ALTER COLUMN amount TYPE NUMERIC(15, 2);
  ```

## References

- Xendit Documentation: https://docs.xendit.co/docs
- Xendit API Reference: https://docs.xendit.co/apidocs
- Xendit Official PHP SDK Reference: https://github.com/xendit/xendit-php

## License & Copyright

Copyright (c) 2026 Indaka Barody.

This plugin is free software; you can redistribute it and/or modify it under the terms of the GNU General Public License as published by the Free Software Foundation, either version 3 of the License, or (at your option) any later version. See the [LICENSE](LICENSE) file for the full license text.
