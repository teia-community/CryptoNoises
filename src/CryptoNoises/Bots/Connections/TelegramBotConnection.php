<?php

namespace CryptoNoises\Bots\Connections;

use CryptoNoises\Bots\Core\NotificationSendFailedException;
use CryptoNoises\Config;
use CryptoNoises\Core\Log;
use CryptoNoises\Entities\CallbackAction;
use CryptoNoises\Entities\User;
use CryptoNoises\Localize\Notification;
use CryptoNoises\Localize\NotificationButton;
use CryptoNoises\Models;
use Exception;
use Throwable;
use TuriBot\Client;

/**
 * https://core.telegram.org/bots/api
 * https://core.telegram.org/bots/api#available-methods
 *
 * https://core.telegram.org/bots/api#html-style
 */
class TelegramBotConnection
{
    // Keep in sync with the log_bot_messages.query_type enum
    const kQUERY_TYPE_Message               = 'message';
    const kQUERY_TYPE_MessageEdited         = 'message:edited';
    const kQUERY_TYPE_CallbackQuery         = 'callback_query';
    const kQUERY_TYPE_UserAction            = 'user_action';
    const kQUERY_TYPE_ApiResponse           = 'api:response';
    const kQUERY_TYPE_ApiSendMessage        = 'api:send-message';

    const FORMAT_HTML                       = 'HTML';

    // Bot API 7.0 replaced the "disable_web_page_preview" flag by the LinkPreviewOptions object
    const LINK_PREVIEW_DISABLED             = ['is_disabled' => true];
    protected string $apiKey;
    protected ?Client $client;

    public User $user;
    #           $user->platformUserId     is telegram_user_id
    #           $user->platformChannelId  is telegram_chat_id

    public TelegramBotWebhook $webhook;

    //------------------------------------------------------------------------------------------------------------------

    public function __construct(string $apiKey = TELEGRAM_BOT_API)
    {
        $this->apiKey = $apiKey;
        $this->client = $this->buildClient($this->apiKey);

        $this->webhook = new TelegramBotWebhook($this);
    }

    //------------------------------------------------------------------------------------------------------------------

    private static array $clients = [];

    private function buildClient(string $apiKey): Client
    {
        if (!isset(self::$clients[$apiKey]))
            self::$clients[$apiKey] = new Client($apiKey, false);

        return self::$clients[$apiKey];
    }

    //------------------------------------------------------------------------------------------------------------------

    public function getBotId(): ?int
    {
        return self::UnpackBotId($this->apiKey);
    }

    public static function UnpackBotId($apiKey): ?int
    {
        if ($apiKey == '')
            return null;

        $channelId = explode(':', $apiKey, 2)[0];

        return is_numeric($channelId) ? $channelId : null;
    }

    //------------------------------------------------------------------------------------------------------------------

    public function initUserByTelegramIds($telegramUserId, $telegramChatId): bool
    {
        $user = User::GetOrCreatePlatformUser(Config::kPLATFORM_Telegram, $telegramUserId, $telegramChatId);

        if ($user == null)
        {
            Log::Error(get_class($this), __FUNCTION__, "Cannot find user item", [
                'telegramUserId' => $telegramUserId,
                'telegramChatId' => $telegramChatId,
            ]);
            return false;
        }

        return $this->initInnerData($user);
    }

    public function initUserById($userId): bool
    {
        $user = User::GetByUserId($userId);

        if ($user == null)
        {
            Log::Error(get_class($this), __FUNCTION__, "Cannot find user item", [
                'user_id' => $userId,
            ]);
            return false;
        }

        return $this->initInnerData($user);
    }

    private function initInnerData(User $user): bool
    {
        $this->user = $user;
        return true;
    }

    //------------------------------------------------------------------------------------------------------------------
    // Send notification

    public function sendBotNotifications(?Notification $notification): void
    {
        while ($notification !== null)
        {
            $this->sendNotification($notification);
            $notification = $notification->next;
        }

        if ($this->webhook->isCallback())
            $this->answerCallbackQuery(''); // Just to hide "Loading..." bar
    }

