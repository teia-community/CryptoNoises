<?php

namespace CryptoNoises\Networks\Tezos\Hunters;

use CryptoCore\Setapp;
use CryptoNoises\Core\Log;
use CryptoNoises\Entities\EventFlow;
use CryptoNoises\Enum;
use CryptoNoises\GatewayTezos;
use CryptoNoisesTezos\Vendors\Tzkt;
use Exception;

/**
 * Direct messages on teia.art (see Setapp\TeiaChannels): a message posted in a DM is addressed to the other participant.
 * Messages in real channels are addressed to nobody in particular and are skipped.
 *
 * The message text is deliberately not passed on, as for tez.cool's chats: anyone can open a DM with any wallet, so the
 * text would make the bot a channel for spam and phishing links. The notification links to the DM instead.
 */
class TeiaChannelsHunter extends AbstractHunter
{
    public static function GetAllMarketContracts(): array
    {
        return [Setapp\TeiaChannels::ChannelsKTID];
    }

    public static function GetMarketplaceContractByTokenContract(string $tokensContract): ?string
    {
        return null;
    }

    //------------------------------------------------------------------------------------------------------------------

    public function parseTransaction(array $recInit, array $subRecords): bool
    {
        if ($recInit['target'] == Setapp\TeiaChannels::ChannelsKTID && $recInit['entrypoint'] == 'post_message')
            return $this->postMessage($recInit, $subRecords);

        return false;
    }

    private function postMessage(array $recInit, array $subRecords): bool
    {
        try
        {
            $channelId = $recInit['parameter']['value']['channel_id'] ?? null;

            if ($channelId === null)
                throw new Exception('post_message without a channel_id');

            $recipient = self::DmRecipient((string) $channelId, $recInit['sender']);

            // A channel message, or a DM to oneself
            if ($recipient === null)
                return $this->fixEventAsSkipped($recInit, $subRecords);

            $event = new EventFlow();
            $event->initInTezosNetworkByRecord($recInit);

            $event->event_type      = Enum\EventFlowType::TeiaDm;
            $event->sender_address  = $recInit['sender'];
            $event->target_address  = $recipient;
            $event->custom_data     = ['channel_id' => (string) $channelId];

            $this->parser->pushEvent($event);
            return true;
        }
        catch (Exception $e)
        {
            Log::Warning(get_class($this), __FUNCTION__, $e->getMessage()." #{$recInit['id']}");
            return false;
        }
    }

    /** The other participant when the channel is a DM, else null */
    private static function DmRecipient(string $channelId, string $sender): ?string
    {
        $channel = self::BigmapValue(Setapp\TeiaChannels::Bigmap_Channels, $channelId);
        $admins  = self::BigmapValue(Setapp\TeiaChannels::Bigmap_ChannelAdmins, $channelId);

        if (!is_array($channel) || !is_array($admins))
            throw new Exception("channel $channelId not found");

        $creator = $channel['creator'] ?? null;

        if (!empty($channel['hidden']) || !isset($channel['access_mode']['closed']) || count($admins) != 1 || $admins[0] == $creator)
            return null;

        $recipient = $sender == $creator ? $admins[0] : $creator;

        return $recipient != $sender ? $recipient : null;
    }

    /** From this indexer's copy of the bigmap; from TzKT when that does not have it yet */
    private static function BigmapValue(int $bigmap, string $key): ?array
    {
        $value = GatewayTezos\BigmapGate::GetValueByBigmapAndKey($bigmap, $key);

        return is_array($value) ? $value : Tzkt::GetBigmapKeyValue($bigmap, $key);
    }
}
