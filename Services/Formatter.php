<?php

namespace Modules\DiscordIntegration\Services;

use App\Thread;

/**
 * Turns FreeScout messages into Discord messages.
 */
class Formatter
{
    // Discord allows 4096 characters per embed.
    const PART_LENGTH = 4000;
    const MAX_PARTS = 5;
    const NAME_LENGTH = 100;

    const COLOR_CUSTOMER = 0x5865F2;
    const COLOR_STAFF = 0x3BA55D;

    public static function threadName($conversation)
    {
        $subject = trim(preg_replace('/\s+/u', ' ', (string) $conversation->getSubject()));

        return self::shorten('#'.$conversation->number.' '.$subject, self::NAME_LENGTH);
    }

    /**
     * One message, split into as many Discord messages as it needs.
     */
    public static function parts(Thread $thread, $conversation)
    {
        $from_customer = (int) $thread->type === Thread::TYPE_CUSTOMER;
        $texts = self::split(self::text($thread));

        $parts = [];
        foreach ($texts as $i => $text) {
            $embed = [
                'description' => $text,
                'color'       => $from_customer ? self::COLOR_CUSTOMER : self::COLOR_STAFF,
            ];
            if ($i === 0) {
                $embed['author'] = ['name' => self::shorten(self::author($thread, $conversation, $from_customer), 256)];
            }
            $parts[] = ['embeds' => [$embed]];
        }

        return $parts;
    }

    /**
     * Staff appear under the name that customers already see in emails, which the mailbox settings control.
     */
    protected static function author($thread, $conversation, $from_customer)
    {
        if ($from_customer) {
            $customer = $thread->created_by_customer ?: $conversation->customer;
            $name = $customer ? $customer->getFullName(true) : '';
        } else {
            $name = $conversation->mailbox->getMailFrom($thread->created_by_user, $conversation, $thread)['name'];
        }

        return trim((string) $name) ?: ($from_customer ? __('Customer') : __('Support'));
    }

    protected static function text($thread)
    {
        // The converter turns bold text and headings into capitals, so those tags are removed first.
        $html = preg_replace('#</?(b|strong)\b[^>]*>#i', '', (string) $thread->body);
        $html = preg_replace('#<(/?)(h[1-6]|th)\b[^>]*>#i', '<$1div>', $html);
        $text = trim(\Helper::htmlToText($html));
        $text = preg_replace("/\n{3,}/", "\n\n", $text);
        // Without this, a customer could hide a different address behind a link's text.
        $text = str_replace('[', '\[', $text);

        $files = $thread->attachments->pluck('file_name')->all();
        if ($files) {
            $text .= "\n\n".__('Attachments, available in FreeScout: :files', ['files' => implode(', ', $files)]);
        }

        return trim($text) === '' ? __('(no text)') : trim($text);
    }

    /**
     * A Discord message as HTML for FreeScout and emails.
     */
    public static function toHtml(array $message)
    {
        $text = $message['content'];
        foreach ($message['mentions'] ?? [] as $person) {
            $name = $person['global_name'] ?? $person['username'];
            $text = str_replace(['<@'.$person['id'].'>', '<@!'.$person['id'].'>'], '@'.$name, $text);
        }
        // Custom emoji look like <:name:123>.
        $text = preg_replace('/<a?:(\w+):\d+>/', ':$1:', $text);
        // Discord doesn't show images written this way, and in an email they could track the reader.
        $text = str_replace('![', '!\\[', $text);

        // Safe mode escapes HTML and unsafe links.
        return (new \Parsedown())->setSafeMode(true)->setBreaksEnabled(true)->text($text);
    }

    /**
     * Split long text at line breaks or spaces where possible.
     */
    protected static function split($text)
    {
        $parts = [];
        while (mb_strlen($text) > self::PART_LENGTH && count($parts) < self::MAX_PARTS - 1) {
            $part = mb_substr($text, 0, self::PART_LENGTH);
            foreach (["\n", ' '] as $separator) {
                $position = mb_strrpos($part, $separator);
                if ($position > self::PART_LENGTH / 2) {
                    $part = mb_substr($part, 0, $position);
                    break;
                }
            }
            $parts[] = $part;
            $text = ltrim(mb_substr($text, mb_strlen($part)));
        }
        $parts[] = self::shorten($text, self::PART_LENGTH);

        return $parts;
    }

    protected static function shorten($text, $length)
    {
        return mb_strlen($text) > $length ? mb_substr($text, 0, $length - 1).'…' : $text;
    }
}