    const kDELIVERY_RETRY_DELAY             = 3; // seconds

    private ?string $lastSendError = null;
    private ?int $lastSendErrorCode = null;

    //------------------------------------------------------------------------------------------------------------------
    // Telegram's limits (core.telegram.org/bots/faq): about one message a second in a chat, 20 a minute in a group or
    // channel, about 30 a second in all. Past them it answers 429 with parameters.retry_after. The notifier paces its
    // sends to stay under them - a backlog for one user (an indexer catching up, say) would otherwise hit 429 within
    // a second - and every send waits out a 429 instead of failing. Interactive replies are not paced: a short burst
    // in answer to a user's own command is within what Telegram allows.

    const kPACE_CHAT_SEC                    = 1.05;
    const kPACE_GROUP_SEC                   = 3.1;      // groups and channels: chat ids below zero
    const kPACE_ALL_SEC                     = 0.04;
    const kMAX_429_RETRIES                  = 3;
    const kMAX_RETRY_AFTER_SEC              = 60;

    /** @var array<string, float> chat id => when the last message went to it (this process) */
    private static array $lastSentAt = [];
    private static float $lastAnySentAt = 0;

    /** Set on the notifier path (deliverBotNotifications) */
    private bool $paced = false;

    /**
     * Runs one Bot API call to the current chat: paced on the notifier path, and repeated after a 429 once Telegram's
     * retry_after has passed (up to kMAX_429_RETRIES times, each wait at most kMAX_RETRY_AFTER_SEC).
     */
    private function throttled(callable $request)
    {
        $chat = (string) ($this->user->platformChannelId ?? '');

        for ($attempt = 0; ; $attempt++)
        {
            if ($this->paced)
                $this->waitForSendSlot($chat);

            $result = $request();
            self::$lastSentAt[$chat] = self::$lastAnySentAt = microtime(true);

            $retryAfter = (is_object($result) && empty($result->ok) && (int) ($result->error_code ?? 0) === 429)
                ? max(1, (int) ($result->parameters->retry_after ?? 1))
                : null;

            if ($retryAfter === null || $attempt >= self::kMAX_429_RETRIES || $retryAfter > self::kMAX_RETRY_AFTER_SEC
                || \CryptoCore\Process\Shutdown::Requested())
                return $result;

            Log::Notice(get_class($this), __FUNCTION__, "Telegram rate limit for chat $chat: retrying in {$retryAfter} s");
            sleep($retryAfter + 1);
        }
    }

    private function waitForSendSlot(string $chat): void
    {
        $interval = str_starts_with($chat, '-') ? self::kPACE_GROUP_SEC : self::kPACE_CHAT_SEC;
        $readyAt  = max((self::$lastSentAt[$chat] ?? 0) + $interval, self::$lastAnySentAt + self::kPACE_ALL_SEC);
        $wait     = $readyAt - microtime(true);

        if ($wait > 0)
            usleep((int) ($wait * 1e6));
    }

    /**
     * Notifier path: every message must reach Telegram. A failed message is sent once more after a short delay,
     * then the failure is reported to the caller (already delivered messages of the chain are not sent again).
     *
     * @throws NotificationSendFailedException
     */
    public function deliverBotNotifications(?Notification $notification): void
    {
        $this->paced = true;

        while ($notification !== null)
        {
            if (!$this->sendNotification($notification))
            {
                sleep(self::kDELIVERY_RETRY_DELAY);

                if (!$this->sendNotification($notification))
                    throw new NotificationSendFailedException('Telegram: '.($this->lastSendError ?? 'unknown error'));
            }

            $notification = $notification->next;
        }
    }

    private bool $didUpdateMessage = false;

