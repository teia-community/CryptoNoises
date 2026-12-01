<?php

namespace CryptoNoises\Localize\Notification;

use CryptoNoises\Bots\Core\SlashCommand;
use CryptoNoises\Entities\User;
use CryptoNoises\Localize\Notification;

class ProcessingResult extends Notification
{
    public ?bool $discord_isAllowEphemeralResponse  = true;

    // What the user typed is echoed back: keep a pasted wall of text from making the message too long to send
    const kMAX_NAMES        = 20;
    const kMAX_NAME_LENGTH  = 80;

    // Why the listed items failed, shown under them
    private ?string $hint = null;

    //------------------------------------------------------------------------------------------------------------------

    public static function Success(?User $user, string $processType): self
    {
        $instance = new self($user);

        switch ($processType)
        {
            case 'wallet-delete':   $instance->title = ['✅ Wallets were successfully deleted']; break;
            case 'follow':          $instance->title = ['✅ You are now following']; break;
            case 'unfollow':        $instance->title = ['✅ You unfollowed']; break;
            default:                $instance->title = ['✅ Done']; break;
        }

        return $instance;
    }

    public static function Failed(?User $user, string $processType): self
    {
        $instance = new self($user);

        switch ($processType)
        {
            case 'wallet-add':      $instance->title = ['❌ Failed to add the wallet(s)']; break;
            case 'wallet-delete':   $instance->title = ['❌ Failed to delete the wallet(s)']; break;
            case 'follow':          $instance->title = ['❌ Failed to follow']; break;
            case 'unfollow':        $instance->title = ['❌ Failed to unfollow']; break;
            default:                $instance->title = ['❌ Failed']; break;
        }

        $address = 'a Tezos wallet address (tz1…, tz2…, tz3…, tz4…) or a registered .tez domain';

        $instance->hint = match ($processType)
        {
            'wallet-add'    => "Not recognized. Send $address, optionally followed by a name.",
            'wallet-delete' => 'Not among your wallets. Send an address or .tez domain from '
                                    .$instance->wrapCommand(SlashCommand::WALLETS_LIST).', or its number in that list.',
            'follow', 'unfollow' => "Not recognized. Send $address.",
            default         => null,
        };

        return $instance;
    }

    public function addWalletNames(array $walletNames): void
    {
        $walletNames = array_values(array_filter(array_unique(array_map('trim', $walletNames)), fn ($n) => $n !== ''));
        $more        = count($walletNames) - self::kMAX_NAMES;

        if(self::IsDiscord())
            $this->description[] = '```';

        foreach (array_slice($walletNames, 0, self::kMAX_NAMES) as $walletName)
        {
            if (mb_strlen($walletName) > self::kMAX_NAME_LENGTH)
                $walletName = mb_substr($walletName, 0, self::kMAX_NAME_LENGTH).'…';

            // Typed by the user: no markup of theirs may break the message
            $this->addWalletName(self::IsDiscord() ? str_replace('`', "'", $walletName) : self::SafeText($walletName));
        }

        if ($more > 0)
            $this->addWalletName("… and $more more");

        if(self::IsDiscord())
            $this->description[] = '```';

        if ($this->hint !== null)
            $this->description[] = $this->hint;
    }

    public function addWalletName(string $walletName): void
    {
        if (self::IsTelegram())
        {
            $this->description[] = $walletName;
        }
        else if(self::IsDiscord())
        {
            $this->description[] = '- '.$walletName;
        }
    }
}
