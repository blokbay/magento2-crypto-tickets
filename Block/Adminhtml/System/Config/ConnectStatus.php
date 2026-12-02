<?php
/**
 * Copyright Blokbay. Licensed under the MIT License, see LICENSE.txt.
 */
declare(strict_types=1);

namespace Blokbay\Tickets\Block\Adminhtml\System\Config;

use Blokbay\Tickets\Model\StatusCore;
use Blokbay\Payment\Model\Api;
use Blokbay\Payment\Model\Connect;
use Blokbay\Payment\Model\ConnectCore;
use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\FlagManager;

/**
 * Status of the Blokbay account at the top of the settings of this module. A store has ONE Blokbay account, so the connection
 * ("Connect with Blokbay", wallet-only start, keys and webhook) is made once in the "Crypto (Blokbay)" payment method and this
 * module uses its keys: a second connection would replace the secret key and switch off the payment method.
 */
class ConnectStatus extends Field
{
    /**
     * @param Context $context
     * @param Connect $connect
     * @param Api $api
     * @param FlagManager $flags
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly Connect $connect,
        private readonly Api $api,
        private readonly FlagManager $flags,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @inheritdoc
     */
    public function render(AbstractElement $element)
    {
        $secret = $this->api->secret('secret_key');
        $manage = $this->connect->configUrl();
        $core = $this->connect->core();
        $html = '';
        if ($secret !== '') {
            $account = $core->account($secret);
            if (isset($account['_code']) && (int) $account['_code'] === 200) {
                $this->flags->saveFlag('blokbay_connect_coins', ConnectCore::coins($account));
            }
            $seen = (int) $this->flags->getFlagData('blokbay_connect_webhook_seen');
            $html .= (new StatusCore($core->base()))->statusPanel($account, $seen, $this->connect->siteHost(), $manage);
            $note = __('This module uses the Blokbay connection of the "Crypto (Blokbay)" payment method: connect or reconnect your account there, once for all.');
        } else {
            $note = __('Connect your Blokbay account in the "Crypto (Blokbay)" payment method (one click): this module uses its keys.');
        }
        $html .= '<div id="blokbay-connect-shared" style="background:#fff;border:1px solid #c3c4c7;border-left:4px solid #b8935a;'
            . 'padding:14px 20px;max-width:760px;margin:0 0 14px"><p style="margin:0 0 10px">' . $this->escapeHtml((string) $note)
            . '</p><p style="margin:0"><a class="action-default primary" id="blokbay-connect-open" href="' . $this->escapeUrl($manage) . '">'
            . $this->escapeHtml((string) __('Open the Blokbay payment settings')) . '</a></p></div>';
        return '<tr id="row_blokbay_tickets_connect"><td colspan="4">' . $html . '</td></tr>';
    }
}