    private function sendNotification(Notification $notification): bool
    {
        if (!$this->didUpdateMessage)
        {
            $editMessageId = $this->webhook->isCallback() ? $this->webhook->getMessageId() : null;
            $this->didUpdateMessage = true;
        }
        else
        {
            $editMessageId = null;
        }

        // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - -

        if ($notification instanceof Notification\System_Skip)
            return true;

        if ($notification instanceof Notification\System_Delete && $editMessageId !== null)
        {
            $this->deleteMessage($editMessageId);
            return true;
        }

        // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - -

        list ($message, $imageUrl, $videoUrl, $inlineKeyboard) = $this->buildMessage($notification);

        if ($videoUrl && $imageUrl)
        {
            $result = $this->sendVideo($videoUrl, $imageUrl, $message, $inlineKeyboard);

            if ($result)
                return true;

            // Still rate-limited after the retries: a text-only message now would be refused too
            if ($this->lastSendErrorCode === 429)
                return false;
        }
        else if ($imageUrl)
        {
            $result = $this->sendPhoto($imageUrl, $message, $inlineKeyboard);

            if ($result)
                return true;

            // Still rate-limited after the retries: a text-only message now would be refused too
            if ($this->lastSendErrorCode === 429)
                return false;
        }

        return $this->sendMessage($message, $inlineKeyboard, $editMessageId) !== null;
    }

    protected function buildMessage(Notification $notification): array
    {
        $blocks = [];

        if ($title = $notification->getTitle())
            $blocks[] = $title;

        if ($description = $notification->getDescription())
            $blocks[] = $description;

        if ($footer = $notification->getFooterWithAttentions())
            $blocks[] = $footer;

        $message = join(PHP_EOL.Notification::EMPTY_LINE.PHP_EOL, $blocks);

        // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - -

        $buttons = $notification->getButtons();

        if (!empty($buttons))
        {
            $inlineKeyboard = [];

            foreach ($buttons as $buttonsInRow)
            {
                $inlineButtons = [];

                foreach ($buttonsInRow as $button)
                {
                    $inlineButton = null;

                    switch ($button->type)
                    {
                        case NotificationButton::kTYPE_CallbackAction:
                            $inlineButton = [
                                'text'          => $button->caption,
                                'callback_data' => CallbackAction::PackFullCustomId($button->callbackAuid),
                            ];
                            break;

                        case NotificationButton::kTYPE_Link:
                            $inlineButton = [
                                'text'          => $button->caption,
                                'url'           => $button->url,
                            ];
                            break;
                    }

                    if ($inlineButton)
                        $inlineButtons[] = $inlineButton;
                }

                $inlineKeyboard[] = $inlineButtons;
            }
        }
        else
        {
            $inlineKeyboard = null;
        }

        // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - -

        $imageUrl = $notification->getPreviewThumbnailUrl();
        $videoUrl = $notification->getPreviewMovieClipUrl();

        return [$message, $imageUrl, $videoUrl, $inlineKeyboard];
    }

    //------------------------------------------------------------------------------------------------------------------
    // Send messages

    public function sendMessage($message, $inlineKeyboard=null, $editMessageId=null): ?int
    {
        $this->lastSendError = null;

        try
        {
            if (!isset($this->user) || $this->user->platformChannelId == null)
                throw new Exception("platformChannelId is null");

            if ($message == '')
                throw new Exception("Attempt to send an empty message");

            $menu = $inlineKeyboard ? ['inline_keyboard' => $inlineKeyboard] : null;

            if ($editMessageId)
            {
                $result = $this->throttled(fn () => $this->client->editMessageText(
                    text:                   $message,
                    chat_id:                $this->user->platformChannelId,
                    message_id:             $editMessageId,
                    parse_mode:             self::FORMAT_HTML,
                    link_preview_options:   self::LINK_PREVIEW_DISABLED,
                    reply_markup:           $menu
                ));
            }
            else
            {
                $result = $this->throttled(fn () => $this->client->sendMessage(
                    chat_id:                $this->user->platformChannelId,
                    text:                   $message,
                    parse_mode:             self::FORMAT_HTML,
                    link_preview_options:   self::LINK_PREVIEW_DISABLED,
                    reply_markup:           $menu
                ));
            }

            // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - -

            $request = [
                'message'         => $message,
                'inline_keyboard' => $inlineKeyboard,
            ];

            $this->postAnalyzeResponse($editMessageId ? 'message:edit' : 'message', $message, $request, $result);

            return $result->ok ? $result->result->message_id : null;
        }
        catch (Throwable $e)
        {
            $this->lastSendError ??= $e->getMessage();
            Log::Error(get_class($this), __FUNCTION__, $e->getMessage(), $this->webhook->getRawData());
            return null;
        }
    }

