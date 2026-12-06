<?php

namespace CryptoNoises\Localize\Notification\Transaction;

use CryptoNoises\Entities\User;
use CryptoNoises\Localize\NotificationButton;

/** A direct message to the wallet on teia.art, with its text (cut at 300 characters). Bound in AbstractBot_Notification_Events. */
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
                self::EMPTY_LINE,
                '<i>“{###COMMENT###}”</i>',
                self::EMPTY_LINE,
                '- From: '.$this->presetSenderProfile(),
            ];
        }
        else if (self::IsDiscord())
        {
            $this->title = ['New direct message on Teia'];
            $this->url   = '{###DM_URL###}';

            $this->description = [
                '> {###COMMENT###}',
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
