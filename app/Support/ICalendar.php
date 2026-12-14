<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/** Writes an iCalendar (RFC 5545) feed; times are in UTC so no time zone definitions are needed. */
class ICalendar
{
    /** @param  iterable<array{uid: string, summary: string, start: Carbon, end: Carbon, all_day?: bool, description?: ?string, location?: ?string, url?: ?string}>  $events */
    public static function render(string $name, iterable $events): string
    {
        $host = parse_url(config('app.url'), PHP_URL_HOST) ?: 'readererer';
        $stamp = now()->utc()->format('Ymd\THis\Z');
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Readererer//Calendar feed//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:'.self::text($name),
            'REFRESH-INTERVAL;VALUE=DURATION:PT1H',
            'X-PUBLISHED-TTL:PT1H',
        ];

        foreach ($events as $event) {
            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:'.$event['uid'].'@'.$host;
            $lines[] = 'DTSTAMP:'.$stamp;
            if ($event['all_day'] ?? false) {
                $lines[] = 'DTSTART;VALUE=DATE:'.$event['start']->format('Ymd');
                $lines[] = 'DTEND;VALUE=DATE:'.$event['end']->copy()->addDay()->format('Ymd');
            } else {
                $lines[] = 'DTSTART:'.$event['start']->copy()->utc()->format('Ymd\THis\Z');
                $lines[] = 'DTEND:'.$event['end']->copy()->utc()->format('Ymd\THis\Z');
            }
            $lines[] = 'SUMMARY:'.self::text($event['summary']);
            foreach (['description' => 'DESCRIPTION', 'location' => 'LOCATION'] as $key => $property) {
                if (filled($event[$key] ?? null)) {
                    $lines[] = $property.':'.self::text($event[$key]);
                }
            }
            if (filled($event['url'] ?? null)) {
                $lines[] = 'URL:'.$event['url'];
            }
            $lines[] = 'END:VEVENT';
        }

        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", array_map(self::fold(...), $lines))."\r\n";
    }

    private static function text(string $value): string
    {
        return str_replace(['\\', ';', ',', "\r\n", "\n", "\r"], ['\\\\', '\;', '\,', '\n', '\n', '\n'], $value);
    }

    /** Lines longer than 75 octets continue on lines starting with a space, never splitting a UTF-8 character. */
    private static function fold(string $line): string
    {
        $folded = '';
        $limit = 75;
        while (strlen($line) > $limit) {
            $chunk = mb_strcut($line, 0, $limit, 'UTF-8');
            $folded .= $chunk."\r\n ";
            $line = substr($line, strlen($chunk));
            $limit = 74;
        }

        return $folded.$line;
    }
}