    /** Our own previews go up as files: their URL is often not reachable from Telegram */
    private static function Upload(?string $url): \TuriBot\InputFile|string|null
    {
        $file = \CryptoNoises\Bots\Helpers\LocalMedia::PathForUrl($url);

        return $file !== null ? new \TuriBot\InputFile($file) : $url;
    }

    public function sendPhoto($imageUrl, $caption, $inlineKeyboard=null): ?int
    {
        $this->lastSendError = null;

        try
        {
            if (!isset($this->user) || $this->user->platformChannelId == null)
                throw new Exception("platformChannelId is null");

            $menu = $inlineKeyboard ? ['inline_keyboard' => $inlineKeyboard] : null;

            $result = $this->throttled(fn () => $this->client->sendPhoto(
                chat_id:        $this->user->platformChannelId,
                photo:          self::Upload($imageUrl),
                caption:        $caption,
                parse_mode:     self::FORMAT_HTML,
                reply_markup:   $menu
            ));

            // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - -

            $request = [
                'image_url'         => $imageUrl,
                'caption'           => $caption,
                'inline_keyboard'   => $inlineKeyboard,
            ];

            $this->postAnalyzeResponse('photo', $caption, $request, $result);

            return $result->ok ? $result->result->message_id : null;
        }
        catch (Throwable $e)
        {
            $this->lastSendError ??= $e->getMessage();
            Log::Error(get_class($this), __FUNCTION__, $e->getMessage(), $this->webhook->getRawData());
            return null;
        }
    }

    public function sendAnimation($animeUrl, $thumbUrl, $caption, $inlineKeyboard=null): ?int
    {
        $this->lastSendError = null;

        try
        {
            if (!isset($this->user) || $this->user->platformChannelId == null)
                throw new Exception("platformChannelId is null");

            $menu = $inlineKeyboard ? ['inline_keyboard' => $inlineKeyboard] : null;

            $result = $this->throttled(fn () => $this->client->sendAnimation(
                chat_id:        $this->user->platformChannelId,
                animation:      self::Upload($animeUrl),
                thumbnail:      self::Upload($thumbUrl),
                caption:        $caption,
                parse_mode:     self::FORMAT_HTML,
                reply_markup:   $menu
            ));

            // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - -

            $request = [
                'animation_url'     => $animeUrl,
                'thumb_url'         => $thumbUrl,
                'caption'           => $caption,
                'inline_keyboard'   => $inlineKeyboard,
            ];

            $this->postAnalyzeResponse('animation', $caption, $request, $result);

            return $result->ok ? $result->result->message_id : null;
        }
        catch (Throwable $e)
        {
            $this->lastSendError ??= $e->getMessage();
            Log::Error(get_class($this), __FUNCTION__, $e->getMessage(), $this->webhook->getRawData());
            return null;
        }
    }

    public function sendVideo($videoUrl, $thumbUrl, $caption, $inlineKeyboard=null): ?int
    {
        $this->lastSendError = null;

        try
        {
            if (!isset($this->user) || $this->user->platformChannelId == null)
                throw new Exception("platformChannelId is null");

            $menu = $inlineKeyboard ? ['inline_keyboard' => $inlineKeyboard] : null;

            $result = $this->throttled(fn () => $this->client->sendVideo(
                chat_id:        $this->user->platformChannelId,
                video:          self::Upload($videoUrl),
                thumbnail:      self::Upload($thumbUrl),
                caption:        $caption,
                parse_mode:     self::FORMAT_HTML,
                reply_markup:   $menu
            ));

            // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - -

            $request = [
                'video_url'         => $videoUrl,
                'thumb_url'         => $thumbUrl,
                'caption'           => $caption,
                'inline_keyboard'   => $inlineKeyboard,
            ];

            $this->postAnalyzeResponse('video', $caption, $request, $result);

            return $result->ok ? $result->result->message_id : null;
        }
        catch (Throwable $e)
        {
            $this->lastSendError ??= $e->getMessage();
            Log::Error(get_class($this), __FUNCTION__, $e->getMessage(), $this->webhook->getRawData());
            return null;
        }
    }

