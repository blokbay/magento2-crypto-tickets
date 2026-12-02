<?php
/**
 * Copyright Blokbay. Licensed under the MIT License, see LICENSE.txt.
 */
declare(strict_types=1);

namespace Blokbay\Tickets\Model\Attribute\Backend;

use Blokbay\Tickets\Model\Config;
use Blokbay\Tickets\Model\Shares;
use Magento\Eav\Model\Entity\Attribute\Backend\AbstractBackend;
use Magento\Framework\Exception\LocalizedException;

/**
 * Checks the shares of a product before it is saved: valid EIP-55 wallets, no duplicates, shares below 100% that do
 * not add up to more than 100%, at most 6 partners. Wallets are stored in their checksummed form.
 */
class Partners extends AbstractBackend
{
    /**
     * @param Shares $shares
     * @param Config $config
     */
    public function __construct(
        private readonly Shares $shares,
        private readonly Config $config
    ) {
    }

    /**
     * @inheritdoc
     */
    public function beforeSave($object)
    {
        $raw = [
            'organizer_name' => (string) $object->getData('blokbay_tk_org_name'),
            'organizer_wallet' => (string) $object->getData('blokbay_tk_org_wallet'),
            'partners' => $this->config->parseLines((string) $object->getData('blokbay_tk_partners')),
        ];
        $res = $this->shares->normalize($raw);
        if ($res['errors']) {
            $lines = [];
            foreach ($res['errors'] as $e) {
                $lines[] = $this->config->errorText($e['code'], (int) $e['row']);
            }
            throw new LocalizedException(__('Crypto ticket split: %1', implode(' ', $lines)));
        }
        $cfg = $res['config'];
        $object->setData('blokbay_tk_org_wallet', $cfg['organizer_wallet']);
        $object->setData('blokbay_tk_partners', $this->config->formatLines($cfg['partners']));
        return parent::beforeSave($object);
    }
}
