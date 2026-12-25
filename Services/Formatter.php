<?php

namespace Modules\DiscordIntegration\Services;

use App\Conversation;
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
    // Discord's limits for servers without boosts.
    const MAX_FILE_SIZE = 10 * 1024 * 1024;
    const MAX_FILES = 10;
    const MIN_PICTURE_SIZE = 20 * 1024;

    const COLOR_CUSTOMER = 0x5865F2;
    const COLOR_STAFF = 0x3BA55D;

    public static function threadName($conversation)
    {
        $subject = trim(preg_replace('/\s+/u', ' ', (string) $conversation->getSubject()));

        $status = self::isClosed($conversation) ? Conversation::STATUS_CLOSED : (int) $conversation->status;

        return self::shorten('['.self::statuses()[$status].'] #'.$conversation->number.' '.$subject, self::NAME_LENGTH);
    }

    /**
     * The statuses that people see in Discord.
     */
    public static function statuses()
    {
        return [
            Conversation::STATUS_ACTIVE  => __('Active'),
            Conversation::STATUS_PENDING => __('Pending'),
            Conversation::STATUS_CLOSED  => __('Closed'),
        ];
    }

    /**
     * Customers can see the status, so spam and deleted tickets are shown as closed.
     */
    public static function isClosed($conversation)
    {
        return $conversation->isClosed() || $conversation->isSpam() || !$conversation->isPublished();
    }

    /**
     * One message, split into as many Discord messages as it needs. A part has embeds or files.
     */
    public static function parts(Thread $thread, $conversation)
    {
        $from_customer = (int) $thread->type === Thread::TYPE_CUSTOMER;
        list($batches, $too_large) = self::files($thread);
        $texts = self::split(self::text($thread, (bool) $batches, $too_large));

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
        foreach ($batches as $files) {
            $parts[] = ['files' => $files];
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

    /**
     * The message's attachments, in groups that fit in one Discord message, and the names of files that never fit.
     */
    protected static function files($thread)
    {
        $batches = $too_large = [];
        $size = 0;
        foreach ($thread->all_attachments as $file) {
            // Small pictures inside the text are mostly logos in signatures. Larger ones are often screenshots.
            if ($file->embedded && $file->size < self::MIN_PICTURE_SIZE) {
                continue;
            }
            if ($file->size > self::MAX_FILE_SIZE) {
                $too_large[] = $file->file_name;
                continue;
            }
            if (!$batches || $size + $file->size > self::MAX_FILE_SIZE || count(end($batches)) >= self::MAX_FILES) {
                $batches[] = [];
                $size = 0;
            }
            $batches[count($batches) - 1][] = $file;
            $size += $file->size;
        }

        return [$batches, $too_large];
    }

    /**
     * A message about files that did not make it to Discord.
     */
    public static function missingFiles(array $names)
    {
        return __('Some files could not be added here: :files', ['files' => implode(', ', $names)]);
    }

    protected static function text($thread, $has_files, array $too_large)
    {
        // The converter turns bold text and headings into capitals, so those tags are removed first.
        $html = preg_replace('#</?(b|strong)\b[^>]*>#i', '', (string) $thread->body);
        $html = preg_replace('#<(/?)(h[1-6]|th)\b[^>]*>#i', '<$1div>', $html);
        $text = trim(\Helper::htmlToText($html));
        $text = preg_replace("/\n{3,}/", "\n\n", $text);
        // Without this, a customer could hide a different address behind a link's text.
        $text = str_replace('[', '\[', $text);

        if ($too_large) {
            $text .= "\n\n".self::missingFiles($too_large);
        }

        return trim($text) ?: ($has_files ? __('(attachment)') : __('(no text)'));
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
