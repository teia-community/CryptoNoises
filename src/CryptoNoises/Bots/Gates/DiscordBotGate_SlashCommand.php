<?php

namespace CryptoNoises\Bots\Gates;

use CryptoNoises\Bots\Core\SlashCommand;
use CryptoNoises\Bots\Core\UserRequest;
use CryptoNoises\Localize\Phrase;
use CryptoNoises\Models;
use Discord\Builders\MessageBuilder;
use Discord\Discord;
use Discord\Parts\Interactions\Interaction;

trait DiscordBotGate_SlashCommand
{
    public static function OnSlashCommand(Discord $discord, Interaction $interaction, SlashCommand $slashCommand): bool
    {
        $logRecord = Models\Log\BotMessagesDiscord::model()->saveInteraction($interaction);

        $botGate = DiscordBotGate::NewByInteraction($discord, $interaction);

        if ($botGate === null)
        {
            $interaction->respondWithMessage(MessageBuilder::new()->setContent(Phrase::I()->systemError), true);

            $discord->getLogger()->error("Cannot initialize bot-gate", [
                'location'      => 'DiscordBotGate::OnSlashCommand',
                'attributes'    => $interaction->data->getRawAttributes(),
            ]);
            return false;
        }

        $result = false;

        if (!UserRequest::Run(DiscordBotGate::class, function () use (&$result, $botGate, $discord, $interaction, $slashCommand)
            { $result = $botGate->routeBySlashCommand($discord, $interaction, $slashCommand); },
            ['command' => $slashCommand->command, 'vars' => $slashCommand->vars]))
        {
            $botGate->replySystemError();
        }

        return $logRecord->done($result);
    }

    public function routeBySlashCommand(Discord $discord, Interaction $interaction, SlashCommand $slashCommand): bool
    {
        // Options the user left empty are not sent at all
        $address = $slashCommand->vars['address'] ?? null;

        switch ($slashCommand->command)
        {
            case SlashCommand::START:               return $this->start();
            case SlashCommand::HELP:                return $this->help();

            case SlashCommand::SUMMARY:             return $this->walletsSummary();
            case SlashCommand::WALLETS_LIST:        return $this->walletsList();
            case SlashCommand::ADD_WALLET:          return $this->walletAdd($address, null);
            case SlashCommand::DELETE_WALLET:       return $this->walletDelete($address, null);

            case SlashCommand::FOLLOWING:           return $this->following();
            case SlashCommand::FOLLOW:              return $this->follow($address, null);
            case SlashCommand::UNFOLLOW:            return $this->unfollow($address, null);

            case SlashCommand::DOMAINS:             return $this->domains();
            case SlashCommand::OFFERS:              return $this->offers();
            case SlashCommand::COINS:               return $this->coinsRates();

            case SlashCommand::SETTINGS:            return $this->settings();

            case SlashCommand::ABOUT_TOKEN:         return $this->aboutToken($address, $slashCommand->vars['token_id'] ?? null);

            // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - -

            case SlashCommand::REDIRECT_DM:         return $this->redirectDM($interaction);
        }

        // A command registered by an older version of the bot
        $this->sendNotifications($this->doCallbackIsUndefined($this->dcBotConnection->user));
        return false;
    }
}
