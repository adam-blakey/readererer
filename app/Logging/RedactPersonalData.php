<?php

namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\LogRecord;

/**
 * The tap of the application's own log channels, which admins can read: the redaction Nightwatch's copy gets,
 * but the IP stays and exceptions keep their trace.
 */
class RedactPersonalData
{
    public function __invoke(Logger $logger): void
    {
        $logger->pushProcessor(fn (LogRecord $record) => NightwatchRedaction::logRecord($record, primary: true));
    }
}
