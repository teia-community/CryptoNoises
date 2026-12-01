<?php

namespace CryptoNoises\Bots\Core;

use CryptoNoises\Core\Log;
use ErrorException;
use Throwable;

/**
 * Runs the handling of one user request: a command, a button, a message.
 *
 * Fat-Free ends the process on any PHP warning. In a long-running bot that takes the bot down for everyone over one
 * odd input, and the user gets no answer ("The application did not respond"). Here a warning becomes an exception,
 * the operators are alerted, and the caller answers the user.
 */
final class UserRequest
{
    /** @return bool false when the handling failed */
    public static function Run(string $scope, callable $handler, array $context = []): bool
    {
        $previous = null;

        $previous = set_error_handler(function (int $level, string $text, string $file = '', int $line = 0) use (&$previous)
        {
            // Deprecations, and diagnostics silenced with @, are handled as before
            if (($level & (E_DEPRECATED | E_USER_DEPRECATED)) || !(error_reporting() & $level))
                return $previous !== null ? $previous($level, $text, $file, $line) : false;

            throw new ErrorException($text, 0, $level, $file, $line);
        });

        try
        {
            $handler();
            return true;
        }
        catch (Throwable $e)
        {
            try
            {
                Log::Error($scope, 'user-request', $e->getMessage().' @'.basename($e->getFile()).':'.$e->getLine(), $context);
            }
            catch (Throwable $logError)
            {
                error_log("$scope: {$e->getMessage()} (alert failed: {$logError->getMessage()})");
            }
            return false;
        }
        finally
        {
            restore_error_handler();
        }
    }
}