    public function sendMediaGroup($media): ?int
    {
        $this->lastSendError = null;

        try
        {
            if (!isset($this->user) || $this->user->platformChannelId == null)
                throw new Exception("platformChannelId is null");

            // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - -
            # https://core.telegram.org/bots/api#available-methods

            $result = $this->throttled(fn () => $this->client->sendMediaGroup(
                $this->user->platformChannelId, #   $chat_id
                $media));                        #   $media .....

            // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - -

            $this->postAnalyzeResponse('media_group', null, $media, $result);

            return $result->ok ? ($result->result[0]->message_id ?? null) : null; // an album returns a list of messages
        }
        catch (Throwable $e)
        {
            $this->lastSendError ??= $e->getMessage();
            Log::Error(get_class($this), __FUNCTION__, $e->getMessage(), $this->webhook->getRawData());
            return null;
        }
    }

    public function answerCallbackQuery(string $message): bool
    {
        try
        {
            $callbackQueryId = $this->webhook->getCallbackQueryId();

            if ($callbackQueryId == null)
                throw new Exception("callbackQueryId is NULL");

            $result = $this->client->answerCallbackQuery($callbackQueryId, $message);

            // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - -

            $this->postAnalyzeResponse('callback_answer', $message, null, $result);

            return $result->ok;
        }
        catch (Throwable $e)
        {
            Log::Error(get_class($this), __FUNCTION__, $e->getMessage(), $this->webhook->getRawData());
            return false;
        }
    }

    //------------------------------------------------------------------------------------------------------------------

    public function deleteMessage($messageId): bool
    {
        try
        {
            if (!isset($this->user) || $this->user->platformChannelId == null)
                throw new Exception("platformChannelId is null");

            $result = $this->throttled(fn () => $this->client->deleteMessage(
                $this->user->platformChannelId,
                $messageId));

            // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - -

            $request = [
                'messageId' => $messageId,
            ];

            $this->postAnalyzeResponse('message:delete', '', $request, $result);

            return $result->ok;
        }
        catch (Throwable $e)
        {
            Log::Error(get_class($this), __FUNCTION__, $e->getMessage(), $this->webhook->getRawData());
            return false;
        }
    }

    //------------------------------------------------------------------------------------------------------------------

    private function postAnalyzeResponse($subtype, $message, $request, $response): void
    {
        $this->lastSendErrorCode = $response->ok ? null : (int) ($response->error_code ?? 0);

        if (!$response->ok)
        {
            $errorMsg = '#'.$response->error_code.': '.$response->description;
            $this->lastSendError = $errorMsg;

            if ($response->error_code == 403)
                $this->user->deactivate($errorMsg);
        }
        else
        {
            $errorMsg = null;
        }

        // - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - - -

        $logItem = [
            'channel_id'    => $this->getBotId(),
            'status'        => $response->ok ? Models\Log\BotMessagesTelegram::kSTATUS_Ok : Models\Log\BotMessagesTelegram::kSTATUS_Error,
            'query_type'    => $this->webhook->getMessageId() ? self::kQUERY_TYPE_ApiResponse : self::kQUERY_TYPE_ApiSendMessage,
            'query_subtype' => $subtype,
            'user_id'       => $this->user->userId,

            'from_user_id'  => $this->user->platformUserId,
            'chat_id'       => $this->user->platformChannelId,

            'message_id'    => is_object($response->result ?? null) ? ($response->result->message_id ?? null) : null,
            'message_pid'   => $this->webhook->getMessageId(),
            'message_text'  => $message,

            'data_request'  => $request,
            'data_response' => $response,
            'error'         => $errorMsg,
        ];

        Models\Log\BotMessagesTelegram::model()->save($logItem);
    }
}
