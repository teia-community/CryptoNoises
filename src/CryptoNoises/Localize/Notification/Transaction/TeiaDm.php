<?php

namespace CryptoNoises\Localize\Notification\Transaction;

use CryptoNoises\Entities\User;
use CryptoNoises\Localize\NotificationButton;

/**
 * A direct message to the wallet on teia.art.
 *
 * The message text is not shown on purpose: any wallet can open a DM, and a bot notification must not carry what a
 * stranger wrote. The button opens the DM, where it is read.
 */
class TeiaDm extends AbstractTransaction
{
    public static function I(?User $user): self
    {
        return new self($user);
    }

    public function __construct(?User $user)
    {
        parent::__construct($user);

        if (self::IsTelegram())
        {
            $this->description = [
                '💬 New direct message on Teia',
                '- From: '.$this->presetSenderProfile(),
            ];
        }
        else if (self::IsDiscord())
        {
            $this->title = ['New direct message on Teia'];
            $this->url   = '{###DM_URL###}';

            $this->description = [
                '- From: '.$this->presetSenderProfile(),
            ];

            $this->color = self::COLOR_BLUE;
        }

        $this->buttons[] = [
            NotificationButton::Link('Read it on teia.art', '{###DM_URL###}'),
        ];

        $this->footer = []; // reset!
    }
}
