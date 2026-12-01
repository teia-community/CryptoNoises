<?php

namespace CryptoNoises\Bots;

use CryptoNoises\Core\Log;
use CryptoNoises\Entities\User;
use CryptoNoises\Localize\Notification;
use CryptoNoises\Networks\Tezos\TezosNetwork;

trait AbstractBot_About
{
    protected function doAboutToken(User $user, ?string $tokenContract, ?string $tokenId): ?Notification
    {
        $tokenContract = trim((string) $tokenContract);
        $tokenId       = trim((string) $tokenId);

        if ($tokenContract === '' && $tokenId === '')
            return Notification\AboutToken_HowToUse::I($user);

        if (!TezosNetwork::IsContractAddressValid($tokenContract))
            return Notification\AboutToken_HowToUse::I($user)
                ->setError('The token address must be a contract address starting with KT1 (36 characters).');

        // Token IDs are natural numbers, of any size
        if (!preg_match('/^[0-9]{1,78}$/', $tokenId))
            return Notification\AboutToken_HowToUse::I($user)
                ->setError($tokenId === '' ? 'The token ID is missing.' : 'The token ID must be a whole number, like 0 or 12345.');

        $tokenEntity = \CryptoNoises\GatewayTezos\Tokens::GetTokenDetails($tokenContract, $tokenId, true);

        if ($tokenEntity === null)
        {
            Log::Notice('AbstractBot_About', 'doAboutToken', "$tokenContract:$tokenId", 'NOT-EXISTS');
            return Notification\AboutToken_NotExists::I($user)
                ->bind('{###TOKEN_CONTRACT###}', $tokenContract)   // both validated above: no markup
                ->bind('{###TOKEN_ID###}',       $tokenId);
        }

        Log::Notice('AbstractBot_About', 'doAboutToken', "$tokenContract:$tokenId", 'OK');
        return Notification\AboutToken::I($user)->setToken($tokenEntity);
    }
}
