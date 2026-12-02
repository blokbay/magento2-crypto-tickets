<?php
/**
 * Copyright Blokbay. Licensed under the MIT License, see LICENSE.txt.
 */
declare(strict_types=1);

namespace Blokbay\Tickets\Model;

use Blokbay\Payment\Model\ConnectCore;

/**
 * Status panel of the Blokbay connection (the one of the "Crypto (Blokbay)" payment method) in the languages of this module:
 * the panel and its texts come from the connection helper of the payment module, the texts are translated with the
 * translation files of Magento.
 */
class StatusCore extends ConnectCore
{
    /**
     * @inheritdoc
     */
    public function t($text)
    {
        return (string) __($text);
    }

    /**
     * English texts of the status panel, listed here so that the translation files of this module are built with them.
     *
     * @return array
     */
    public function catalog(): array
    {
        return [
            __('Blokbay does not accept the saved secret key (it was replaced or mistyped): payments cannot be created.'),
            __('Connect again'),
            __('Blokbay could not be reached right now, so the status cannot be shown. Reload this page in a minute.'),
            __('Connected: the API keys are valid.'),
            __('Wallet set: your customers can pay with %s.'),
            __('No wallet address yet: customers cannot pay until you add the address where you want to be paid.'),
            __('Add your wallet'),
            __('Payment notifications are not set up: Blokbay does not know the address of this site, so payments are confirmed only when the customer comes back.'),
            __('Payment notifications go to another site (%s), not to this site.'),
            __('Payment notifications work: last event received on %s.'),
            __('No payment notification has reached this site yet. Send a test event from your Blokbay dashboard and reload this page.'),
            __('Send a test event'),
            __('Last payment received: %1$s %2$s on %3$s.'),
            __('No payment received yet. Make a real test payment of 1 USD and watch it arrive in your wallet.'),
            __('Status'),
            __('Make a 1 USD test payment'),
        ];
    }
}
