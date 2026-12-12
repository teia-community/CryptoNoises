<?php

namespace CryptoNoises\Core;

use CryptoCore\Vss\Vss;
use CryptoNoises\Bots\Connections\MatrixClient;
use CryptoNoises\Bots\Connections\TelegramBotConnection;
use CryptoNoises\Config;
use Throwable;

/**
 * Errors to the operators: a Matrix room (api.matrix.alerts_room) and/or the Telegram debugger bot.
 *
 * The same error (digits ignored) goes out at most once an hour, with a count of the repeats, and at most
 * kMAX_PER_HOUR alerts go out per hour in all; ops_alerts_sent keeps that across processes.
 */
final class OpsAlerts
{
    const kREPEAT_AFTER_SEC     = 3600;
    const kMAX_PER_HOUR         = 30;

    private static bool $sending = false;
    private static ?TelegramBotConnection $telegram = null;

    public static function Send(string $level, string $message): void
    {
        if (self::$sending)
            return;     // a failed send logs an error, which must not come back here

        self::$sending = true;

        try
        {
            $matrixRoom = Config::cfg()->matrixAlertsRoom;
            $telegram   = self::Telegram();

            if ($matrixRoom === '' && $telegram === null)
                return;

            $repeats = self::Claim($message);

            if ($repeats === null)
                return;

            $environment = Config::cfg()->isProduction() ? 'PROD' : 'STAGING';
            $text = "[$environment] $level: ".mb_substr($message, 0, 1500).($repeats ? " (+$repeats similar in the last hour)" : '');

            if ($matrixRoom !== '' && MatrixClient::IsConfigured())
                self::SendMatrix($matrixRoom, $text);

            $telegram?->sendMessage(htmlspecialchars($text, ENT_QUOTES));
        }
        catch (Throwable $e)
        {
            error_log('OpsAlerts: '.$e->getMessage());
        }
        finally
        {
            self::$sending = false;
        }
    }

    /** Straight to the room, unless it fails or older alerts still wait in the outbox: then into the outbox, in order */
    private static function SendMatrix(string $room, string $text): void
    {
        try
        {
            if (!Vss::db()->queryScalar("SELECT EXISTS (SELECT 1 FROM ops_alerts_outbox)"))
            {
                MatrixClient::I()->sendMessage($room, ['msgtype' => 'm.notice', 'body' => $text]);
                return;
            }
        }
        catch (Throwable $e)
        {
            error_log('OpsAlerts: '.$e->getMessage());
        }

        Vss::db()->query("INSERT INTO ops_alerts_outbox (body) VALUES (:b)", ['b' => $text]);
    }

    /**
     * Sends the outbox, oldest first, with the time each alert was raised. Called by the Matrix sync loop once its
     * syncs succeed again; throws at the first failure and keeps what is left. Alerts older than a day are dropped.
     * @return int alerts sent
     */
    public static function FlushMatrixOutbox(): int
    {
        $room = Config::cfg()->matrixAlertsRoom;

        if ($room === '')
            return 0;

        Vss::db()->query("DELETE FROM ops_alerts_outbox WHERE ts_created < NOW() - INTERVAL 1 DAY");

        $sent = 0;

        foreach (Vss::db()->query("SELECT id, UNIX_TIMESTAMP(ts_created) ts, body FROM ops_alerts_outbox ORDER BY id LIMIT 50") as $row)
        {
            $body = $row['body'].' (delayed, raised '.gmdate('H:i', (int) $row['ts']).' UTC)';
            MatrixClient::I()->sendMessage($room, ['msgtype' => 'm.notice', 'body' => $body]);
            Vss::db()->query("DELETE FROM ops_alerts_outbox WHERE id = :id", ['id' => $row['id']]);
            $sent++;
        }

        return $sent;
    }

    /** @return int|null repeats since the last time this error went out; null when it is not to be sent now */
    private static function Claim(string $message): ?int
    {
        $hash = sha1(preg_replace('/\d+/', '#', $message));
        $row  = Vss::db()->queryRow("SELECT repeats, ts_sent > NOW() - INTERVAL :s SECOND AS recent FROM ops_alerts_sent WHERE alert_hash = :h",
            ['h' => $hash, 's' => self::kREPEAT_AFTER_SEC]);

        if (!empty($row['recent']))
        {
            Vss::db()->query("UPDATE ops_alerts_sent SET repeats = repeats + 1 WHERE alert_hash = :h", ['h' => $hash]);
            return null;
        }

        $sentLastHour = (int) Vss::db()->queryScalar("SELECT COUNT(*) FROM ops_alerts_sent WHERE ts_sent > NOW() - INTERVAL 1 HOUR");

        if ($sentLastHour >= self::kMAX_PER_HOUR)
            return null;

        Vss::db()->query("INSERT INTO ops_alerts_sent (alert_hash, ts_sent, repeats) VALUES (:h, NOW(), 0)
            ON DUPLICATE KEY UPDATE ts_sent = NOW(), repeats = 0", ['h' => $hash]);

        return (int) ($row['repeats'] ?? 0);
    }

    private static function Telegram(): ?TelegramBotConnection
    {
        if (self::$telegram === null && defined('TELEGRAM_DEBUGGER_API') && TELEGRAM_DEBUGGER_API != '' && TELEGRAM_DEBUGGER_USER_ID > 0)
        {
            $connection = new TelegramBotConnection(TELEGRAM_DEBUGGER_API);

            if ($connection->initUserByTelegramIds(TELEGRAM_DEBUGGER_USER_ID, TELEGRAM_DEBUGGER_USER_ID))
                self::$telegram = $connection;
        }

        return self::$telegram;
    }
}
